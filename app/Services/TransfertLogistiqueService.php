<?php

namespace App\Services;

use App\Enums\StatutTransfert;
use App\Models\Parametre;
use App\Models\ProduitVariante;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransfertLogistiqueService
{
    public const MESSAGE_DESTINATION_CHANGEE = 'La destination de ce transfert a changé : la réception n\'a pas été enregistrée. Actualisez la page.';

    /**
     * Workflow : BROUILLON → CHARGEMENT → TRANSIT → RECEPTION → CLOTURE (TRANSIT → RETOURNE quand
     * toute la marchandise revient au site source, cf. TransfertRetourService).
     *
     * Saisie et transition sont enregistrées ensemble ou pas du tout (ADR 0074) : une étape refusée
     * ne laisse aucune quantité, et une saisie concurrente ne remplace jamais celle qui est validée.
     *
     * @param  ?StatutTransfert  $statutAttendu  statut vu par l'appelant : l'étape est refusée s'il a changé entre-temps, au lieu de valider l'étape suivante à la place
     * @param  ?array<int, array<string, mixed>>  $saisie  quantités saisies à l'écran, exigées pour chaque ligne au chargement et à la réception ; null quand elles ont déjà été enregistrées par l'API
     * @param  ?string  $destinationAttendueId  destination vue par l'appelant : la réception est refusée si elle a changé entre-temps (ADR 0077)
     * @param  ?User  $receptionnaire  auteur de la réception : ses droits sont revérifiés sous verrou, sur la destination en cours (ADR 0077)
     *
     * @throws ValidationException si le statut ou la destination a changé, si la saisie est incomplète ou si les pré-conditions ne sont pas satisfaites
     */
    public static function avancerStatut(
        TransfertLogistique $transfert,
        ?StatutTransfert $statutAttendu = null,
        ?array $saisie = null,
        ?string $destinationAttendueId = null,
        ?User $receptionnaire = null,
    ): TransfertLogistique {
        $resultat = DB::transaction(function () use ($transfert, $statutAttendu, $saisie, $destinationAttendueId, $receptionnaire) {
            // Relecture sous verrou (ADR 0029) : un retour concurrent (TransfertRetourService) et
            // une double soumission de la même étape se sérialisent. Le statut, les lignes et les
            // quantités retournées contrôlés ci-dessous sont ceux écrits par l'opération précédente.
            $transfert = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();

            if ($statutAttendu !== null && $transfert->statut !== $statutAttendu) {
                SaisieQuantites::refuser(SaisieQuantites::MESSAGE_ETAPE_CHANGEE);
            }

            $suivant = match ($transfert->statut) {
                StatutTransfert::BROUILLON => StatutTransfert::CHARGEMENT,
                StatutTransfert::CHARGEMENT => StatutTransfert::TRANSIT,
                StatutTransfert::TRANSIT => StatutTransfert::RECEPTION,
                default => null,
            };

            if ($suivant === null) {
                return $transfert;
            }

            if ($suivant === StatutTransfert::RECEPTION) {
                self::verifierReceptionnaire($transfert, $destinationAttendueId, $receptionnaire);
            }

            if ($saisie !== null) {
                self::enregistrerSaisie($transfert, $saisie);
            }

            self::validerPreconditions($transfert, $suivant);

            $updates = ['statut' => $suivant->value];

            // Départ réel enregistré quand le camion part (TRANSIT)
            if ($suivant === StatutTransfert::TRANSIT) {
                $updates['date_depart_reelle'] = now()->toDateString();
            }

            // Arrivée réelle enregistrée à la RECEPTION. La première réception reste datée même si
            // celle-ci est invalidée puis ressaisie : elle interdit le changement de destination (ADR 0077).
            if ($suivant === StatutTransfert::RECEPTION) {
                $updates['date_arrivee_reelle'] = now()->toDateString();
                $updates['premiere_reception_at'] = $transfert->premiere_reception_at ?? now();
            }

            $transfert->update($updates);

            // Sortie stock source : marchandises physiquement parties (TRANSIT)
            if ($suivant === StatutTransfert::TRANSIT) {
                MouvementStockService::enregistrerSortieSource($transfert);

                // Chargement validé — génère la commission logistique si le paramètre
                // organisation est CHARGEMENT_VALIDE (cf. CommissionTriggerService).
                // Sous RECEPTION_EFFECTUEE (défaut), n'a aucun effet : la génération
                // reste portée par la validation admin de la réception.
                CommissionTriggerService::onTransfertChargementValide($transfert);
            }

            // Entrée stock destination : marchandises reçues (RECEPTION)
            if ($suivant === StatutTransfert::RECEPTION) {
                MouvementStockService::enregistrerEntreeDestination($transfert);

                // Approbation admin non requise (réglage du SITE DESTINATION si dérogation
                // explicite, sinon repli sur le paramètre organisation — défaut = requise, cf.
                // Site::approbationReceptionObligatoireEffective()) : la réception vaut
                // directement accord, sans clic manuel "Approuver la réception". validated_by
                // reste null pour distinguer cette auto-approbation d'une décision humaine. Le
                // déclenchement réel de la commission suit ensuite exactement la même règle que
                // l'accord manuel (cf. CommissionTriggerService::onTransfertReceptionEffectuee(),
                // no-op sous CHARGEMENT_VALIDE puisque la commission existe déjà depuis le départ).
                if (! self::approbationReceptionObligatoire($transfert)) {
                    $transfert->update([
                        'validation_reception' => 'accord',
                        'validated_by' => null,
                        'validated_at' => now(),
                    ]);

                    CommissionTriggerService::onTransfertReceptionEffectuee($transfert);

                    TransfertActiviteService::log($transfert, 'validation_admin_auto');
                }

                // Signalement seulement (ADR 0032), envoyé après le commit : l'écart reste traité
                // manuellement, ni le stock ni la commission ne sont touchés.
                TransfertEcartReceptionService::signalerApresReception($transfert);
            }

            return $transfert->fresh();
        });

        // Les appelants relisent l'instance qu'ils ont passée (statut, lignes) : elle reflète l'état
        // écrit sous verrou, comme avant que la transition ne travaille sur une copie verrouillée.
        $transfert->refresh();

        return $resultat;
    }

    /**
     * Réception relue sous le verrou du transfert (ADR 0077) : une redirection enregistrée entre
     * l'ouverture de la réception et sa validation la fait refuser, au lieu de faire entrer en stock
     * à la nouvelle destination une marchandise réceptionnée par l'ancienne. La destination vue par
     * l'appelant et les droits du réceptionnaire sont contrôlés sur la copie verrouillée.
     *
     * @throws ValidationException
     */
    public static function verifierReceptionnaire(TransfertLogistique $transfert, ?string $destinationAttendueId, ?User $receptionnaire): void
    {
        if ($destinationAttendueId !== null && $transfert->site_destination_id !== $destinationAttendueId) {
            SaisieQuantites::refuser(self::MESSAGE_DESTINATION_CHANGEE);
        }

        if ($receptionnaire !== null && ! $receptionnaire->can('validerReception', $transfert)) {
            SaisieQuantites::refuser(self::MESSAGE_DESTINATION_CHANGEE);
        }
    }

    /**
     * Enregistre la saisie de l'étape en cours, sous le verrou du transfert : quantité chargée au
     * CHARGEMENT, réception en TRANSIT, rien aux autres étapes. Une quantité chargée modifiée après
     * le départ fausserait la sortie de stock déjà passée et les quantités retournables (ADR 0029).
     * Le motif et le type d'une saisie précédente sont remplacés, jamais conservés.
     *
     * @param  array<int, array<string, mixed>>  $saisie
     */
    private static function enregistrerSaisie(TransfertLogistique $transfert, array $saisie): void
    {
        $chargement = $transfert->statut === StatutTransfert::CHARGEMENT;
        if (! $chargement && $transfert->statut !== StatutTransfert::TRANSIT) {
            return;
        }

        $transfert->load('lignes');
        $parLigne = $chargement
            ? SaisieQuantites::exiger($transfert->lignes, $saisie, 'quantite_chargee', 'quantite_recue', 'Toutes les lignes doivent avoir une quantité chargée renseignée.')
            : SaisieQuantites::exiger($transfert->lignes, $saisie, 'quantite_recue', 'quantite_chargee', 'Toutes les lignes doivent avoir une quantité reçue renseignée.');

        foreach ($transfert->lignes as $ligne) {
            $donnees = $parLigne->get($ligne->id);

            $ligne->update($chargement ? [
                'quantite_chargee' => $donnees['quantite_chargee'],
                'motif_ecart_chargement' => SaisieQuantites::motif($donnees['motif_ecart_chargement'] ?? null),
            ] : [
                'quantite_recue' => $donnees['quantite_recue'],
                'ecart_type' => $donnees['ecart_type'] ?? null,
                'ecart_motif' => SaisieQuantites::motif($donnees['ecart_motif'] ?? null),
            ]);
        }
    }

    /**
     * Résout si l'approbation admin de la réception est obligatoire pour CE transfert —
     * dérogation du site destination si explicitement configurée, sinon repli sur le paramètre
     * organisation (cf. Site::approbationReceptionObligatoireEffective()). `?? Parametre::...`
     * en filet de sécurité pur (site_destination_id ne devrait jamais être null à ce stade du
     * workflow, cf. checkChargement()), jamais un cas réellement atteint en pratique.
     */
    private static function approbationReceptionObligatoire(TransfertLogistique $transfert): bool
    {
        $transfert->loadMissing('siteDestination');

        return $transfert->siteDestination?->approbationReceptionObligatoireEffective()
            ?? Parametre::isApprobationReceptionLogistiqueObligatoire($transfert->organization_id);
    }

    /**
     * Clôturer automatiquement un transfert en RECEPTION une fois toutes les commissions versées.
     * Ne pas appeler manuellement : déclenché uniquement par VersementCommissionLogistiqueController.
     *
     * @throws \LogicException si le transfert n'est pas en RECEPTION ou si la commission est incomplète
     */
    public static function cloturerAutomatiquement(TransfertLogistique $transfert): TransfertLogistique
    {
        if ($transfert->statut !== StatutTransfert::RECEPTION) {
            throw new \LogicException('Seul un transfert en RECEPTION peut être clôturé automatiquement.');
        }

        $transfert->loadMissing('commission');

        if ($transfert->commission && ! $transfert->commission->isVersee()) {
            throw new \LogicException('La commission logistique n\'est pas encore entièrement versée.');
        }

        $transfert->update(['statut' => StatutTransfert::CLOTURE->value]);

        return $transfert->fresh();
    }

    /**
     * Annuler un transfert — autorisé uniquement en BROUILLON ou CHARGEMENT.
     * Silently no-op si le statut n'est pas éligible (la policy devrait déjà avoir bloqué).
     */
    public static function annuler(TransfertLogistique $transfert): TransfertLogistique
    {
        if (! $transfert->isAnnulable()) {
            return $transfert;
        }

        $transfert->update(['statut' => StatutTransfert::ANNULE->value]);

        return $transfert->fresh();
    }

    // ── Pré-conditions ────────────────────────────────────────────────────────

    public static function validerPreconditions(TransfertLogistique $transfert, StatutTransfert $cible): void
    {
        $errors = [];

        match ($cible) {
            StatutTransfert::CHARGEMENT => self::checkChargement($transfert, $errors),
            StatutTransfert::TRANSIT => self::checkTransit($transfert, $errors),
            StatutTransfert::RECEPTION => self::checkReception($transfert, $errors),
            default => null,
        };

        if (! empty($errors)) {
            throw ValidationException::withMessages(['statut' => $errors]);
        }
    }

    /**
     * BROUILLON → CHARGEMENT : véhicule + au moins une ligne requise.
     */
    private static function checkChargement(TransfertLogistique $t, array &$errors): void
    {
        $t->loadMissing('lignes');

        if ($t->lignes->isEmpty()) {
            $errors[] = 'Le transfert doit contenir au moins une ligne produit.';
        }

        if (! $t->vehicule_id) {
            $errors[] = 'Un véhicule doit être assigné avant de démarrer le chargement.';
        }
    }

    /**
     * CHARGEMENT → TRANSIT : toutes les quantités chargées doivent être renseignées, puis
     * (uniquement si c'est le cas) tout écart motivé et chaque ligne vérifiée contre le stock
     * disponible du site source — cf. checkDisponibiliteStockSource().
     */
    private static function checkTransit(TransfertLogistique $t, array &$errors): void
    {
        $t->loadMissing('lignes.variante.produit');

        $manquantes = $t->lignes->filter(fn ($l) => $l->quantite_chargee === null);

        if ($manquantes->isNotEmpty()) {
            $errors[] = 'Toutes les lignes doivent avoir une quantité chargée renseignée.';

            return;
        }

        foreach ($t->lignes as $ligne) {
            $erreur = SaisieQuantites::erreurMotif(self::nomArticle($ligne), $ligne->ecart_chargement, $ligne->motif_ecart_chargement);
            if ($erreur !== null) {
                $errors[] = $erreur;
            }
        }

        self::checkDisponibiliteStockSource($t, $errors);
    }

    private static function nomArticle(TransfertLigne $ligne): string
    {
        return $ligne->variante?->produit?->nom ?? 'Produit';
    }

    /**
     * Vérifie, ligne par ligne, que la quantité chargée ne dépasse pas le stock disponible du
     * site source — cf. verifierDisponibiliteLignes() ci-dessous, point d'entrée unique
     * réutilisé par TransfertLogistiqueController::store()/update() (création/modification,
     * 04/09/2026 — avant ce correctif, un transfert pouvait être créé avec une quantité
     * demandée supérieure au stock, le seul contrôle existant intervenait au chargement) ET ce
     * contrôle au chargement. Le stock a pu changer entre les deux étapes (autre transfert/vente
     * entre-temps) : chaque contrôle reste indispensable même si le précédent a déjà validé le
     * transfert à son étape.
     */
    private static function checkDisponibiliteStockSource(TransfertLogistique $t, array &$errors): void
    {
        $t->loadMissing('lignes');

        $lignes = $t->lignes->map(fn ($l) => [
            'variante_id' => $l->variante_id,
            'quantite' => $l->quantite_chargee,
        ])->all();

        self::verifierDisponibiliteLignes($t->site_source_id, $lignes, $errors);
    }

    /**
     * Cœur RÉUTILISABLE du contrôle de disponibilité — jamais dupliqué en logique dans les
     * contrôleurs. Vérifie que chaque ligne (variante_id => quantité) ne dépasse pas le stock
     * disponible du site source donné. Contrairement à l'équivalent côté vente
     * (CommandeVenteService::verifierDisponibiliteLignes()), AUCUN court-circuit
     * Parametre::isVentesAutoriseesSansStock() ici : ce paramètre est réservé au PDV et aux
     * commandes vente (décision produit du 23/08/2026), jamais aux transferts — un transfert
     * déplace un stock qui doit déjà exister physiquement ailleurs, contrairement à une vente
     * client. Avant le correctif du 23/08/2026, aucun contrôle n'existait au chargement :
     * MouvementStockService::appliquer() clampait silencieusement la sortie source à 0 (cf.
     * audit stock du 23/08/2026). Ignore les lignes dont le produit ne gère pas de stock (type
     * service). Appelée par :
     *  - TransfertLogistiqueController::store()/update() (création/modification, 04/09/2026) ;
     *  - checkDisponibiliteStockSource() ci-dessus (chargement).
     *
     * @param  array<int, array{variante_id: string, quantite: int}>  $lignes
     * @param  array<int, string>  $errors  Passé par référence, une entrée par ligne en anomalie.
     */
    public static function verifierDisponibiliteLignes(string $siteSourceId, array $lignes, array &$errors): void
    {
        if (empty($lignes)) {
            return;
        }

        $varianteIds = array_column($lignes, 'variante_id');
        $variantes = ProduitVariante::with('produit.produitType')
            ->whereIn('id', $varianteIds)
            ->get()
            ->keyBy('id');

        foreach ($lignes as $ligne) {
            $variante = $variantes->get($ligne['variante_id']);
            $produit = $variante?->produit;
            if (! $produit?->produitType?->gere_stock) {
                continue;
            }

            $disponible = MouvementStockService::quantiteDisponible($ligne['variante_id'], $siteSourceId);

            if ($ligne['quantite'] > $disponible) {
                $errors[] = "Stock insuffisant pour « {$produit->nom} » sur le site source : {$ligne['quantite']} demandés, {$disponible} disponibles.";
            }
        }
    }

    /**
     * TRANSIT → RECEPTION : toutes les quantités reçues et types d'écart requis, et un motif pour
     * tout écart (ADR 0074). Une ligne déjà partiellement revenue au site source ne peut recevoir
     * plus que chargé − retourné (ADR 0029, A1) ; sans retour, un surplus reste permis (écart
     * SURPLUS).
     */
    private static function checkReception(TransfertLogistique $t, array &$errors): void
    {
        $t->loadMissing('lignes.variante.produit');

        $incompletes = $t->lignes->filter(
            fn ($l) => $l->quantite_recue === null || $l->ecart_type === null
        );

        if ($incompletes->isNotEmpty()) {
            $errors[] = 'Toutes les lignes doivent avoir une quantité reçue et un type d\'écart renseigné.';

            return;
        }

        foreach ($t->lignes as $ligne) {
            $nom = self::nomArticle($ligne);
            $max = $ligne->quantite_recevable_max;
            $erreur = $max !== null && $ligne->quantite_recue > $max
                ? "« {$nom} » : {$ligne->quantite_recue} reçus, mais seulement {$max} peuvent l'être (chargé : {$ligne->quantite_chargee}, retourné au site source : {$ligne->quantite_retournee})."
                : SaisieQuantites::erreurMotif($nom, $ligne->ecart, $ligne->ecart_motif);
            if ($erreur !== null) {
                $errors[] = $erreur;
            }
        }
    }

    /**
     * RECEPTION → CLOTURE : commissions entièrement versées (si existantes).
     */
    private static function checkCloture(TransfertLogistique $t, array &$errors): void
    {
        $t->loadMissing(['lignes', 'commission']);

        if ($t->commission && ! $t->commission->isVersee()) {
            $errors[] = 'Les commissions logistiques doivent être entièrement versées avant la clôture.';
        }
    }
}
