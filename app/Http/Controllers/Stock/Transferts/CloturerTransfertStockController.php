<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Services\Stock\TransfertStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CloturerTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert, TransfertStockService $service): RedirectResponse
    {
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('cloturer', $transfert);

        $data = $request->validate(
            ['motif' => ['required', 'string', 'max:500']],
            ['motif.required' => 'Le motif de la clôture est obligatoire.'],
        );
        $service->cloturerNonRecu($transfert, $request->user(), $data['motif']);

        return back()->with('success', 'Transfert clos comme non reçu : la quantité en transit est constatée en perte.');
    }
}
