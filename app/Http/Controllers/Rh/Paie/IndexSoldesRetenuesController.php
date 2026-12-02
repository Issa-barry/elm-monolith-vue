<?php

namespace App\Http\Controllers\Rh\Paie;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\User;
use App\Services\Comptabilite\ReportRetenuesService;
use App\Services\Comptabilite\SoldesRetenuesService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** RH → Soldes de retenues (ADR 0075, docs/paie.md PAIE-010) : consultation seule. */
class IndexSoldesRetenuesController extends Controller
{
    public function __invoke(Request $request, SoldesRetenuesService $soldes): Response
    {
        $user = $request->user();
        abort_unless($user->can('rh-soldes-paie.read'), 403);

        $filtres = [
            'recherche' => trim((string) $request->input('recherche', '')),
            'situation' => (string) $request->input('situation', ''),
        ];
        if (! array_key_exists($filtres['situation'], SoldesRetenuesService::SITUATIONS)) {
            $filtres['situation'] = '';
        }
        // Filtre Agence libre seulement avec la vision de toutes les agences (sinon : ses agences).
        $siteIds = $user->voitToutesLesAgences()
            ? array_values(array_filter((array) $request->input('site_ids', []), 'is_string'))
            : [];

        return Inertia::render('Paie/SoldesRetenues', [
            'soldes' => $soldes->soldes($user, $filtres, $siteIds),
            'excedents' => $soldes->excedents($user, $filtres, $siteIds),
            'filters' => [...$filtres, 'site_ids' => $siteIds],
            'sites' => $this->sites($user),
            'situations' => SoldesRetenuesService::optionsSituation(),
            'report_actif' => ReportRetenuesService::actif(),
        ]);
    }

    /** @return list<array{id: string, nom: string}> */
    private function sites(User $user): array
    {
        $sites = $user->voitToutesLesAgences()
            ? Site::where('organization_id', $user->organization_id)->orderBy('nom')->get(['id', 'nom'])
            : $user->sites()->orderBy('sites.nom')->get(['sites.id', 'sites.nom']);

        return $sites->map(fn (Site $s) => ['id' => $s->id, 'nom' => $s->nom])->values()->all();
    }
}
