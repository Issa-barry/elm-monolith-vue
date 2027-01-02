<?php

namespace App\Http\Controllers\Settings\SortiesStock;

use App\Http\Controllers\Controller;
use App\Support\Stock\Sorties\ReglesValidationSorties;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class UpdateSortiesStockParametrageController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('parametres.update'), 403);

        ReglesValidationSorties::enregistrer($request->user()->organization_id, $request->only('regles'));

        return back()->with('success', 'Règles de validation des sorties de stock enregistrées.');
    }
}
