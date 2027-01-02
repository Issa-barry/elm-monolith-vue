<?php

namespace App\Policies;

use App\Enums\StatutTransfert;
use App\Models\EcartRegularisation;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Support\Stock\Ecarts\DecisionRegularisation;

/**
 * Chaque étape d'un transfert a sa permission, sans permission implicite ni dispense de rôle
 * (ADR 0084, section 7) : `logistique.update` n'ouvre que la modification. Qui agit sur toutes les
 * agences (User::agitSurToutesLesAgences()) garde ce périmètre, mais a besoin de la permission.
 */
class TransfertLogistiquePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('logistique.read');
    }

    public function view(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.read')
            && $this->sameOrganization($user, $transfert);
    }

    public function create(User $user): bool
    {
        return $user->can('logistique.create');
    }

    public function update(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.update')
            && $this->sameOrganization($user, $transfert)
            && $transfert->isEditable()
            && $this->couvreSites($user, $transfert, ['source']);
    }

    /** Organiser le transport (TRL-007), au site de départ et jusqu'à l'expédition. */
    public function organiserTransport(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.update')
            && $this->sameOrganization($user, $transfert)
            && $transfert->isTransportModifiable()
            && $this->couvreSites($user, $transfert, ['source']);
    }

    public function delete(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.delete')
            && $this->sameOrganization($user, $transfert)
            && $transfert->isBrouillon();
    }

    /**
     * Avancer d'une étape : démarrer puis valider le chargement au site de départ, réceptionner au
     * site destinataire. « Réceptionné » → « Clôturé » n'est jamais manuel (TRL-026).
     */
    public function avancerStatut(User $user, TransfertLogistique $transfert): bool
    {
        return match ($transfert->statut) {
            StatutTransfert::BROUILLON, StatutTransfert::CHARGEMENT => $this->validerChargement($user, $transfert),
            StatutTransfert::TRANSIT => $this->validerReception($user, $transfert),
            default => false,
        };
    }

    /** Charger et expédier (TRL-019), au site de départ. Le livreur de l'équipe passe par son application. */
    public function validerChargement(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.valider_chargement')
            && $this->sameOrganization($user, $transfert)
            && $this->couvreSites($user, $transfert, ['source']);
    }

    /** Réceptionner (TRL-022), au site destinataire actuel. */
    public function validerReception(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.valider_reception')
            && $this->sameOrganization($user, $transfert)
            && $this->couvreSites($user, $transfert, ['destination']);
    }

    /** Annuler un transfert, au site de départ et seulement avant le départ (brouillon, chargement). */
    public function annuler(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.annuler')
            && $this->sameOrganization($user, $transfert)
            && $transfert->isAnnulable()
            && $this->couvreSites($user, $transfert, ['source']);
    }

    /**
     * Enregistrer le retour au site source de tout ou partie de la marchandise (ADR 0029, cf.
     * TransfertRetourService). Permission dédiée `logistique.enregistrer_retour` ; c'est le site
     * SOURCE qui constate le retour physique et dont le stock est réintégré — les administrateurs
     * ont autorité sur toute l'organisation, comme pour annuler(). Les conditions métier sont
     * portées par TransfertLogistique::isRetournable(), aussi relue par le service (le
     * Gate::before du super admin contourne cette Policy, jamais le service).
     */
    public function enregistrerRetour(User $user, TransfertLogistique $transfert): bool
    {
        if (! $user->can('logistique.enregistrer_retour')) {
            return false;
        }
        if (! $this->sameOrganization($user, $transfert)) {
            return false;
        }
        if (! $transfert->isRetournable()) {
            return false;
        }

        if ($user->agitSurToutesLesAgences()) {
            return true;
        }

        return $transfert->site_source_id !== null
            && $user->isAssignedToSite($transfert->site_source_id);
    }

    /**
     * Changer la destination d'un transfert parti (ADR 0077, cf. ChangementDestinationTransfertService).
     * Permission dédiée `logistique.changer_destination`, exigée de tous : aucun rôle n'en dispense
     * (seul le Gate::before du super admin passe). C'est le site SOURCE, qui organise le camion, qui
     * redirige ; administrateurs et superviseur agissent sur toutes les agences, comme pour le retour.
     * L'éligibilité est portée par TransfertLogistique::isRedirigeable(), relue par le service sous
     * verrou.
     */
    public function changerDestination(User $user, TransfertLogistique $transfert): bool
    {
        if (! $user->can('logistique.changer_destination')) {
            return false;
        }
        if (! $this->sameOrganization($user, $transfert)) {
            return false;
        }
        if (! $transfert->isRedirigeable()) {
            return false;
        }

        if ($user->agitSurToutesLesAgences()) {
            return true;
        }

        return $transfert->site_source_id !== null
            && $user->isAssignedToSite($transfert->site_source_id);
    }

    /**
     * Prendre une décision de régularisation d'un écart depuis la fiche (ADR 0081, REGUL-003,
     * REGUL-008). Chaque décision a sa permission, indépendante, sans dispense de rôle ; l'utilisateur
     * doit en plus couvrir chaque site dont le stock bouge (affecté au site, ou agissant sur toutes
     * les agences). L'état (accord de la réception, quantité en attente, stock) est relu par
     * RegularisationEcartsService sous verrou.
     */
    public function deciderRegularisation(User $user, TransfertLogistique $transfert, DecisionRegularisation $decision): bool
    {
        if (! $decision->estDeFiche() || ! $user->can($decision->permission())) {
            return false;
        }

        return $this->sameOrganization($user, $transfert)
            && $this->couvreSites($user, $transfert, array_keys($decision->mouvements()));
    }

    /**
     * Compenser une décision (REGUL-005) : `logistique.annuler_regularisation`, et les sites dont les
     * contre-mouvements touchent le stock (ceux de la décision ; le site source pour un retour).
     */
    public function compenserRegularisation(User $user, TransfertLogistique $transfert, EcartRegularisation $regularisation): bool
    {
        if (! $user->can(DecisionRegularisation::PERMISSION_ANNULER)) {
            return false;
        }

        return $this->sameOrganization($user, $transfert)
            && $regularisation->organization_id === $transfert->organization_id
            && $this->couvreSites($user, $transfert, array_keys($regularisation->decision->mouvements()));
    }

    /**
     * Confirmer l'arrivée au site source d'un surplus renvoyé (ADR 0081, révision du 20/12/2026) :
     * permission du retour, `logistique.enregistrer_retour`, et site source couvert. Sans mouvement de
     * stock ; l'état (retour en cours, non compensé) est relu par SurplusReceptionService sous verrou.
     */
    public function confirmerArriveeSurplus(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.enregistrer_retour')
            && $this->sameOrganization($user, $transfert)
            && $this->couvreSites($user, $transfert, ['source']);
    }

    public function validerReceptionAdmin(User $user, TransfertLogistique $transfert): bool
    {
        return $transfert->isReception()
            && $this->deciderReceptionAdmin($user, $transfert);
    }

    /**
     * Approuver, refuser ou renvoyer une réception, au site destinataire. Indépendant du statut :
     * l'API mobile répond sur le statut par son propre message (422), qu'un refus d'autorisation
     * masquerait.
     */
    public function deciderReceptionAdmin(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.approuver_reception')
            && $this->sameOrganization($user, $transfert)
            && $this->couvreSites($user, $transfert, ['destination']);
    }

    public function voirCommission(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.read')
            && $this->sameOrganization($user, $transfert);
    }

    public function verserCommission(User $user, TransfertLogistique $transfert): bool
    {
        return $user->can('logistique.commission.verser')
            && $this->sameOrganization($user, $transfert)
            && ($transfert->isReception() || $transfert->isCloture());
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function sameOrganization(User $user, TransfertLogistique $transfert): bool
    {
        return $user->organization_id === $transfert->organization_id;
    }

    /** @param  list<'source'|'destination'>  $cotes */
    private function couvreSites(User $user, TransfertLogistique $transfert, array $cotes): bool
    {
        if ($user->agitSurToutesLesAgences()) {
            return true;
        }

        foreach ($cotes as $cote) {
            $siteId = $cote === 'source' ? $transfert->site_source_id : $transfert->site_destination_id;
            if ($siteId === null || ! $user->isAssignedToSite($siteId)) {
                return false;
            }
        }

        return true;
    }
}
