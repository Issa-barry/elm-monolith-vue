<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Services\Stock\TransfertStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ExpedierTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert, TransfertStockService $service): RedirectResponse
    {
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('expedier', $transfert);

        $data = $request->validate(
            [
                'date_expedition' => ['required', 'date', 'before_or_equal:today'],
                'quantites' => ['required', 'array'],
                'motif_reliquat' => ['nullable', 'string', 'max:500'],
            ],
            [
                'date_expedition.required' => 'La date d’expédition est obligatoire.',
                'date_expedition.before_or_equal' => 'La date d’expédition ne peut pas être dans le futur.',
                'quantites.required' => 'Saisissez les quantités expédiées.',
            ],
        );
        $service->expedier($transfert, $request->user(), $data['quantites'], $data['date_expedition'], $data['motif_reliquat'] ?? null);

        return back()->with('success', 'Transfert expédié : les quantités ont quitté le site de départ et sont en transit.');
    }
}
