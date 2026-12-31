<?php

namespace App\Support\Stock\Sorties;

use App\Models\SortieStock;
use App\Models\User;
use App\Services\SiteScopeService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Périmètre de consultation des bons de sortie (ADR 0079, lot 3) : les sorties des agences visibles
 * par l'utilisateur, plus celles qu'il a demandées ou validées. Sans la permission de consulter
 * (permission de demander seule, 25/12/2026) : ses propres demandes, et rien d'autre. Partagé par la liste des sorties et
 * l'onglet « Pièces » de la fiche véhicule (STK-068), pour qu'aucun écran n'en montre davantage.
 */
class PerimetreConsultationSorties
{
    public function __construct(private readonly SiteScopeService $perimetre) {}

    /**
     * @param  Builder<SortieStock>  $query  requête sur `sorties_stock`
     */
    public function appliquer(Builder $query, User $user): Builder
    {
        if (! $user->can('sorties-stock.read')) {
            return $query->where('organization_id', $user->organization_id)->where('created_by', $user->id);
        }

        $consultables = $this->perimetre->accessibleSiteIds($user);

        return $query
            ->where('organization_id', $user->organization_id)
            ->when($consultables->isNotEmpty() || ! $user->voitToutesLesAgences(), fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereIn('site_id', $consultables->all() ?: [''])
                ->orWhere('created_by', $user->id)
                ->orWhere('validee_par', $user->id)));
    }
}
