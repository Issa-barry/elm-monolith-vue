<?php

namespace App\Http\Controllers\Settings\SortiesStock;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Support\Stock\Sorties\ReglesValidationSorties;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Paramètres → Sorties de stock : règles de validation par rôle (agences couvertes, plafond). */
class EditSortiesStockParametrageController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless($request->user()->can('parametres.update'), 403);
        $orgId = $request->user()->organization_id;

        return Inertia::render('settings/SortiesStockParametrage', [
            'regles' => ReglesValidationSorties::parRole($orgId),
            'sites' => Site::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom']),
        ]);
    }
}
