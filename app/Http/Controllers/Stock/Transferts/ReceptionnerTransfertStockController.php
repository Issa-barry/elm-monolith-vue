<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Services\Stock\TransfertStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Permission `transferts-stock.receptionner` (policy) ; rattachement au site destinataire contrôlé par le service (STK-036). */
class ReceptionnerTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert, TransfertStockService $service): RedirectResponse
    {
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('receptionner', $transfert);

        $data = $request->validate(
            [
                'date_reception' => ['required', 'date', 'before_or_equal:today'],
                'quantites' => ['required', 'array'],
                'motifs' => ['nullable', 'array'],
                'motifs.*' => ['nullable', 'string', 'max:500'],
            ],
            [
                'date_reception.required' => 'La date de réception est obligatoire.',
                'date_reception.before_or_equal' => 'La date de réception ne peut pas être dans le futur.',
                'quantites.required' => 'Saisissez les quantités reçues.',
            ],
        );
        $service->receptionner($transfert, $request->user(), $data['quantites'], $data['motifs'] ?? [], $data['date_reception']);

        return back()->with('success', 'Transfert réceptionné : les quantités reçues sont entrées au site destinataire.');
    }
}
