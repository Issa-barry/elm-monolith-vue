<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use App\Support\Stock\Sorties\JournalConsultationSorties;
use App\Support\Stock\Sorties\OperationSortieStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StoreSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStockService $service): RedirectResponse
    {
        $this->authorize('create', SortieStock::class);

        $data = $request->validate(SortieStockService::reglesSaisie(), SortieStockService::messagesSaisie());
        // Idempotence (ADR 0069) : un double envoi ou une nouvelle tentative rend le bon d'origine.
        $operation = OperationSortieStock::depuisRequete($request, ['type' => 'demande_sortie_stock'] + $data);
        $sortie = $service->creer($request->user(), $data, $operation);

        return redirect()->route('stock.sorties.show', $sortie)
            ->with(JournalConsultationSorties::RETOUR_ACTION, true)
            ->with('success', "Demande de sortie {$sortie->numero} enregistrée. Elle doit être validée avant la remise.");
    }
}
