<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use App\Support\Stock\Sorties\JournalConsultationSorties;
use App\Support\Stock\Sorties\OperationSortieStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RemettreSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, SortieStockService $service): RedirectResponse
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('remettre', $sortie);

        $data = $request->validate(
            ['date_remise' => ['required', 'date', 'before_or_equal:today']],
            [
                'date_remise.required' => 'La date de remise est obligatoire.',
                'date_remise.before_or_equal' => 'La date de remise ne peut pas être dans le futur.',
            ],
        );
        // Idempotence (ADR 0069) : un double envoi ou un rejeu rend la remise d'origine (ou son refus).
        $operation = OperationSortieStock::depuisRequete($request, [
            'type' => 'remise_sortie_stock', 'sortie_stock_id' => $sortie->id, 'date_remise' => $data['date_remise'],
        ]);
        $service->remettre($sortie, $request->user(), $data['date_remise'], $operation);

        return back()->with(JournalConsultationSorties::RETOUR_ACTION, true)->with('success', 'Sortie remise : le stock du site a été diminué.');
    }
}
