<?php

namespace App\Http\Controllers\Produits\Stock;

use App\Enums\StockStatut;
use App\Http\Controllers\Controller;
use App\Models\Categorie;
use App\Models\MouvementStock;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Services\DroitAjustementStockService;
use App\Services\MouvementStockMotifService;
use App\Services\SavedFilterService;
use App\Services\Stock\ActivationSortiesStockService;
use App\Services\Stock\DestinationsSortieService;
use App\Services\StockStatutService;
use App\Support\Stock\EtatStock;
use App\Support\Ventes\MisesDeCoteRetours;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class IndexStockController extends Controller
{
    public function __construct(
        private readonly DroitAjustementStockService $droitService,
        private readonly StockStatutService $stockStatutService,
        private readonly SavedFilterService $savedFilterService,
    ) {}

    public function __invoke(Request $request): Response
    {
        $this->authorize('viewAny', Produit::class);

        $request->validate(['saved_view' => ['nullable', 'ulid']]);
        $savedView = $this->savedFilterService->applyToRequest($request, 'stock');

        $user = $request->user();
        $orgId = (string) $user->organization_id;
        $sites = EtatStock::sitesConsultables($user, $orgId);
        $siteIds = $this->siteIdsFiltres($request, $sites, $user->voitToutesLesAgences());
        $seuilOrganisation = Parametre::getSeuilStockFaible($orgId);

        $filters = [
            'search' => trim((string) $request->input('search', '')),
            'recherche' => trim((string) $request->input('recherche', '')),
            'categorie_id' => $this->premiereValeur($request->input('categorie_id')),
            'stock_statut' => $this->premiereValeur($request->input('stock_statut')),
            'site_ids' => $siteIds,
        ];

        $sitesAjustables = $this->droitService->canAjuster($user, $orgId)
            ? ($this->droitService->sitesAutorises($user, $orgId) ?? $sites)
            : collect();
        $sitesAjustablesIds = $sitesAjustables->pluck('id')->map(fn ($id) => (string) $id)->values();

        $query = $this->stockQuery($orgId, $siteIds, $seuilOrganisation, $filters);
        $stocks = $query->paginate(25)->withQueryString();

        $this->enrichirLignes($stocks, $orgId, $sitesAjustablesIds);

        return Inertia::render('Produits/Stock/Index', [
            'stocks' => $stocks,
            'sites' => $sites->values(),
            'categories' => Categorie::where('organization_id', $orgId)
                ->where('statut', 'actif')
                ->orderBy('nom')
                ->get(['id', 'nom']),
            'stock_statuts' => collect(StockStatut::cases())->map(fn (StockStatut $statut) => [
                'value' => $statut->value,
                'label' => $statut->label(),
            ]),
            'filters' => $filters,
            'saved_view' => $savedView,
            'can_augmenter_stock' => $this->droitService->canAugmenter($user, $orgId),
            'can_diminuer_stock' => $this->droitService->canDiminuer($user, $orgId),
            // Avertissement de la fenêtre « Ajuster le stock » (ADR 0082, RETREC-024), pour les
            // produits de la page seulement.
            'mises_de_cote_retours' => $sitesAjustables->isNotEmpty()
                ? MisesDeCoteRetours::aSuivre($orgId, collect($stocks->items())->pluck('produit_id'))
                : [],
        ]);
    }

    private function stockQuery(string $orgId, array $siteIds, int $seuilOrganisation, array $filters): Builder
    {
        // Requête et expressions partagées avec Stat-Stock (EtatStock) : quantités physique /
        // réservée / disponible, seuil, disponibilité et alerte résolus PAR SITE.
        $quantite = EtatStock::QUANTITE;
        $seuil = EtatStock::SEUIL;
        $disponible = EtatStock::DISPONIBLE;

        $query = EtatStock::requete($orgId, $siteIds, $seuilOrganisation);

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(fn (Builder $q) => $q
                ->where('p.nom', 'like', "%{$search}%")
                ->orWhere('pv.sku', 'like', "%{$search}%"));
        }

        // Recherche globale de la barre rapide : plus large que « Produit ou SKU » (search).
        if ($filters['recherche'] !== '') {
            $terme = '%'.$filters['recherche'].'%';
            $query->where(fn (Builder $q) => $q
                ->where('p.nom', 'like', $terme)
                ->orWhere('pv.sku', 'like', $terme)
                ->orWhere('pv.code_barres', 'like', $terme)
                ->orWhere('s.nom', 'like', $terme)
                ->orWhere('s.code', 'like', $terme)
                ->orWhere('c.nom', 'like', $terme)
                ->orWhereExists(fn (Builder $valeurs) => $valeurs
                    ->selectRaw('1')
                    ->from('produit_variante_valeurs as pvv')
                    ->join('produit_option_valeurs as pov', 'pov.id', '=', 'pvv.produit_option_valeur_id')
                    ->whereColumn('pvv.produit_variante_id', 'pv.id')
                    ->where('pov.valeur', 'like', $terme)));
        }

        if ($filters['categorie_id']) {
            $query->where('p.categorie_id', $filters['categorie_id']);
        }

        // Décision du 02/09/2026 (révisée l'après-midi même : disponibilité et alerte sont deux
        // notions INDÉPENDANTES, jamais mélangées dans le statut lui-même) : un site NON
        // DISPONIBLE pour ce produit n'a aucune rupture "métier" possible, quelle que soit sa
        // quantité réelle — {$disponible} = 1 gouverne les quatre filtres de statut. L'ALERTE,
        // elle, n'intervient PAS ici : cette page reste opérationnelle, le stock réel s'affiche
        // même sur un site sans alerte active (seules les notifications/badges d'alerte ailleurs
        // dans l'app sont conditionnés par l'alerte, cf. StockStatutService).
        match ($filters['stock_statut']) {
            StockStatut::STOCK_NEGATIF->value => $query
                ->whereRaw("{$disponible} = 1")
                ->whereRaw("{$quantite} < 0"),
            StockStatut::RUPTURE->value => $query
                ->whereRaw("{$disponible} = 1")
                ->whereRaw("{$quantite} = 0"),
            StockStatut::STOCK_FAIBLE->value => $query
                ->whereRaw("{$disponible} = 1")
                ->whereRaw("{$quantite} > 0")
                ->whereRaw("{$seuil} > 0", [$seuilOrganisation])
                ->whereRaw("{$quantite} <= {$seuil}", [$seuilOrganisation]),
            StockStatut::DISPONIBLE->value => $query
                ->whereRaw("{$disponible} = 1")
                ->whereRaw("{$quantite} > 0")
                ->whereRaw("({$seuil} <= 0 OR {$quantite} > {$seuil})", [$seuilOrganisation, $seuilOrganisation]),
            default => null,
        };

        return $query
            ->orderBy('p.nom')
            ->orderBy('pv.position')
            ->orderBy('s.nom');
    }

    private function enrichirLignes(LengthAwarePaginator $stocks, string $orgId, Collection $sitesAjustablesIds): void
    {
        $rows = collect($stocks->items());
        $varianteIds = $rows->pluck('variante_id')->unique()->values();
        $siteIds = $rows->pluck('site_id')->unique()->values();

        $variantes = ProduitVariante::with(['valeurs.option', 'media', 'produit.medias'])
            ->where('organization_id', $orgId)
            ->whereIn('id', $varianteIds)
            ->get()
            ->keyBy('id');

        $derniersMouvements = MouvementStock::where('organization_id', $orgId)
            ->whereIn('produit_variante_id', $varianteIds)
            ->whereIn('site_id', $siteIds)
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->get(['id', 'produit_variante_id', 'site_id', 'type', 'quantite', 'source_type', 'source_id', 'notes', 'date', 'created_at'])
            ->unique(fn (MouvementStock $mouvement) => $mouvement->produit_variante_id.'|'.$mouvement->site_id)
            ->keyBy(fn (MouvementStock $mouvement) => $mouvement->produit_variante_id.'|'.$mouvement->site_id);

        // Motif + source (« Vente CMD-… », « Transfert TR-… », ou le motif saisi pour un
        // ajustement manuel) — jamais déduit du seul signe/montant du mouvement, cf. AGENTS.md
        // §6. Réutilise MouvementStockMotifService::annoter(), déjà utilisé par la modale
        // Historique, plutôt que de dupliquer cette résolution ici.
        MouvementStockMotifService::annoter($derniersMouvements);

        // STK-003 (ADR 0079) : diminution limitée aux motifs d’inventaire selon la catégorie (résolue en
        // mémoire), seulement une fois le circuit des sorties activé pour l’organisation.
        $circuitSortiesActive = ActivationSortiesStockService::estActive($orgId);
        $catalogue = $circuitSortiesActive ? DestinationsSortieService::catalogue($orgId) : [];

        $stocks->setCollection($rows->map(function ($row) use ($variantes, $derniersMouvements, $sitesAjustablesIds, $catalogue, $circuitSortiesActive) {
            $variante = $variantes->get($row->variante_id);
            // L'état (Rupture / Stock faible / Disponible) se base sur le DISPONIBLE — jamais le
            // physique brut : un stock physique positif mais entièrement réservé par des
            // commandes confirmées n'est plus vendable, il ne doit donc jamais afficher
            // « Disponible » (cf. commentaire de stockQuery()). Fonction PURE (statutPour()) : le
            // stock physique reste réel, jamais masqué par la disponibilité/l'alerte — cf.
            // `disponible_sur_site` ci-dessous, exposé séparément pour l'affichage "Non
            // disponible".
            $statut = $this->stockStatutService->statutPour(
                (int) $row->qte_disponible,
                (int) $row->seuil_effectif,
            );
            $dernierMouvement = $derniersMouvements->get($row->variante_id.'|'.$row->site_id);

            return [
                'produit_id' => $row->produit_id,
                'produit_nom' => $row->produit_nom,
                'image_url' => $variante?->effective_image_url,
                'categorie_id' => $row->categorie_id,
                'categorie_nom' => $row->categorie_nom,
                'diminution_inventaire_seulement' => $circuitSortiesActive && DestinationsSortieService::resoudreDansCatalogue($row->categorie_id, $catalogue)->destination->autoriseUneDestination(),
                'variante_id' => $row->variante_id,
                'variante_libelle' => EtatStock::libelleVariante($variante),
                'is_default' => (bool) $row->is_default,
                'sku' => $row->sku,
                'site_id' => $row->site_id,
                'site_nom' => $row->site_nom,
                'site_code' => $row->site_code,
                'qte_disponible' => (int) $row->qte_disponible,
                'qte_physique' => (int) $row->qte_physique,
                'qte_engagee' => (int) $row->qte_reservee,
                // Bloqué et Entrant ne sont pas encore calculés côté backend (Lot 3 / Lot 2) —
                // explicitement null, jamais 0 : un 0 laisserait croire à un contrôle déjà fait
                // (cf. audit stock du 25/08/2026, « ne jamais afficher de fausse valeur »).
                'qte_bloquee' => null,
                'qte_entrante' => null,
                'seuil_effectif' => (int) $row->seuil_effectif,
                'disponible_sur_site' => (bool) $row->disponible_sur_site,
                'statut' => $statut->value,
                'statut_label' => $statut->label(),
                'dernier_mouvement' => $dernierMouvement ? [
                    'type' => $dernierMouvement->type,
                    'quantite' => (int) $dernierMouvement->quantite,
                    'motif_label' => $dernierMouvement->motif_label,
                    // Date métier de l'opération — jamais created_at (horodatage technique),
                    // cf. HistoriqueProduitController pour la même distinction.
                    'date' => $dernierMouvement->date?->format('d/m/Y'),
                ] : null,
                'can_ajuster' => $sitesAjustablesIds->contains((string) $row->site_id),
            ];
        }));
    }

    private function siteIdsFiltres(Request $request, Collection $sites, bool $toutesAgences): array
    {
        $consultables = $sites->pluck('id')->map(fn ($id) => (string) $id)->all();
        if (! $toutesAgences) {
            return $consultables;
        }

        $demandes = array_values(array_filter(array_map('strval', (array) $request->input('site_ids', []))));

        return $demandes === [] ? $consultables : array_values(array_intersect($consultables, $demandes));
    }

    private function premiereValeur(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = collect($value)->first(fn ($item) => $item !== null && $item !== '');
        }

        return $value === null || $value === '' ? null : (string) $value;
    }
}
