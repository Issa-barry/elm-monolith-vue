<?php

namespace App\Http\Controllers\Depenses;

use App\Http\Controllers\Controller;
use App\Models\Depense;
use App\Models\Organization;
use App\Support\Depenses\DepenseListingService;
use App\Support\Depenses\DepensePerimetre;
use App\Support\Depenses\ImputationsStockListing;
use App\Support\Depenses\ListeConsolideeDepenses;
use App\Support\Depenses\OrigineDepenses;
use App\Support\Periodes\Periode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class ImprimerDepenseController extends Controller
{
    public function __construct(
        private readonly DepenseListingService $listing,
        private readonly DepensePerimetre $perimetre,
        private readonly ListeConsolideeDepenses $consolidee,
    ) {}

    public function __invoke(Request $request): Response
    {
        $this->authorize('viewAny', Depense::class);
        // Origine (ADR 0083) : `saisies` par défaut, impression actuelle à l'identique (DEPIMP-034).
        $origine = OrigineDepenses::depuisRequeteValidee($request);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $periode = Periode::depuisRequeteValidee($request);
        $filters = $request->only(['search', 'type', 'statut', 'categorie', 'vehicule', 'concerne', 'telephone_concerne', 'montant', 'proprietaire_id', 'vehicule_ids']);
        $siteIds = $this->perimetre->sitesFiltres($user, (array) $request->input('site_ids', []));
        $org = Organization::find($orgId);
        $printedBy = $user->name;
        $now = now();

        $consolidee = $origine !== ListeConsolideeDepenses::SAISIES;
        $sitesStock = collect();
        if ($consolidee) {
            // Deux parties, « Dépenses saisies » puis « Imputations issues du stock », chacune avec ses
            // totaux par agence ; aucun total général commun (DEPIMP-034).
            $lignes = $this->consolidee->toutesLesLignes(
                $origine,
                $user,
                array_merge($filters, $request->only('statut_imputation')),
                $siteIds,
                (array) $request->input('site_ids', []),
                $periode,
            );
            $rows = collect($lignes['saisies']);
            $sitesStock = self::parAgence(collect($lignes['stock']))->map(fn (array $site) => [
                ...$site,
                'valeur_remise' => $site['rows']->sum('valeur_remise'),
                'valeur_retournee' => $site['rows']->sum('valeur_retournee'),
                'net_imputable' => $site['rows']->sum('net_imputable'),
            ]);
        } else {
            $depenses = $this->listing->query($user, $filters, $siteIds, $periode)
                ->with(['depenseType', 'site', 'user', 'validateur', 'commandeVente:id,reference', 'transfertLogistique:id,reference'])
                ->get();

            [$labelCache, $vehiculeInfoCache] = $this->listing->preloadBeneficiaires($depenses->all());
            $rows = $depenses->map(fn (Depense $d) => $this->listing->transform($d, $labelCache, $vehiculeInfoCache));
        }

        $sites = self::parAgence($rows)->map(fn (array $site) => [...$site, 'total' => $site['rows']->sum('montant')]);

        return response()->view('print.depenses', [
            'sites' => $sites,
            'consolidee' => $consolidee,
            // En « Issues du stock », la partie des dépenses saisies n'a pas lieu d'être.
            'avec_depenses_saisies' => $origine !== ListeConsolideeDepenses::STOCK,
            'sites_stock' => $sitesStock,
            'statut_imputation_affiche' => collect(ImputationsStockListing::optionsStatutsImputation())
                ->firstWhere('value', $request->input('statut_imputation'))['label'] ?? '',
            // Bornes réellement appliquées, aussi pour une période rapide (« Ce mois »…).
            'filters' => [...$filters, 'date_debut' => $periode->debut?->toDateString(), 'date_fin' => $periode->fin?->toDateString()],
            // Statut de l'en-tête : une valeur (envoyée par l'écran) affichée telle quelle, ou plusieurs
            // (`statut[]=…`, lien ou favori) jointes par des virgules, comme le filtre les applique.
            'statut_affiche' => collect((array) ($filters['statut'] ?? []))
                ->flatten()
                ->filter(fn ($valeur) => is_scalar($valeur) && (string) $valeur !== '')
                ->implode(', '),
            'org' => $org,
            'printed_by' => $printedBy,
            'generated_at' => $now,
        ]);
    }

    /**
     * Lignes regroupées par agence, dans l'ordre de leur première apparition.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array{site_nom: ?string, rows: Collection<int, array<string, mixed>>}>
     */
    private static function parAgence(Collection $rows): Collection
    {
        return $rows->groupBy(fn ($row) => $row['site']['id'] ?? 'sans-site')
            ->map(fn ($siteRows) => [
                'site_nom' => $siteRows->first()['site']['nom'] ?? null,
                'rows' => $siteRows,
            ])->values();
    }
}
