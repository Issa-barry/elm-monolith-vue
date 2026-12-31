<?php

namespace App\Services\Ventes;

use App\Enums\AuditEvent;
use App\Models\CashbackTransaction;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\CommandeVenteRetour;
use App\Models\CommandeVenteRetourLigne;
use App\Models\Parametre;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\CommandeVenteActiviteService;
use App\Services\MouvementStockService;
use App\Services\Ventes\Regularisation\RegularisationVenteService;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Réception à l'agence d'un retour de livraison déclaré (ADR 0082, RETREC-005 à 015) : l'agent
 * répartit TOUTE la quantité déclarée de chaque ligne entre saine, cassée, perdue, restée chez le
 * client, refus annulé par le client et autre. Seule la part saine entre en stock, au site de la
 * vente, à la valeur de la sortie du chargement ; les autres catégories ne créent aucun mouvement
 * (la marchandise est déjà sortie au chargement). La facture, la commission et la comptabilité
 * restent celles de la déclaration : jamais de hausse à la réception.
 *
 * La réception est définitive et débloque le véhicule quand c'était son dernier retour en attente,
 * quelle que soit la répartition. Une quantité restée chez le client, un refus annulé ou une
 * marchandise revenue en plus et mise de côté ouvrent le suivi commercial, qui ne bloque ni le
 * véhicule ni la clôture de la commande.
 *
 * Contrôles faits ici et non seulement dans la Policy (le Gate::before du super administrateur la
 * contourne) : permission, retour de cette vente encore en attente, séparation des tâches — le
 * déclarant ne réceptionne pas son retour, super administrateur compris, sauf dérogation de
 * l'organisation (tracée).
 */
final class ReceptionRetourVenteService
{
    /** Catégories dont la somme doit égaler la quantité déclarée de la ligne. */
    public const CATEGORIES = [
        'quantite_recue_saine',
        'quantite_cassee',
        'quantite_perdue',
        'quantite_restee_client',
        'quantite_refus_annule',
        'quantite_autre',
    ];

    private const NON_AUTORISE = 'Vous n\'êtes pas autorisé à réceptionner ce retour.';

    /** Quantités qui ouvrent le suivi commercial (RETREC-019 et RETREC-022). */
    private const QUANTITES_A_SUIVRE = ['quantite_restee_client', 'quantite_refus_annule', 'quantite_mise_de_cote'];

    /**
     * @param  array<int, array<string, mixed>>  $lignesData  une entrée par ligne du retour : `id` (ligne du retour), les six catégories, `justification_autre`, `quantite_mise_de_cote`
     *
     * @throws ValidationException
     */
    public static function receptionner(
        CommandeVente $commande,
        string $retourId,
        array $lignesData,
        ?string $commentaire,
        User $user,
    ): CommandeVenteRetour {
        if (! $user->can('ventes.receptionner_retour') || $user->organization_id !== $commande->organization_id) {
            throw ValidationException::withMessages(['reception' => self::NON_AUTORISE]);
        }

        $commentaire = $commentaire !== null && trim($commentaire) !== '' ? trim($commentaire) : null;

        return DB::transaction(function () use ($commande, $retourId, $lignesData, $commentaire, $user) {
            $commande = CommandeVente::whereKey($commande->id)->lockForUpdate()->firstOrFail();

            $retour = CommandeVenteRetour::whereKey($retourId)
                ->where('commande_vente_id', $commande->id)
                ->where('organization_id', $commande->organization_id)
                ->lockForUpdate()
                ->first();

            if ($retour === null) {
                throw ValidationException::withMessages(['reception' => 'Ce retour n\'appartient pas à cette vente.']);
            }

            $raison = self::raisonReceptionImpossible($retour, $user);
            if ($raison !== null) {
                throw ValidationException::withMessages(['reception' => $raison]);
            }

            $parLeDeclarant = self::estLeDeclarant($retour, $user);

            $retour->load('lignes.ligne.variante.produit.produitType');
            $repartitions = self::normaliser($retour, $lignesData);

            if (collect($repartitions)->sum('quantite_mise_de_cote') > 0) {
                $raisonMiseDeCote = self::raisonMiseDeCoteImpossible($commande);
                if ($raisonMiseDeCote !== null) {
                    throw ValidationException::withMessages(['lignes' => $raisonMiseDeCote]);
                }
            }

            $detailLignes = [];
            foreach ($retour->lignes as $ligne) {
                $repartition = $repartitions[$ligne->id];
                $ligne->update($repartition);

                self::reintegrerPartSaine($commande, $ligne, $user->id);

                $detailLignes[] = [
                    'produit' => $ligne->libelle_snapshot,
                    'variante_id' => $ligne->variante_id,
                    'quantite_declaree' => (int) $ligne->quantite_retournee,
                    ...$repartition,
                ];
            }

            $aSuivre = collect($repartitions)->contains(
                fn (array $r) => collect(self::QUANTITES_A_SUIVRE)->contains(fn (string $cle) => $r[$cle] > 0),
            );

            $retour->update([
                'statut_reception' => CommandeVenteRetour::RECEPTION_FAITE,
                'receptionne_at' => now(),
                'receptionne_par_id' => $user->id,
                'commentaire_reception' => $commentaire,
                'derogation_meme_auteur' => $parLeDeclarant,
                'suivi_commercial' => $aSuivre ? CommandeVenteRetour::SUIVI_A_SUIVRE : null,
            ]);

            $details = array_filter([
                'retour_id' => $retour->id,
                'lignes' => $detailLignes,
                'quantite_entree_stock' => collect($repartitions)->sum('quantite_recue_saine'),
                'livreur_id' => $retour->livreur_id,
                'suivi_commercial' => $retour->suivi_commercial,
                'derogation_meme_auteur' => $parLeDeclarant ?: null,
                'commentaire' => $commentaire,
            ], fn ($valeur) => $valeur !== null);

            CommandeVenteActiviteService::log($commande, 'retour_receptionne', $details, $user->id);

            app(AuditLogService::class)->record(
                $commande,
                AuditEvent::RETOUR_RECEPTIONNE,
                $user,
                ['retour_id' => $retour->id, 'statut_reception' => CommandeVenteRetour::RECEPTION_EN_ATTENTE],
                ['statut_reception' => CommandeVenteRetour::RECEPTION_FAITE, ...$details],
            );

            // Le dernier retour en attente lève l'obstacle à la clôture (RETREC-023).
            $commande->fresh()->cloturerSiComplete();

            return $retour->fresh('lignes');
        });
    }

    /**
     * Pourquoi cet utilisateur ne peut pas réceptionner ce retour, ou null s'il le peut : permission,
     * organisation, retour encore en attente, séparation des tâches (RETREC-012 à 014). Lue aussi par
     * la fiche de la vente pour n'afficher l'action qu'à qui peut la faire.
     */
    public static function raisonReceptionImpossible(CommandeVenteRetour $retour, User $user): ?string
    {
        if (! $user->can('ventes.receptionner_retour') || $user->organization_id !== $retour->organization_id) {
            return self::NON_AUTORISE;
        }

        if (! $retour->estEnAttenteReception()) {
            return 'Ce retour a déjà été réceptionné.';
        }

        if (self::estLeDeclarant($retour, $user) && ! Parametre::isVentesRetourReceptionParDeclarantAutorisee($retour->organization_id)) {
            return 'Vous avez déclaré ce retour : un autre utilisateur habilité doit le réceptionner.';
        }

        return null;
    }

    /**
     * Pourquoi la marchandise revenue au-delà de la déclaration ne peut pas être mise de côté sur
     * cette vente, ou null si elle le peut (ADR 0082, section 7) : un outil contrôlé la traite —
     * retour complémentaire avant encaissement, régularisation après encaissement (ADR 0043) sinon.
     */
    public static function raisonMiseDeCoteImpossible(CommandeVente $commande): ?string
    {
        if ($commande->raisonRetourImpossible() === null) {
            return 'La marchandise revenue en plus se déclare par un retour complémentaire : déclarez-le, puis réceptionnez-le.';
        }

        // Mêmes conditions que la régularisation après encaissement (raisonNonEligible() et refus du
        // cashback, cf. RegularisationVenteService::blocages()).
        $regularisable = RegularisationVenteService::raisonNonEligible($commande) === null
            && ! CashbackTransaction::where('vente_id', $commande->id)->where('type', CashbackTransaction::TYPE_GAIN)->exists();

        return $regularisable
            ? 'La marchandise revenue en plus se traite par la régularisation après encaissement de cette vente.'
            : null;
    }

    private static function estLeDeclarant(CommandeVenteRetour $retour, User $user): bool
    {
        return $retour->created_by !== null && $retour->created_by === $user->id;
    }

    /**
     * Une répartition par ligne du retour, ni plus ni moins, dont la somme des catégories égale la
     * quantité déclarée (RETREC-005, RETREC-007).
     *
     * @param  array<int, array<string, mixed>>  $lignesData
     * @return array<string, array<string, int|string|null>> indexé par id de ligne du retour
     *
     * @throws ValidationException
     */
    private static function normaliser(CommandeVenteRetour $retour, array $lignesData): array
    {
        $recues = collect($lignesData)->keyBy(fn ($l) => (string) ($l['id'] ?? ''));

        if ($recues->keys()->diff($retour->lignes->pluck('id'))->isNotEmpty()) {
            throw ValidationException::withMessages(['lignes' => 'Une ligne de la réception n\'appartient pas à ce retour.']);
        }

        $repartitions = [];
        foreach ($retour->lignes as $ligne) {
            $libelle = $ligne->libelle_snapshot ?? 'Produit';
            $donnees = $recues->get($ligne->id);

            if ($donnees === null) {
                throw ValidationException::withMessages(['lignes' => "« {$libelle} » : répartissez la quantité déclarée."]);
            }

            $repartition = [];
            foreach ([...self::CATEGORIES, 'quantite_mise_de_cote'] as $cle) {
                $valeur = $donnees[$cle] ?? 0;
                if (! is_numeric($valeur) || (int) $valeur != $valeur || (int) $valeur < 0) {
                    throw ValidationException::withMessages(['lignes' => "« {$libelle} » : saisissez des quantités entières positives ou nulles."]);
                }
                $repartition[$cle] = (int) $valeur;
            }

            $declaree = (int) $ligne->quantite_retournee;
            $repartie = array_sum(array_intersect_key($repartition, array_flip(self::CATEGORIES)));
            if ($repartie !== $declaree) {
                throw ValidationException::withMessages([
                    'lignes' => "« {$libelle} » : {$repartie} réparti(s) pour {$declaree} déclaré(s). Répartissez exactement la quantité déclarée.",
                ]);
            }

            $justification = trim((string) ($donnees['justification_autre'] ?? ''));
            if ($repartition['quantite_autre'] > 0 && $justification === '') {
                throw ValidationException::withMessages(['lignes' => "« {$libelle} » : justifiez la quantité « Autre »."]);
            }
            $repartition['justification_autre'] = $repartition['quantite_autre'] > 0 ? $justification : null;

            $repartitions[$ligne->id] = $repartition;
        }

        return $repartitions;
    }

    /**
     * ENTRÉE de la seule part saine au site de la vente, rattachée à la ligne du retour et valorisée
     * à la valeur unitaire de la sortie du chargement (ADR 0079, STK-022 b). Ignore les produits qui
     * ne gèrent pas de stock, comme la sortie du chargement. Idempotente par ligne de retour.
     */
    private static function reintegrerPartSaine(CommandeVente $commande, CommandeVenteRetourLigne $ligne, string $userId): void
    {
        if ((int) $ligne->quantite_recue_saine <= 0 || ! $ligne->ligne?->variante?->produit?->produitType?->gere_stock) {
            return;
        }

        MouvementStockService::reintegrerRetour(
            varianteId: $ligne->variante_id,
            siteId: $commande->site_id,
            orgId: $commande->organization_id,
            quantite: (int) $ligne->quantite_recue_saine,
            sourceType: CommandeVenteRetourLigne::class,
            sourceId: $ligne->id,
            userId: $userId,
            valorisation: ContexteValorisation::retour(CommandeVenteLigne::class, $ligne->commande_vente_ligne_id, $commande->site_id),
        );
    }
}
