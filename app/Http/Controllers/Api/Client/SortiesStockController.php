<?php

namespace App\Http\Controllers\Api\Client;

use App\Enums\DestinationSortie;
use App\Enums\StatutSortieStock;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Client\SortiesStockMineRequest;
use App\Http\Resources\Api\Client\SortieStockResource;
use App\Models\SortieStock;
use App\Models\User;
use App\Services\Client\ClientIdentityResolver;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Pièces remises vers les véhicules du propriétaire du compte (ADR 0079, STK-067) : les sorties
 * **remises** dont il est le propriétaire **figé à la remise**, jamais celles d'un véhicule qu'il a
 * acquis depuis (elles restent au propriétaire de l'époque, comme leur retenue, STK-063). Un compte
 * sans activité propriétaire reçoit une liste vide (ADR 0055).
 */
class SortiesStockController extends Controller
{
    public function __construct(private readonly ClientIdentityResolver $identityResolver) {}

    public function __invoke(SortiesStockMineRequest $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();
        $identity = $this->identityResolver->resolve($user);
        $filters = $request->filters();

        $sorties = SortieStock::query()
            ->where('organization_id', $identity->organizationId)
            ->where('proprietaire_id', $identity->proprietaire?->id)
            ->whereNotNull('proprietaire_id')
            ->where('statut', StatutSortieStock::REMISE->value)
            ->where('destination', DestinationSortie::VEHICULE->value)
            ->when($filters['vehicule_id'] !== null, fn ($q) => $q->where('vehicule_id', $filters['vehicule_id']))
            ->tap(fn ($q) => $request->periode()->appliquer($q, 'date_intervention', colonneDate: true))
            ->with(['lignes', 'retours:id,sortie_stock_id,montant', 'vehicule:id,nom_vehicule'])
            ->orderByDesc('date_intervention')
            ->orderByDesc('numero')
            ->paginate($request->perPage())
            ->withQueryString();

        return SortieStockResource::collection($sorties)->additional(['filters' => $filters]);
    }
}
