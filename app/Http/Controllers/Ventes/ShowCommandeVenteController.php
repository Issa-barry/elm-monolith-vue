<?php

namespace App\Http\Controllers\Ventes;

use App\Enums\MotifRetourCommande;
use App\Enums\NatureOperation;
use App\Enums\StatutCommission;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CommandeVente;
use App\Models\CommissionEcartRegularisation;
use App\Models\RegularisationVente;
use App\Models\Site;
use App\Models\User;
use App\Services\AnnulationExceptionnelleService;
use App\Services\Tresorerie\AgenceEncaissementResolver;
use App\Services\Tresorerie\CaisseAgentResolver;
use App\Services\Tresorerie\DetteInterAgencesService;
use App\Services\Tresorerie\MoyensEncaissementResolver;
use App\Services\VehiculeCapaciteService;
use App\Services\Ventes\Regularisation\RegularisationVenteService;
use App\Services\Ventes\SurplusVenteService;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use App\Support\Ventes\CommandeVenteCommissionStatus;
use App\Support\Ventes\PrecommandeEcran;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class ShowCommandeVenteController extends Controller
{
    private const DATE_DISPLAY_FORMAT = 'd/m/Y';

    public function __construct(private readonly VehiculeCapaciteService $vehiculeCapaciteService) {}

    public function __invoke(CommandeVente $vente): Response
    {
        $this->authorize('view', $vente);

        $commande = $vente;
        $commande->load(['vehicule.proprietaire', 'vehicule.typeVehicule', 'vehicule.equipe.livreurs', 'client', 'site', 'lignes.variante.produit', 'createdBy', 'facture.encaissements.creator', 'facture.encaissements.siteEncaissement', 'commissions', 'activites.user', 'retours.createdBy', 'retours.lignes']);

        $commande->cloturerSiComplete();
        $commande->refresh();

        $user = auth()->user();
        $facture = $commande->facture;
        $reversements = $facture ? app(DetteInterAgencesService::class)->reversements($facture->encaissements) : [];
        $encaissementAgences = $facture ? (app(AgenceEncaissementResolver::class)->pourEcran($user, [$facture])[$facture->id] ?? null) : null;
        $agenceDefaut = collect($encaissementAgences['agences'] ?? [])->firstWhere('site_id', $encaissementAgences['agence_defaut'] ?? null);

        // Acompte d'une précommande pas encore remise (ADR 0019) : toujours reçu par l'agence de la
        // précommande (décision D11) — aucun choix d'agence, moyens et caisse de CETTE agence.
        $estAcompte = $commande->estPrecommandeAvantRemise();
        if ($estAcompte) {
            $encaissementAgences = null;
            $agenceDefaut = [
                'moyens' => app(MoyensEncaissementResolver::class)->pourSitePourEncaisseur($user, $commande->organization_id, $commande->site_id),
                'peut_encaisser_especes' => app(CaisseAgentResolver::class)->caisseActive($commande->organization_id, (string) $user->id, $commande->site_id) !== null,
            ];
        }

        $vehicule = $commande->vehicule;
        $equipe = $vehicule?->equipe;
        $chauffeur = $equipe?->livreurs->first(fn ($l) => ($l->pivot->role ?? null) === 'chauffeur');
        $convoyeurs = $equipe ? $equipe->livreurs->filter(fn ($l) => ($l->pivot->role ?? null) !== 'chauffeur') : collect();

        $lignes = $commande->lignes->map(fn ($l) => [
            'id' => $l->id,
            'variante_id' => $l->variante_id,
            'produit_nom' => $l->libelle_snapshot ?? $l->variante?->produit?->nom,
            'quantite_demandee' => $l->quantite_demandee,
            'quantite_chargee' => $l->quantite_chargee,
            // Précommande : le chargement est plafonné au préparé, la part non préparée est posée par
            // le serveur (ADR 0081, ECLOG-006) ; null hors précommande.
            'quantite_preparee' => $commande->est_precommande ? $l->quantite_preparee : null,
            'quantite_livree' => $l->quantite_livree,
            'quantite_retournee' => (int) $l->quantite_retournee,
            'quantite_retournable' => $l->quantite_retournable,
            'type_ecart' => $l->type_ecart?->value,
            'type_ecart_label' => $l->type_ecart?->label(),
            'commentaire_ecart' => $l->commentaire_ecart,
            'type_ecart_reception' => $l->type_ecart_reception?->value,
            'type_ecart_reception_label' => $l->type_ecart_reception?->label(),
            'commentaire_ecart_reception' => $l->commentaire_ecart_reception,
            'ecart_chargement' => $l->ecart_chargement,
            'ecart_livraison' => $l->ecart_livraison,
            'prix_usine_snapshot' => (float) $l->prix_usine_snapshot,
            'prix_vente_snapshot' => (float) $l->prix_vente_snapshot,
            'prix_origine_snapshot' => $l->prix_origine_snapshot?->value,
            'total_ligne' => (float) $l->total_ligne,
        ]);

        $logs = AuditLog::where('organization_id', $commande->organization_id)
            ->where('auditable_type', CommandeVente::class)
            ->where('auditable_id', $commande->id)
            ->orderByDesc('created_at')
            ->get();

        // L'audit garde l'identifiant technique de l'agence d'encaissement (ADR 0012) ; l'historique
        // affiche son nom — y compris pour les entrées déjà enregistrées.
        $nomsSites = Site::where('organization_id', $commande->organization_id)
            ->whereIn('id', $logs->flatMap(fn (AuditLog $l) => [
                $l->old_values['site_encaissement_id'] ?? null,
                $l->new_values['site_encaissement_id'] ?? null,
            ])->filter()->unique()->values())
            ->pluck('nom', 'id');
        $lisibles = fn (?array $valeurs) => self::avecAgenceLisible($valeurs, $nomsSites);

        $historiques = $logs->map(fn (AuditLog $log) => [
            'id' => $log->id,
            'event_code' => $log->event_code,
            'event_label' => $log->event_label,
            'actor_name' => $log->actor_name_snapshot ?? 'Système',
            'old_values' => $lisibles($log->old_values),
            'new_values' => $lisibles($log->new_values),
            'created_at' => $log->created_at->format('d/m/Y H:i'),
        ]);

        $retours = $commande->retours->map(fn ($r) => [
            'id' => $r->id,
            'nature' => $r->nature,
            'created_at' => $r->created_at->format('d/m/Y H:i'),
            'created_by' => $r->createdBy?->name ?? 'Système',
            'motif' => $r->motif->value,
            'motif_label' => $r->motif->label(),
            'commentaire' => $r->commentaire,
            'quantite_totale' => $r->quantite_totale,
            'montant_retourne' => (float) $r->montant_retourne,
            'retour_total' => $r->retour_total,
            'lignes' => $r->lignes->map(fn ($rl) => [
                'produit_nom' => $rl->libelle_snapshot,
                'quantite' => $rl->quantite_retournee,
                'montant' => (float) $rl->montant_retourne,
            ])->values(),
        ])->values();

        $activites = $commande->activites->map(fn ($a) => [
            'id' => $a->id,
            'action' => $a->action,
            'action_label' => $a->action_label,
            'user_name' => $a->user?->name ?? 'Système',
            'created_at' => $a->created_at->format('d/m/Y H:i'),
            'details' => $a->details,
        ]);

        // Backend commun, expérience UI séparée : même construction de données pour les deux
        // natures, seul le composant Vue rendu diffère (présentation uniquement, cf. distributions.show).
        $component = $commande->nature_operation === NatureOperation::DISTRIBUTION_CLIENT
            ? 'Distributions/Show'
            : 'Ventes/Show';

        return Inertia::render($component, [
            'historiques' => $historiques,
            'activites' => $activites,
            'retours' => $retours,
            'motifs_retour' => MotifRetourCommande::options(),
            // Motifs d'écart proposés selon l'étape et le sens calculé (ADR 0081).
            'motifs_ecart' => MotifEcart::catalogue(),
            // Surplus de réception : accepté ou refusé par le client ; un refus reste à régulariser
            // jusqu'à l'arrivée au site et bloque le véhicule, jamais l'encaissement (21/12/2026).
            'traitements_surplus' => TraitementSurplus::options(EtapeEcart::RECEPTION_VENTE),
            'surplus_refuses' => SurplusVenteService::pourFiche($commande, $user),
            'commande' => [
                'id' => $commande->id,
                'reference' => $commande->reference,
                'statut' => $commande->statut?->value,
                'statut_label' => $commande->statut_label,
                'statut_affichage' => $commande->statutAffichage(),
                'statut_color' => $commande->statut?->color(),
                'total_commande' => (float) $commande->total_commande,
                'mode_tarification_snapshot' => $commande->mode_tarification_snapshot?->value,
                'mode_tarification_label' => $commande->mode_tarification_snapshot?->label(),
                'commission_eligible_snapshot' => (bool) $commande->commission_eligible_snapshot,
                'nature_operation' => $commande->nature_operation?->value,
                'nature_operation_label' => $commande->nature_operation?->label(),
                // Précommande (ADR 0019) : marqueur, date prévue de remise, retard dérivé.
                'est_precommande' => (bool) $commande->est_precommande,
                'date_remise_prevue' => $commande->date_remise_prevue?->format(self::DATE_DISPLAY_FORMAT),
                'en_retard' => $commande->isEnRetard(),
                'mode_remise_grossiste' => $commande->mode_remise_grossiste?->value,
                'mode_remise_grossiste_label' => $commande->mode_remise_grossiste?->label(),
                'vehicule_nom' => $commande->vehicule?->nom_vehicule,
                'vehicule_detail' => $vehicule ? [
                    'nom' => $vehicule->nom_vehicule,
                    'immatriculation' => $vehicule->immatriculation,
                    'type' => $vehicule->typeVehicule?->nom,
                    'capacites' => $this->vehiculeCapaciteService->capacitesParCategorieAvecNoms($vehicule),
                    'proprietaire_nom' => $vehicule->proprietaire
                        ? trim($vehicule->proprietaire->prenom.' '.$vehicule->proprietaire->nom)
                        : null,
                    'proprietaire_telephone' => $vehicule->proprietaire?->telephone,
                    'proprietaire_code_phone_pays' => $vehicule->proprietaire?->code_phone_pays,
                ] : null,
                'livreur_nom' => $chauffeur?->libelleAffichage(),
                'livreur_telephone' => $chauffeur?->telephone,
                'equipe_detail' => $equipe ? [
                    'nom' => $vehicule->nom_vehicule,
                    'taux_commission_proprietaire' => $equipe->taux_commission_proprietaire !== null
                        ? (float) $equipe->taux_commission_proprietaire
                        : null,
                    'chauffeur' => $chauffeur ? [
                        'nom' => $chauffeur->libelleAffichage(),
                        'telephone' => $chauffeur->telephone,
                    ] : null,
                    'convoyeurs' => $convoyeurs->map(fn ($l) => [
                        'nom' => $l->libelleAffichage(),
                        'telephone' => $l->telephone,
                    ])->values(),
                ] : null,
                'client_nom' => $commande->client?->nom_complet,
                'client_detail' => $commande->client ? [
                    'nom' => $commande->client->nom_complet,
                    'telephone' => $commande->client->telephone,
                    'code_phone_pays' => $commande->client->code_phone_pays,
                    'ville' => $commande->client->ville,
                    'adresse' => $commande->client->adresse,
                    'cashback_eligible' => (bool) $commande->client->cashback_eligible,
                ] : null,
                'site_nom' => $commande->site?->nom,
                'motif_annulation' => $commande->motif_annulation,
                'annulee_at' => $commande->annulee_at?->toISOString(),
                'a_charger_at' => $commande->a_charger_at?->format(self::DATE_DISPLAY_FORMAT),
                'chargement_demarre_at' => $commande->chargement_demarre_at?->format(self::DATE_DISPLAY_FORMAT),
                'chargement_valide_at' => $commande->chargement_valide_at?->format(self::DATE_DISPLAY_FORMAT),
                'livree_at' => $commande->livree_at?->format(self::DATE_DISPLAY_FORMAT),
                'reception_validee_at' => $commande->reception_validee_at?->format(self::DATE_DISPLAY_FORMAT),
                'closed_at' => $commande->closed_at?->format(self::DATE_DISPLAY_FORMAT),
                'is_brouillon' => $commande->isBrouillon(),
                'is_a_charger' => $commande->isACharger(),
                'is_chargement_en_cours' => $commande->isChargementEnCours(),
                'is_livraison_en_cours' => $commande->isLivraisonEnCours(),
                'is_livree' => $commande->isLivree(),
                'is_facturation' => $commande->isFacturation(),
                'is_cloturee' => $commande->isCloturee(),
                'is_annulee' => $commande->isAnnulee(),
                'is_retournee' => $commande->isRetournee(),
                'is_annulee_erreur_saisie' => $commande->isAnnuleeErreurSaisie(),
                'annulation_exceptionnelle' => $commande->isAnnuleeErreurSaisie() && $commande->annulationExceptionnelle
                    ? [
                        'par' => $commande->annulationExceptionnelle->user?->name,
                        'le' => $commande->annulationExceptionnelle->confirmee_at?->format(self::DATE_DISPLAY_FORMAT),
                        'motif' => $commande->annulationExceptionnelle->motif,
                        'montant_encaisse' => (float) $commande->annulationExceptionnelle->montant_encaisse,
                        'code_envoye_a' => $commande->annulationExceptionnelle->code_envoye_a,
                    ]
                    : null,
                // Même garde-fou que can_valider_reception ci-dessous : Gate::before bypasse
                // modifierContenu() (donc isEditable()) pour super_admin, ce flag doit rester
                // explicite pour ne pas afficher "Modifier" passé le brouillon.
                'can_modifier' => $commande->isEditable() && $user->can('modifierContenu', $commande),
                'can_confirmer' => $commande->isBrouillon() && $user->can('confirmer', $commande),
                'can_demarrer_chargement' => $commande->isACharger() && $user->can('demarrerChargement', $commande),
                'can_valider_chargement' => $commande->isChargementEnCours() && $user->can('validerChargement', $commande),
                // Condition métier explicite en plus de $user->can() : le Gate::before
                // (AuthServiceProvider) bypasse toutes les Policies pour super_admin, donc
                // $user->can('validerReception', ...) seul ignorerait requiertReceptionExplicite()
                // et afficherait ce bouton à un super_admin même sur une vente standard.
                'can_valider_reception' => $commande->isLivraisonEnCours()
                    && $commande->requiertReceptionExplicite()
                    && $user->can('validerReception', $commande),
                // Condition métier explicite (isRetournable()) en plus de $user->can(), pour la même
                // raison que can_valider_reception : le Gate::before de super_admin bypasse la
                // Policy — sans elle ce bouton s'afficherait à un super_admin hors livraison.
                'can_enregistrer_retour' => $commande->isRetournable()
                    && $user->can('enregistrerRetour', $commande),
                'can_annuler' => $commande->statut->isAnnulable()
                    && (! $facture || (float) $facture->montant_encaisse === 0.0)
                    && $user->can('annuler', $commande),
                // Condition d'état explicite (raisonStatutNonEligible()) en plus de la permission, même
                // raison que can_enregistrer_retour : le Gate::before du super admin bypasse la Policy.
                // Les garde-fous fins (commission traitée, caisse versée…) sont affichés dans le
                // récapitulatif du dialogue, pas ici.
                'can_annuler_exceptionnel' => AnnulationExceptionnelleService::raisonStatutNonEligible($commande) === null
                    && $user->can('annulerExceptionnel', $commande),
                // Régularisation après encaissement (ADR 0043) : état explicite + permission (même
                // raison : Gate::before du super admin). Les refus fins sont dans le récapitulatif.
                'can_regulariser' => RegularisationVenteService::raisonNonEligible($commande) === null
                    && $user->can('regulariserApresEncaissement', $commande),
                // Permission dédiée `factures.encaisser` depuis le 13/09/2026, indépendante de
                // ventes.update — même séparation que demarrerChargement/validerChargement/
                // validerReception dans CommandeVentePolicy (cf. docs/grossiste.md). L'org est
                // déjà garantie par le authorize('view', $vente) plus haut dans ce contrôleur.
                'can_encaisser' => $facture && ! $facture->isAnnulee()
                    && (float) $facture->montant_restant > 0
                    && ($commande->isEncaissable() || $estAcompte)
                    && $user->can('factures.encaisser'),
                // Le prochain encaissement sera un acompte (avance client), pas un encaissement de facture.
                'encaissement_est_acompte' => $estAcompte,
                // Agence d'encaissement = agence de l'utilisateur (ADR 0012, AgenceEncaissementResolver) :
                // agences proposées, leurs moyens et leurs espèces (caisse dédiée de l'agent DANS
                // l'agence) — indicateurs d'affichage, la garantie réelle reste le contrôle serveur à
                // l'enregistrement. Les deux clés historiques reprennent l'agence présélectionnée.
                'encaissement_agences' => $encaissementAgences,
                'peut_encaisser_especes' => (bool) ($agenceDefaut['peut_encaisser_especes'] ?? false),
                'moyens_encaissement' => $agenceDefaut['moyens'] ?? [],
                'created_at' => $commande->created_at?->format(self::DATE_DISPLAY_FORMAT),
                'created_by' => $commande->createdBy?->name,
                'lignes' => $lignes,
            ],
            'facture' => $facture ? [
                'id' => $facture->id,
                'reference' => $facture->reference,
                'montant_net' => (float) $facture->montant_net,
                'montant_encaisse' => (float) $facture->montant_encaisse,
                'montant_restant' => (float) $facture->montant_restant,
                'statut' => $facture->statut_facture?->value,
                'statut_label' => $facture->statut_label,
                'encaissements' => $facture->encaissements->map(fn ($e) => [
                    // Encaissé par une autre agence (ADR 0012) : où l'argent a été reçu et où en est
                    // son reversement à l'agence de la commande. Null sinon.
                    // Agence qui a reçu l'argent, toujours affichée (ADR 0012) ; le reversement n'existe
                    // que pour un encaissement reçu par une autre agence que celle de la commande.
                    'encaisse_a' => $e->siteEncaissement?->nom,
                    'pour_autre_agence' => $e->estPourAutreAgence(),
                    'reversement' => $reversements[$e->id] ?? null,
                    'id' => $e->id,
                    'montant' => (float) $e->montant,
                    'date_encaissement' => $e->date_encaissement?->format(self::DATE_DISPLAY_FORMAT),
                    'heure' => $e->created_at?->format('H:i'),
                    'mode_paiement' => $e->mode_paiement?->value,
                    'mode_paiement_label' => $e->mode_paiement?->label(),
                    'operateur_mobile_money_label' => $e->operateur_mobile_money?->label(),
                    'reference_paiement' => $e->reference_paiement,
                    'est_acompte' => (bool) $e->est_acompte,
                    'note' => $e->note,
                    'created_by' => $e->creator?->name,
                ])->values(),
            ] : null,
            'precommande' => app(PrecommandeEcran::class)->pour($commande, $user),
            'regularisations' => $this->regularisations($commande, $user),
            'regularisation_remboursement' => $this->remboursementRegularisation($commande, $user),
            'commission_statut' => $this->getCommissionStatutGlobal($commande),
            'commission_generation_statut' => CommandeVenteCommissionStatus::getCommissionGenerationStatut($commande),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function regularisations(CommandeVente $commande, User $user): array
    {
        $peutRegulariser = $user->can('regulariserApresEncaissement', $commande);

        return $commande->regularisations()
            ->with(['user', 'ecartsCommission.regularisePar'])
            ->get()
            ->map(fn (RegularisationVente $r) => [
                'id' => $r->id,
                'confirmee_at' => $r->confirmee_at?->format('d/m/Y H:i'),
                'par' => $r->user?->name ?? 'Système',
                'motif' => $r->motif,
                'montant_avant' => (float) $r->montant_avant,
                'montant_apres' => (float) $r->montant_apres,
                'excedent' => (float) $r->excedent,
                'traitement_excedent_label' => RegularisationVente::libelleTraitementExcedent($r->traitement_excedent),
                'commissions_avant' => (float) $r->commissions_avant,
                'commissions_apres' => (float) $r->commissions_apres,
                'lignes' => collect($r->recapitulatif['lignes'] ?? [])
                    ->filter(fn (array $l) => ($l['quantite_retiree'] ?? 0) > 0)
                    ->map(fn (array $l) => [
                        'produit' => $l['produit'],
                        'quantite_avant' => $l['quantite_avant'],
                        'quantite_apres' => $l['quantite_apres'],
                    ])->values(),
                'ecarts' => $r->ecartsCommission->map(fn (CommissionEcartRegularisation $e) => [
                    'id' => $e->id,
                    'beneficiaire' => $e->beneficiaire_libelle,
                    'montant_avant' => (float) $e->montant_avant,
                    'montant_apres' => (float) $e->montant_apres,
                    'montant_verse' => (float) $e->montant_verse,
                    'ecart' => (float) $e->ecart,
                    'sens' => $e->sens,
                    'sens_label' => $e->sensLabel(),
                    'statut' => $e->statut,
                    'statut_label' => $e->statutLabel(),
                    'commentaire' => $e->commentaire_regularisation,
                    'regularise_par' => $e->regularisePar?->name,
                    'regularise_at' => $e->regularise_at?->format('d/m/Y H:i'),
                    'can_marquer_regularise' => $e->peutEtreMarqueRegularise() && $peutRegulariser,
                ])->values(),
            ])
            ->values()
            ->all();
    }

    /**
     * Trop-perçu laissé par une régularisation « montant reçu » (ADR 0043), à rembourser par
     * l'action de remboursement existante (permission `ventes.rembourser`).
     *
     * @return array<string, mixed>|null
     */
    private function remboursementRegularisation(CommandeVente $commande, User $user): ?array
    {
        $facture = $commande->facture;
        if ($commande->est_precommande || ! $facture || $facture->tropPercu() <= 0 || ! $commande->regularisations()->exists()) {
            return null;
        }

        $peutRembourser = $user->can('rembourser', $commande);

        return [
            'trop_percu' => $facture->tropPercu(),
            'rembourse' => $facture->montantRembourse(),
            'can_rembourser' => $peutRembourser,
            'decaissement' => $peutRembourser ? app(PrecommandeEcran::class)->decaissement($commande, $user) : null,
        ];
    }

    private function getCommissionStatutGlobal(CommandeVente $commande): ?array
    {
        $commissions = $commande->commissions;
        if ($commissions->isEmpty()) {
            return null;
        }

        if ($commissions->every(fn ($c) => $c->statut === StatutCommission::CREEE)) {
            return ['value' => 'creee', 'label' => 'Créée'];
        }
        if ($commissions->every(fn ($c) => $c->statut === StatutCommission::PAYE)) {
            return ['value' => 'paye', 'label' => 'Payée'];
        }
        if ($commissions->some(fn ($c) => $c->statut === StatutCommission::PAYE || $c->statut === StatutCommission::PARTIEL)) {
            return ['value' => 'partiel', 'label' => 'Partiellement payée'];
        }

        return ['value' => 'impaye', 'label' => 'Impayée'];
    }

    /**
     * Remplace `site_encaissement_id` par `agence_encaissement` (nom de l'agence) dans des valeurs
     * d'audit — jamais un identifiant technique à l'écran.
     *
     * @param  array<string, mixed>|null  $valeurs
     * @param  Collection<string, string>  $nomsSites
     * @return array<string, mixed>|null
     */
    private static function avecAgenceLisible(?array $valeurs, $nomsSites): ?array
    {
        if (! is_array($valeurs) || ! array_key_exists('site_encaissement_id', $valeurs)) {
            return $valeurs;
        }

        $id = $valeurs['site_encaissement_id'];
        unset($valeurs['site_encaissement_id']);
        $valeurs['agence_encaissement'] = $id ? ($nomsSites[$id] ?? '—') : null;

        return $valeurs;
    }
}
