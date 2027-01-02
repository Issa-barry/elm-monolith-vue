<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use App\Support\Stock\Sorties\JournalConsultationSorties;
use App\Support\Stock\Sorties\OperationSortieStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AnnulerSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, SortieStockService $service): RedirectResponse
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('annuler', $sortie);

        $data = $request->validate(
            ['motif' => ['required', 'string', 'max:500']],
            ['motif.required' => 'Le motif d’annulation est obligatoire.'],
        );
        // Idempotence (ADR 0069) : un double envoi ou un rejeu rend l'annulation d'origine.
        $operation = OperationSortieStock::depuisRequete($request, [
            'type' => 'annulation_sortie_stock', 'sortie_stock_id' => $sortie->id, 'motif' => $data['motif'],
        ]);
        $sortie = $service->annuler($sortie, $request->user(), $data['motif'], $operation);

        // Seule une sortie validée a des quantités réservées. La date de validation reste après
        // l'annulation (et s'efface au retour à « Demandée ») : le message est juste aussi au rejeu.
        $message = $sortie->validee_at !== null ? 'Sortie annulée : les quantités réservées sont libérées.' : 'Sortie annulée.';

        return back()->with(JournalConsultationSorties::RETOUR_ACTION, true)->with('success', $message);
    }
}
