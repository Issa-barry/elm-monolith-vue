<?php

namespace App\Http\Controllers;

use App\Enums\TypeVariablePaie;
use App\Models\PaieLigne;
use App\Models\PaieVariable;
use App\Services\Comptabilite\RetenueManuelleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Retenues saisies à la main : état et verrous contrôlés par RetenueManuelleService. */
class PaieVariableController extends Controller
{
    public function store(Request $request, PaieLigne $ligne, RetenueManuelleService $retenues): RedirectResponse
    {
        $this->authorize('update', $ligne->periode);

        $retenues->ajouter($ligne, $this->donnees($request), $request->user());

        return back()->with('success', 'Variable ajoutée.');
    }

    public function update(Request $request, PaieVariable $variable, RetenueManuelleService $retenues): RedirectResponse
    {
        $this->authorize('update', $variable->ligne->periode);

        $retenues->modifier($variable, $this->donnees($request), $request->user());

        return back()->with('success', 'Variable mise à jour.');
    }

    public function destroy(Request $request, PaieVariable $variable, RetenueManuelleService $retenues): RedirectResponse
    {
        $this->authorize('update', $variable->ligne->periode);

        $retenues->supprimer($variable, $request->user());

        return back()->with('success', 'Variable supprimée.');
    }

    /** @return array<string, mixed> */
    private function donnees(Request $request): array
    {
        return $request->validate([
            // Retenues seulement : les gains viennent de la transmission RH (ADR 0041).
            'type' => ['required', 'string', Rule::in(TypeVariablePaie::valeursRetenues())],
            'libelle' => ['required', 'string', 'max:150'],
            'montant' => ['required', 'numeric', 'min:0.01'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
    }
}
