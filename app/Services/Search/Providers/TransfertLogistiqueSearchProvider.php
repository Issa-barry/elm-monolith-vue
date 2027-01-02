<?php

namespace App\Services\Search\Providers;

use App\Features\ModuleFeature;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\ModuleService;
use App\Services\Search\Concerns\EscapesSearchTerm;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResultItem;
use Illuminate\Support\Collection;

class TransfertLogistiqueSearchProvider implements SearchProvider
{
    use EscapesSearchTerm;

    public function key(): string
    {
        return 'transferts';
    }

    public function label(): string
    {
        return 'Transferts';
    }

    /** Mêmes conditions que la fiche : permission logistique et module actif. */
    public function authorize(User $user): bool
    {
        return $user->can('logistique.read')
            && $user->organization !== null
            && ModuleService::isActive(ModuleFeature::LOGISTIQUE, $user->organization);
    }

    public function search(string $query, User $user, int $limit): Collection
    {
        $like = $this->likeTerm($query);

        return TransfertLogistique::query()
            ->with(['siteSource:id,nom', 'siteDestination:id,nom'])
            ->where('organization_id', $user->organization_id)
            ->dansAgencesDe($user)
            ->where(fn ($q) => $q
                ->where('reference', 'like', $like)
                ->orWhereHas('vehicule', fn ($v) => $v->where('nom_vehicule', 'like', $like)))
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get(['id', 'reference', 'site_source_id', 'site_destination_id', 'created_at'])
            ->map(fn (TransfertLogistique $t) => new SearchResultItem(
                id: $t->id,
                title: $t->reference,
                subtitle: collect([$t->siteSource?->nom, $t->siteDestination?->nom])->filter()->implode(' → ') ?: null,
            ))
            ->toBase();
    }
}
