<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use App\Support\Stock\Sorties\JournalConsultationSorties;
use App\Support\Stock\Sorties\OperationSortieStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Permission `sorties-stock.valider` (policy) ; règle de validation du rôle, séparation des tâches
 * et disponibilité contrôlées par le service, sous verrou (ADR 0079, P-DEF).
 */
class ValiderSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, SortieStockService $service): RedirectResponse
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('valider', $sortie);

        // Idempotence (ADR 0069) : un double envoi ou un rejeu rend la validation d'origine.
        $operation = OperationSortieStock::depuisRequete($request, ['type' => 'validation_sortie_stock', 'sortie_stock_id' => $sortie->id]);
        $service->valider($sortie, $request->user(), $operation);

        return back()->with(JournalConsultationSorties::RETOUR_ACTION, true)->with('success', 'Sortie validée : les quantités sont réservées au site jusqu’à la remise.');
    }
}
