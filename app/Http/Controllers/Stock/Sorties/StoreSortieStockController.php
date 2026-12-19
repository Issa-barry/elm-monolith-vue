<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StoreSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStockService $service): RedirectResponse
    {
        $this->authorize('create', SortieStock::class);

        $data = $request->validate(SortieStockService::reglesSaisie(), SortieStockService::messagesSaisie());
        $sortie = $service->creer($request->user(), $data);

        return redirect()->route('stock.sorties.show', $sortie)
            ->with('success', "Demande de sortie {$sortie->numero} enregistrée. Elle doit être validée avant la remise.");
    }
}
