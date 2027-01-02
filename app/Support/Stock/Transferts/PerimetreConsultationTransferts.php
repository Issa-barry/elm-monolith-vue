<?php

namespace App\Support\Stock\Transferts;

use App\Models\TransfertStock;
use App\Models\User;
use App\Services\SiteScopeService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Périmètre de consultation des transferts de stock (ADR 0079, lot 5) : ceux dont le site de départ
 * ou le site destinataire est visible par l'utilisateur, plus ceux qu'il a demandés. Partagé par la
 * liste et la fiche, pour qu'aucun écran n'en montre davantage.
 */
class PerimetreConsultationTransferts
{
    public function __construct(private readonly SiteScopeService $perimetre) {}

    /**
     * @param  Builder<TransfertStock>  $query
     * @return Builder<TransfertStock>
     */
    public function appliquer(Builder $query, User $user): Builder
    {
        $query->where('organization_id', $user->organization_id);
        if ($user->voitToutesLesAgences()) {
            return $query;
        }
        $sites = $this->perimetre->accessibleSiteIds($user)->all() ?: [''];

        return $query->where(fn (Builder $q) => $q
            ->whereIn('site_source_id', $sites)
            ->orWhereIn('site_destination_id', $sites)
            ->orWhere('created_by', $user->id));
    }

    public function couvre(TransfertStock $transfert, User $user): bool
    {
        if ($user->voitToutesLesAgences() || $transfert->created_by === $user->id) {
            return true;
        }
        $sites = $this->perimetre->accessibleSiteIds($user);

        return $sites->contains($transfert->site_source_id) || $sites->contains($transfert->site_destination_id);
    }
}
