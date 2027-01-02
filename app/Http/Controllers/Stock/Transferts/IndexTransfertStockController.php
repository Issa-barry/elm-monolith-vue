<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Enums\StatutTransfertStock;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\TransfertStock;
use App\Services\SiteScopeService;
use App\Support\Periodes\Periode;
use App\Support\Stock\Transferts\PerimetreConsultationTransferts;
use App\Support\Stock\Transferts\PresentationTransfertStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Liste des transferts de stock (ADR 0079, lot 5). Consultation : transferts dont un des deux sites
 * est visible par l'utilisateur, plus ceux qu'il a demandés. Le filtre Agence retient les transferts
 * qui partent du site ou y arrivent. Période sur la date de la demande.
 */
class IndexTransfertStockController extends Controller
{
    public function __invoke(Request $request, SiteScopeService $perimetre, PerimetreConsultationTransferts $consultation, PresentationTransfertStock $presentation): Response
    {
        $this->authorize('viewAny', TransfertStock::class);

        $request->validate([
            'recherche' => ['nullable', 'string', 'max:255'],
            'statut' => ['nullable', 'string'],
            'site_ids' => ['nullable', 'array'],
            'site_ids.*' => ['string'],
        ]);
        $periode = Periode::depuisRequeteValidee($request);

        $user = $request->user();
        $filters = $request->only(['statut', 'recherche']);
        $siteIds = array_values(array_filter((array) $request->input('site_ids', [])));

        $query = $consultation->appliquer(TransfertStock::query(), $user)
            ->when($siteIds !== [], fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereIn('site_source_id', $siteIds)
                ->orWhereIn('site_destination_id', $siteIds)))
            ->when($filters['statut'] ?? null, fn (Builder $q, string $statut) => $q->where('statut', $statut))
            ->with(['siteSource:id,nom', 'siteDestination:id,nom', 'demandeur.personne'])
            ->withSum('lignes', 'qte_demandee');

        $recherche = trim((string) ($filters['recherche'] ?? ''));
        if ($recherche !== '') {
            $like = '%'.$recherche.'%';
            // Regroupée : la recherche ne doit jamais élargir le périmètre.
            $query->where(fn (Builder $q) => $q
                ->where('numero', 'like', $like)
                ->orWhereHas('lignes', fn (Builder $q) => $q->where('libelle_snapshot', 'like', $like)));
        }

        $periode->appliquer($query, 'created_at');

        $paginator = $query->orderByDesc('created_at')->paginate(30)->withQueryString();

        $consultables = $perimetre->accessibleSiteIds($user);
        $sites = Site::where('organization_id', $user->organization_id)
            ->when(! $user->voitToutesLesAgences(), fn ($q) => $q->whereIn('id', $consultables->all() ?: ['']))
            ->orderBy('nom')
            ->get(['id', 'nom']);

        return Inertia::render('Stock/Transferts/Index', [
            'transferts' => [
                'data' => collect($paginator->items())->map(fn (TransfertStock $t) => $presentation->ligneListe($t))->values(),
                'total' => $paginator->total(),
                'par_page' => $paginator->perPage(),
                'page' => $paginator->currentPage(),
            ],
            'filters' => array_merge($filters, ['site_ids' => $siteIds], $periode->valeursFiltre()),
            'statuts' => StatutTransfertStock::options(),
            'sites' => $sites->map(fn (Site $s) => ['id' => $s->id, 'nom' => $s->nom])->values(),
        ]);
    }
}
