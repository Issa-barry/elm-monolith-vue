<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Services\Stock\TransfertStockService;
use App\Support\Stock\Transferts\PresentationTransfertStock;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Création fermée (ADR 0084, lot 0) : refus pour tous, que le super administrateur ne contourne pas. */
class CreateTransfertStockController extends Controller
{
    public function __invoke(Request $request, PresentationTransfertStock $presentation): Response
    {
        $this->authorize('create', TransfertStock::class);
        abort_unless(TransfertStockService::creationOuverte(), 403, TransfertStockService::MESSAGE_CREATION_FERMEE);

        return Inertia::render('Stock/Transferts/Form', [
            'transfert' => null,
            'options' => $presentation->optionsFormulaire($request->user()),
        ]);
    }
}
