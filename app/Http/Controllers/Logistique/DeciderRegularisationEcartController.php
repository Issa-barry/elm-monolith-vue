<?php

namespace App\Http\Controllers\Logistique;

use App\Http\Controllers\Controller;
use App\Models\TransfertLogistique;
use App\Services\Stock\RegularisationEcartsService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DeciderRegularisationEcartController extends Controller
{
    /**
     * Décision de régularisation d'un écart depuis la fiche du transfert (ADR 0081, REGUL-003) :
     * permission de la décision et sites couverts par la policy, état relu sous verrou par le service.
     */
    public function __invoke(Request $request, TransfertLogistique $transfert_logistique, string $part): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(array_map(fn (DecisionRegularisation $d) => $d->value, DecisionRegularisation::deFiche()))],
            'quantite' => ['required', 'integer', 'min:1'],
            'commentaire' => ['nullable', 'string', 'max:500'],
            'en_attente' => ['nullable', 'integer', 'min:0'],
        ], [
            'decision.required' => 'Choisissez une décision.',
            'decision.in' => 'Décision invalide.',
            'quantite.required' => 'La quantité est obligatoire.',
            'quantite.integer' => 'La quantité doit être un nombre entier.',
            'quantite.min' => 'La quantité régularisée doit être d\'au moins 1.',
            'commentaire.max' => 'Le commentaire ne dépasse pas 500 caractères.',
        ]);

        $decision = DecisionRegularisation::from($data['decision']);
        $this->authorize('deciderRegularisation', [$transfert_logistique, $decision]);

        try {
            RegularisationEcartsService::decider(
                $transfert_logistique,
                $part,
                $decision,
                (int) $data['quantite'],
                $data['commentaire'] ?? null,
                isset($data['en_attente']) ? (int) $data['en_attente'] : null,
                $request->user()->id,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('success', "Décision enregistrée : {$decision->label()}.");
    }
}
