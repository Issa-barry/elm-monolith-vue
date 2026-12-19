<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Support\Stock\Sorties\PresentationSortieStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EditSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, PresentationSortieStock $presentation): Response|RedirectResponse
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('update', $sortie);

        if (! $sortie->estDemandee()) {
            return redirect()->route('stock.sorties.show', $sortie)
                ->with('error', 'Seule une demande non validée peut être modifiée.');
        }

        return Inertia::render('Stock/Sorties/Form', [
            'sortie' => $presentation->valeursFormulaire($sortie),
            'options' => $presentation->optionsFormulaire($request->user()),
        ]);
    }
}
