<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Support\Stock\Transferts\PresentationTransfertStock;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ShowTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert, PresentationTransfertStock $presentation): Response
    {
        // Aucun passe-droit de rôle hors de son organisation.
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('view', $transfert);

        return Inertia::render('Stock/Transferts/Show', [
            'transfert' => $presentation->fiche($transfert, $request->user()),
        ]);
    }
}
