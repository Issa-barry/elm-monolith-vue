<?php

namespace App\Http\Controllers\Divers;

use App\Http\Controllers\Controller;
use App\Models\TransfertLogistique;
use App\Services\Stock\TableauDeBordEcartsService;
use App\Support\Periodes\Periode;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tableau de bord des écarts de stock, Stat-Écarts (docs/tableau-de-bord-ecarts.md) : droit de
 * lecture des transferts (`logistique.read`), agences de l'utilisateur. Filtres : agence, article,
 * période ; la liste détaillée se filtre en plus par type d'écart et se pagine.
 */
class IndexDashboardEcartsController extends Controller
{
    public function __invoke(Request $request, TableauDeBordEcartsService $tableauDeBord): Response
    {
        $this->authorize('viewAny', TransfertLogistique::class);
        $user = $request->user();

        $periode = Periode::depuisRequeteValidee($request, 'ce_mois', TableauDeBordEcartsService::PERIODES);

        $agences = $tableauDeBord->agencesProposees($user);
        $valides = $request->validate(
            [
                'site_id' => ['nullable', 'string', Rule::in(array_column($agences, 'value'))],
                'article' => ['nullable', 'string', 'max:64'],
                'type' => ['nullable', 'string', Rule::in(TableauDeBordEcartsService::TYPES)],
                'page' => ['nullable', 'integer', 'min:1'],
            ],
            [
                'site_id.in' => 'Agence inconnue ou hors de votre périmètre.',
                'type.in' => 'Type d\'écart inconnu.',
            ],
        );

        $donnees = $tableauDeBord->calculer(
            $user,
            $periode,
            $agences,
            $valides['site_id'] ?? null,
            $valides['article'] ?? null,
            $valides['type'] ?? null,
            (int) ($valides['page'] ?? 1),
        );

        return Inertia::render('DashboardEcarts', $donnees);
    }
}
