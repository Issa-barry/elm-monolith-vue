<?php

namespace App\Http\Controllers\Comptabilite;

use App\Enums\ModePaiement;
use App\Enums\SiteType;
use App\Enums\StatutCommission;
use App\Enums\StatutDepense;
use App\Http\Controllers\Controller;
use App\Models\Categorie;
use App\Models\CommissionCibleType;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionProcessus;
use App\Models\Depense;
use App\Models\Organization;
use App\Models\PaiementFichePaiement;
use App\Models\Site;
use App\Services\Commission\AgencePayeuseCommissionService;
use App\Services\Commission\FichePayableResolver;
use App\Services\CommissionVenteCalculatorService;
use App\Services\PeriodeComptableService;
use App\Services\SavedFilterService;
use App\Support\Commission\CommissionDetailFilters;
use App\Support\Commission\CommissionKpiBuckets;
use App\Support\Commission\CommissionPeriodeFilter;
use App\Support\Commission\CommissionProcessusFilter;
use App\Support\Commission\CommissionSourceSiteFilter;
use App\Support\Commission\CommissionStatutFilter;
use App\Support\Commission\CommissionSummaryFormatter;
use App\Support\Commission\LecturePartsCommission;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Écran "Commission sites" — mirroring CommissionVenteController, source CommissionEnveloppePart
 * (lue en lignes légères, LecturePartsCommission : mêmes règles et même ordre d'addition)
 * filtrée sur beneficiaire_type=site ET enveloppe.cible_type=site (jamais un simple
 * beneficiaire_type=site seul, cf. convention déjà établie pour proprietaire/livreur). Le
 * bénéficiaire EST le site métier de l'opération — jamais un gérant, un employé, ou une équipe :
 * aucune notion d'éligibilité, de fonction, de rôle ou d'affectation n'intervient ici. Mêmes
 * conventions que les autres écrans Commission v2 : cartes de synthèse, DataFilters, StatusDot,
 * exports. Le bouton Payer d'une ligne enregistre le paiement sur la fiche de la période
 * (FichePayableResolver) — jamais une chaîne de paiement parallèle.
 */
class CommissionSiteController extends Controller
{
    private const DATE_FORMAT = 'd/m/Y';

    private function scalarInput(Request $request, string $key): string
    {
        $value = $request->input($key, '');

        return trim(is_array($value) ? (string) reset($value) : (string) $value);
    }

    public function index(Request $request): Response
    {
        abort_unless(auth()->user()->canReadCommissions(), 403);

        $request->validate(['saved_view' => ['nullable', 'ulid']]);
        $savedView = app(SavedFilterService::class)->applyToRequest($request, 'commissions-sites');

        [$list, $meta] = $this->resolveBeneficiaires($request);
        $orgId = auth()->user()->organization_id;

        $kpis = [
            'commissions_generees' => (float) $list->sum('total_genere'),
            'depenses' => (float) $list->sum('total_frais'),
            'net_valide' => (float) $list->sum('total_net_cumule'),
            'reste_a_payer' => (float) $list->sum('solde_restant'),
        ];

        $earliestDate = CommissionEnveloppePart::where('beneficiaire_type', CommissionEnveloppePart::TYPE_SITE)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId)->where('cible_type', CommissionCibleType::CODE_SITE))
            ->join('commission_enveloppes', 'commission_enveloppes.id', '=', 'commission_enveloppe_parts.enveloppe_id')
            ->min('commission_enveloppes.earned_at');

        $periodesDisponibles = $earliestDate
            ? PeriodeComptableService::periodesDisponibles(Carbon::parse($earliestDate))
            : [];

        return Inertia::render('Comptabilite/CommissionSite/Index', [
            'saved_view' => $savedView,
            'beneficiaires' => $list,
            'kpis' => $kpis,
            'search' => $meta['search'],
            'filtre_statuts' => $meta['filtre_statuts'],
            'filtre_site_ids' => $meta['filtre_site_ids'],
            'filtre_categorie_id' => $meta['filtre_categorie_id'],
            'filtre_site_type' => $meta['filtre_site_type'],
            'filtre_processus' => $meta['filtre_processus'],
            'processus_options' => CommissionProcessusFilter::options(),
            'selected_periodes' => CommissionPeriodeFilter::selection($request->input('periode', [])),
            'periodes_disponibles' => $periodesDisponibles,
            'sites' => Site::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom']),
            'categories' => Categorie::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom']),
            'site_types' => $meta['site_types'],
            'can_payer' => auth()->user()->can('comptabilite.payer'),
        ]);
    }

    /**
     * Page détail d'un site — mêmes conventions que CommissionConsultantController::show()
     * (synthèse, détail par commande, dépenses, paiements, historique), sans workflow de
     * validation de période ni paiement direct (can_payer reste false, cf. docblock de classe).
     * Contrairement au consultant, le véhicule ayant livré chaque commande reste affiché : un
     * site voit passer plusieurs véhicules, information pertinente ici (jamais pour un
     * consultant, qui n'a aucun lien avec un véhicule précis).
     */
    public function show(Request $request, string $siteId): Response
    {
        abort_unless(auth()->user()->canReadCommissions(), 403);

        $orgId = auth()->user()->organization_id;

        $site = Site::find($siteId);
        $nom = $site?->nom ?? '—';

        $filtreProcessus = $this->scalarInput($request, 'processus') ?: CommissionProcessus::CODE_VENTE;
        $allPartsQuery = CommissionEnveloppePart::with(['enveloppe.source.vehicule'])
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_SITE)
            ->where('beneficiaire_id', $siteId)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId)
                ->where('cible_type', CommissionCibleType::CODE_SITE))
            ->orderByDesc('enveloppe_id');
        $allParts = CommissionProcessusFilter::appliquer($allPartsQuery, $filtreProcessus)->get();

        $filters = CommissionDetailFilters::fromRequest($request);
        $periodeFilter = $filters['periode'];
        if ($periodeFilter !== '' && ! preg_match('/^\d{4}-\d{2}-(P1|P2|M)$/', $periodeFilter)) {
            $periodeFilter = '';
        }

        $fraisDepensesQuery = Depense::with(['depenseType:id,libelle', 'user', 'validateur'])
            ->where('organization_id', $orgId)
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_SITE)
            ->where('beneficiaire_id', $siteId)
            ->where('statut', StatutDepense::VALIDE->value);

        if ($periodeFilter !== '') {
            [$debutDep, $finDep] = PeriodeComptableService::dateRangeForCode($periodeFilter);
            $fraisDepensesQuery->whereBetween('date_depense', [$debutDep->toDateString(), $finDep->toDateString().' 23:59:59']);
        }

        $fraisDepensesAffichees = $fraisDepensesQuery->orderByDesc('date_depense')->get();
        $totalFraisDepenses = (float) $fraisDepensesAffichees->sum('montant');

        $earliestCommission = $allParts
            ->filter(fn (CommissionEnveloppePart $p) => $p->enveloppe?->earned_at !== null)
            ->sortBy(fn (CommissionEnveloppePart $p) => $p->enveloppe->earned_at)
            ->first();
        $earliestDate = $earliestCommission?->enveloppe?->earned_at ?? now();
        $periodesDisponibles = PeriodeComptableService::periodesDisponibles(Carbon::parse($earliestDate));

        $filteredParts = $allParts->filter(function (CommissionEnveloppePart $p) use ($periodeFilter) {
            if ($periodeFilter === '') {
                return true;
            }
            $earnedAt = $p->enveloppe?->earned_at;

            return $earnedAt && PeriodeComptableService::codeFor('site', Carbon::parse($earnedAt)) === $periodeFilter;
        });

        // net/verse/reste restent calculés exclusivement sur les parts déjà actives (jamais
        // CREEE) — jamais mélangées à une commission pas encore éligible au paiement, même
        // logique que les autres écrans détail Commission (décision produit du 20/08/2026).
        $activeParts = $filteredParts->filter(fn (CommissionEnveloppePart $p) => $p->statut !== StatutCommission::CREEE);
        $resume = CommissionVenteCalculatorService::calculerResume(
            (float) $activeParts->sum('montant_brut'),
            0.0,
            (float) $activeParts->sum(fn (CommissionEnveloppePart $p) => $p->montant_a_payer),
            $totalFraisDepenses,
            (float) $activeParts->sum('montant_verse'),
        );
        $buckets = CommissionKpiBuckets::calculer($filteredParts);

        $historiqueCommandes = $filteredParts
            ->groupBy('enveloppe_id')
            ->map(function (Collection $partsGroup) {
                $first = $partsGroup->first();
                $enveloppe = $first->enveloppe;
                $source = $enveloppe?->source;
                $periodeCode = $enveloppe?->earned_at
                    ? PeriodeComptableService::codeFor('site', Carbon::parse($enveloppe->earned_at))
                    : null;

                $montantAPayer = (float) $partsGroup->sum(fn (CommissionEnveloppePart $p) => $p->montant_a_payer);
                $montantVerse = (float) $partsGroup->sum('montant_verse');

                return [
                    'commission_id' => $enveloppe?->id,
                    'reference' => $source?->reference,
                    'date' => $enveloppe?->earned_at ? Carbon::parse($enveloppe->earned_at)->format(self::DATE_FORMAT) : null,
                    'vehicule' => $source?->vehicule ? [
                        'id' => $source->vehicule->id,
                        'nom' => $source->vehicule->nom_vehicule,
                        'immatriculation' => $source->vehicule->immatriculation,
                    ] : null,
                    'montant_brut' => (float) $partsGroup->sum('montant_brut'),
                    'montant' => $montantAPayer,
                    'paye' => $montantVerse,
                    'reste' => max(0.0, $montantAPayer - $montantVerse),
                    'statut' => $first->statut?->label(),
                    'statut_dot_class' => $first->statut instanceof StatutCommission ? $first->statut->dotClass() : 'bg-zinc-400 dark:bg-zinc-500',
                    'periode' => $periodeCode,
                    'periode_label' => $periodeCode ? PeriodeComptableService::labelForCode($periodeCode) : null,
                ];
            })
            ->values();

        $historiquePaiementsQuery = PaiementFichePaiement::with('createur')
            ->whereHas('fiche', fn ($q) => $q->where('organization_id', $orgId)
                ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_SITE)
                ->where('beneficiaire_id', $siteId))
            ->orderByDesc('date_paiement');

        if ($periodeFilter !== '') {
            [$debutPaiement, $finPaiement] = PeriodeComptableService::dateRangeForCode($periodeFilter);
            $historiquePaiementsQuery->whereBetween('date_paiement', [$debutPaiement->toDateString(), $finPaiement->toDateString().' 23:59:59']);
        }

        $historiquePaiements = $historiquePaiementsQuery
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'paid_at' => $p->date_paiement?->format(self::DATE_FORMAT),
                'montant' => (float) $p->montant,
                'mode_paiement' => $p->mode_paiement instanceof ModePaiement
                    ? $p->mode_paiement->label()
                    : (string) $p->mode_paiement,
                'note' => $p->note,
                'created_by' => $p->createur?->name,
            ]);

        $periodeRange = ['debut' => null, 'fin' => null];
        if ($periodeFilter !== '') {
            [$debutRange, $finRange] = PeriodeComptableService::dateRangeForCode($periodeFilter);
            $periodeRange = ['debut' => $debutRange->toDateString(), 'fin' => $finRange->toDateString()];
        }

        return Inertia::render('Comptabilite/CommissionSite/Show', [
            'site' => [
                'id' => $siteId,
                'nom' => $nom,
                'code' => $site?->code,
                'telephone' => null,
            ],
            'commission_summary' => CommissionSummaryFormatter::format(
                $resume['brut'],
                $totalFraisDepenses,
                $resume['net'],
                $resume['verse'],
                $resume['reste'],
                $buckets,
            ),
            'expenses' => $fraisDepensesAffichees->map(fn ($d) => [
                'id' => $d->id,
                'date' => $d->date_depense->format(self::DATE_FORMAT),
                'type' => $d->depenseType?->libelle ?? '—',
                'commentaire' => $d->commentaire,
                'saisi_par' => $d->user?->name,
                'validateur' => $d->validateur?->name,
                'montant' => (float) $d->montant,
            ])->values(),
            'commission_details' => $historiqueCommandes,
            'payments' => $historiquePaiements,
            'modes_paiement' => ModePaiement::options(),
            'selected_periode' => $periodeFilter,
            'periodes_disponibles' => $periodesDisponibles,
            'filters' => [
                'periode' => $periodeFilter,
                'vehicule_ids' => [],
                'site_ids' => [],
                'periode_range' => $periodeRange,
            ],
            'filtre_processus' => $filtreProcessus,
            'processus_options' => CommissionProcessusFilter::options(),
            'can_payer' => false,
        ]);
    }

    /**
     * Construit la liste des bénéficiaires (= sites) filtrée — unique source pour index() ET les
     * exports, jamais deux implémentations divergentes du même périmètre visible.
     *
     * @return array{0: Collection<int, array<string, mixed>>, 1: array<string, mixed>}
     */
    private function resolveBeneficiaires(Request $request): array
    {
        $user = auth()->user();
        $orgId = $user->organization_id;
        $search = trim((string) $request->input('search', ''));
        // Plusieurs statuts / périodes cochés s'unissent (décision produit du 18/10/2026).
        $filtreStatuts = CommissionStatutFilter::normaliser($request->input('statut', []));
        $filtrePeriodes = CommissionPeriodeFilter::normaliserCodes($request->input('periode', []));
        $filtreCategorieId = $this->scalarInput($request, 'categorie_id');
        $filtreSiteType = $this->scalarInput($request, 'site_type');
        // Décision produit du 02/09/2026 : plus de repli implicite sur "vente" — aucune sélection
        // = "Tous les processus", plusieurs processus cochés s'unissent (cf. docs/commissions.md
        // et CommissionProcessusFilter).
        $filtreProcessus = CommissionProcessusFilter::normaliserCodes($request->input('processus', []));

        $toutesAgences = $user->voitToutesLesAgences();
        $filtreSiteIds = $toutesAgences ? array_values(array_filter((array) $request->input('site_ids', []))) : [];

        // Requête filtrée des parts : jamais chargée en entier, lue en lignes légères
        // (LecturePartsCommission) — charger chaque part avec sa vente, son site et toutes les
        // lignes de sa commission sur tout l'historique faisait l'essentiel du temps de la page.
        $query = CommissionEnveloppePart::query()
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_SITE)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('enveloppe', function ($q) use ($orgId, $filtrePeriodes) {
                $q->where('organization_id', $orgId)
                    ->where('cible_type', CommissionCibleType::CODE_SITE);
                CommissionPeriodeFilter::appliquer($q, $filtrePeriodes, 'earned_at');
            });

        // L'agence qui paie toutes les fiches Site voit tous les sites ; les autres lisent les
        // commissions de leur propre site (ADR 0061).
        $perimetre = app(AgencePayeuseCommissionService::class)->perimetreLecture($user, 'site');
        if ($toutesAgences && ! empty($filtreSiteIds)) {
            $query->whereIn('beneficiaire_id', $filtreSiteIds);
        } elseif (! $toutesAgences && ! empty($perimetre)) {
            $query->whereIn('beneficiaire_id', $perimetre);
        }

        CommissionProcessusFilter::appliquer($query, $filtreProcessus);

        if ($filtreCategorieId !== '') {
            $query->whereHas('enveloppe.lignes', fn ($q) => $q->where('categorie_id_snapshot', $filtreCategorieId));
        }

        if ($filtreSiteType !== '') {
            // Cf. docblock de CommissionSourceSiteFilter : jamais whereHas('enveloppe.source.site',
            // ...) en chaîne à points, qui plante dès que CommandeVente ET TransfertLogistique
            // coexistent en base.
            CommissionSourceSiteFilter::appliquer($query, fn ($q) => $q->where('type', $filtreSiteType));
        }

        // Parts dans l'ordre de la requête (ordre des additions inchangé), avec le processus de
        // leur commission ; catégories (snapshot des lignes, catégorie non supprimée) lues en SQL.
        $partsParSite = collect(LecturePartsCommission::lignes($query))->groupBy('beneficiaire_id');
        $enveloppes = $partsParSite->isEmpty() ? [] : LecturePartsCommission::enveloppes(LecturePartsCommission::enveloppeIds($query));
        $categoriesParSite = $this->categoriesParSite($query);

        $allSiteIds = $partsParSite->keys()->map(fn ($id) => (string) $id)->all();
        $fraisDepensesParSite = $this->fraisDepensesParSite($orgId, $allSiteIds, $filtrePeriodes);
        $sitesById = Site::whereIn('id', $allSiteIds)->get()->keyBy('id');
        $fichesPayables = FichePayableResolver::pourBeneficiaires($user, CommissionEnveloppePart::TYPE_SITE, $allSiteIds, $filtrePeriodes);

        $beneficiaires = $partsParSite->map(function (Collection $parts, string $siteId) use (
            $categoriesParSite, $fraisDepensesParSite, $sitesById, $fichesPayables, $enveloppes,
        ) {
            $site = $sitesById->get($siteId);
            $fraisDepenses = $fraisDepensesParSite[$siteId] ?? 0.0;

            $partsPayables = $parts->filter(
                fn (object $p) => $p->statut !== StatutCommission::CREEE->value
            );

            $resume = CommissionVenteCalculatorService::calculerResume(
                (float) $partsPayables->sum('brut'),
                0.0,
                (float) $partsPayables->sum('a_payer'),
                $fraisDepenses,
                (float) $partsPayables->sum('verse'),
            );

            $buckets = CommissionKpiBuckets::calculerLignes($parts);

            $statutGlobal = $partsPayables->isEmpty() && $buckets['en_attente_periode'] > 0.009
                ? StatutCommission::CREEE->value
                : $resume['statut'];

            return [
                'beneficiaire_id' => $siteId,
                'beneficiaire_nom' => $site?->nom ?? '—',
                'site_code' => $site?->code,
                'site_type' => $site?->type?->value,
                'site_type_label' => $site?->type?->label(),
                'categories' => $categoriesParSite->get($siteId, collect())->values()->all(),
                'total_brut_cumule' => $resume['brut'],
                'total_frais' => $resume['frais'],
                'total_net_cumule' => $resume['net'],
                'total_verse' => $resume['verse'],
                'solde_restant' => $resume['reste'],
                'nb_commandes' => $parts->pluck('enveloppe_id')->unique()->count(),
                'statut_global' => $statutGlobal,
                'statut_label' => $this->statutLabel($statutGlobal),
                'total_genere' => $buckets['total_genere'],
                'en_attente_periode' => $buckets['en_attente_periode'],
                'payable' => $buckets['payable'],
                // Toujours exposé, même filtré sur un seul processus (décision produit du
                // 02/09/2026) : la provenance reste visible sans devoir rouvrir le filtre.
                'processus_labels' => CommissionProcessusFilter::labelsPourCodes($parts
                    ->map(fn (object $part) => $enveloppes[$part->enveloppe_id]->code ?? null)
                    ->filter()->unique()->all()),
                // Payable uniquement via la fiche due de la période, cf. docblock de classe.
                'can_pay' => $fichesPayables->has($siteId),
                'fiche_a_payer' => $fichesPayables->get($siteId),
            ];
        })->values();

        $beneficiaires = CommissionStatutFilter::appliquer($beneficiaires, $filtreStatuts);

        if ($search !== '') {
            $s = mb_strtolower($search);
            $beneficiaires = $beneficiaires->filter(
                fn ($b) => str_contains(mb_strtolower((string) $b['beneficiaire_nom']), $s)
                    || str_contains(mb_strtolower((string) $b['site_code']), $s)
            );
        }

        $siteTypes = collect(SiteType::cases())
            ->map(fn ($t) => ['value' => $t->value, 'label' => $t->label()])
            ->values();

        return [$beneficiaires->sortBy('beneficiaire_nom')->values(), [
            'search' => $search,
            'filtre_statuts' => $filtreStatuts,
            'filtre_periodes' => $filtrePeriodes,
            'filtre_site_ids' => $filtreSiteIds,
            'filtre_categorie_id' => $filtreCategorieId,
            'filtre_site_type' => $filtreSiteType,
            'filtre_processus' => $filtreProcessus,
            'site_types' => $siteTypes,
        ]];
    }

    /**
     * Catégories (noms, triés, sans doublon) des lignes des commissions de chaque site, comme
     * la relation enveloppe.lignes.categorieSnapshot : une catégorie supprimée n'est pas reprise.
     *
     * @param  Builder<CommissionEnveloppePart>  $parts
     * @return Collection<string, Collection<int, string>>
     */
    private function categoriesParSite(Builder $parts): Collection
    {
        return DB::table('commission_enveloppe_lignes as l')
            ->join('categories as c', fn ($j) => $j->on('c.id', '=', 'l.categorie_id_snapshot')->whereNull('c.deleted_at'))
            ->joinSub((clone $parts)->setEagerLoads([])->toBase()
                ->select('commission_enveloppe_parts.beneficiaire_id', 'commission_enveloppe_parts.enveloppe_id')->distinct(), 'p', 'p.enveloppe_id', '=', 'l.enveloppe_id')
            ->distinct()
            ->get(['p.beneficiaire_id', 'c.nom'])
            ->groupBy(fn (object $l) => (string) $l->beneficiaire_id)
            ->map(fn (Collection $lignes) => $lignes->pluck('nom')->filter()->unique()->sort()->values());
    }

    private function statutLabel(string $statut): string
    {
        return match ($statut) {
            StatutCommission::CREEE->value => 'À valider',
            StatutCommission::IMPAYE->value => 'Impayé',
            StatutCommission::PARTIEL->value => 'Partiel',
            StatutCommission::PAYE->value => 'Payé',
            StatutCommission::ANNULEE->value => 'Annulée',
            default => $statut,
        };
    }

    /**
     * Dépenses attribuées directement au site (beneficiaire_type=site) — même mécanisme
     * générique que pour les autres bénéficiaires. Renvoie toujours un tableau vide aujourd'hui
     * tant qu'aucune dépense ne peut encore être créée avec ce bénéficiaire côté module Dépenses
     * (hors périmètre de cette mission, cf. rapport de livraison) : la requête reste posée pour
     * ne rien casser le jour où cette capacité existera.
     *
     * @param  array<int, string>  $siteIds
     * @param  array<int, string>  $periodes
     */
    private function fraisDepensesParSite(string $orgId, array $siteIds, array $periodes = []): array
    {
        if (empty($siteIds)) {
            return [];
        }

        $query = Depense::where('beneficiaire_type', CommissionEnveloppePart::TYPE_SITE)
            ->whereIn('beneficiaire_id', $siteIds)
            ->where('statut', StatutDepense::VALIDE->value)
            ->where('organization_id', $orgId);

        CommissionPeriodeFilter::appliquer($query, $periodes, 'date_depense', colonneDate: true);

        return $query->get(['beneficiaire_id', 'montant'])
            ->groupBy('beneficiaire_id')
            ->map(fn ($d) => (float) $d->sum('montant'))
            ->toArray();
    }

    // ── Exports ───────────────────────────────────────────────────────────────
    // Reprennent exactement le périmètre visible dans index() (mêmes filtres) — seule
    // la sortie diffère.

    public function exportExcel(Request $request): StreamedResponse
    {
        abort_unless(auth()->user()->canReadCommissions(), 403);
        abort_unless(auth()->user()->can('commissions.exporter'), 403);

        [$rows] = $this->resolveBeneficiaires($request);
        $filename = 'commissions-sites-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['Site', 'Code', 'Type', 'Catégories', 'Généré (GNF)', 'Brut validé (GNF)', 'Dépenses (GNF)', 'Net validé (GNF)', 'Déjà payé (GNF)', 'Reste à payer (GNF)', 'Statut'], ';');
            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row['beneficiaire_nom'],
                    $row['site_code'] ?? '',
                    $row['site_type_label'] ?? '',
                    implode(' / ', $row['categories'] ?? []),
                    number_format((float) $row['total_genere'], 0, ',', ' '),
                    number_format((float) $row['total_brut_cumule'], 0, ',', ' '),
                    number_format((float) $row['total_frais'], 0, ',', ' '),
                    number_format((float) $row['total_net_cumule'], 0, ',', ' '),
                    number_format((float) $row['total_verse'], 0, ',', ' '),
                    number_format((float) $row['solde_restant'], 0, ',', ' '),
                    $row['statut_label'],
                ], ';');
            }
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportPdf(Request $request): HttpResponse
    {
        abort_unless(auth()->user()->canReadCommissions(), 403);
        abort_unless(auth()->user()->can('commissions.exporter'), 403);

        [$rows, $meta] = $this->resolveBeneficiaires($request);
        $org = Organization::find(auth()->user()->organization_id);
        $periodeLabel = CommissionPeriodeFilter::label($meta['filtre_periodes']);

        $pdf = Pdf::loadView('pdf.commissions.sites', [
            'title' => 'Commissions des sites',
            'org' => $org,
            'periode_label' => $periodeLabel,
            'rows' => $rows,
            'printed_by' => auth()->user()->name ?? '—',
            'generated_at' => now(),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('commissions-sites-'.now()->format('Y-m-d').'.pdf');
    }
}
