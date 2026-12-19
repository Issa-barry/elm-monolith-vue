<?php

namespace App\Policies;

use App\Models\SortieStock;
use App\Models\User;
use App\Services\SiteScopeService;

/**
 * Permission + organisation + périmètre d'agences. Consultation : agences visibles par
 * l'utilisateur (SiteScopeService), plus les sorties qu'il a demandées ou validées. Écriture
 * (modifier, remettre, annuler, retourner) : agences auxquelles il est rattaché. La validation est
 * bornée par la règle de rôle du domaine `sorties_stock`, contrôlée par SortieStockService. Les
 * états, les plafonds et la séparation des tâches sont vérifiés par le service, sous verrou.
 */
class SortieStockPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('sorties-stock.read');
    }

    public function view(User $user, SortieStock $sortie): bool
    {
        if (! $user->can('sorties-stock.read') || $sortie->organization_id !== $user->organization_id) {
            return false;
        }
        if (in_array($user->id, [$sortie->created_by, $sortie->validee_par], true)) {
            return true;
        }
        $sites = app(SiteScopeService::class)->accessibleSiteIds($user);

        return $sites->isEmpty() ? $user->voitToutesLesAgences() : $sites->contains($sortie->site_id);
    }

    public function create(User $user): bool
    {
        return $user->can('sorties-stock.create');
    }

    public function update(User $user, SortieStock $sortie): bool
    {
        return $user->can('sorties-stock.update') && $this->peutAgir($user, $sortie);
    }

    public function valider(User $user, SortieStock $sortie): bool
    {
        return $user->can('sorties-stock.valider') && $sortie->organization_id === $user->organization_id;
    }

    public function remettre(User $user, SortieStock $sortie): bool
    {
        return $user->can('sorties-stock.remettre') && $this->peutAgir($user, $sortie);
    }

    public function annuler(User $user, SortieStock $sortie): bool
    {
        return $user->can('sorties-stock.annuler') && $this->peutAgir($user, $sortie);
    }

    public function retour(User $user, SortieStock $sortie): bool
    {
        return $user->can('sorties-stock.retour') && $this->peutAgir($user, $sortie);
    }

    private function peutAgir(User $user, SortieStock $sortie): bool
    {
        if ($sortie->organization_id !== $user->organization_id) {
            return false;
        }
        $sites = app(SiteScopeService::class)->assignedSiteIds($user);

        return $sites->isEmpty() ? $user->agitSurToutesLesAgences() : $sites->contains($sortie->site_id);
    }
}
