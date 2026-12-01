<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Enums\StatutContrat;
use App\Enums\TypeContrat;
use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Support\Rh\ContratListing;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IndexContratController extends Controller
{
    public function __invoke(Request $request, ContratListing $listing): Response
    {
        $this->authorize('viewAny', Contrat::class);

        $user = auth()->user();
        $filters = $request->only(['statut_contrat', 'type_contrat']);
        // Filtre Agence : seulement pour qui voit toutes les agences ; sinon le périmètre suffit.
        $filtreSiteIds = $user->voitToutesLesAgences()
            ? array_values(array_filter((array) $request->input('site_ids', [])))
            : [];

        $contrats = $listing->query($user, $filters, $filtreSiteIds)->orderByDesc('date_debut')->get();

        return Inertia::render('Contrats/Index', [
            'contrats' => $listing->lignes($user, $contrats),
            'filters' => [...$filters, 'site_ids' => $filtreSiteIds],
            'sites' => $listing->sites($user),
            'type_contrat_options' => TypeContrat::options(),
            'statut_contrat_options' => StatutContrat::options(),
        ]);
    }
}
