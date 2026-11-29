<?php

namespace App\Policies;

use App\Enums\StatutDepense;
use App\Models\Depense;
use App\Models\User;
use App\Services\DroitCreationDepenseService;
use App\Support\Depenses\DepensePerimetre;

class DepensePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('depenses.read');
    }

    public function view(User $user, Depense $depense): bool
    {
        return $user->can('depenses.read')
            && app(DepensePerimetre::class)->peutVoir($user, $depense);
    }

    public function create(User $user): bool
    {
        return $user->can('depenses.create');
    }

    public function update(User $user, Depense $depense): bool
    {
        return $user->can('depenses.update')
            && app(DepensePerimetre::class)->peutVoir($user, $depense)
            && in_array($depense->statut, [StatutDepense::BROUILLON, StatutDepense::REJETE, StatutDepense::ANNULE]);
    }

    /** DEPVAL-002 : le plafond de montant est contrôlé par ValiderDepenseController. */
    public function valider(User $user, Depense $depense): bool
    {
        return $this->peutTraiterSoumission($user, $depense, 'depenses.valider');
    }

    /** DEPVAL-006 : le rejet ne dépend jamais du plafond. */
    public function rejeter(User $user, Depense $depense): bool
    {
        return $this->peutTraiterSoumission($user, $depense, 'depenses.rejeter');
    }

    /**
     * Aucun rôle ni aucune autre permission (`depenses.update` compris) ne remplace la permission
     * demandée ; Super Admin passe par le Gate::before global (DEPVAL-001).
     */
    private function peutTraiterSoumission(User $user, Depense $depense, string $permission): bool
    {
        if ($user->organization_id !== $depense->organization_id) {
            return false;
        }

        if (! $user->can($permission)) {
            return false;
        }

        $service = app(DroitCreationDepenseService::class);
        $droit = $service->droitValidationPour($user, $user->organization_id);

        return $service->peutValiderSurSite($user, $droit, $depense->site_id);
    }

    public function delete(User $user, Depense $depense): bool
    {
        return $user->can('depenses.delete')
            && app(DepensePerimetre::class)->peutVoir($user, $depense)
            && $depense->statut === StatutDepense::BROUILLON;
    }
}
