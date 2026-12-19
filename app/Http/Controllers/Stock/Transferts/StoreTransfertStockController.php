<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Services\Stock\TransfertStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StoreTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStockService $service): RedirectResponse
    {
        $this->authorize('create', TransfertStock::class);

        $data = $request->validate(TransfertStockService::reglesSaisie(), TransfertStockService::messagesSaisie());
        $transfert = $service->creer($request->user(), $data);

        return redirect()->route('stock.transferts.show', $transfert)
            ->with('success', "Demande de transfert {$transfert->numero} enregistrée. Elle doit être validée avant l’expédition.");
    }
}
