<?php

namespace App\Services\Stock;

use App\Enums\StatutTransfert;
use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\MouvementStock;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\TransfertRetourLigne;
use App\Models\VarianteStock;
use App\Services\Logistique\ClotureTransfertService;
use App\Services\MouvementStockService;
use App\Services\TransfertActiviteService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\OperationRegularisation;
use App\Support\Stock\Ecarts\TraitementEcart;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Régularisation des parts « À régulariser » d'un transfert (ADR 0081, REGUL-001 à 010) :
 *  - décisions de la fiche du transfert (REGUL-003), après l'accord de la réception ;
 *  - retour au site source après la réception (D18, REGUL-009), imputé par TransfertRetourService ;
 *  - compensation d'une décision (REGUL-005), seule correction possible : contre-mouvements et
 *    décision d'annulation au journal, la part redevient en attente et un transfert clôturé
 *    revient à « Réceptionné » (ADR 0084, TRL-030 à TRL-039) ;
 *  - blocage de l'invalidation de la réception tant qu'une décision avec mouvement n'est pas
 *    compensée (REGUL-006, tranché le 18/12/2026).
 *
 * Toute écriture se fait sous le verrou du transfert, déjà pris par la réception, le retour et
 * l'invalidation, puis sous celui de la part ou de la décision : la quantité en attente est relue
 * sous ces verrous, deux décisions simultanées ne peuvent pas toutes deux aboutir et une même
 * quantité n'est jamais régularisée deux fois (REGUL-010). Chaque mouvement a pour origine sa
 * décision (index unique des mouvements) : aucune double entrée ni sortie.
 *
 * Valorisation (ADR 0079) : voir valorisation() pour les décisions, compenserRetour() pour la
 * compensation d'un retour ; une décision compensée est annulée à la valeur exacte de ses mouvements.
 */
final class RegularisationEcartsService
{
    public const MESSAGE_PART_CHANGEE = 'Cet écart a changé entre-temps (une autre décision ou un retour vient d\'être enregistré) : rechargez la fiche avant de décider.';

    /**
     * Quantité qui peut encore revenir au site source après la réception, ou null quand la réception
     * n'est pas au journal (réception antérieure à l'ADR 0081 : la règle de l'ADR 0029 s'applique).
     */
    public static function quantiteRetournableApresReception(TransfertLigne $ligne): ?int
    {
        $parts = self::partsRetournables($ligne);

        return $parts?->sum(fn (EcartRepartition $part) => $part->quantiteEnAttente());
    }

    /**
     * Impute un retour après la réception aux parts en attente, « Ramené au site source » d'abord :
     * une décision par part, rattachée à la ligne de retour qui porte l'entrée au site source. Sans
     * effet pour une réception hors journal.
     *
     * @throws LogicException si la quantité dépasse ce qui est en attente : le service de retour l'a bornée avant
     */
    public static function imputerRetour(TransfertLigne $ligne, TransfertRetourLigne $retourLigne, int $quantite, ?string $auteurId): void
    {
        self::exigerTransaction();

        $parts = self::partsRetournables($ligne);
        if ($parts === null) {
            return;
        }

        $reste = $quantite;

        foreach ($parts as $part) {
            $enAttente = $part->quantiteEnAttente();
            $imputee = min($enAttente, $reste);
            if ($imputee <= 0) {
                continue;
            }

            EcartRegularisation::create([
                'organization_id' => $part->organization_id,
                'ecart_repartition_id' => $part->id,
                'decision' => DecisionRegularisation::RETOUR_SITE_SOURCE,
                'quantite' => $imputee,
                'source_type' => $retourLigne->getMorphClass(),
                'source_id' => $retourLigne->getKey(),
                'auteur_id' => $auteurId,
                'decide_at' => now(),
            ]);

            $part->actualiserStatutRegularisation();

            $reste -= $imputee;
        }

        if ($reste > 0) {
            throw new LogicException("Retour de {$quantite} supérieur à la quantité en attente de régularisation.");
        }
    }

    /**
     * Décision de la fiche du transfert sur une part à régulariser (REGUL-003). Les permissions et
     * les sites couverts sont vérifiés par TransfertLogistiquePolicy::deciderRegularisation() ; l'état
     * (accord de la réception, quantité en attente, stock du site source) est relu ici, sous verrou.
     *
     * @param  ?int  $enAttenteVue  quantité en attente affichée à l'utilisateur : la décision est refusée si elle a changé entre-temps (double envoi, décision ou retour concurrent)
     * @param  bool  $cloturer  clôture le transfert si plus rien ne s'y oppose (ADR 0084, TRL-028) ; faux quand l'appelant vérifie la clôture lui-même, en fin d'opération
     *
     * @throws ValidationException
     */
    public static function decider(
        TransfertLogistique $transfert,
        string $partId,
        DecisionRegularisation $decision,
        int $quantite,
        ?string $commentaire,
        ?int $enAttenteVue,
        ?string $auteurId,
        bool $cloturer = true,
    ): EcartRegularisation {
        if (! $decision->estDeFiche()) {
            throw new LogicException("La décision « {$decision->label()} » ne se prend pas depuis la fiche du transfert.");
        }

        $commentaire = self::texte($commentaire);
        if ($decision->commentaireObligatoire() && $commentaire === null) {
            self::refuser('commentaire', "Un commentaire est obligatoire pour « {$decision->label()} ».");
        }
        if ($quantite <= 0) {
            self::refuser('quantite', 'La quantité régularisée doit être d\'au moins 1.');
        }

        return DB::transaction(function () use ($transfert, $partId, $decision, $quantite, $commentaire, $enAttenteVue, $auteurId, $cloturer) {
            $transfert = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();

            $raison = self::raisonDecisionImpossible($transfert);
            if ($raison !== null) {
                self::refuser('regularisation', $raison);
            }

            $part = self::partDuTransfert($transfert, $partId);

            if (! $decision->applicableA($part->motif, $part->est_excedent)) {
                self::refuser('decision', "« {$decision->label()} » ne s'applique pas à un écart « {$part->motif->label()} ».");
            }

            $enAttente = $part->quantiteEnAttente();
            if ($enAttenteVue !== null && $enAttenteVue !== $enAttente) {
                self::refuser('regularisation', self::MESSAGE_PART_CHANGEE);
            }
            if ($quantite > $enAttente) {
                self::refuser('quantite', "Seules {$enAttente} unité(s) de cet écart restent à régulariser : {$quantite} demandées.");
            }

            $id = (string) Str::ulid();
            $variante = $part->saisie->produit_variante_id;

            // Sortie d'abord : son contrôle de stock refuse la décision avant toute écriture.
            $mouvements = $decision->mouvements();
            arsort($mouvements);
            foreach ($mouvements as $cote => $sens) {
                $siteId = self::site($transfert, $cote);
                if ($sens === 'sortie') {
                    self::exigerDisponible($variante, $siteId, $transfert->organization_id, $quantite, 'Stock disponible insuffisant au site source pour confirmer la provenance', 'faites d\'abord l\'inventaire du site source (REGUL-004).');
                }

                MouvementStockService::appliquer(
                    varianteId: $variante,
                    siteId: $siteId,
                    orgId: $transfert->organization_id,
                    type: $sens,
                    quantite: $quantite,
                    sourceType: EcartRegularisation::class,
                    sourceId: $id,
                    userId: $auteurId,
                    valorisation: self::valorisation($decision, $sens, $quantite, $transfert, $part),
                );
            }

            $regularisation = EcartRegularisation::forceCreate([
                'id' => $id,
                'organization_id' => $part->organization_id,
                'ecart_repartition_id' => $part->id,
                'decision' => $decision,
                'quantite' => $quantite,
                // Origine de ses mouvements : la décision elle-même ; aucune sans mouvement.
                'source_type' => $decision->creeMouvement() ? EcartRegularisation::class : null,
                'source_id' => $decision->creeMouvement() ? $id : null,
                'commentaire' => $commentaire,
                'auteur_id' => $auteurId,
                'decide_at' => now(),
            ]);

            $part->actualiserStatutRegularisation();

            TransfertActiviteService::log($transfert, 'regularisation_decidee', self::trace($transfert, $part, $regularisation, $commentaire), $auteurId);

            if ($cloturer) {
                ClotureTransfertService::cloturerSiPossible($transfert);
            }

            return $regularisation;
        });
    }

    /**
     * Compense une décision (REGUL-005) : ses mouvements sont annulés par contre-mouvements, une
     * décision de compensation est écrite au journal et la part redevient en attente. Un retour au
     * site source (D18) est compensé par une sortie au site source, rattachée à la compensation, et
     * la quantité retournée de la ligne diminue d'autant. Une décision ne se compense qu'une fois.
     *
     * Un transfert clôturé revient à « Réceptionné », réception toujours approuvée, et se clôturera de
     * nouveau après une nouvelle décision, quelle que soit sa date (ADR 0084, TRL-029, TRL-034).
     * Refusée si la valeur du stock devenait négative ou incohérente (TRL-035). Aucune commission n'est
     * modifiée (TRL-036).
     *
     * @param  ?OperationRegularisation  $operation  clé envoyée par l'écran : un rejeu rend l'annulation déjà enregistrée
     *
     * @throws ValidationException
     */
    public static function compenser(TransfertLogistique $transfert, string $regularisationId, ?string $motif, ?string $auteurId, ?OperationRegularisation $operation = null): EcartRegularisation
    {
        $motif = self::texte($motif);
        if ($motif === null) {
            self::refuser('motif', 'Le motif de la compensation est obligatoire.');
        }

        return DB::transaction(function () use ($transfert, $regularisationId, $motif, $auteurId, $operation) {
            $transfert = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();

            $dejaEnregistree = $operation !== null ? self::compensationDeLOperation($transfert, $operation) : null;
            if ($dejaEnregistree !== null) {
                return $dejaEnregistree;
            }

            $decision = EcartRegularisation::whereKey($regularisationId)
                ->where('organization_id', $transfert->organization_id)
                ->lockForUpdate()
                ->first();

            if ($decision === null || ! self::partsDuTransfert($transfert)->whereKey($decision->ecart_repartition_id)->exists()) {
                self::refuser('regularisation', 'Cette décision n\'appartient pas à une réception active de ce transfert.');
            }
            if ($decision->decision === DecisionRegularisation::COMPENSATION) {
                self::refuser('regularisation', 'Une compensation ne se compense pas : prenez une nouvelle décision.');
            }
            if ($decision->estCompensee()) {
                self::refuser('regularisation', 'Cette décision a déjà été compensée.');
            }

            $part = EcartRepartition::whereKey($decision->ecart_repartition_id)->lockForUpdate()->firstOrFail();
            $variante = $part->saisie->produit_variante_id;
            $id = (string) Str::ulid();
            $statutAvant = $transfert->statut;

            $effet = match (true) {
                $decision->decision === DecisionRegularisation::RETOUR_SITE_SOURCE => self::compenserRetour($transfert, $part, $decision, $id, $variante, $auteurId),
                $decision->decision->creeMouvement() => self::compenserMouvements($transfert, $part, $decision, $variante),
                default => ['mouvements' => [], 'valorisation' => null],
            };

            $compensation = EcartRegularisation::forceCreate([
                'id' => $id,
                'organization_id' => $decision->organization_id,
                'ecart_repartition_id' => $part->id,
                'decision' => DecisionRegularisation::COMPENSATION,
                'quantite' => $decision->quantite,
                'source_type' => $decision->decision === DecisionRegularisation::RETOUR_SITE_SOURCE ? EcartRegularisation::class : null,
                'source_id' => $decision->decision === DecisionRegularisation::RETOUR_SITE_SOURCE ? $id : null,
                'commentaire' => $motif,
                'auteur_id' => $auteurId,
                'decide_at' => now(),
                'operation_id' => $operation?->cle,
                'operation_empreinte' => $operation?->empreinte,
            ]);

            $decision->update(['compensee_par_id' => $compensation->id, 'compensee_at' => now()]);

            $part->actualiserStatutRegularisation();

            if ($transfert->isCloture()) {
                $transfert->update([
                    'statut' => StatutTransfert::RECEPTION->value,
                    'cloture_automatique' => true,
                ]);
            }

            TransfertActiviteService::log($transfert, 'regularisation_compensee', [
                ...self::trace($transfert, $part, $decision, $motif),
                'compensation_id' => $compensation->id,
                'statut_avant' => $statutAvant->value,
                'statut_avant_label' => $statutAvant->label(),
                'statut_apres' => $transfert->statut->value,
                'statut_apres_label' => $transfert->statut->label(),
                'contre_mouvements' => $effet['mouvements'],
                // Null : variante non valorisée ou aucun mouvement, jamais une valeur de 0.
                'effet_valeur' => $effet['valorisation'],
            ], $auteurId);

            return $compensation;
        });
    }

    /** @throws ValidationException si la clé a servi à une autre saisie */
    private static function compensationDeLOperation(TransfertLogistique $transfert, OperationRegularisation $operation): ?EcartRegularisation
    {
        $existante = EcartRegularisation::where('organization_id', $transfert->organization_id)
            ->where('operation_id', $operation->cle)
            ->first();

        if ($existante !== null) {
            $operation->exigerMemeSaisie($existante->operation_empreinte);
        }

        return $existante;
    }

    /**
     * REGUL-006 : une réception dont une décision avec mouvement (retour au site source compris)
     * n'est pas compensée ne peut pas être invalidée. Null quand l'invalidation est permise.
     */
    public static function raisonInvalidationImpossible(TransfertLogistique $transfert): ?string
    {
        $bloquantes = EcartRegularisation::query()
            ->whereIn('decision', array_map(fn (DecisionRegularisation $d) => $d->value, DecisionRegularisation::avecMouvement()))
            ->whereNull('compensee_par_id')
            ->whereIn('ecart_repartition_id', self::partsDuTransfert($transfert)->select('ecarts_repartitions.id'))
            ->count();

        if ($bloquantes === 0) {
            return null;
        }

        return "La réception ne peut pas être renvoyée en livraison : {$bloquantes} régularisation(s) avec mouvement de stock (retour au site source compris) y sont rattachées. Compensez-les d'abord depuis « Écarts à régulariser » : toute correction passe par une compensation tracée.";
    }

    /** Appelé par l'invalidation, sous le verrou du transfert (REGUL-006). */
    public static function refuserInvalidationSiRegularisee(TransfertLogistique $transfert): void
    {
        $raison = self::raisonInvalidationImpossible($transfert);
        if ($raison !== null) {
            self::refuser('decision', $raison);
        }
    }

    /** REGUL-002 : une décision n'est possible qu'une fois la réception enregistrée et approuvée. */
    public static function raisonDecisionImpossible(TransfertLogistique $transfert): ?string
    {
        if (! in_array($transfert->statut, [StatutTransfert::RECEPTION, StatutTransfert::CLOTURE], true)) {
            return 'Un écart ne se régularise qu\'une fois la réception enregistrée.';
        }

        if (! $transfert->isValideeAdmin()) {
            return $transfert->isRefuseeAdmin()
                ? 'La réception a été refusée : un écart ne se régularise qu\'après l\'accord de la réception.'
                : 'La réception doit d\'abord être approuvée : un écart ne se régularise qu\'après l\'accord de la réception.';
        }

        return null;
    }

    /**
     * Parts à régulariser des réceptions actives du transfert, toutes décisions comprises (REGUL-001).
     *
     * @return Builder<EcartRepartition>
     */
    public static function partsDuTransfert(TransfertLogistique $transfert): Builder
    {
        return EcartRepartition::query()
            ->where('traitement', TraitementEcart::A_REGULARISER->value)
            ->whereHas('saisie', fn (Builder $q) => $q
                ->where('operation_type', $transfert->getMorphClass())
                ->where('operation_id', $transfert->getKey())
                ->where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)
                ->where('statut', EcartSaisie::STATUT_ACTIF));
    }

    private static function partDuTransfert(TransfertLogistique $transfert, string $partId): EcartRepartition
    {
        $part = self::partsDuTransfert($transfert)->whereKey($partId)->lockForUpdate()->first();

        if ($part === null) {
            self::refuser('regularisation', 'Cet écart n\'est pas à régulariser sur une réception active de ce transfert.');
        }

        return $part;
    }

    /**
     * Contre-mouvements des mouvements de la décision. Une entrée annulée retire la marchandise du
     * site : refusée si elle n'y est plus disponible (jamais de stock négatif pour un transfert).
     *
     * @return array{mouvements: list<array<string, mixed>>, valorisation: ?array<string, int|float>}
     */
    private static function compenserMouvements(TransfertLogistique $transfert, EcartRepartition $part, EcartRegularisation $decision, string $variante): array
    {
        foreach ($decision->decision->mouvements() as $cote => $sens) {
            // Tous les stocks sont verrouillés avant la valorisation, comme dans appliquer().
            VarianteStock::lockOuCreer($variante, self::site($transfert, $cote), $transfert->organization_id);
            if ($sens === 'entree') {
                self::exigerDisponible($variante, self::site($transfert, $cote), $transfert->organization_id, $decision->quantite, 'La marchandise régularisée n\'est plus disponible', 'corrigez d\'abord le stock du site par un ajustement d\'inventaire.');
            }
        }

        $effet = EffetCompensationService::verifierSousVerrou($transfert, $decision, $part);

        $annules = MouvementStockService::annulerMouvementsDeSource(EcartRegularisation::class, $decision->id);

        if ($annules->count() !== count($decision->decision->mouvements())) {
            throw new LogicException("Décision {$decision->id} : mouvements introuvables ou déjà annulés.");
        }

        // Relu en base : le lien vers le contre-mouvement n'est pas reporté sur les modèles retournés.
        $contreMouvements = MouvementStock::whereIn('id', $annules->pluck('id'))->pluck('annule_par_id')->all();

        return self::avecIdentifiants($effet, $transfert, $contreMouvements);
    }

    /**
     * Retour au site source compensé : sortie au site source rattachée à la compensation (l'entrée
     * du retour, partagée par les parts du même retour, reste intacte) et quantité retournée de la
     * ligne diminuée d'autant.
     *
     * @return array{mouvements: list<array<string, mixed>>, valorisation: ?array<string, int|float>}
     */
    private static function compenserRetour(TransfertLogistique $transfert, EcartRepartition $part, EcartRegularisation $decision, string $compensationId, string $variante, ?string $auteurId): array
    {
        $ligne = TransfertLigne::whereKey($part->saisie->ligne_id)->lockForUpdate()->firstOrFail();
        if ((int) $ligne->quantite_retournee < $decision->quantite) {
            throw new LogicException("Ligne {$ligne->id} : quantité retournée inférieure au retour à compenser.");
        }

        self::exigerDisponible($variante, $transfert->site_source_id, $transfert->organization_id, $decision->quantite, 'La marchandise retournée n\'est plus disponible au site source', 'corrigez d\'abord le stock du site par un ajustement d\'inventaire.');

        $effet = EffetCompensationService::verifierSousVerrou($transfert, $decision, $part);

        $sortie = MouvementStockService::appliquer(
            varianteId: $variante,
            siteId: $transfert->site_source_id,
            orgId: $transfert->organization_id,
            type: 'sortie',
            quantite: $decision->quantite,
            sourceType: EcartRegularisation::class,
            sourceId: $compensationId,
            userId: $auteurId,
            valorisation: EffetCompensationService::contexteRetour($transfert, $decision),
        );

        $ligne->update(['quantite_retournee' => (int) $ligne->quantite_retournee - $decision->quantite]);

        return self::avecIdentifiants($effet, $transfert, [$sortie?->id]);
    }

    /**
     * Contre-mouvements tracés avec l'identifiant de chaque mouvement écrit (TRL-039).
     *
     * @param  array{mouvements: list<array<string, mixed>>, valorisation: ?array<string, int|float>}  $effet
     * @param  list<?string>  $ids
     * @return array{mouvements: list<array<string, mixed>>, valorisation: ?array<string, int|float>}
     */
    private static function avecIdentifiants(array $effet, TransfertLogistique $transfert, array $ids): array
    {
        $parSite = MouvementStock::whereIn('id', array_filter($ids))->pluck('id', 'site_id');

        return [
            'mouvements' => array_map(fn (array $m) => [
                ...$m,
                'mouvement_id' => $parSite->get(self::site($transfert, $m['cote'])),
            ], $effet['mouvements']),
            'valorisation' => $effet['valorisation'],
        ];
    }

    /** Disponible (physique − réservé) relu sous le verrou du stock, avant une sortie. */
    private static function exigerDisponible(string $varianteId, string $siteId, string $orgId, int $quantite, string $constat, string $conseil): void
    {
        $stock = VarianteStock::lockOuCreer($varianteId, $siteId, $orgId);
        $disponible = (int) $stock->qte_stock - (int) $stock->qte_reservee;

        if ($disponible < $quantite) {
            self::refuser('quantite', "{$constat} : {$quantite} à retirer, {$disponible} disponible(s) ; {$conseil}");
        }
    }

    /** Détail figé de la décision pour l'historique du transfert. */
    private static function trace(TransfertLogistique $transfert, EcartRepartition $part, EcartRegularisation $decision, ?string $commentaire): array
    {
        $part->saisie->loadMissing('ligne.variante.produit');

        return [
            'regularisation_id' => $decision->id,
            'produit' => $part->saisie->ligne?->variante?->produit?->nom ?? 'Produit',
            'motif_ecart' => $part->motif->label(),
            // Équipe et véhicule du constat, conservés même sans nom affichable.
            'equipe_livraison_id' => $part->saisie->equipe_livraison_id,
            'vehicule_id' => $part->saisie->vehicule_id,
            'decision' => $decision->decision->value,
            'decision_label' => $decision->decision->label(),
            'quantite' => $decision->quantite,
            'commentaire' => $commentaire,
            'mouvements' => collect($decision->decision->mouvements())
                ->map(fn (string $sens, string $cote) => [
                    'site' => $cote === 'source' ? $transfert->siteSource?->nom : $transfert->siteDestination?->nom,
                    'sens' => $sens,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Valorisation d'un mouvement de décision (ADR 0079). Le transfert est réceptionné : rien de la
     * ligne n'est en transit, et le manque de la réception a déjà quitté la valeur comme une perte.
     *  - Provenance confirmée : transfert non enregistré du site source vers la destination ; les
     *    deux mouvements passent par le transit dans la même transaction, la valeur ne change pas.
     *  - Retrouvé au site source : la marchandise revient, à la valeur unitaire de la sortie de la
     *    ligne au départ, comme un retour au site source (STK-022 b).
     *  - Provenance inconnue : entrée au CUMP du moment, comme un ajustement d'inventaire.
     */
    private static function valorisation(DecisionRegularisation $decision, string $sens, int $quantite, TransfertLogistique $transfert, EcartRepartition $part): ?ContexteValorisation
    {
        return match ($decision) {
            DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE => ContexteValorisation::transfert($sens === 'sortie' ? $quantite : -$quantite),
            DecisionRegularisation::RETROUVE_SITE_SOURCE => ContexteValorisation::retour(TransfertLigne::class, $part->saisie->ligne_id, $transfert->site_source_id),
            default => null,
        };
    }

    private static function site(TransfertLogistique $transfert, string $cote): string
    {
        return $cote === 'source' ? $transfert->site_source_id : $transfert->site_destination_id;
    }

    /**
     * Parts retournables de la réception active de la ligne, dans l'ordre d'imputation ; null sans
     * réception au journal.
     *
     * @return ?Collection<int, EcartRepartition>
     */
    private static function partsRetournables(TransfertLigne $ligne): ?Collection
    {
        $saisie = EcartSaisie::query()
            ->where('ligne_type', $ligne->getMorphClass())
            ->where('ligne_id', $ligne->getKey())
            ->where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)
            ->where('statut', EcartSaisie::STATUT_ACTIF)
            ->first();

        if ($saisie === null) {
            return null;
        }

        $ordre = DecisionRegularisation::motifsRetournables();

        return $saisie->repartitions()
            ->where('traitement', TraitementEcart::A_REGULARISER->value)
            // Un surplus n'a jamais quitté le site source pour le système : il n'y revient pas en stock.
            ->where('est_excedent', false)
            ->whereIn('motif', array_map(fn ($motif) => $motif->value, $ordre))
            ->get()
            ->sortBy(fn (EcartRepartition $part) => array_search($part->motif, $ordre, true))
            ->values();
    }

    private static function texte(?string $valeur): ?string
    {
        $valeur = $valeur !== null ? trim($valeur) : null;

        return $valeur === null || $valeur === '' ? null : mb_substr($valeur, 0, 500);
    }

    private static function refuser(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }

    private static function exigerTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Une régularisation s\'écrit dans une transaction, sous le verrou du transfert.');
        }
    }
}
