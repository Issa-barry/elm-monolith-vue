<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Enums\DestinationSortie;
use App\Enums\StatutSortieStock;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SortieStock;
use App\Services\SiteScopeService;
use App\Services\Stock\ActivationSortiesStockService;
use App\Support\Periodes\Periode;
use App\Support\Stock\Sorties\PerimetreConsultationSorties;
use App\Support\Stock\Sorties\PresentationSortieStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Liste des bons de sortie (ADR 0079, lot 3). Consultation : agences visibles par l'utilisateur,
 * plus les sorties qu'il a demandées ou validées. Période sur la date d'intervention.
 */
class IndexSortieStockController extends Controller
{
    public function __invoke(Request $request, SiteScopeService $perimetre, PerimetreConsultationSorties $consultation, PresentationSortieStock $presentation): Response
    {
        $this->authorize('viewList', SortieStock::class);

        $request->validate([
            'recherche' => ['nullable', 'string', 'max:255'],
            'statut' => ['nullable', 'string'],
            'destination' => ['nullable', 'string'],
        ]);
        $periode = Periode::depuisRequeteValidee($request);

        $user = $request->user();
        $orgId = $user->organization_id;
        $filters = $request->only(['statut', 'destination', 'recherche']);
        $siteIds = array_values(array_filter((array) $request->input('site_ids', [])));
        $consultables = $perimetre->accessibleSiteIds($user);

        $query = $consultation->appliquer(SortieStock::query(), $user)
            ->when($siteIds !== [], fn (Builder $q) => $q->whereIn('site_id', $siteIds))
            ->when($filters['statut'] ?? null, fn (Builder $q, string $statut) => $q->where('statut', $statut))
            ->when($filters['destination'] ?? null, fn (Builder $q, string $destination) => $q->where('destination', $destination))
            ->with([
                'site:id,nom', 'vehicule.proprietaire', 'siteBeneficiaire:id,nom', 'demandeur.personne', 'validateur.personne',
                'lignes.variante.produit', 'lignes.variante.valeurs.option',
            ]);

        $recherche = trim((string) ($filters['recherche'] ?? ''));
        if ($recherche !== '') {
            $like = '%'.$recherche.'%';
            // Regroupée : la recherche ne doit jamais élargir le périmètre.
            $query->where(fn (Builder $q) => $q
                ->where('numero', 'like', $like)
                ->orWhere('vehicule_immatriculation', 'like', $like)
                ->orWhere('proprietaire_nom', 'like', $like)
                ->orWhere('site_beneficiaire_nom', 'like', $like)
                ->orWhereHas('vehicule', fn (Builder $q) => $q->where('immatriculation', 'like', $like)->orWhere('nom_vehicule', 'like', $like))
                ->orWhereHas('lignes', fn (Builder $q) => $q->where('libelle_snapshot', 'like', $like)->orWhere('numero_serie', 'like', $like)
                    ->orWhereHas('variante.produit', fn (Builder $q) => $q->where('nom', 'like', $like))));
        }

        $periode->appliquer($query, 'date_intervention', colonneDate: true);

        $paginator = $query->orderByDesc('date_intervention')->orderByDesc('created_at')->paginate(30)->withQueryString();

        $sites = Site::where('organization_id', $orgId)
            ->when($consultables->isNotEmpty() || ! $user->voitToutesLesAgences(), fn ($q) => $q->whereIn('id', $consultables->all() ?: ['']))
            ->orderBy('nom')
            ->get(['id', 'nom']);

        return Inertia::render('Stock/Sorties/Index', [
            'sorties' => [
                'data' => collect($paginator->items())->map(fn (SortieStock $s) => $presentation->ligneListeAvecActions($s, $user))->values(),
                'total' => $paginator->total(),
                'par_page' => $paginator->perPage(),
                'page' => $paginator->currentPage(),
            ],
            'circuit_actif' => ActivationSortiesStockService::estActive($orgId),
            'filters' => array_merge($filters, ['site_ids' => $siteIds], $periode->valeursFiltre()),
            'statuts' => StatutSortieStock::options(),
            'destinations' => [
                ['value' => DestinationSortie::VEHICULE->value, 'label' => DestinationSortie::VEHICULE->label()],
                ['value' => DestinationSortie::INTERNE->value, 'label' => DestinationSortie::INTERNE->label()],
            ],
            'sites' => $sites->map(fn (Site $s) => ['id' => $s->id, 'nom' => $s->nom])->values(),
        ]);
    }
}
