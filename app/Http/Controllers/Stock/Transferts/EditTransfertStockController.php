<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Support\Stock\Transferts\PresentationTransfertStock;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EditTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert, PresentationTransfertStock $presentation): Response
    {
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('update', $transfert);
        abort_unless($transfert->estDemande(), 404);

        return Inertia::render('Stock/Transferts/Form', [
            'transfert' => $presentation->valeursFormulaire($transfert),
            'options' => $presentation->optionsFormulaire($request->user()),
        ]);
    }
}
