<?php

namespace App\Http\Controllers\Ventes;

use App\Http\Controllers\Controller;
use App\Models\CommandeVente;
use App\Services\Ventes\SurplusVenteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ConfirmerArriveeSurplusVenteController extends Controller
{
    /**
     * Arrivée au site d'un surplus refusé par le client à la réception (ADR 0081, révision du
     * 20/12/2026) : trace seulement, aucun mouvement de stock. Lève le blocage de l'encaissement
     * quand c'était le dernier surplus à régulariser.
     */
    public function __invoke(Request $request, CommandeVente $commande_vente, string $regularisation): RedirectResponse
    {
        $this->authorize('confirmerArriveeSurplus', $commande_vente);

        try {
            SurplusVenteService::confirmerArrivee($commande_vente, $regularisation, $request->user()->id);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Arrivée du surplus refusé confirmée.');
    }
}
