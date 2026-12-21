<?php

namespace App\Http\Controllers\Logistique;

use App\Http\Controllers\Controller;
use App\Models\TransfertLogistique;
use App\Services\Logistique\SurplusReceptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ConfirmerArriveeSurplusController extends Controller
{
    /**
     * Arrivée au site source d'un surplus de réception renvoyé (ADR 0081, révision du 20/12/2026) :
     * trace seulement, aucun mouvement de stock. Permission du retour et site source couvert.
     */
    public function __invoke(Request $request, TransfertLogistique $transfert_logistique, string $regularisation): RedirectResponse
    {
        $this->authorize('confirmerArriveeSurplus', $transfert_logistique);

        try {
            SurplusReceptionService::confirmerArrivee($transfert_logistique, $regularisation, $request->user()->id);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('success', 'Arrivée du surplus au site source confirmée.');
    }
}
