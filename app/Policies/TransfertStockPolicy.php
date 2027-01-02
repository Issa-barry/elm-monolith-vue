<?php

namespace App\Policies;

use App\Models\TransfertStock;
use App\Models\User;
use App\Support\Stock\Transferts\PerimetreConsultationTransferts;

/**
 * Permission + organisation. Consultation : un des deux sites du transfert visible par
 * l'utilisateur, ou transfert qu'il a demandé (PerimetreConsultationTransferts). Les actions exigent
 * leur permission ; le rattachement au site concerné (départ ou destinataire, STK-036) et l'étape
 * sont contrôlés par TransfertStockService, sous verrou.
 */
class TransfertStockPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('transferts-stock.read');
    }

    public function view(User $user, TransfertStock $transfert): bool
    {
        return $user->can('transferts-stock.read')
            && $transfert->organization_id === $user->organization_id
            && app(PerimetreConsultationTransferts::class)->couvre($transfert, $user);
    }

    public function create(User $user): bool
    {
        return $user->can('transferts-stock.create');
    }

    public function update(User $user, TransfertStock $transfert): bool
    {
        return $this->peut($user, $transfert, 'transferts-stock.update');
    }

    public function valider(User $user, TransfertStock $transfert): bool
    {
        return $this->peut($user, $transfert, 'transferts-stock.valider');
    }

    public function expedier(User $user, TransfertStock $transfert): bool
    {
        return $this->peut($user, $transfert, 'transferts-stock.expedier');
    }

    public function receptionner(User $user, TransfertStock $transfert): bool
    {
        return $this->peut($user, $transfert, 'transferts-stock.receptionner');
    }

    public function cloturer(User $user, TransfertStock $transfert): bool
    {
        return $this->peut($user, $transfert, 'transferts-stock.cloturer');
    }

    public function annuler(User $user, TransfertStock $transfert): bool
    {
        return $this->peut($user, $transfert, 'transferts-stock.annuler');
    }

    private function peut(User $user, TransfertStock $transfert, string $permission): bool
    {
        return $user->can($permission) && $transfert->organization_id === $user->organization_id;
    }
}
