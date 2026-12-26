<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use App\Support\Stock\Sorties\JournalConsultationSorties;
use App\Support\Stock\Sorties\OperationSortieStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StoreRetourSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, SortieStockService $service): RedirectResponse
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('retour', $sortie);

        $data = $request->validate(
            [
                'ligne_id' => ['required', 'string'],
                'quantite' => ['required', 'integer', 'min:1'],
                'date' => ['required', 'date', 'before_or_equal:today'],
                'motif' => ['required', 'string', 'max:500'],
            ],
            [
                'ligne_id.required' => 'Choisissez la ligne retournée.',
                'quantite.required' => 'La quantité retournée est obligatoire.',
                'quantite.min' => 'La quantité retournée doit être supérieure à 0.',
                'date.required' => 'La date du retour est obligatoire.',
                'date.before_or_equal' => 'La date du retour ne peut pas être dans le futur.',
                'motif.required' => 'Le motif du retour est obligatoire.',
            ],
        );
        // Idempotence (ADR 0069) : un double envoi rend le retour d'origine, sans second mouvement.
        $operation = OperationSortieStock::depuisRequete($request, [
            'type' => 'retour_sortie_stock',
            'sortie_stock_id' => $sortie->id,
            'ligne_id' => $data['ligne_id'],
            'quantite' => (int) $data['quantite'],
            'date' => $data['date'],
            'motif' => $data['motif'],
        ]);
        $service->retourner($sortie, $request->user(), $data['ligne_id'], (int) $data['quantite'], $data['date'], $data['motif'], $operation);

        return back()->with(JournalConsultationSorties::RETOUR_ACTION, true)->with('success', 'Retour enregistré : la quantité est revenue dans le stock du site.');
    }
}
