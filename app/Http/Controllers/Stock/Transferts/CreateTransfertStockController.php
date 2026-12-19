<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Support\Stock\Transferts\PresentationTransfertStock;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CreateTransfertStockController extends Controller
{
    public function __invoke(Request $request, PresentationTransfertStock $presentation): Response
    {
        $this->authorize('create', TransfertStock::class);

        return Inertia::render('Stock/Transferts/Form', [
            'transfert' => null,
            'options' => $presentation->optionsFormulaire($request->user()),
        ]);
    }
}
