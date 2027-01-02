<?php

namespace App\Policies;

use App\Models\CommandeVente;
use App\Models\User;
use App\Services\Ventes\PrecommandeService;

class CommandeVentePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ventes.read');
    }

    public function view(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.read')
            && $this->sameOrganization($user, $commande);
    }

    public function create(User $user): bool
    {
        return $user->can('ventes.create');
    }

    /** Création d'une précommande, acompte initial compris (ADR 0019) — permission dédiée. */
    public function precommander(User $user): bool
    {
        return $user->can('ventes.precommander');
    }

    /** Lancer et valider la préparation d'une précommande (ADR 0019). */
    public function preparer(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.preparer') && $this->sameOrganization($user, $commande);
    }

    public function validerRetrait(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.valider_retrait') && $this->sameOrganization($user, $commande);
    }

    /**
     * Retrait ↔ livraison avant le chargement (décision D16). L'état est vérifié par
     * PrecommandeModeRemiseService (Gate::before du super admin).
     */
    public function changerModeRemise(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.changer_mode_remise') && $this->sameOrganization($user, $commande);
    }

    /**
     * Confirmer la livraison d'une précommande (décision D13) — même permission que la validation de
     * réception : ceux qui constatent réellement la livraison. L'état est vérifié par
     * PrecommandeService::confirmerLivraison() (Gate::before du super admin).
     */
    public function confirmerLivraison(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.valider_reception') && $this->sameOrganization($user, $commande);
    }

    /** Rembourser un client (trop-perçu d'une précommande) — sortie réelle de trésorerie. */
    public function rembourser(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.rembourser') && $this->sameOrganization($user, $commande);
    }

    /**
     * Annuler une précommande : procédure simple avant préparation, renforcée ensuite (décision D1).
     * L'état réel de la commande reste vérifié par PrecommandeService (Gate::before du super admin).
     */
    public function annulerPrecommande(User $user, CommandeVente $commande): bool
    {
        $permission = PrecommandeService::annulationRenforcee($commande)
            ? 'ventes.annuler_precommande_preparee'
            : 'ventes.annuler_precommande';

        return $user->can($permission) && $this->sameOrganization($user, $commande);
    }

    public function update(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.update')
            && $this->sameOrganization($user, $commande);
    }

    /**
     * Modifier le CONTENU de la commande (lignes, quantités...) — jamais après le démarrage du
     * chargement (règle actuelle : "modifiable uniquement en BROUILLON", cf.
     * StatutCommandeVente::isEditable()). Ability distincte de update() ci-dessus, qui reste
     * permission+organisation seule : relancerCommissions() (cf.
     * Ventes\RelancerCommissionsCommandeVenteController) s'exerce volontairement sur des commandes
     * déjà sorties de BROUILLON et continue donc de s'appuyer sur `update()` telle quelle
     * (`can_encaisser`, lui, vérifie sa propre permission `factures.encaisser` depuis le
     * 13/09/2026 — cf. Ventes\ShowCommandeVenteController). Avant cette
     * méthode, `isEditable()` n'était vérifié qu'à la main dans le contrôleur (abort_if séparé
     * + recalcul du flag `can_modifier` dupliqué à 2 endroits) — jamais dans la Policy
     * elle-même, donc absent de tout futur appelant qui autoriserait via `update()` seule.
     */
    public function modifierContenu(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.update')
            && $this->sameOrganization($user, $commande)
            && $commande->isEditable();
    }

    public function delete(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.delete')
            && $this->sameOrganization($user, $commande);
    }

    /** Confirmer (BROUILLON → A_CHARGER) */
    public function confirmer(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.update')
            && $this->sameOrganization($user, $commande)
            && $commande->isBrouillon();
    }

    /**
     * Démarrer le chargement (A_CHARGER → CHARGEMENT_EN_COURS).
     * Permission dédiée `ventes.demarrer_chargement`, indépendante de `ventes.update` depuis le
     * 13/09/2026 : décision produit — un livreur/agent "chargement" peut démarrer un chargement
     * sans pouvoir modifier le contenu de la commande ni valider les étapes suivantes. Avant
     * cette date, `ventes.update` seul suffisait pour les quatre transitions du workflow (cf.
     * migration backfill_ventes_workflow_permissions qui a préservé la capacité de tous les
     * rôles existants ayant déjà `ventes.update`).
     */
    public function demarrerChargement(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.demarrer_chargement')
            && $this->sameOrganization($user, $commande)
            && $commande->isACharger();
    }

    /**
     * Valider le chargement (CHARGEMENT_EN_COURS → LIVRAISON_EN_COURS).
     * Permission dédiée `ventes.valider_chargement`, indépendante de `ventes.update` — voir la
     * docblock de demarrerChargement() ci-dessus pour le contexte de cette séparation.
     */
    public function validerChargement(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.valider_chargement')
            && $this->sameOrganization($user, $commande)
            && $commande->isChargementEnCours();
    }

    /**
     * Valider la réception (LIVRAISON_EN_COURS → LIVREE) — réservée aux commandes nécessitant une
     * réception explicite (cf. CommandeVente::requiertReceptionExplicite() : distribution_client,
     * et depuis le 06/09/2026 Grossiste + Livraison, cf. docs/grossiste.md).
     * Permission dédiée `ventes.valider_reception` depuis le 13/09/2026 (auparavant `ventes.update`,
     * ce qui donnait à tout rôle "Commercial" ayant simplement le droit de modifier une vente la
     * capacité de valider sa réception client — voir la docblock de demarrerChargement() ci-dessus
     * pour le contexte complet de cette séparation en trois permissions indépendantes).
     */
    public function validerReception(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.valider_reception')
            && $this->sameOrganization($user, $commande)
            && $commande->isLivraisonEnCours()
            && $commande->requiertReceptionExplicite();
    }

    /**
     * Enregistrer un retour de livraison (marchandise revenue avec le livreur avant tout
     * encaissement, cf. CommandeVenteRetourService). Permission dédiée `ventes.enregistrer_retour`,
     * indépendante de `ventes.update` : un retour réduit la facture, réintègre le stock et réajuste
     * la commission — une action financière à réserver aux profils qui constatent réellement la
     * livraison. Les conditions métier (LIVRAISON_EN_COURS, rien d'encaissé, vente standard) sont
     * portées par CommandeVente::isRetournable(), source unique aussi relue par le service (le
     * Gate::before de super_admin contourne cette Policy, jamais le service).
     */
    public function enregistrerRetour(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.enregistrer_retour')
            && $this->sameOrganization($user, $commande)
            && $commande->isRetournable();
    }

    /**
     * Réceptionner à l'agence un retour de livraison déclaré (ADR 0082, RETREC-012) : permission
     * dédiée, indépendante de la déclaration. Le service revérifie la permission, le retour en
     * attente et la séparation des tâches (le Gate::before de super_admin contourne cette Policy).
     */
    public function receptionnerRetour(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.receptionner_retour')
            && $this->sameOrganization($user, $commande);
    }

    /**
     * Confirmer l'arrivée au site d'un surplus refusé par le client à la réception (ADR 0081, révision
     * du 20/12/2026) : simple trace, aucun mouvement de stock. Même permission qu'un retour de
     * livraison ; le service vérifie que le surplus appartient à la vente.
     */
    public function confirmerArriveeSurplus(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.enregistrer_retour')
            && $this->sameOrganization($user, $commande);
    }

    /** Avancer d'une étape — agrège les quatre transitions ci-dessus */
    public function avancerStatut(User $user, CommandeVente $commande): bool
    {
        if (! $this->sameOrganization($user, $commande)) {
            return false;
        }

        return match ($commande->statut) {
            default => $this->confirmer($user, $commande)
                       || $this->demarrerChargement($user, $commande)
                       || $this->validerChargement($user, $commande)
                       || $this->validerReception($user, $commande),
        };
    }

    /**
     * Annulation — admins uniquement, depuis BROUILLON ou A_CHARGER.
     */
    public function annuler(User $user, CommandeVente $commande): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin_entreprise'])
            && $this->sameOrganization($user, $commande)
            && $commande->statut->isAnnulable();
    }

    /**
     * Annulation exceptionnelle d'une commande saisie par erreur (cf. AnnulationExceptionnelleService)
     * — permission dédiée, accordée au seul super_admin par défaut. L'état de la commande n'est pas
     * vérifié ici : le Gate::before du super admin court-circuiterait ce contrôle, il est donc porté
     * par AnnulationExceptionnelleService::raisonStatutNonEligible(), appelé explicitement.
     */
    public function annulerExceptionnel(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.annuler_exceptionnel')
            && $this->sameOrganization($user, $commande);
    }

    /**
     * Régularisation d'une vente déjà encaissée (ADR 0043) — permission dédiée, super_admin par
     * défaut. L'état de la commande est vérifié par RegularisationVenteService::raisonNonEligible()
     * (Gate::before du super admin).
     */
    public function regulariserApresEncaissement(User $user, CommandeVente $commande): bool
    {
        return $user->can('ventes.regulariser_apres_encaissement')
            && $this->sameOrganization($user, $commande);
    }

    private function sameOrganization(User $user, CommandeVente $commande): bool
    {
        return $user->organization_id === $commande->organization_id;
    }
}
