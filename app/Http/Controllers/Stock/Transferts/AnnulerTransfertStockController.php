<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Services\Stock\TransfertStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AnnulerTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert, TransfertStockService $service): RedirectResponse
    {
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('annuler', $transfert);

        $data = $request->validate(
            ['motif' => ['required', 'string', 'max:500']],
            ['motif.required' => 'Le motif d’annulation est obligatoire.'],
        );
        // Seul un transfert validé a des quantités réservées : une demande annulée n'en libère aucune.
        $reservait = $transfert->estValide();
        $service->annuler($transfert, $request->user(), $data['motif']);

        return back()->with('success', $reservait ? 'Transfert annulé : les quantités réservées sont libérées.' : 'Transfert annulé.');
    }
}
