<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class UpdateSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, SortieStockService $service): RedirectResponse
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('update', $sortie);

        $data = $request->validate(SortieStockService::reglesSaisie(), SortieStockService::messagesSaisie());
        $service->modifier($sortie, $request->user(), $data);

        return redirect()->route('stock.sorties.show', $sortie)->with('success', 'Demande de sortie modifiée.');
    }
}
