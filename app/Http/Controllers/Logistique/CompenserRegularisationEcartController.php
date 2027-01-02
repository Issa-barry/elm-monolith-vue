<?php

namespace App\Http\Controllers\Logistique;

use App\Http\Controllers\Controller;
use App\Models\EcartRegularisation;
use App\Models\TransfertLogistique;
use App\Services\Stock\RegularisationEcartsService;
use App\Support\Stock\Ecarts\OperationRegularisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CompenserRegularisationEcartController extends Controller
{
    /**
     * Compensation d'une décision de régularisation (ADR 0081, REGUL-005) : contre-mouvements et
     * décision d'annulation au journal, motif obligatoire ; la part redevient en attente et un
     * transfert clôturé revient à « Réceptionné » (ADR 0084, TRL-030 à TRL-039).
     */
    public function __invoke(Request $request, TransfertLogistique $transfert_logistique, string $regularisation): RedirectResponse
    {
        $data = $request->validate([
            'motif' => ['required', 'string', 'max:500'],
        ], [
            'motif.required' => 'Le motif de la compensation est obligatoire.',
            'motif.max' => 'Le motif ne dépasse pas 500 caractères.',
        ]);

        $decision = EcartRegularisation::query()
            ->where('organization_id', $transfert_logistique->organization_id)
            ->findOrFail($regularisation);

        $this->authorize('compenserRegularisation', [$transfert_logistique, $decision]);

        try {
            RegularisationEcartsService::compenser(
                $transfert_logistique,
                $decision->id,
                $data['motif'],
                $request->user()->id,
                OperationRegularisation::depuisRequete($request, ['regularisation' => $decision->id, 'motif' => $data['motif']]),
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('success', 'Régularisation compensée : l\'écart est de nouveau à régulariser.');
    }
}
