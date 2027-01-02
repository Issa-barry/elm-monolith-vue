<?php

namespace App\Http\Controllers\Api\Backoffice\Logistique;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Logistique\TransfertResource;
use App\Models\EquipeLivraison;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\Logistique\CreationTransfertService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TransfertsController extends Controller
{
    public function __construct(private readonly CreationTransfertService $creation) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = TransfertLogistique::query()
            ->with([
                'siteSource:id,nom',
                'siteDestination:id,nom',
                'vehicule:id,nom_vehicule,immatriculation',
                'equipeLivraison:id,vehicule_id', 'equipeLivraison.vehicule:id,nom_vehicule',
                'lignes',
            ])
            ->where('organization_id', $user->organization_id)
            ->dansAgencesDe($user);

        if ($request->filled('statut')) {
            $query->where('statut', $request->query('statut'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(fn (Builder $q) => $q
                ->where('reference', 'like', "%{$search}%")
                ->orWhereHas('siteSource', fn ($q2) => $q2->where('nom', 'like', "%{$search}%"))
                ->orWhereHas('siteDestination', fn ($q2) => $q2->where('nom', 'like', "%{$search}%"))
            );
        }

        $transferts = $query->orderByDesc('updated_at')->get();

        return response()->json(TransfertResource::collection($transferts));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $orgId = $user->organization_id;

        $data = $request->validate([
            'site_source_id' => ['required', 'string', Rule::exists('sites', 'id')->where('organization_id', $orgId)],
            'site_destination_id' => ['required', 'string', Rule::exists('sites', 'id')->where('organization_id', $orgId), 'different:site_source_id'],
            'vehicule_id' => ['nullable', 'string', Rule::exists('vehicules', 'id')->where('organization_id', $orgId)->where('livraison_logistique', true)],
            'date_depart_prevue' => ['nullable', 'date'],
            'date_arrivee_prevue' => ['nullable', 'date', 'after_or_equal:date_depart_prevue'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.produit_id' => ['required', 'string', Rule::exists('produits', 'id')->where('organization_id', $orgId)],
            'lignes.*.variante_id' => ['nullable', 'string', Rule::exists('produit_variantes', 'id')->where('organization_id', $orgId)],
            'lignes.*.quantite_demandee' => ['required', 'integer', 'min:1'],
        ], [
            'vehicule_id.exists' => 'Seuls les véhicules autorisés pour la logistique peuvent réaliser un transfert.',
            'date_arrivee_prevue.after_or_equal' => 'La date d\'arrivée doit être postérieure ou égale à la date de départ.',
        ]);

        // Même règle que le back-office web : seul qui agit sur toutes les agences choisit librement le départ.
        if (! $user->agitSurToutesLesAgences() && ! $user->isAssignedToSite($data['site_source_id'])) {
            throw ValidationException::withMessages([
                'site_source_id' => 'Le site source doit être une de vos agences.',
            ]);
        }

        // Mêmes contrôles que le web (ADR 0084, section 8) ; l'équipe est celle du véhicule, sans
        // quoi son livreur ne voit pas le transfert dans son application.
        $transfert = $this->creation->creer($orgId, [
            ...$data,
            'equipe_livraison_id' => EquipeLivraison::idPourVehicule($data['vehicule_id'] ?? null),
        ]);

        $transfert->load([
            'siteSource:id,nom',
            'siteDestination:id,nom',
            'vehicule:id,nom_vehicule,immatriculation',
            'equipeLivraison:id,vehicule_id', 'equipeLivraison.vehicule:id,nom_vehicule',
            'lignes.variante:id,produit_id,sku',
            'lignes.variante.produit:id,nom',
        ]);

        return response()->json(new TransfertResource($transfert), 201);
    }

    public function show(TransfertLogistique $transfert): JsonResponse
    {
        $transfert->load([
            'siteSource:id,nom',
            'siteDestination:id,nom',
            'vehicule:id,nom_vehicule,immatriculation',
            'equipeLivraison:id,vehicule_id', 'equipeLivraison.vehicule:id,nom_vehicule',
            'lignes.variante:id,produit_id,sku',
            // image_url est un accesseur (dérivé de produit_medias, pas une colonne) : on charge
            // la relation medias plutôt que de la lister dans un select() limité aux colonnes.
            'lignes.variante.produit:id,nom',
            'lignes.variante.produit.medias',
            'commission.parts',
            'activites',
        ]);

        return response()->json((new TransfertResource($transfert))->avecEcarts());
    }
}
