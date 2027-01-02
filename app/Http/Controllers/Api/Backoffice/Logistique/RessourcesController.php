<?php

namespace App\Http\Controllers\Api\Backoffice\Logistique;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\Vehicules\BlocageChargementVehiculeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RessourcesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $userSite = $user->sites()->wherePivot('is_default', true)->first()
            ?? $user->sites()->first();

        $sites = Site::query()
            ->where('organization_id', $user->organization_id)
            ->orderBy('nom')
            ->get();

        // Ressource "logistique" : uniquement les véhicules autorisés pour ce workflow (cf.
        // Vehicule::scopeLivraisonLogistique(), même filtre que TransfertLogistiqueController)
        // — un véhicule vente-only (ou sans aucun usage, cf. import flotte) n'a pas sa place
        // dans ce sélecteur mobile. Sans équipe, il serait refusé (ADR 0084, TRL-008).
        $vehicules = Vehicule::query()
            ->where('organization_id', $user->organization_id)
            ->where('is_active', true)
            ->livraisonLogistique()
            ->whereHas('equipe')
            ->orderBy('nom_vehicule')
            ->get(['id', 'nom_vehicule', 'immatriculation']);

        // Véhicule bloqué (surplus non régularisé, ADR 0081 ECLOG-014 ; retour non réceptionné,
        // ADR 0082) : il reste proposé, avec la raison. Le champ garde son nom `blocage_surplus`
        // pour les applications publiées.
        $blocages = BlocageChargementVehiculeService::messagesParVehicule($user->organization_id, $vehicules->pluck('id'));

        return response()->json([
            'user_site' => $userSite ? [
                'id' => $userSite->id,
                'nom' => $userSite->nom,
                'code' => $userSite->code ?? '',
                'type' => $userSite->type?->value ?? '',
            ] : null,
            'sites' => $sites->map(fn ($s) => [
                'id' => $s->id,
                'nom' => $s->nom,
                'code' => $s->code ?? '',
                'type' => $s->type?->value ?? '',
            ])->values(),
            'vehicules' => $vehicules->map(fn (Vehicule $v) => [
                'id' => $v->id,
                'nom_vehicule' => $v->nom_vehicule,
                'immatriculation' => $v->immatriculation,
                'blocage_surplus' => $blocages->get($v->id),
            ])->values(),
        ]);
    }
}
