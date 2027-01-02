<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Services\Stock\TransfertStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Permission `transferts-stock.valider` (policy) ; site de départ et disponible contrôlés par le service, sous verrou. */
class ValiderTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert, TransfertStockService $service): RedirectResponse
    {
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('valider', $transfert);

        $service->valider($transfert, $request->user());

        return back()->with('success', 'Transfert validé : les quantités sont réservées au site de départ jusqu’à l’expédition.');
    }
}
