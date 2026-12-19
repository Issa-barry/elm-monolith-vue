<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Support\Stock\Sorties\PresentationSortieStock;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ShowSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, PresentationSortieStock $presentation): Response
    {
        // Aucun passe-droit de rôle hors de son organisation.
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('view', $sortie);

        return Inertia::render('Stock/Sorties/Show', [
            'sortie' => $presentation->fiche($sortie, $request->user()),
        ]);
    }
}
