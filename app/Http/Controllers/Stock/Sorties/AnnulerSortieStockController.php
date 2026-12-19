<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AnnulerSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, SortieStockService $service): RedirectResponse
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('annuler', $sortie);

        $data = $request->validate(
            ['motif' => ['required', 'string', 'max:500']],
            ['motif.required' => 'Le motif d’annulation est obligatoire.'],
        );
        $service->annuler($sortie, $request->user(), $data['motif']);

        return back()->with('success', 'Sortie annulée : les quantités réservées sont libérées.');
    }
}
