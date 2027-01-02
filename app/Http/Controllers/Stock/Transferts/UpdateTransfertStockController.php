<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Services\Stock\TransfertStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class UpdateTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert, TransfertStockService $service): RedirectResponse
    {
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('update', $transfert);

        $data = $request->validate(TransfertStockService::reglesSaisie(), TransfertStockService::messagesSaisie());
        $service->modifier($transfert, $request->user(), $data);

        return redirect()->route('stock.transferts.show', $transfert)->with('success', 'Demande de transfert modifiée.');
    }
}
