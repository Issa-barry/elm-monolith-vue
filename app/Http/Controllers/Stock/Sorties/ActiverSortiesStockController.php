<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Services\Stock\ActivationSortiesStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Activation du circuit des sorties pour l'organisation de l'utilisateur (ADR 0079, STK-003) :
 * datée, attribuée, journalisée et définitive. Permission `sorties-stock.activer`.
 */
class ActiverSortiesStockController extends Controller
{
    public function __invoke(Request $request, ActivationSortiesStockService $activation): RedirectResponse
    {
        abort_unless($request->user()->can('sorties-stock.activer'), 403);

        $activation->activer($request->user()->organization, $request->user());

        return back()->with('success', 'Circuit des sorties de stock activé. Les sorties de pièces passent désormais par un bon de sortie validé.');
    }
}
