<?php

namespace App\Http\Controllers\Settings\Depenses;

use App\Http\Controllers\Controller;
use App\Models\Parametre;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Fréquence des pleins (DEPCARB-009) : contrôle actif ou non, et nombre de commandes qu'un véhicule
 * doit faire entre deux dépenses de carburant. Réglage de l'organisation courante uniquement.
 */
class UpdateFrequenceCarburantParametrageController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('parametres.update'), 403);

        $validated = $request->validate([
            'actif' => ['required', 'boolean'],
            'commandes_entre_pleins' => ['required', 'integer', 'min:1', 'max:'.Parametre::COMMANDES_ENTRE_PLEINS_MAX],
        ], [
            'commandes_entre_pleins.min' => 'Il faut au moins 1 commande entre deux pleins.',
            'commandes_entre_pleins.max' => 'Le nombre de commandes entre deux pleins ne peut pas dépasser '.Parametre::COMMANDES_ENTRE_PLEINS_MAX.'.',
        ]);

        Parametre::setDepensesFrequenceCarburant(
            $request->user()->organization_id,
            (bool) $validated['actif'],
            (int) $validated['commandes_entre_pleins'],
        );

        return back()->with('success', 'Fréquence des pleins mise à jour.');
    }
}
