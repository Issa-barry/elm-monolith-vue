<?php

namespace App\Services\Commission;

use App\Enums\CommissionActivationStatut;
use App\Enums\CommissionGenerationDeclenchePar;
use App\Enums\CommissionGenerationStatut;
use App\Enums\CommissionMotifNonGeneration;
use App\Enums\CommissionUniteCalcul;
use App\Enums\OrigineCommissionPart;
use App\Enums\StatutCommission;
use App\Enums\StatutPeriodePaiement;
use App\Enums\TypePeriodePaiement;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\CommissionCibleType;
use App\Models\CommissionConsultantAffectation;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionEnveloppeLigne;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionGenerationAttempt;
use App\Models\CommissionProcessus;
use App\Models\CommissionRegle;
use App\Models\EquipeLivraisonPartageCategorie;
use App\Models\PaiementPeriode;
use App\Models\Prestataire;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Notifications\CommissionGenereeNotification;
use App\Notifications\CommissionManquanteNotification;
use App\Services\Notification\BeneficiaireUserResolver;
use App\Services\Notification\NotificationDispatcher;
use App\Services\Notification\PushBodyFormatter;
use App\Services\PeriodeCalculatorService;
use App\Services\PeriodePaiementService;
use App\Support\Commission\EligibiliteCommissionTransfert;
use App\Support\Database\TransactionAnnulee;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Moteur unique de génération d'enveloppes de commission — vente (standard ou distribution
 * client) et transfert logistique, pour toute organisation (moteur unique depuis le
 * 03/09/2026, cf. CommissionTriggerService — la bascule par organisation a été retirée).
 * Chaque méthode publique ouvre sa PROPRE transaction, isolée, et n'échoue jamais de façon à
 * faire annuler l'opération appelante :
 * toute erreur est interceptée et tracée dans commission_generation_attempts, jamais relancée vers
 * l'appelant. Cette isolation rend l'appel sans risque même imbriqué dans la transaction métier
 * déclenchante (chargement, encaissement...) — appelé en tout dernier, une fois toutes les
 * écritures métier de l'opération faites.
 *
 * Barèmes fixes PAR_UNITE_VENDUE résolus par catégorie/produit/variante via
 * CommissionRegleResolver, répartition Livreur en montants fixes via EquipeLivraisonPartageCategorie
 * (jamais un pourcentage). Le couplage à une source précise (CommandeVente/TransfertLogistique) est
 * isolé dans les deux adaptateurs contexteDepuis*() ; genererDepuisContexte() ne connaît que
 * CommissionOperationContext, un objet générique.
 */
class CommissionEnveloppeGenerator
{
    /**
     * Bénéficiaires toujours uniques sur leur enveloppe (aucune répartition possible) : leur
     * part est validée d'office à la génération. Les livreurs (partage d'équipe) restent en
     * validation manuelle — c'est là que se constatent absences et remplacements. Le parrain,
     * bien que dans le partage d'équipe, n'est jamais absent ni remplacé : validé d'office.
     */
    public const TYPES_VALIDATION_AUTOMATIQUE = [
        CommissionEnveloppePart::TYPE_PROPRIETAIRE,
        CommissionEnveloppePart::TYPE_SITE,
        CommissionEnveloppePart::TYPE_PRESTATAIRE,
        CommissionEnveloppePart::TYPE_PARRAIN,
    ];

    /**
     * Résout un CommissionRegle PAR_UNITE_VENDUE par ligne de commande
     * (variante > produit > catégorie exacte > globale, décision AMOA #3),
     * agrège en une seule enveloppe par cible (décision AMOA #6). Le processus
     * (vente ou distribution_client) est déterminé par CommandeVente::nature_operation,
     * figé à la création de la commande — jamais recalculé ici.
     *
     * Révisé le 02/09/2026 (décision produit) : "processus métier" (identité de la commission,
     * reporting, historique) et "barème" (montant réellement appliqué) sont deux notions
     * distinctes — une distribution client reste taguée CODE_DISTRIBUTION_CLIENT (jamais
     * silencieusement reclassée), mais tant qu'aucune CommissionRegle active ne lui est
     * explicitement propre, le montant appliqué est celui de CODE_LOGISTIQUE_TRANSFERT (cf.
     * CommissionProcessusDefaults::processusResolutionBareme(), source unique de ce repli).
     */
    public static function genererPourCommandeVente(
        CommandeVente $commande,
        CommissionGenerationDeclenchePar $declenchePar = CommissionGenerationDeclenchePar::SYSTEME,
        ?string $declencheurUserId = null,
        ?Carbon $earnedAt = null,
    ): void {
        // Chantier 2A (05/09/2026, généralisation de l'ancien correctif Grossiste) : il n'y a
        // plus de verrou global ici. commission_eligible_snapshot (dérivé de
        // Vehicule::livraison_vente/livraison_logistique, cf. VehiculeCommandeContextResolver)
        // ne conditionne plus QUE les cibles PROPRIETAIRE/EQUIPE_LIVRAISON — transmis via
        // CommissionOperationContext::$vehiculeEligibleCommission, lu uniquement dans
        // genererDepuisContexte(). SITE et CONSULTANT sont désormais toujours évalués, pour
        // tout type de client, avec ou sans véhicule — cf. docs/commissions.md.
        //
        // Identité du processus résolue par CommissionProcessusDefaults::identiteCodePourVente() —
        // source UNIQUE partagée avec CommandeVenteFormBuilder::ensurePartageLivraisonCategorieConfigure()
        // (chantier « Transfert grossiste », 05/09/2026, cf. docs/grossiste.md) : jamais un second
        // calcul indépendant qui pourrait diverger.
        $processusCode = CommissionProcessusDefaults::identiteCodePourVente(
            $commande->nature_operation,
            // D12 (lot 7c) : nature du client enregistrée sur la commande, repli D13.
            $commande->natureClient(),
            $commande->mode_remise_grossiste,
        );

        $ctx = self::contexteDepuisCommandeVente($commande, $earnedAt);

        self::executerAvecTentative(
            $ctx, $processusCode, $declenchePar, $declencheurUserId,
            fn (CommissionProcessus $identite, Collection $existantes) => self::genererDepuisContexte(
                $ctx, $identite, CommissionProcessusDefaults::processusResolutionBareme($identite), $existantes,
            ),
        );
    }

    /**
     * Régénération ciblée de l'enveloppe Livreur d'une commande (PARRAIN-023 : part du parrain
     * prise rétroactivement) — même principe que le retour partiel (CommissionTriggerService::
     * onRetourEnregistre()) : l'enveloppe est supprimée (unicité source × cible) puis recréée à sa
     * date de gain d'origine, avec le partage d'équipe en vigueur à cette date. Les autres cibles
     * (propriétaire, site, consultant) ne sont jamais touchées. À appeler dans une transaction :
     * une erreur (partage non conforme au barème de la date) lève une ValidationException et
     * annule tout.
     *
     * @throws ValidationException
     */
    public static function regenererEnveloppeEquipe(CommandeVente $commande): void
    {
        // Même verrou que la génération normale (executerAvecTentative()) : une génération ou un
        // recalcul simultané sur cette commande attend la fin de celui-ci, puis retrouve
        // l'enveloppe déjà remplacée (idempotence par cible).
        CommandeVente::whereKey($commande->id)->lockForUpdate()->value('id');

        $enveloppe = CommissionEnveloppe::where('source_type', CommandeVente::class)
            ->where('source_id', $commande->id)
            ->where('cible_type', CommissionCibleType::CODE_EQUIPE_LIVRAISON)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->first();
        if (! $enveloppe) {
            return;
        }

        $earnedAt = Carbon::parse($enveloppe->earned_at);
        $enveloppe->lignes()->delete();
        $enveloppe->parts()->delete();
        $enveloppe->delete();

        $processusCode = CommissionProcessusDefaults::identiteCodePourVente(
            $commande->nature_operation,
            // D12 (lot 7c) : nature du client enregistrée sur la commande, repli D13.
            $commande->natureClient(),
            $commande->mode_remise_grossiste,
        );
        $identite = CommissionProcessus::firstOrCreate(
            ['organization_id' => $commande->organization_id, 'code' => $processusCode],
            [...CommissionProcessusDefaults::pour($commande->organization_id, $processusCode), 'statut' => CommissionActivationStatut::ACTIF->value],
        );
        $existantes = CommissionEnveloppe::where('source_type', CommandeVente::class)
            ->where('source_id', $commande->id)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->get();

        ['erreurs' => $erreurs] = self::genererDepuisContexte(
            self::contexteDepuisCommandeVente($commande->fresh(['lignes', 'vehicule', 'client']), $earnedAt),
            $identite,
            CommissionProcessusDefaults::processusResolutionBareme($identite),
            $existantes,
            ciblesAutorisees: [CommissionCibleType::CODE_EQUIPE_LIVRAISON],
        );

        if (! empty($erreurs)) {
            throw ValidationException::withMessages([
                'repartitions' => sprintf(
                    'Commission de la commande %s (%s) impossible à recalculer : %s',
                    $commande->reference,
                    $earnedAt->format('d/m/Y'),
                    implode(' ', array_column($erreurs, 'message')),
                ),
            ]);
        }
    }

    /**
     * Calcule, SANS RIEN ÉCRIRE, les enveloppes qu'une génération produirait aujourd'hui pour cette
     * commande, à la date de gain donnée (donc avec les barèmes et le partage d'équipe en vigueur à
     * cette date) — utilisé par la régularisation après encaissement (ADR 0043) pour comparer la
     * commission recalculée sur les quantités corrigées à celle déjà générée. Même moteur, mêmes
     * règles que genererPourCommandeVente() : seule la persistance est omise.
     *
     * @return array{enveloppes: array<string, array<string, mixed>>, erreurs: list<array<string, mixed>>}
     */
    public static function simulerPourCommandeVente(CommandeVente $commande, Carbon $earnedAt): array
    {
        $processusCode = CommissionProcessusDefaults::identiteCodePourVente(
            $commande->nature_operation,
            // D12 (lot 7c) : nature du client enregistrée sur la commande, repli D13.
            $commande->natureClient(),
            $commande->mode_remise_grossiste,
        );
        $identite = CommissionProcessus::firstOrCreate(
            ['organization_id' => $commande->organization_id, 'code' => $processusCode],
            [...CommissionProcessusDefaults::pour($commande->organization_id, $processusCode), 'statut' => CommissionActivationStatut::ACTIF->value],
        );

        $resultat = self::genererDepuisContexte(
            self::contexteDepuisCommandeVente($commande, $earnedAt),
            $identite,
            CommissionProcessusDefaults::processusResolutionBareme($identite),
            collect(),
            persister: false,
        );

        return ['enveloppes' => $resultat['simulation'], 'erreurs' => $resultat['erreurs']];
    }

    /**
     * Génère la commission d'un transfert logistique via le moteur générique — le seul moteur
     * de commission logistique depuis le 03/09/2026 (retrait de la bascule par organisation
     * et de l'ancien CommissionLogistiqueService). $champQuantite ('quantite_chargee' ou
     * 'quantite_recue') est décidé par l'appelant selon le déclencheur configuré pour
     * l'organisation, jamais ici.
     */
    public static function genererPourTransfertLogistique(
        TransfertLogistique $transfert,
        string $champQuantite,
        CommissionGenerationDeclenchePar $declenchePar = CommissionGenerationDeclenchePar::SYSTEME,
        ?string $declencheurUserId = null,
    ): void {
        $ctx = self::contexteDepuisTransfertLogistique($transfert, $champQuantite);

        self::executerAvecTentative(
            $ctx, CommissionProcessus::CODE_LOGISTIQUE_TRANSFERT, $declenchePar, $declencheurUserId,
            // Jamais de repli pour un transfert : logistique_transfert est déjà son propre barème.
            fn (CommissionProcessus $identite, Collection $existantes) => self::genererDepuisContexte($ctx, $identite, $identite, $existantes),
        );
    }

    // ── Adaptateurs source → contexte générique ──────────────────────────────

    private static function contexteDepuisCommandeVente(CommandeVente $commande, ?Carbon $earnedAt = null): CommissionOperationContext
    {
        $commande->loadMissing(['lignes.variante.produit.categorie', 'vehicule.equipe.membres.livreur', 'vehicule.proprietaire', 'site', 'equipeLivraison']);

        // Une commande à réception explicite (cf. CommandeVente::requiertReceptionExplicite() :
        // distribution_client, Grossiste + Livraison depuis le 06/09/2026) se calcule sur les
        // quantités réellement RÉCEPTIONNÉES (quantite_livree), jamais chargées — la validation
        // de réception est son unique déclencheur (cf.
        // CommissionTriggerService::onReceptionValidee()), décision produit du 30/08/2026 qui
        // révise COMM-004. Les autres commandes (chargement = seul jalon disponible) se calculent
        // sur la quantité chargée NETTE des retours de livraison (quantite_nette_chargee, cf.
        // CommandeVenteRetourService) — identique à quantite_chargee tant qu'aucun retour n'a eu
        // lieu.
        $quantiteField = $commande->requiertReceptionExplicite()
            ? 'quantite_livree'
            : 'quantite_nette_chargee';

        return new CommissionOperationContext(
            organizationId: $commande->organization_id,
            sourceType: CommandeVente::class,
            sourceId: $commande->id,
            reference: $commande->reference,
            montantReference: (float) $commande->total_commande,
            vehicule: $commande->vehicule,
            site: $commande->site,
            earnedAt: $earnedAt ?? Carbon::today(),
            sourceLigneType: CommandeVenteLigne::class,
            quantiteField: $quantiteField,
            lignes: $commande->lignes,
            vehiculeEligibleCommission: (bool) $commande->commission_eligible_snapshot,
            equipeLivraison: $commande->equipeLivraisonPourCommission(),
        );
    }

    /**
     * Site cible toujours le site SOURCE du transfert, jamais la destination, et toujours
     * explicite (jamais une stratégie d'ancrage implicite) — décision produit explicite.
     *
     * Seules les lignes de produits Fabricable entrent dans le calcul (ADR 0078) : les autres sont
     * écartées ici, avant toute résolution de barème (règle globale comprise), pour tous les
     * bénéficiaires, et transmises au contexte pour être tracées dans la tentative. Un transport hors
     * flotte écarte de la même façon toutes ses lignes (ADR 0084, section 6).
     */
    private static function contexteDepuisTransfertLogistique(TransfertLogistique $transfert, string $champQuantite): CommissionOperationContext
    {
        $transfert->loadMissing(['lignes.variante.produit.categorie', 'lignes.variante.produit.produitType', 'vehicule.equipe.membres.livreur', 'vehicule.proprietaire', 'siteSource']);

        ['eligibles' => $lignesEligibles, 'exclues' => $lignesExclues] = EligibiliteCommissionTransfert::repartir($transfert);
        $motifExclusion = $transfert->isHorsFlotte() ? EligibiliteCommissionTransfert::MOTIF_HORS_FLOTTE : EligibiliteCommissionTransfert::MOTIF_EXCLUSION;

        $verbeEvenement = $champQuantite === 'quantite_recue' ? 'réceptionné' : 'chargé';

        return new CommissionOperationContext(
            organizationId: $transfert->organization_id,
            sourceType: TransfertLogistique::class,
            sourceId: $transfert->id,
            reference: $transfert->reference,
            montantReference: 0.0,
            vehicule: $transfert->vehicule,
            site: $transfert->siteSource,
            earnedAt: $transfert->date_arrivee_reelle ? Carbon::instance($transfert->date_arrivee_reelle) : Carbon::today(),
            sourceLigneType: TransfertLigne::class,
            quantiteField: $champQuantite,
            lignes: $lignesEligibles,
            // Toujours true : seul un transfert de la flotte, donc avec un véhicule, garde des lignes
            // éligibles — aucun équivalent de commission_eligible_snapshot ici.
            vehiculeEligibleCommission: true,
            equipeLivraison: $transfert->equipeLivraisonPourCommission()?->loadMissing('membres.livreur'),
            notifSourceLabel: 'transfert_logistique',
            notifLibelleOperation: 'Le transfert logistique',
            notifVerbeEvenement: $verbeEvenement,
            notifUrlPath: '/backoffice/logistique/',
            notifActionLabel: 'Voir le transfert',
            lignesExclues: $lignesExclues
                ->map(fn (TransfertLigne $ligne) => EligibiliteCommissionTransfert::trace($ligne, $champQuantite, $motifExclusion))
                ->all(),
        );
    }

    /**
     * Encapsule le cycle commun à toutes les sources : résolution du processus actif,
     * idempotence, transaction isolée, traçabilité de la tentative — jamais de
     * rethrow vers l'appelant (décision AMOA #2, round 2).
     */
    private static function executerAvecTentative(
        CommissionOperationContext $ctx,
        string $processusCode,
        CommissionGenerationDeclenchePar $declenchePar,
        ?string $declencheurUserId,
        \Closure $generation,
    ): void {
        // Aucune notion d'« activation » séparée : toute organisation utilise le même
        // moteur de commission dès sa création — le processus est provisionné à la
        // volée s'il n'existe pas encore (ex: organisation fraîchement créée), jamais
        // un pré-requis silencieusement bloquant.
        $processus = CommissionProcessus::firstOrCreate(
            ['organization_id' => $ctx->organizationId, 'code' => $processusCode],
            [...CommissionProcessusDefaults::pour($ctx->organizationId, $processusCode), 'statut' => CommissionActivationStatut::ACTIF->value],
        );

        // Verrou de ligne sur la source le temps de vérifier l'idempotence et de
        // générer : deux déclenchements concurrents pour la même opération (retry,
        // webhook, double appel résiduel côté déclencheur) se sérialisent — le second,
        // une fois le verrou obtenu, retrouve l'enveloppe déjà créée et s'arrête, au lieu
        // de produire deux tentatives quasi simultanées (cf. incident CMD-230826-004, 2
        // tentatives ERREUR à 1s d'écart). Défense en profondeur : le correctif du double
        // appel constaté est côté déclencheurs (cf. Ventes\StoreEncaissementVenteController) — ce
        // verrou couvre tout futur appel qui dupliquerait malgré tout le déclenchement.
        // Transaction imbriquée (savepoint) sans risque : la génération elle-même garde
        // sa propre transaction interne isolée juste en dessous.
        DB::transaction(function () use ($ctx, $processus, $declenchePar, $declencheurUserId, $generation) {
            $ctx->sourceType::whereKey($ctx->sourceId)->lockForUpdate()->value('id');

            // Idempotence PAR CIBLE (R3, 24/09/2026) — révise l'ancien « une enveloppe existe = no-op
            // total », qui rendait toute génération PARTIELLE définitivement irrégularisable : une
            // relance ne retrouvait jamais la cible en échec. Désormais, quand la DERNIÈRE tentative
            // est PARTIEL, seules les cibles manquantes sont générées (jamais une enveloppe existante
            // recréée, cf. genererDepuisContexte()), à la date de gain d'origine. Dans tous les
            // autres cas où des enveloppes existent (génération complète, ou enveloppe annulée par
            // un retour total/une annulation) : no-op, comme avant.
            $existantes = CommissionEnveloppe::query()
                ->where('source_type', $ctx->sourceType)
                ->where('source_id', $ctx->sourceId)
                ->get();
            if ($existantes->isNotEmpty() && ! self::completionAutorisee($ctx, $existantes)) {
                return;
            }

            try {
                ['erreurs' => $erreursDetaillees, 'creees' => $enveloppesCreees] = DB::transaction(fn () => $generation($processus, $existantes));
                $erreursCibles = array_column($erreursDetaillees, 'message');

                // "Succès" ne veut pas dire "une commission a réellement été créée" :
                // l'absence de barème actif pour une catégorie résout silencieusement à
                // 0 (décision AMOA #4, jamais une erreur) — correct pour le calcul, mais
                // une opération dont le fait générateur est passé sans AUCUNE enveloppe
                // créée doit être signalée, sinon ça passe totalement inaperçu (incident
                // 2026-08-25 : CMD-250826-007 facturée et payée, catégorie jamais
                // configurée dans Paramètres > Commissions, aucune alerte).
                $auMoinsUneEnveloppe = CommissionEnveloppe::query()
                    ->where('source_type', $ctx->sourceType)
                    ->where('source_id', $ctx->sourceId)
                    ->exists();

                // Chantier 2A (05/09/2026, indépendance des cibles) : trois statuts possibles,
                // jamais un simple binaire SUCCES/ERREUR — PARTIEL couvre "certaines cibles
                // générées avec succès, au moins une autre à régulariser", sans plus jamais
                // annuler les cibles correctement résolues (révise l'ancienne décision AMOA #4
                // "tout-ou-rien", cf. genererDepuisContexte()).
                $statut = match (true) {
                    empty($erreursCibles) => CommissionGenerationStatut::SUCCES,
                    $auMoinsUneEnveloppe => CommissionGenerationStatut::PARTIEL,
                    default => CommissionGenerationStatut::ERREUR,
                };

                CommissionGenerationAttempt::create([
                    'organization_id' => $ctx->organizationId,
                    'source_type' => $ctx->sourceType,
                    'source_id' => $ctx->sourceId,
                    'processus_id' => $processus->id,
                    'statut' => $statut->value,
                    'motif_erreur' => empty($erreursCibles) ? null : implode(' | ', $erreursCibles),
                    // `cibles` : une entrée structurée par cible en échec (code de motif, montant
                    // attendu, contexte de diagnostic) — lue par CommissionMonitoringService.
                    // `lignes_exclues` : lignes écartées avant le calcul (ADR 0078), même en SUCCES.
                    'detail_erreur' => self::detailTentative(
                        empty($erreursCibles) ? [] : ['erreurs' => $erreursCibles, 'cibles' => $erreursDetaillees],
                        $ctx,
                    ),
                    'declenchee_par' => $declenchePar->value,
                    'created_by' => $declencheurUserId,
                ]);

                // Les bénéficiaires connectés (propriétaire/livreur) sont notifiés de leur part
                // dès qu'au moins une enveloppe est créée — y compris en PARTIEL : une cible cassée
                // ne doit jamais retarder la notification des cibles correctement résolues. Une
                // complétion ne notifie que les enveloppes qu'elle vient de créer, jamais une
                // seconde fois les parts déjà annoncées.
                // Envois après le commit (03/10/2026) : jamais pendant le verrou de la source — un
                // SMTP lent bloquait l'opération et faisait dépasser le délai nginx d'une relance
                // multiple (504). Une génération annulée par l'appelant n'envoie donc plus rien.
                if (! empty($enveloppesCreees)) {
                    DB::afterCommit(fn () => self::notifierCommissionGeneree($ctx, $enveloppesCreees));
                }

                // Toute nouvelle enveloppe est répercutée tout de suite sur la période qui la
                // couvre : recalcul (période calculée), réouverture (période déjà validée, cf.
                // PeriodeValidationService::rouvrirSiDesynchronisee) et validation
                // automatique si ses parts sont toutes validées (propriétaire/site/consultant).
                // Un incident côté période ne doit jamais faire échouer la génération elle-même.
                if (! empty($enveloppesCreees)) {
                    try {
                        self::ouvrirPeriodesParrain($ctx->organizationId, $enveloppesCreees);
                        app(PeriodeCalculatorService::class)->recalculerPeriodesConcernees(
                            $ctx->organizationId,
                            Carbon::parse($existantes->isNotEmpty() ? $existantes->min('earned_at') : $ctx->earnedAt),
                        );
                    } catch (Throwable $e) {
                        Log::error('Mise à jour des périodes après génération de commission échouée', [
                            'source_id' => $ctx->sourceId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                // Alerte régularisation : succès total mais 0 enveloppe (aucun barème nulle
                // part, cas silencieux légitime), ou au moins une cible en erreur (PARTIEL/ERREUR).
                // Jamais pour une opération sans aucune ligne éligible (transfert de matériel seul,
                // ADR 0078 ; transport hors flotte, ADR 0084) : aucune commission n'y est due, ce n'est pas un oubli de barème.
                $aucuneLigneEligible = $ctx->lignes->isEmpty() && ! empty($ctx->lignesExclues);
                if ((! $auMoinsUneEnveloppe && ! $aucuneLigneEligible) || ! empty($erreursCibles)) {
                    $motif = empty($erreursCibles) ? null : implode(' | ', $erreursCibles);
                    DB::afterCommit(fn () => self::alerterCommissionManquante($ctx, $declencheurUserId, $motif, $declenchePar));
                }
            } catch (Throwable $e) {
                // Filet de sécurité pour toute erreur imprévue : depuis le chantier 2A,
                // genererDepuisContexte() retourne les cas métier connus au lieu de lever. Toute
                // autre erreur (base, code) devient une tentative ERREUR visible et relançable au
                // monitoring — jamais une génération annulée sans trace (incident TRF-271026-016 :
                // réception approuvée, aucune tentative, aucune commission). Exception : deadlock,
                // délai de verrou ou connexion perdue — MySQL a pu annuler TOUTE la transaction,
                // la tentative ne serait pas réellement enregistrée. On laisse remonter : l'appelant
                // annule l'opération entière (approbation comprise) et l'utilisateur réessaie.
                if (TransactionAnnulee::estCompromise($e)) {
                    throw $e;
                }

                if ($e instanceof InvalidArgumentException) {
                    Log::warning('Génération commission v2 en erreur : '.$e->getMessage(), [
                        'source_type' => $ctx->sourceType,
                        'source_id' => $ctx->sourceId,
                    ]);
                } else {
                    report($e);
                }

                CommissionGenerationAttempt::create([
                    'organization_id' => $ctx->organizationId,
                    'source_type' => $ctx->sourceType,
                    'source_id' => $ctx->sourceId,
                    'processus_id' => $processus->id,
                    'statut' => CommissionGenerationStatut::ERREUR->value,
                    'motif_erreur' => $e->getMessage(),
                    'detail_erreur' => self::detailTentative(['erreurs' => [$e->getMessage()], 'cibles' => [[
                        'cible' => null,
                        'cle' => null,
                        'code' => CommissionMotifNonGeneration::ERREUR_TECHNIQUE->value,
                        'message' => $e->getMessage(),
                        'montant_attendu' => null,
                        'contexte' => [],
                    ]]], $ctx),
                    'declenchee_par' => $declenchePar->value,
                    'created_by' => $declencheurUserId,
                ]);

                $motif = $e->getMessage();
                DB::afterCommit(fn () => self::alerterCommissionManquante($ctx, $declencheurUserId, $motif, $declenchePar));

                // Volontairement pas de rethrow : un échec de génération n'est jamais
                // une erreur de l'opération métier qui l'a déclenchée. L'opération
                // reste "à régulariser", jamais rollbackée.
            }
        });
    }

    /**
     * Détail enregistré sur la tentative : erreurs par cible éventuelles et lignes écartées avant
     * le calcul (ADR 0078). Null quand il n'y a ni l'un ni l'autre, comme avant.
     *
     * @param  array<string, mixed>  $erreurs
     * @return array<string, mixed>|null
     */
    private static function detailTentative(array $erreurs, CommissionOperationContext $ctx): ?array
    {
        if (! empty($ctx->lignesExclues)) {
            $erreurs['lignes_exclues'] = $ctx->lignesExclues;
        }

        return $erreurs === [] ? null : $erreurs;
    }

    /**
     * Une complétion (génération des seules cibles manquantes) n'a de sens que si la dernière
     * tentative a laissé l'opération PARTIELLE, et jamais sur une opération dont une commission a
     * été annulée (retour total, annulation de commande) : ces enveloppes annulées doivent rester
     * la vérité de l'opération, jamais complétées par-dessus.
     *
     * @param  Collection<int, CommissionEnveloppe>  $existantes
     */
    private static function completionAutorisee(CommissionOperationContext $ctx, Collection $existantes): bool
    {
        if ($existantes->contains(fn (CommissionEnveloppe $e) => $e->statut === StatutCommission::ANNULEE)) {
            return false;
        }

        $derniere = CommissionGenerationAttempt::query()
            ->where('source_type', $ctx->sourceType)
            ->where('source_id', $ctx->sourceId)
            ->latest('created_at')
            ->latest('id')
            ->first();

        return $derniere?->statut === CommissionGenerationStatut::PARTIEL;
    }

    /**
     * Période clôturée qui paierait une cible manquante : on refuse d'y ajouter la part, qui n'y
     * serait jamais payée. Une période seulement validée, même déjà payée, l'accepte : elle est
     * rouverte et la part va sur une fiche complémentaire (ADR 0010, point 4, cf.
     * PeriodeValidationService::rouvrirSiDesynchronisee()).
     *
     * Enveloppe de l'équipe qui porte une part de parrain (ADR 0035) : sa période « parrain »
     * compte aussi, la part n'y serait jamais payée.
     *
     * @param  list<array<string, mixed>>  $parts
     */
    private static function periodeClotureePour(string $organizationId, string $cibleType, Carbon $date, array $parts = []): ?PaiementPeriode
    {
        $types = match ($cibleType) {
            CommissionCibleType::CODE_PROPRIETAIRE => [TypePeriodePaiement::PROPRIETAIRE],
            CommissionCibleType::CODE_EQUIPE_LIVRAISON => [TypePeriodePaiement::LIVREUR],
            CommissionCibleType::CODE_SITE => [TypePeriodePaiement::SITE],
            CommissionCibleType::CODE_CONSULTANT => [TypePeriodePaiement::CONSULTANT],
            default => [],
        };

        if (collect($parts)->contains('beneficiaire_type', CommissionEnveloppePart::TYPE_PARRAIN)) {
            $types[] = TypePeriodePaiement::PARRAIN;
        }

        if ($types === []) {
            return null;
        }

        return PaiementPeriode::where('organization_id', $organizationId)
            ->whereIn('type', array_map(fn (TypePeriodePaiement $t) => $t->value, $types))
            ->where('statut', StatutPeriodePaiement::CLOTUREE->value)
            ->whereDate('date_debut', '<=', $date)
            ->whereDate('date_fin', '>=', $date)
            ->first();
    }

    /**
     * Alerte l'organisation (administrateurs + utilisateur à l'origine de
     * l'événement déclencheur) qu'une opération n'a produit AUCUNE commission —
     * échec technique (motif renseigné) ou succès silencieux (aucun barème actif,
     * cf. ci-dessus). Ne doit JAMAIS interrompre la génération ni l'opération métier
     * appelante : toute erreur d'envoi (mail indisponible, etc.) est avalée et
     * journalisée, jamais relancée — même garantie que le reste de cette classe.
     *
     * Relance manuelle (Monitoring ou fiche commande) : notification dans l'application
     * seulement, jamais d'email — l'alerte email a déjà été envoyée au premier échec.
     */
    private static function alerterCommissionManquante(
        CommissionOperationContext $ctx,
        ?string $declencheurUserId,
        ?string $motifErreur,
        CommissionGenerationDeclenchePar $declenchePar,
    ): void {
        try {
            $notification = new CommissionManquanteNotification(
                $ctx->sourceId,
                $ctx->reference,
                $ctx->montantReference,
                $motifErreur,
                $ctx->notifLibelleOperation,
                $ctx->notifVerbeEvenement,
                $ctx->notifUrlPath,
                $ctx->notifActionLabel,
                parEmail: $declenchePar !== CommissionGenerationDeclenchePar::UTILISATEUR,
            );

            // whereHas(...) plutôt que le scope role() de Spatie : ce dernier lève
            // RoleDoesNotExist dès qu'UN SEUL des noms fournis n'existe pas encore pour
            // le guard (constaté : "super_admin" absent sur une organisation fraîche en
            // test) — un simple whereIn SQL reste robuste même si un rôle n'existe pas.
            $destinataires = User::where('organization_id', $ctx->organizationId)
                ->whereHas('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'admin_entreprise']))
                ->get()
                ->keyBy('id');

            if ($declencheurUserId) {
                $declencheur = User::find($declencheurUserId);
                if ($declencheur) {
                    $destinataires->put($declencheur->id, $declencheur);
                }
            }

            foreach ($destinataires as $destinataire) {
                $destinataire->notify($notification);
            }
        } catch (Throwable $e) {
            Log::error('CommissionManquanteNotification : envoi échoué', [
                'source_type' => $ctx->sourceType,
                'source_id' => $ctx->sourceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Notifie les bénéficiaires réellement connectés (proprietaire, livreur)
     * des parts de commission venant d'être créées pour cette opération —
     * jamais `site`/`consultant` (aucun compte utilisateur, cf.
     * BeneficiaireUserResolver). Même garantie d'isolation que
     * alerterCommissionManquante() : jamais de rethrow vers l'appelant.
     */
    /**
     * PARRAIN-017 : la part d'un parrain apparaît sur sa fiche de quinzaine sans action manuelle. Les
     * périodes de paiement se créent à la demande (écran de la période, prévision de trésorerie) et
     * le recalcul ne traite que celles qui existent : la période « Parrains » qui couvre la commission
     * est donc ouverte ici si elle manque, avant ce recalcul.
     *
     * @param  list<string>  $enveloppeIds
     */
    private static function ouvrirPeriodesParrain(string $organizationId, array $enveloppeIds): void
    {
        $dates = CommissionEnveloppe::whereIn('id', $enveloppeIds)
            ->whereHas('parts', fn ($q) => $q->where('beneficiaire_type', CommissionEnveloppePart::TYPE_PARRAIN))
            ->pluck('earned_at')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->unique();

        foreach ($dates as $date) {
            app(PeriodePaiementService::class)->getOrCreatePeriod($organizationId, TypePeriodePaiement::PARRAIN, Carbon::parse($date));
        }
    }

    /**
     * @param  list<string>  $enveloppeIds  enveloppes créées par CETTE génération
     */
    private static function notifierCommissionGeneree(CommissionOperationContext $ctx, array $enveloppeIds): void
    {
        try {
            $parts = CommissionEnveloppePart::whereIn('enveloppe_id', $enveloppeIds)->whereIn('beneficiaire_type', [
                CommissionEnveloppePart::TYPE_PROPRIETAIRE,
                CommissionEnveloppePart::TYPE_LIVREUR,
            ])->get();

            // Clé du payload push : historique "commande_id"/"transfert_id" selon la source, cf.
            // CommissionLogistiqueService::notifierCommissionGeneree() pour le transfert legacy.
            $pushDataKey = $ctx->sourceType === TransfertLogistique::class ? 'transfert_id' : 'commande_id';

            foreach ($parts as $part) {
                $user = BeneficiaireUserResolver::resolve($part->beneficiaire_type, $part->beneficiaire_id);
                $notif = new CommissionGenereeNotification($ctx->notifSourceLabel, $ctx->sourceId, $ctx->reference, (float) $part->montant_net);
                // Réutilise le titre/message déjà construits par la notification database —
                // jamais un second texte pour le push (même événement, même sens).
                $notifData = $user ? $notif->toArray($user) : null;

                NotificationDispatcher::send(
                    $notif,
                    [$user],
                    'commissions',
                    $notifData ? fn () => [
                        'title' => $notifData['titre'],
                        'body' => PushBodyFormatter::format($notifData),
                        'data' => ['type' => 'commission.generated', $pushDataKey => $ctx->sourceId],
                    ] : null,
                );
            }
        } catch (Throwable $e) {
            Log::error('CommissionGenereeNotification : envoi échoué', [
                'source_type' => $ctx->sourceType,
                'source_id' => $ctx->sourceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // ── Cœur générique : résolution de règles + agrégation par cible ─────────

    /**
     * $processusIdentite tague la CommissionEnveloppe créée (reporting/historique — jamais
     * recalculé après coup) ; $processusBareme est celui dont les CommissionRegle/partages sont
     * réellement lus pour calculer les montants — les deux diffèrent uniquement pour
     * distribution_client tant qu'il n'a pas sa propre configuration (cf.
     * CommissionProcessusDefaults::processusResolutionBareme()), identiques dans tous les autres cas.
     *
     * Retourne les erreurs des cibles dont le bénéficiaire n'a pas pu être résolu (liste vide
     * si tout s'est bien passé, une entrée structurée par erreur, cf. erreurCible()), jamais levées en exception depuis le chantier 2A (05/09/2026,
     * indépendance des cibles) : une cible cassée n'empêche plus la persistance des cibles
     * correctement résolues de la même opération (cf. executerAvecTentative(), qui décide du
     * statut SUCCES/PARTIEL/ERREUR à partir de ce retour). Révise l'ancienne décision AMOA #4
     * (tout-ou-rien), désormais réservée au seul cas où AUCUNE cible n'a pu être générée, cf.
     * docs/commissions.md.
     *
     * Complétion (R3, 24/09/2026) — $existantes non vide : seules les cibles SANS enveloppe sont
     * persistées (clé cible_type, et cible_type + consultant pour la cible Consultant qui peut en
     * compter plusieurs), à la date de gain d'origine des enveloppes existantes — barème et
     * partage résolus à cette date (option A), jamais la configuration du jour. Une cible manquante
     * dont la période de paiement est déjà validée/clôturée reste à régulariser, avec un motif
     * explicite, plutôt que d'être créée dans une période où elle ne serait jamais payée.
     *
     * @param  Collection<int, CommissionEnveloppe>  $existantes
     * @return array{erreurs: list<array{cible: string, cle: string, code: string, message: string, montant_attendu: ?float, contexte: array<string, mixed>}>, creees: list<string>}
     */
    /**
     * @param  list<string>|null  $ciblesAutorisees  restreint la génération à ces cibles (régénération
     *                                               ciblée, cf. regenererEnveloppeEquipe())
     */
    private static function genererDepuisContexte(CommissionOperationContext $ctx, CommissionProcessus $processusIdentite, CommissionProcessus $processusBareme, Collection $existantes, ?array $ciblesAutorisees = null, bool $persister = true): array
    {
        $vehicule = $ctx->vehicule;

        $completion = $existantes->isNotEmpty();
        $earnedAt = $completion ? Carbon::parse($existantes->min('earned_at')) : $ctx->earnedAt;
        $clesExistantes = $existantes
            ->map(fn (CommissionEnveloppe $e) => $e->cible_type === CommissionCibleType::CODE_CONSULTANT
                ? "{$e->cible_type}:{$e->cible_id}"
                : $e->cible_type)
            ->all();
        $lignes = $ctx->lignes;

        $cibles = [];
        // PROPRIETAIRE/EQUIPE_LIVRAISON n'ont de sens qu'avec un véhicule ELIGIBLE (chantier 2A,
        // 05/09/2026) : $vehicule seul ne suffit pas — un véhicule peut être présent mais non
        // autorisé pour l'usage réellement concerné par l'opération (ex: véhicule vente-only
        // utilisé pour une distribution), auquel cas $ctx->vehiculeEligibleCommission est false
        // (cf. VehiculeCommandeContextResolver). Absent pour toute commande sans véhicule, quel
        // que soit le type de client (généralisation de l'ancienne exception Grossiste, cf.
        // docs/commissions.md) — un transfert logistique a toujours vehiculeEligibleCommission
        // true. Un véhicule éligible mais sans équipe reste géré plus bas (erreur "à
        // régulariser"), comportement inchangé.
        if ($vehicule && $ctx->vehiculeEligibleCommission) {
            $cibles[] = CommissionCibleType::CODE_PROPRIETAIRE;
            $cibles[] = CommissionCibleType::CODE_EQUIPE_LIVRAISON;
        }
        // Site : cible directe supplémentaire, ancrée sur le site porté par le contexte (site de
        // l'opération pour une vente, site source explicite pour un transfert) — s'applique dès
        // qu'un site est présent (décision produit 2026-08-21 : jamais limité aux dépôts, jamais
        // conditionné à un gérant/une fonction/un rôle). Un site absent laisse simplement la cible
        // hors de $cibles : aucune tentative, aucune erreur — mirroring le comportement "pas de
        // règle configurée = pas de cible" déjà appliqué partout ailleurs.
        //
        // `commissionsActives() === false` (COMM-013, docs/commissions.md) suit EXACTEMENT le même
        // traitement que "site absent" — jamais un $erreurs (à régulariser). Testé en usage réel le
        // 13/09/2026 : un premier essai traitait ça comme une erreur de résolution (même famille que
        // "consultant inactif"/"véhicule sans propriétaire"), ce qui plaçait la tentative en PARTIEL
        // — or CommandeVente::commissionsPretesPourCloture() n'autorise la clôture QUE sous SUCCES
        // (cf. CommissionGenerationAttempt), jamais PARTIEL. Un site désactivé étant une
        // configuration délibérée et PERMANENTE (pas une anomalie à corriger), chaque commande de ce
        // site restait bloquée "à régulariser" pour toujours, avec un bouton "Relancer la
        // génération" voué à échouer indéfiniment — contraire à COMM-013 qui garantit que les autres
        // cibles/la commande fonctionnent normalement. La désactivation d'un site doit se comporter
        // en tout point comme si ce site ne portait jamais la cible SITE, jamais comme une
        // résolution ratée.
        if ($ctx->site && $ctx->site->commissionsActives()) {
            $cibles[] = CommissionCibleType::CODE_SITE;
        }
        // Consultant : toujours candidate, contrairement à Site — elle ne dépend d'aucune donnée
        // de l'opération, seulement d'une désignation au niveau organisation (cf.
        // CommissionConsultantAffectation). Une organisation qui n'a jamais configuré de barème
        // consultant ne verra jamais cette cible produire de contribution (absence de règle = 0,
        // décision AMOA #4) : aucun impact pour les organisations existantes. Indépendante du
        // véhicule (cf. décision produit du 05/09/2026, Grossiste + Enlèvement).
        $cibles[] = CommissionCibleType::CODE_CONSULTANT;

        /** @var array<string, array<int, array{ligne: Model, montant: float, regle: CommissionRegle}>> $lignesParCible */
        $lignesParCible = [];

        foreach ($lignes as $ligne) {
            $variante = $ligne->variante;
            $produit = $variante?->produit;
            $categorie = $produit?->categorie;
            $quantiteBrute = $ligne->{$ctx->quantiteField};

            // Vente directe (aucun véhicule) : CommandeVenteService::creerFactureDirecte() ne
            // comporte structurellement aucune étape de chargement, donc quantite_chargee ne sera
            // JAMAIS renseignée pour ces lignes — se rabat sur quantite_demandee, même convention
            // que CommandeVenteService::decrementerStockDirect() (quantite_chargee ??
            // quantite_demandee). Sans ce repli, toute vente directe générait silencieusement une
            // commission Consultant/Site à 0 GNF quel que soit le barème configuré, contredisant
            // COMM-008/COMM-009 (cf. docs/commissions.md) qui garantissent ces cibles pour tout
            // type de client, avec ou sans véhicule. Jamais appliqué à quantite_livree (réception
            // explicite) : là, null signifie légitimement "pas encore réceptionné" (COMM-004).
            if ($quantiteBrute === null && $vehicule === null && in_array($ctx->quantiteField, ['quantite_chargee', 'quantite_nette_chargee'], true)) {
                $quantiteBrute = $ligne->quantite_demandee;
            }

            $quantite = (float) $quantiteBrute;

            foreach ($cibles as $cibleCode) {
                $regle = CommissionRegleResolver::resolve(
                    $ctx->organizationId,
                    $processusBareme->id,
                    $cibleCode,
                    $variante?->id,
                    $produit?->id,
                    $categorie?->id,
                    $earnedAt,
                    $vehicule?->type_vehicule_id,
                );

                // Absence de règle = 0 pour cette cible sur cette ligne, jamais une
                // erreur (décision AMOA #4) — on passe simplement à la ligne suivante.
                if (! $regle || $regle->unite_calcul !== CommissionUniteCalcul::PAR_UNITE_VENDUE) {
                    continue;
                }

                $montantLigne = round($quantite * (float) $regle->montant, 2);

                $lignesParCible[$cibleCode][] = [
                    'ligne' => $ligne,
                    'variante' => $variante,
                    'categorie' => $categorie,
                    'quantite' => $quantite,
                    'montant' => $montantLigne,
                    'regle' => $regle,
                ];
            }
        }

        // Indépendance des cibles (chantier 2A, 05/09/2026 — révise l'ancienne décision AMOA #4
        // "tout-ou-rien", cf. §D de la conception cible) : les erreurs collectées ci-dessous ne
        // bloquent plus la persistance des cibles correctement résolues, cf. plus bas.
        $erreurs = [];
        $enveloppesACreer = [];

        foreach ($lignesParCible as $cibleCode => $contributions) {
            $montantTotal = round(array_sum(array_column($contributions, 'montant')), 2);

            if ($cibleCode === CommissionCibleType::CODE_PROPRIETAIRE) {
                if (! $vehicule->proprietaire_id) {
                    $erreurs[] = self::erreurCible($cibleCode, CommissionMotifNonGeneration::PROPRIETAIRE_MANQUANT, 'véhicule sans propriétaire.', $montantTotal, [
                        'vehicule_id' => $vehicule->id,
                    ]);

                    continue;
                }
                $enveloppesACreer[$cibleCode] = [
                    'montant' => $montantTotal,
                    'cible_id' => $vehicule->proprietaire_id,
                    'contributions' => $contributions,
                    'parts' => [[
                        'beneficiaire_type' => CommissionEnveloppePart::TYPE_PROPRIETAIRE,
                        'beneficiaire_id' => $vehicule->proprietaire_id,
                        'taux' => null,
                        'montant' => $montantTotal,
                    ]],
                ];

                continue;
            }

            if ($cibleCode === CommissionCibleType::CODE_EQUIPE_LIVRAISON) {
                // COMM-023 : pour une vente, l'équipe figée au chargement, même remplacée ou
                // supprimée depuis ; sinon l'équipe actuelle du véhicule.
                $equipe = $ctx->equipeLivraison;

                if (! $equipe) {
                    $erreurs[] = self::erreurCible($cibleCode, CommissionMotifNonGeneration::EQUIPE_LIVRAISON_MANQUANTE, 'aucune équipe de livraison configurée pour le véhicule.', $montantTotal, [
                        'vehicule_id' => $vehicule->id,
                    ]);

                    continue;
                }

                // CommissionGroupe stable du véhicule (cible_id, traçabilité inchangée) — le
                // partage réel n'est plus calculé via ce groupe : le partage Livreur est défini PAR
                // CATÉGORIE (ET PAR PROCESSUS), en montants GNF entiers fixes
                // (equipe_livraison_partages_categorie), jamais un pourcentage. Ses membres ne sont
                // resynchronisés que depuis l'équipe actuelle du véhicule, jamais depuis une
                // ancienne équipe figée au chargement.
                $groupe = $equipe->id === $vehicule->equipe?->id
                    ? CommissionGroupeSyncService::syncEquipeLivraisonVehicule($vehicule)
                    : CommissionGroupeSyncService::groupeEquipeLivraisonVehicule($vehicule);

                $parCategorie = collect($contributions)->groupBy(
                    fn (array $c) => $c['categorie']?->id ?? 'sans_categorie'
                );

                $montantParBeneficiaire = [];
                $montantUnitaireParBeneficiaire = [];
                $typeParBeneficiaire = [];
                $montantTotalEquipe = 0;
                $repartitionEchouee = false;
                // Erreurs de la cible collectées à part : leur montant attendu (enveloppe complète
                // de l'équipe, toutes catégories) n'est connu qu'après la boucle.
                $erreursEquipe = [];
                $montantAttenduEquipe = 0.0;

                foreach ($parCategorie as $categorieId => $contribsCategorie) {
                    if ($categorieId === 'sans_categorie') {
                        $montantAttenduEquipe += (float) $contribsCategorie->sum('montant');
                        $erreursEquipe[] = self::erreurCible($cibleCode, CommissionMotifNonGeneration::CATEGORIE_MANQUANTE, 'une ligne sans catégorie ne peut pas résoudre de partage Livreur.', null, [
                            'equipe_id' => $equipe->id,
                        ]);
                        $repartitionEchouee = true;

                        continue;
                    }

                    // Barème Livreur résolu au niveau CATÉGORIE uniquement (jamais variante/
                    // produit) — cf. CommissionPartageLivraisonCategorieChecker, source unique
                    // partagée avec EquipeLivraisonController::validatePartagesCategorie et les
                    // garde-fous préventifs à la création (CommandeVenteFormBuilder,
                    // TransfertLogistiqueController), pour garantir que "enveloppe" et "partage
                    // manquant" signifient toujours la même chose partout. Une éventuelle règle
                    // plus spécifique (variante/produit) sur une ligne de cette catégorie n'est
                    // donc pas prise en compte ici, contrairement aux autres cibles — limite
                    // assumée, cohérente avec le fait que le partage Livreur n'existe jamais à un
                    // grain plus fin.
                    $enveloppeUnitaire = CommissionPartageLivraisonCategorieChecker::resoudreEnveloppe(
                        $ctx->organizationId,
                        $processusBareme->id,
                        $categorieId,
                        $vehicule->type_vehicule_id,
                        $earnedAt,
                    );

                    // Barème Livreur configuré à 0 pour cette catégorie : valeur métier valide
                    // ("aucune commission à distribuer"), jamais un partage à exiger ni une
                    // erreur — rien à répartir, on passe à la suivante.
                    if ($enveloppeUnitaire <= 0) {
                        continue;
                    }

                    $quantiteCategorie = (int) $contribsCategorie->sum('quantite');
                    $montantAttenduEquipe += $quantiteCategorie * $enveloppeUnitaire;
                    $contexteCategorie = [
                        'equipe_id' => $equipe->id,
                        'categorie_id' => $categorieId,
                        'quantite' => $quantiteCategorie,
                        'enveloppe_unitaire' => $enveloppeUnitaire,
                    ];

                    $partages = CommissionPartageLivraisonCategorieChecker::partagesActifsPourGeneration(
                        $processusIdentite,
                        $processusBareme,
                        $equipe->id,
                        $categorieId,
                        $earnedAt,
                    );

                    if ($partages->isEmpty()) {
                        $erreursEquipe[] = self::erreurCible($cibleCode, CommissionMotifNonGeneration::PARTAGE_LIVREUR_MANQUANT, "partage non configuré pour cette équipe sur la catégorie {$categorieId} — à régulariser.", null, $contexteCategorie);
                        $repartitionEchouee = true;

                        continue;
                    }

                    $membresValidation = $partages->map(fn (EquipeLivraisonPartageCategorie $p) => (object) [
                        'beneficiaire_id' => $p->beneficiaire_id,
                        'montant_unitaire' => $p->montant_unitaire,
                    ]);

                    try {
                        CommissionPartageLivraisonValidator::valider($membresValidation, $enveloppeUnitaire);
                    } catch (InvalidArgumentException $e) {
                        $attribue = (int) $partages->sum(fn (EquipeLivraisonPartageCategorie $p) => (int) $p->montant_unitaire);
                        $erreursEquipe[] = self::erreurCible($cibleCode, CommissionMotifNonGeneration::PARTAGE_LIVREUR_NON_CONFORME, $e->getMessage(), null, [
                            ...$contexteCategorie,
                            'attribue' => $attribue,
                            'ecart' => $enveloppeUnitaire - $attribue,
                            'parts' => $partages->map(fn (EquipeLivraisonPartageCategorie $p) => [
                                'livreur_id' => $p->livreur_id,
                                'parrain_id' => $p->parrain_id,
                                'montant_unitaire' => $p->montant_unitaire === null ? null : (int) $p->montant_unitaire,
                            ])->values()->all(),
                        ]);
                        $repartitionEchouee = true;

                        continue;
                    }

                    // Le parrain est une ligne du même partage : sa part sort de cette enveloppe,
                    // le total de l'équipe reste quantité × barème.
                    foreach ($partages as $partage) {
                        // Part du parrain à 0 GNF : rien à lui verser — aucune part, donc aucune ligne
                        // de fiche à 0 qui rouvrirait sa période (et ses écritures) pour rien.
                        if ($partage->estParrain() && (int) $partage->montant_unitaire === 0) {
                            continue;
                        }
                        $type = $partage->estParrain() ? CommissionEnveloppePart::TYPE_PARRAIN : CommissionEnveloppePart::TYPE_LIVREUR;
                        $cleBeneficiaire = $type.':'.$partage->beneficiaire_id;
                        $montantMembre = $quantiteCategorie * (int) $partage->montant_unitaire;

                        $montantParBeneficiaire[$cleBeneficiaire] = ($montantParBeneficiaire[$cleBeneficiaire] ?? 0) + $montantMembre;
                        $montantUnitaireParBeneficiaire[$cleBeneficiaire] = (int) $partage->montant_unitaire;
                        $typeParBeneficiaire[$cleBeneficiaire] = $type;
                    }

                    $montantTotalEquipe += $quantiteCategorie * $enveloppeUnitaire;
                }

                if ($repartitionEchouee) {
                    foreach ($erreursEquipe as $erreurEquipe) {
                        $erreurs[] = [...$erreurEquipe, 'montant_attendu' => $montantAttenduEquipe];
                    }

                    continue;
                }

                // Toutes les catégories contributrices avaient un barème Livreur à 0 (ou
                // aucune n'a résolu de règle) : rien à distribuer, aucune enveloppe à créer —
                // même silence que l'absence de règle (décision AMOA #4).
                if (empty($montantParBeneficiaire)) {
                    continue;
                }

                $enveloppesACreer[$cibleCode] = [
                    'montant' => $montantTotalEquipe,
                    'cible_id' => $groupe->id,
                    'contributions' => $contributions,
                    'parts' => array_map(fn (string $cleBeneficiaire) => [
                        'beneficiaire_type' => $typeParBeneficiaire[$cleBeneficiaire],
                        'beneficiaire_id' => explode(':', $cleBeneficiaire, 2)[1],
                        'taux' => null,
                        'montant_unitaire' => $montantUnitaireParBeneficiaire[$cleBeneficiaire],
                        'montant' => $montantParBeneficiaire[$cleBeneficiaire],
                    ], array_keys($montantParBeneficiaire)),
                ];

                continue;
            }

            if ($cibleCode === CommissionCibleType::CODE_SITE) {
                $site = $ctx->site;

                // Bénéficiaire = le Site lui-même, directement — jamais un gérant, un employé, ou
                // un CommissionGroupe. Aucune vérification de gérant/fonction/rôle/statut/compte
                // utilisateur (décision produit 2026-08-21) : mode DIRECT au même titre que
                // CODE_PROPRIETAIRE ci-dessus, pas de répartition à calculer.
                if (! $site) {
                    $erreurs[] = self::erreurCible($cibleCode, CommissionMotifNonGeneration::SITE_MANQUANT, 'opération sans site.', $montantTotal);

                    continue;
                }

                $enveloppesACreer[$cibleCode] = [
                    'montant' => $montantTotal,
                    'cible_id' => $site->id,
                    'contributions' => $contributions,
                    'parts' => [[
                        'beneficiaire_type' => CommissionEnveloppePart::TYPE_SITE,
                        'beneficiaire_id' => $site->id,
                        'taux' => null,
                        'montant' => $montantTotal,
                    ]],
                ];

                continue;
            }

            if ($cibleCode === CommissionCibleType::CODE_CONSULTANT) {
                // Le bénéficiaire est porté par chaque règle de catégorie. Le repli sur
                // l'ancienne affectation globale ne sert qu'aux règles historiques créées
                // avant l'introduction du paramétrage par catégorie.
                $affectationHistorique = CommissionConsultantAffectation::actifPour(
                    $ctx->organizationId,
                );
                $parConsultant = collect($contributions)->groupBy(
                    fn (array $contribution) => $contribution['regle']->consultant_id
                        ?? $affectationHistorique?->prestataire_id
                        ?? 'sans_consultant',
                );

                foreach ($parConsultant as $consultantId => $contributionsConsultant) {
                    if ($consultantId === 'sans_consultant') {
                        $erreurs[] = self::erreurCible(
                            $cibleCode,
                            CommissionMotifNonGeneration::CONSULTANT_NON_DESIGNE,
                            "une catégorie n'a aucun consultant désigné.",
                            round((float) $contributionsConsultant->sum('montant'), 2),
                            ['categorie_ids' => $contributionsConsultant->map(fn (array $c) => $c['categorie']?->id)->filter()->unique()->values()->all()],
                            "{$cibleCode}:sans_consultant",
                        );

                        continue;
                    }

                    $consultantActif = Prestataire::whereKey($consultantId)
                        ->where('organization_id', $ctx->organizationId)
                        ->qualifiesConsultant()
                        ->where('is_active', true)
                        ->exists();

                    if (! $consultantActif) {
                        $erreurs[] = self::erreurCible(
                            $cibleCode,
                            CommissionMotifNonGeneration::CONSULTANT_INACTIF,
                            "le consultant {$consultantId} n'est plus actif.",
                            round((float) $contributionsConsultant->sum('montant'), 2),
                            ['consultant_id' => $consultantId],
                            "{$cibleCode}:{$consultantId}",
                        );

                        continue;
                    }

                    $montantConsultant = round(
                        (float) $contributionsConsultant->sum('montant'),
                        2,
                    );
                    $enveloppesACreer["{$cibleCode}:{$consultantId}"] = [
                        'cible_type' => $cibleCode,
                        'montant' => $montantConsultant,
                        'cible_id' => $consultantId,
                        'contributions' => $contributionsConsultant->all(),
                        'parts' => [[
                            'beneficiaire_type' => CommissionEnveloppePart::TYPE_PRESTATAIRE,
                            'beneficiaire_id' => $consultantId,
                            'taux' => null,
                            'montant' => $montantConsultant,
                        ]],
                    ];
                }
            }
        }

        if ($ciblesAutorisees !== null) {
            $enveloppesACreer = array_filter(
                $enveloppesACreer,
                fn (string $cle) => in_array(explode(':', $cle)[0], $ciblesAutorisees, true),
                ARRAY_FILTER_USE_KEY,
            );
            $erreurs = array_values(array_filter(
                $erreurs,
                fn (array $erreur) => in_array($erreur['cible'], $ciblesAutorisees, true),
            ));
        }

        if ($completion) {
            // Une cible déjà générée n'est jamais recréée — ses erreurs éventuelles de résolution
            // sont sans objet (elle est complète), seules celles des cibles manquantes comptent.
            $ciblesCompletes = array_filter($clesExistantes, fn (string $cle) => ! str_contains($cle, ':'));
            $erreurs = array_values(array_filter(
                $erreurs,
                fn (array $erreur) => ! in_array($erreur['cible'], $ciblesCompletes, true),
            ));

            $enveloppesACreer = array_filter(
                $enveloppesACreer,
                fn (string $cle) => ! in_array($cle, $clesExistantes, true),
                ARRAY_FILTER_USE_KEY,
            );

            foreach (array_keys($enveloppesACreer) as $cle) {
                $cibleType = explode(':', (string) $cle)[0];
                $periode = self::periodeClotureePour($ctx->organizationId, $cibleType, $earnedAt, $enveloppesACreer[$cle]['parts']);
                if ($periode) {
                    $erreurs[] = self::erreurCible(
                        $cibleType,
                        CommissionMotifNonGeneration::PERIODE_FIGEE,
                        sprintf(
                            'la période de paiement %s couvrant le %s est clôturée — la part manquante ne peut plus y être ajoutée.',
                            $periode->reference,
                            $earnedAt->format('d/m/Y'),
                        ),
                        (float) $enveloppesACreer[$cle]['montant'],
                        ['periode_id' => $periode->id, 'periode_reference' => $periode->reference],
                        (string) $cle,
                    );
                    unset($enveloppesACreer[$cle]);
                }
            }
        }

        if (! $persister) {
            return ['erreurs' => $erreurs, 'creees' => [], 'simulation' => $enveloppesACreer];
        }

        // Persistance de toutes les cibles correctement résolues, qu'il y ait ou non des
        // $erreurs par ailleurs (chantier 2A) — executerAvecTentative() décide du statut
        // SUCCES/PARTIEL/ERREUR à partir du $erreurs retourné plus bas, jamais d'un rollback ici.
        $creees = [];
        foreach ($enveloppesACreer as $cibleCode => $e) {
            $enveloppe = CommissionEnveloppe::create([
                'organization_id' => $ctx->organizationId,
                'source_type' => $ctx->sourceType,
                'source_id' => $ctx->sourceId,
                'processus_id' => $processusIdentite->id,
                'cible_type' => $e['cible_type'] ?? $cibleCode,
                'cible_id' => $e['cible_id'],
                'montant_total' => $e['montant'],
                'earned_at' => $earnedAt,
                'statut' => StatutCommission::CREEE->value,
            ]);
            $creees[] = $enveloppe->id;

            foreach ($e['contributions'] as $c) {
                CommissionEnveloppeLigne::create([
                    'enveloppe_id' => $enveloppe->id,
                    'source_ligne_type' => $ctx->sourceLigneType,
                    'source_ligne_id' => $c['ligne']->id,
                    'variante_id' => $c['variante']?->id,
                    'categorie_id_snapshot' => $c['categorie']?->id,
                    'commission_regle_id' => $c['regle']->id,
                    'quantite' => $c['quantite'],
                    'unite_calcul_snapshot' => CommissionUniteCalcul::PAR_UNITE_VENDUE->value,
                    'montant_ligne' => $c['montant'],
                ]);
            }

            foreach ($e['parts'] as $p) {
                CommissionEnveloppePart::create([
                    'enveloppe_id' => $enveloppe->id,
                    'beneficiaire_type' => $p['beneficiaire_type'],
                    'beneficiaire_id' => $p['beneficiaire_id'],
                    'taux_repartition_snapshot' => $p['taux'],
                    'montant_unitaire_snapshot' => $p['montant_unitaire'] ?? null,
                    'montant_brut' => $p['montant'],
                    'montant_net' => $p['montant'],
                    'statut' => StatutCommission::CREEE->value,
                    'origine' => OrigineCommissionPart::THEORIQUE->value,
                    // Bénéficiaire unique sans répartition possible : validée d'office par le
                    // système (validated_by null). Le statut reste CREEE — elle ne devient
                    // payable qu'à la validation de sa période, comme toute commission.
                    'validated_at' => in_array($p['beneficiaire_type'], self::TYPES_VALIDATION_AUTOMATIQUE, true) ? now() : null,
                ]);
            }
        }

        return ['erreurs' => $erreurs, 'creees' => $creees];
    }

    /**
     * Erreur d'une cible, sous forme structurée : `message` garde exactement le texte historique
     * (« Cible <code> : ... », motif_erreur de la tentative et alerte), `code`/`montant_attendu`/
     * `contexte` servent au monitoring des commissions. `cle` = clé d'enveloppe de la cible
     * (cible_type, ou cible_type:consultant pour la cible Consultant).
     *
     * @param  array<string, mixed>  $contexte
     * @return array{cible: string, cle: string, code: string, message: string, montant_attendu: ?float, contexte: array<string, mixed>}
     */
    private static function erreurCible(
        string $cible,
        CommissionMotifNonGeneration $code,
        string $detail,
        ?float $montantAttendu = null,
        array $contexte = [],
        ?string $cle = null,
    ): array {
        return [
            'cible' => $cible,
            'cle' => $cle ?? $cible,
            'code' => $code->value,
            'message' => "Cible {$cible} : {$detail}",
            'montant_attendu' => $montantAttendu,
            'contexte' => $contexte,
        ];
    }
}
