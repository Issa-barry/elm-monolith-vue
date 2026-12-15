<?php

namespace App\Http\Controllers\Comptabilite;

use App\Enums\ModePaiement;
use App\Enums\StatutCommission;
use App\Enums\StatutDepense;
use App\Enums\TypePeriodePaiement;
use App\Http\Controllers\Controller;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionProcessus;
use App\Models\Depense;
use App\Models\Organization;
use App\Models\PaiementFichePaiement;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\Vehicule;
use App\Services\Commission\AgencePayeuseCommissionService;
use App\Services\Commission\FichePayableResolver;
use App\Services\CommissionAdjustmentService;
use App\Services\CommissionStatusResolver;
use App\Services\PeriodeComptableService;
use App\Services\PeriodePaiementService;
use App\Services\SavedFilterService;
use App\Support\Commission\CommissionDetailFilters;
use App\Support\Commission\CommissionKpiBuckets;
use App\Support\Commission\CommissionPdfFooter;
use App\Support\Commission\CommissionPeriodeFilter;
use App\Support\Commission\CommissionProcessusFilter;
use App\Support\Commission\CommissionSiteResponsableFilter;
use App\Support\Commission\CommissionStatutFilter;
use App\Support\Commission\CommissionSummaryFormatter;
use App\Support\Commission\LecturePartsCommission;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CommissionProprietaireController extends Controller
{
    private const DATE_FORMAT = 'd/m/Y';

    /**
     * DataFilters envoie les champs select sous forme de tableau, y compris
     * lorsqu'un seul choix est possible.
     */
    private function scalarInput(Request $request, string $key): string
    {
        $value = $request->input($key, '');

        return trim(is_array($value) ? (string) reset($value) : (string) $value);
    }

    /**
     * Écran "Commission propriétaire". Parts lues en lignes légères (LecturePartsCommission),
     * mêmes règles et même ordre d'addition qu'avec les modèles ; le bouton Payer d'une ligne
     * enregistre le paiement sur la fiche de la période, cf. FichePayableResolver.
     */
    public function index(Request $request): Response
    {
        abort_unless(auth()->user()->canReadCommissions(), 403);

        $request->validate(['saved_view' => ['nullable', 'ulid']]);
        $savedView = app(SavedFilterService::class)->applyToRequest($request, 'commissions-proprietaires');

        $user = auth()->user();
        $orgId = $user->organization_id;
        $filtreNom = trim((string) $request->input('nom', ''));
        $filtreTelephone = trim((string) $request->input('telephone', ''));
        // Plusieurs statuts / périodes cochés s'unissent (décision produit du 18/10/2026).
        $filtreStatuts = CommissionStatutFilter::normaliser($request->input('statut', []));
        $filtrePeriodes = CommissionPeriodeFilter::normaliserCodes($request->input('periode', []));
        // Décision produit du 02/09/2026 : plus de repli implicite sur "vente" — aucune sélection
        // = "Tous les processus", plusieurs processus cochés s'unissent (cf. docs/commissions.md
        // et CommissionProcessusFilter).
        $filtreProcessus = CommissionProcessusFilter::normaliserCodes($request->input('processus', []));

        $toutesAgences = $user->voitToutesLesAgences();
        $sites = Site::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom']);
        $filtreSiteIds = $toutesAgences ? array_values(array_filter((array) $request->input('site_ids', []))) : [];

        // Requête filtrée des parts : jamais chargée en entier, lue en lignes légères
        // (LecturePartsCommission) — charger chaque part avec sa vente, son véhicule et son site
        // sur tout l'historique faisait l'essentiel du temps de la page.
        $query = CommissionEnveloppePart::query()
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_PROPRIETAIRE)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('enveloppe', function ($q) use ($orgId, $filtrePeriodes) {
                $q->where('organization_id', $orgId);
                CommissionPeriodeFilter::appliquer($q, $filtrePeriodes, 'earned_at');
            });

        // Agence = agence de rattachement (site actuel du véhicule), jamais le site où la vente a eu
        // lieu — cf. CommissionEnveloppe::siteResponsableId(). L'agence qui paie toutes les fiches
        // propriétaire voit tout ; les autres lisent les commissions de leurs véhicules (ADR 0061).
        $perimetre = app(AgencePayeuseCommissionService::class)->perimetreLecture($user, 'proprietaire');
        if ($toutesAgences && ! empty($filtreSiteIds)) {
            CommissionSiteResponsableFilter::appliquer($query, $filtreSiteIds);
        } elseif (! $toutesAgences && $perimetre !== null) {
            // Pour un non-admin, une collection vide signifie qu'aucun site n'est accessible.
            CommissionSiteResponsableFilter::appliquer($query, $perimetre);
        }

        CommissionProcessusFilter::appliquer($query, $filtreProcessus);

        // Parts dans l'ordre de la requête (ordre des propriétaires et des additions inchangé),
        // chacune avec la date, le processus, le véhicule, l'agence et le site de sa commission.
        $partsParProprio = collect(LecturePartsCommission::lignes($query))->groupBy('beneficiaire_id');
        $enveloppes = $partsParProprio->isEmpty() ? [] : LecturePartsCommission::enveloppes(LecturePartsCommission::enveloppeIds($query));

        $proprioIds = $partsParProprio->keys()->map(fn ($id) => (string) $id)->values();
        $proprietaires = Proprietaire::with('personne')
            ->where('organization_id', $orgId)
            ->whereIn('id', $proprioIds)
            ->get()
            ->keyBy(fn (Proprietaire $proprietaire) => (string) $proprietaire->id);
        $fraisParProprio = [];

        if ($proprioIds->isNotEmpty()) {
            $vehiculesByProprio = Vehicule::whereIn('proprietaire_id', $proprioIds)
                ->where('organization_id', $orgId)
                ->get(['id', 'proprietaire_id'])
                ->groupBy('proprietaire_id');

            $allVehiculeIds = $vehiculesByProprio->flatten()->pluck('id');

            $applyPeriode = fn ($query) => CommissionPeriodeFilter::appliquer($query, $filtrePeriodes, 'date_depense', colonneDate: true);

            if ($allVehiculeIds->isNotEmpty()) {
                $depQuery = Depense::where('beneficiaire_type', 'vehicule')
                    ->whereIn('beneficiaire_id', $allVehiculeIds)
                    ->where('statut', StatutDepense::VALIDE->value)
                    ->where('organization_id', $orgId);
                $applyPeriode($depQuery);

                $fraisParVehicule = $depQuery->get(['beneficiaire_id', 'montant'])->groupBy('beneficiaire_id');

                foreach ($vehiculesByProprio as $proprioId => $vehicules) {
                    $total = 0.0;
                    foreach ($vehicules as $v) {
                        $total += (float) $fraisParVehicule->get($v->id, collect())->sum('montant');
                    }
                    $fraisParProprio[(string) $proprioId] = $total;
                }
            }

            $depProprioQuery = Depense::where('beneficiaire_type', 'proprietaire')
                ->whereIn('beneficiaire_id', $proprioIds)
                ->where('statut', StatutDepense::VALIDE->value)
                ->where('organization_id', $orgId);
            $applyPeriode($depProprioQuery);

            $fraisDirectsParProprio = $depProprioQuery->get(['beneficiaire_id', 'montant'])->groupBy('beneficiaire_id');
            foreach ($fraisDirectsParProprio as $proprioId => $depenses) {
                $fraisParProprio[(string) $proprioId] = ($fraisParProprio[(string) $proprioId] ?? 0.0) + (float) $depenses->sum('montant');
            }
        }

        // Plus ancienne commission Impayée ou Partielle de chaque propriétaire.
        $aEcheance = [StatutCommission::IMPAYE->value, StatutCommission::PARTIEL->value];
        $premiereEcheanceParProprio = $partsParProprio->map(function (Collection $parts) use ($enveloppes, $aEcheance) {
            $premiere = $parts
                ->filter(fn (object $p) => in_array($p->statut, $aEcheance, true))
                ->map(fn (object $p) => $enveloppes[$p->enveloppe_id]->earned_at ?? null)
                ->filter()
                ->min();

            return $premiere !== null ? Carbon::parse($premiere)->startOfDay() : null;
        });

        $periodesParDate = app(PeriodePaiementService::class)->getPeriodsForDates(
            $orgId,
            TypePeriodePaiement::PROPRIETAIRE,
            $premiereEcheanceParProprio->values(),
        );
        $labelsParStatut = ['creee' => 'Créée', 'impaye' => 'Impayé', 'partiel' => 'Partiel', 'paye' => 'Payé', 'annulee' => 'Annulée'];
        $periodesUniques = $periodesParDate->values()->unique('id');
        $teamStatusParPeriode = $periodesUniques->mapWithKeys(
            fn ($periode) => [$periode->id => CommissionAdjustmentService::statutValidationParBeneficiaire($periode)]
        );

        $fichesPayables = FichePayableResolver::pourBeneficiaires(
            $user,
            CommissionEnveloppePart::TYPE_PROPRIETAIRE,
            $partsParProprio->keys()->map(fn ($id) => (string) $id)->all(),
            $filtrePeriodes,
        );

        $nomsSites = $sites->pluck('nom', 'id');
        $beneficiaires = $partsParProprio->map(function (Collection $parts, string $proprioId) use (
            $fraisParProprio, $premiereEcheanceParProprio, $periodesParDate, $labelsParStatut, $teamStatusParPeriode,
            $proprietaires, $fichesPayables, $nomsSites, $enveloppes,
        ) {
            // total_brut_cumule/total_net_cumule/solde_restant restent calculés exclusivement
            // sur les parts déjà actives (jamais CREEE) — jamais mélangées à une commission pas
            // encore éligible au paiement (cf. compartiments ci-dessous, décision produit du
            // 20/08/2026 « visible ne veut pas dire payable »).
            $partsPayables = $parts->filter(fn (object $p) => $p->statut !== StatutCommission::CREEE->value);
            $totalBrut = (float) $partsPayables->sum('brut');
            $totalAPayer = (float) $partsPayables->sum('a_payer');
            $totalFrais = $fraisParProprio[$proprioId] ?? 0.0;
            $totalNet = max(0.0, $totalAPayer - $totalFrais);
            $totalVerse = (float) $partsPayables->sum('verse');
            $solde = max(0.0, $totalNet - $totalVerse);

            $buckets = CommissionKpiBuckets::calculerLignes($parts);

            $statutGlobal = match (true) {
                $partsPayables->isEmpty() && $buckets['en_attente_periode'] > 0.009 => StatutCommission::CREEE->value,
                $totalNet > 0 && $totalVerse >= $totalNet => StatutCommission::PAYE->value,
                $totalVerse > 0 => StatutCommission::PARTIEL->value,
                default => StatutCommission::IMPAYE->value,
            };

            $premiereEcheance = $premiereEcheanceParProprio->get($proprioId);
            $periode = $premiereEcheance
                ? $periodesParDate->get(PeriodePaiementService::debutKeyForDate(Carbon::parse($premiereEcheance)))
                : null;
            $teamStatus = $periode ? ($teamStatusParPeriode[$periode->id]["proprietaire:{$proprioId}"] ?? null) : null;

            $resolved = CommissionStatusResolver::resolve(
                $periode,
                $teamStatus,
                $statutGlobal,
                $labelsParStatut[$statutGlobal] ?? $statutGlobal,
            );
            $fiche = $fichesPayables->get($proprioId);
            $resolved['can_pay'] = $fiche !== null;

            $beneficiaire = $proprietaires->get($proprioId);
            // Liste derivee uniquement des ventes portant les parts affichees : un vehicule
            // simplement rattache au proprietaire n'apparait jamais. Vehicule et site de chaque
            // vente lus avec les parts (LecturePartsCommission::enveloppes(), aucun N+1).
            $vehicules = $parts
                ->filter(fn (object $part) => ($enveloppes[$part->enveloppe_id]->vehicule_id ?? null) !== null)
                ->groupBy(fn (object $part) => (string) $enveloppes[$part->enveloppe_id]->vehicule_id)
                ->map(function (Collection $vehiculeParts) use ($enveloppes) {
                    $vehicule = $enveloppes[$vehiculeParts->first()->enveloppe_id];
                    $sitesContributeurs = $vehiculeParts
                        ->map(fn (object $part) => $enveloppes[$part->enveloppe_id])
                        ->filter(fn (object $e) => $e->source_site_id !== null)
                        ->map(fn (object $e) => ['id' => (string) $e->source_site_id, 'nom' => $e->source_site_nom])
                        ->unique('id')
                        ->sortBy('nom')
                        ->values();

                    return [
                        'id' => (string) $vehicule->vehicule_id,
                        'nom' => $vehicule->vehicule_nom,
                        'immatriculation' => $vehicule->vehicule_immatriculation,
                        'sites' => $sitesContributeurs->all(),
                        'commission_generee' => CommissionKpiBuckets::calculerLignes($vehiculeParts)['total_genere'],
                    ];
                })
                ->sortBy('nom')
                ->values();
            // Agence(s) qui paient (site responsable de chaque vente), jamais le lieu de vente.
            $agence = $parts
                ->map(fn (object $part) => $nomsSites->get((string) ($enveloppes[$part->enveloppe_id]->site_id ?? '')))
                ->filter()->unique()->sort()->implode(', ');

            return [
                'beneficiaire_id' => $proprioId,
                'beneficiaire_nom' => $beneficiaire?->nom_complet ?? '—',
                'telephone' => $beneficiaire?->telephone,
                'vehicules' => $vehicules->all(),
                'agence' => $agence ?: null,
                'total_brut_cumule' => $totalBrut,
                'total_frais' => $totalFrais,
                'total_net_cumule' => $totalNet,
                'total_verse' => $totalVerse,
                'solde_restant' => $solde,
                'remaining_amount' => $solde,
                'nb_commandes' => $parts->pluck('enveloppe_id')->unique()->count(),
                'statut_global' => $statutGlobal,
                'total_genere' => $buckets['total_genere'],
                'en_attente_periode' => $buckets['en_attente_periode'],
                'payable' => $buckets['payable'],
                // Toujours exposé, même filtré sur un seul processus (décision produit du
                // 02/09/2026) : la provenance reste visible sans devoir rouvrir le filtre.
                'processus_labels' => CommissionProcessusFilter::labelsPourCodes($parts
                    ->map(fn (object $part) => $enveloppes[$part->enveloppe_id]->code ?? null)
                    ->filter()->unique()->all()),
                ...$resolved,
                'fiche_a_payer' => $fiche,
            ];
        })->values();

        $beneficiaires = CommissionStatutFilter::appliquer($beneficiaires, $filtreStatuts);

        if ($filtreNom !== '') {
            $s = mb_strtolower($filtreNom);
            $beneficiaires = $beneficiaires->filter(fn ($b) => str_contains(mb_strtolower((string) $b['beneficiaire_nom']), $s));
        }

        if ($filtreTelephone !== '') {
            $t = preg_replace('/\s/', '', $filtreTelephone);
            $beneficiaires = $beneficiaires->filter(fn ($b) => str_contains(preg_replace('/\s/', '', (string) ($b['telephone'] ?? '')), $t));
        }

        $list = $beneficiaires->values();

        $kpis = [
            'nb_proprietaires' => $list->count(),
            'total_brut' => (float) $list->sum('total_brut_cumule'),
            'total_net' => (float) $list->sum('total_net_cumule'),
            'total_frais' => (float) $list->sum('total_frais'),
            'total_verse' => (float) $list->sum('total_verse'),
            'solde_total' => (float) $list->sum('solde_restant'),
            'total_genere' => (float) $list->sum('total_genere'),
            'en_attente_periode' => (float) $list->sum('en_attente_periode'),
            'payable' => (float) $list->sum('payable'),
        ];

        $earliestDate = CommissionEnveloppePart::where('beneficiaire_type', CommissionEnveloppePart::TYPE_PROPRIETAIRE)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId))
            ->join('commission_enveloppes', 'commission_enveloppes.id', '=', 'commission_enveloppe_parts.enveloppe_id')
            ->min('commission_enveloppes.earned_at');

        $periodesDisponibles = $earliestDate
            ? self::periodesProprietaireBetween(Carbon::parse($earliestDate), now())
            : [];

        $periodeCourante = PeriodeComptableService::periodeCouranteProprietaire();

        // Le statut d'une période n'a de sens que pour UNE période : aucun badge si plusieurs
        // périodes sont cochées.
        $periodeUnique = CommissionPeriodeFilter::codeUnique($filtrePeriodes);
        $periodeAffichee = $filtrePeriodes === [] || $periodeUnique !== null
            ? app(PeriodePaiementService::class)->getPeriodByDate(
                $orgId,
                TypePeriodePaiement::PROPRIETAIRE,
                $periodeUnique !== null ? PeriodeComptableService::dateRangeForCode($periodeUnique)[0] : now(),
            )
            : null;

        return Inertia::render('Comptabilite/CommissionProprietaire/Index', [
            'saved_view' => $savedView,
            'beneficiaires' => $list,
            'kpis' => $kpis,
            'filtre_nom' => $filtreNom,
            'filtre_telephone' => $filtreTelephone,
            'filtre_statuts' => $filtreStatuts,
            'filtre_site_ids' => $filtreSiteIds,
            'filtre_processus' => $filtreProcessus,
            'processus_options' => CommissionProcessusFilter::options(),
            'selected_periodes' => CommissionPeriodeFilter::selection($request->input('periode', [])),
            'periodes_disponibles' => $periodesDisponibles,
            'periode_courante' => $periodeCourante,
            'periode_affichee' => $periodeAffichee ? [
                'id' => $periodeAffichee->id,
                'reference' => $periodeAffichee->reference,
                'statut' => $periodeAffichee->statut->value,
                'statut_label' => $periodeAffichee->statut_label,
            ] : null,
            'sites' => $sites,
            'can_payer' => $user->can('comptabilite.payer'),
        ]);
    }

    public function show(Request $request, string $proprietaireId): Response
    {
        abort_unless(auth()->user()->canReadCommissions(), 403);

        $orgId = auth()->user()->organization_id;

        $proprio = Proprietaire::find($proprietaireId);
        $nom = $proprio ? trim(($proprio->prenom ?? '').' '.($proprio->nom ?? '')) : '—';

        $filtreProcessus = $this->scalarInput($request, 'processus') ?: CommissionProcessus::CODE_VENTE;
        $allPartsQuery = CommissionEnveloppePart::with(['enveloppe.source.site', 'enveloppe.source.vehicule'])
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_PROPRIETAIRE)
            ->where('beneficiaire_id', $proprietaireId)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId))
            ->orderByDesc('enveloppe_id');
        $allParts = CommissionProcessusFilter::appliquer($allPartsQuery, $filtreProcessus)->get();

        $vehicules = Vehicule::where('proprietaire_id', $proprietaireId)
            ->where('organization_id', $orgId)
            ->get(['id', 'nom_vehicule', 'immatriculation'])
            ->keyBy('id');
        $ownedVehiculeIds = $vehicules->keys();

        $periodeCourante = PeriodeComptableService::periodeCouranteProprietaire();
        $filters = CommissionDetailFilters::fromRequest($request);
        $periodeFilter = $filters['periode'];
        $vehiculeIds = $filters['vehicule_ids'];
        $siteIds = $filters['site_ids'];

        $fraisDepensesQuery = Depense::with(['depenseType:id,libelle', 'user', 'validateur'])
            ->where('organization_id', $orgId)
            ->where('statut', StatutDepense::VALIDE->value)
            ->where(function ($query) use ($ownedVehiculeIds, $proprietaireId, $vehiculeIds) {
                if (empty($vehiculeIds)) {
                    $query->where(function ($q) use ($proprietaireId) {
                        $q->where('beneficiaire_type', 'proprietaire')
                            ->where('beneficiaire_id', $proprietaireId);
                    });
                }

                if ($ownedVehiculeIds->isNotEmpty()) {
                    $matchingVehiculeIds = empty($vehiculeIds)
                        ? $ownedVehiculeIds
                        : $ownedVehiculeIds->intersect($vehiculeIds);

                    if ($matchingVehiculeIds->isNotEmpty()) {
                        $query->orWhere(function ($q) use ($matchingVehiculeIds) {
                            $q->where('beneficiaire_type', 'vehicule')
                                ->whereIn('beneficiaire_id', $matchingVehiculeIds);
                        });
                    }
                }
            });

        if ($periodeFilter !== '') {
            [$debutDep, $finDep] = PeriodeComptableService::dateRangeForCode($periodeFilter);
            $fraisDepensesQuery->whereBetween('date_depense', [$debutDep->toDateString(), $finDep->toDateString().' 23:59:59']);
        }

        if (! empty($siteIds)) {
            $fraisDepensesQuery->whereIn('site_id', $siteIds);
        }

        $fraisDepensesAffichees = $fraisDepensesQuery->orderByDesc('date_depense')->get();
        $totalFraisDepenses = (float) $fraisDepensesAffichees->sum('montant');

        $earliestCommission = $allParts
            ->filter(fn (CommissionEnveloppePart $p) => $p->enveloppe?->earned_at !== null)
            ->sortBy(fn (CommissionEnveloppePart $p) => $p->enveloppe->earned_at)
            ->first();
        $earliestDate = $earliestCommission?->enveloppe?->earned_at ?? now();
        $periodesDisponibles = self::periodesProprietaireBetween(Carbon::parse($earliestDate), now());

        $vehiculesDisponibles = $allParts
            ->map(fn (CommissionEnveloppePart $p) => $p->enveloppe?->source?->vehicule)
            ->filter()
            ->unique('id')
            ->sortBy('nom_vehicule')
            ->map(fn ($v) => ['id' => $v->id, 'nom' => $v->nom_vehicule, 'immatriculation' => $v->immatriculation])
            ->values();

        $agencesDisponibles = Site::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom']);

        $filteredParts = $allParts->filter(function (CommissionEnveloppePart $p) use ($periodeFilter, $vehiculeIds, $siteIds) {
            $source = $p->enveloppe?->source;

            if ($periodeFilter !== '') {
                $earnedAt = $p->enveloppe?->earned_at;
                if (! $earnedAt || PeriodeComptableService::codeForProprietaire(Carbon::parse($earnedAt)) !== $periodeFilter) {
                    return false;
                }
            }

            if (! empty($vehiculeIds) && ! in_array($source?->vehicule_id, $vehiculeIds, true)) {
                return false;
            }

            if (! empty($siteIds) && ! in_array($p->enveloppe?->siteResponsableId(), $siteIds, true)) {
                return false;
            }

            return true;
        });

        // total_brut/total_net/solde restent calculés exclusivement sur les parts déjà actives
        // (jamais CREEE) — jamais mélangées à une commission pas encore éligible au paiement
        // (cf. $buckets ci-dessous, décision produit du 20/08/2026). Une part ANNULEE reste listée
        // (traçabilité) mais ne représente plus de créance : exclue de tous les montants.
        $activeParts = $filteredParts->filter(fn (CommissionEnveloppePart $p) => ! in_array($p->statut, [StatutCommission::CREEE, StatutCommission::ANNULEE], true));
        $totalBrut = (float) $activeParts->sum('montant_brut');
        $totalAPayer = (float) $activeParts->sum(fn (CommissionEnveloppePart $p) => $p->montant_a_payer);
        $totalNet = max(0.0, $totalAPayer - $totalFraisDepenses);
        $totalVerse = (float) $activeParts->sum('montant_verse');

        $solde = max(0.0, (float) $activeParts->sum(fn (CommissionEnveloppePart $p) => $p->montant_a_payer) - $totalFraisDepenses - (float) $activeParts->sum('montant_verse'));
        $buckets = CommissionKpiBuckets::calculer($filteredParts);

        if ($solde > 0.009) {
            $earliestUnpaidDate = $activeParts
                ->filter(fn (CommissionEnveloppePart $p) => in_array($p->statut, [StatutCommission::IMPAYE, StatutCommission::PARTIEL], true))
                ->map(fn (CommissionEnveloppePart $p) => $p->enveloppe?->earned_at)
                ->filter()
                ->sort()
                ->first();
            $periodeResolue = $earliestUnpaidDate
                ? app(PeriodePaiementService::class)->getPeriodByDate($orgId, TypePeriodePaiement::PROPRIETAIRE, Carbon::parse($earliestUnpaidDate))
                : null;
        } elseif ($activeParts->isEmpty() && $buckets['en_attente_periode'] > 0.009) {
            // Rien de payable ni de payé, seulement des commissions CREEE : aucune période à
            // résoudre, le resolver retombera sur "creee" via sa branche periode === null.
            $periodeResolue = null;
        } else {
            $periodeResolue = app(PeriodePaiementService::class)->getPeriodByDate($orgId, TypePeriodePaiement::PROPRIETAIRE, now());
        }

        $teamStatus = $periodeResolue
            ? (CommissionAdjustmentService::statutValidationParBeneficiaire($periodeResolue)["proprietaire:{$proprietaireId}"] ?? null)
            : null;

        $paymentValue = match (true) {
            $solde > 0.009 => StatutCommission::IMPAYE->value,
            $activeParts->isEmpty() && $buckets['en_attente_periode'] > 0.009 => StatutCommission::CREEE->value,
            default => StatutCommission::PAYE->value,
        };
        $paymentLabel = ['impaye' => 'Impayé', 'creee' => 'Créée', 'paye' => 'Payé'][$paymentValue] ?? $paymentValue;
        $statutCommission = CommissionStatusResolver::resolve($periodeResolue, $teamStatus, $paymentValue, $paymentLabel);
        $statutCommission['can_pay'] = false;
        $payable = false;

        $historiqueCommandes = $filteredParts
            ->groupBy('enveloppe_id')
            ->map(function (Collection $partsGroup) {
                $first = $partsGroup->first();
                $enveloppe = $first->enveloppe;
                $source = $enveloppe?->source;
                $periodeCode = $enveloppe?->earned_at
                    ? PeriodeComptableService::codeForProprietaire(Carbon::parse($enveloppe->earned_at))
                    : null;

                $montantAPayer = (float) $partsGroup->sum(fn (CommissionEnveloppePart $p) => $p->montant_a_payer);
                $montantVerse = (float) $partsGroup->sum('montant_verse');
                $annulee = $first->statut === StatutCommission::ANNULEE;

                return [
                    'commission_id' => $enveloppe?->id,
                    'reference' => $source?->reference,
                    'date' => $enveloppe?->earned_at ? Carbon::parse($enveloppe->earned_at)->format(self::DATE_FORMAT) : null,
                    'site' => $source?->site?->nom,
                    'vehicule' => $source?->vehicule ? [
                        'id' => $source->vehicule->id,
                        'nom' => $source->vehicule->nom_vehicule,
                        'immatriculation' => $source->vehicule->immatriculation,
                    ] : null,
                    'montant_brut' => (float) $partsGroup->sum('montant_brut'),
                    'montant' => $montantAPayer,
                    'paye' => $montantVerse,
                    'reste' => $annulee ? 0.0 : max(0.0, $montantAPayer - $montantVerse),
                    'annulee' => $annulee,
                    'statut' => $first->statut?->label(),
                    'statut_dot_class' => $first->statut instanceof StatutCommission ? $first->statut->dotClass() : 'bg-zinc-400 dark:bg-zinc-500',
                    'periode' => $periodeCode,
                    'periode_label' => $periodeCode ? PeriodeComptableService::labelForCode($periodeCode) : null,
                ];
            })
            ->values();

        $historiquePaiementsQuery = PaiementFichePaiement::with('createur')
            ->whereHas('fiche', fn ($q) => $q->where('organization_id', $orgId)
                ->where('beneficiaire_type', 'proprietaire')
                ->where('beneficiaire_id', $proprietaireId))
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

        return Inertia::render('Comptabilite/CommissionProprietaire/Show', [
            'proprietaire' => [
                'id' => $proprietaireId,
                'nom' => $nom,
                'telephone' => $proprio?->telephone,
            ],
            'commission_summary' => CommissionSummaryFormatter::format(
                $totalBrut,
                $totalFraisDepenses,
                $totalNet,
                $totalVerse,
                $solde,
                $buckets,
            ),
            'expenses' => $fraisDepensesAffichees->map(function ($d) use ($vehicules) {
                $vehicule = $d->beneficiaire_type === 'vehicule'
                    ? $vehicules->get($d->beneficiaire_id)
                    : null;

                return [
                    'id' => $d->id,
                    'date' => $d->date_depense->format(self::DATE_FORMAT),
                    'type' => $d->depenseType?->libelle ?? '—',
                    'commentaire' => $d->commentaire,
                    'saisi_par' => $d->user?->name,
                    'validateur' => $d->validateur?->name,
                    'vehicule' => $vehicule ? [
                        'id' => $vehicule->id,
                        'nom' => $vehicule->nom_vehicule,
                        'immatriculation' => $vehicule->immatriculation,
                    ] : null,
                    'montant' => (float) $d->montant,
                ];
            })->values(),
            'commission_details' => $historiqueCommandes,
            'payments' => $historiquePaiements,
            'modes_paiement' => ModePaiement::options(),
            'periode_courante' => $periodeCourante,
            'selected_periode' => $periodeFilter,
            'periodes_disponibles' => $periodesDisponibles,
            'payable' => $payable,
            'statut_commission' => $statutCommission,
            'periode_affichee' => $periodeResolue ? [
                'id' => $periodeResolue->id,
                'reference' => $periodeResolue->reference,
                'statut' => $periodeResolue->statut->value,
                'statut_label' => $periodeResolue->statut_label,
            ] : null,
            'filters' => [
                'periode' => $periodeFilter,
                'vehicule_ids' => $vehiculeIds,
                'site_ids' => $siteIds,
                'periode_range' => $periodeRange,
            ],
            'vehicules_disponibles' => $vehiculesDisponibles,
            'agences_disponibles' => $agencesDisponibles,
            'filtre_processus' => $filtreProcessus,
            'processus_options' => CommissionProcessusFilter::options(),
            'can_payer' => false,
        ]);
    }

    /**
     * Agence(s) qui paient les commissions du bénéficiaire (site actuel des véhicules), jamais
     * les sites où les ventes ont eu lieu.
     *
     * @param  Collection<string, string>  $nomsSites
     */
    private static function agencesResponsables(Collection $parts, Collection $nomsSites): string
    {
        return $parts->map(fn (CommissionEnveloppePart $p) => $nomsSites->get((string) $p->enveloppe?->siteResponsableId()))
            ->filter()->unique()->sort()->implode(', ');
    }

    private function buildSiteGroups(Collection $rows): array
    {
        $grouped = $rows->groupBy(fn ($r) => $r['agence'] ?? 'Sans agence')
            ->sortKeys()
            ->map(function (Collection $siteRows, string $siteNom) {
                return [
                    'site_nom' => $siteNom === 'Sans agence' ? null : $siteNom,
                    'rows' => $siteRows->values()->toArray(),
                    'totaux' => [
                        'total_genere' => (float) $siteRows->sum('total_genere'),
                        'total_cumule' => (float) $siteRows->sum('total_cumule'),
                        'total_frais' => (float) $siteRows->sum('frais'),
                        'total_net_valide' => (float) $siteRows->sum('net_valide'),
                        'total_deja_paye' => (float) $siteRows->sum('deja_paye'),
                        'total_reste' => (float) $siteRows->sum('reste'),
                    ],
                ];
            });

        return $grouped->isEmpty()
            ? [['site_nom' => null, 'rows' => [], 'totaux' => ['total_genere' => 0, 'total_cumule' => 0, 'total_frais' => 0, 'total_net_valide' => 0, 'total_deja_paye' => 0, 'total_reste' => 0]]]
            : $grouped->values()->toArray();
    }

    /** @param  array<int, array{nom: string, immatriculation: ?string}>  $vehicules */
    private static function vehiculesEnTexte(array $vehicules): string
    {
        return implode(' / ', array_map(
            fn ($v) => trim($v['nom'].($v['immatriculation'] ? ' '.$v['immatriculation'] : '')),
            $vehicules
        ));
    }

    // ── Exports ───────────────────────────────────────────────────────────────
    //
    // Source CommissionEnveloppePart. Aucune exclusion CREEE ici — comportement
    // volontaire, la commission propriétaire s'exporte quel que soit son statut.

    public function exportExcel(Request $request): StreamedResponse
    {
        abort_unless(auth()->user()->canReadCommissions(), 403);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $filtrePeriodes = CommissionPeriodeFilter::normaliserCodes($request->input('periode', []));
        $filtreStatuts = CommissionStatutFilter::normaliser($request->input('statut', []));
        $filtreNom = trim((string) $request->input('nom', ''));
        $filtreTelephone = trim((string) $request->input('telephone', ''));
        $perimetre = app(AgencePayeuseCommissionService::class)->perimetreLecture($user, 'proprietaire');
        $filtreSiteIds = $user->voitToutesLesAgences()
            ? array_values(array_filter((array) $request->input('site_ids', [])))
            : ($perimetre ?? []);
        $restreindreAuxSites = $user->voitToutesLesAgences() ? ! empty($filtreSiteIds) : $perimetre !== null;
        $filtreProcessus = CommissionProcessusFilter::normaliserCodes($request->input('processus', []));

        [$parts, $fraisParProprio, $motifsParProprio] = $this->loadPartsForExport(
            $orgId,
            $filtrePeriodes,
            $filtreSiteIds,
            $restreindreAuxSites,
            $filtreProcessus,
        );
        $rows = $this->buildExportRows($parts, $fraisParProprio, $motifsParProprio, $filtrePeriodes, $filtreStatuts, $filtreNom, $filtreTelephone);

        $periodeLabel = CommissionPeriodeFilter::label($filtrePeriodes);
        $filename = 'commissions-proprietaires-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows, $periodeLabel) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['Bénéficiaire', 'Téléphone', 'Véhicule(s)', 'Agence', 'Période', 'Généré (GNF)', 'Brut validé (GNF)', 'Dépenses (GNF)', 'Net validé (GNF)', 'Déjà payé (GNF)', 'Reste à payer (GNF)', 'Statut', 'Signature'], ';');
            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row['beneficiaire_nom'],
                    $row['telephone'] ?? '',
                    self::vehiculesEnTexte($row['vehicules'] ?? []),
                    $row['agence'] ?? '',
                    $periodeLabel,
                    number_format((float) $row['total_genere'], 0, ',', ' '),
                    number_format((float) $row['total_cumule'], 0, ',', ' '),
                    number_format((float) $row['frais'], 0, ',', ' '),
                    number_format((float) $row['net_valide'], 0, ',', ' '),
                    number_format((float) $row['deja_paye'], 0, ',', ' '),
                    number_format((float) $row['reste'], 0, ',', ' '),
                    $row['statut'],
                    '',
                ], ';');
            }
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportPdf(Request $request): HttpResponse
    {
        abort_unless(auth()->user()->canReadCommissions(), 403);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $filtrePeriodes = CommissionPeriodeFilter::normaliserCodes($request->input('periode', []));
        $filtreStatuts = CommissionStatutFilter::normaliser($request->input('statut', []));
        $filtreNom = trim((string) $request->input('nom', ''));
        $filtreTelephone = trim((string) $request->input('telephone', ''));
        $perimetre = app(AgencePayeuseCommissionService::class)->perimetreLecture($user, 'proprietaire');
        $filtreSiteIds = $user->voitToutesLesAgences()
            ? array_values(array_filter((array) $request->input('site_ids', [])))
            : ($perimetre ?? []);
        $restreindreAuxSites = $user->voitToutesLesAgences() ? ! empty($filtreSiteIds) : $perimetre !== null;
        $filtreProcessus = CommissionProcessusFilter::normaliserCodes($request->input('processus', []));

        [$parts, $fraisParProprio, $motifsParProprio] = $this->loadPartsForExport(
            $orgId,
            $filtrePeriodes,
            $filtreSiteIds,
            $restreindreAuxSites,
            $filtreProcessus,
        );
        $rows = $this->buildExportRows($parts, $fraisParProprio, $motifsParProprio, $filtrePeriodes, $filtreStatuts, $filtreNom, $filtreTelephone);
        $siteGroups = $this->buildSiteGroups($rows);

        $org = Organization::find($orgId);
        $periodeLabel = CommissionPeriodeFilter::label($filtrePeriodes);

        $pdf = Pdf::loadView('pdf.commissions.index', [
            'title' => 'Commissions propriétaire',
            'org' => $org,
            'periode_label' => $periodeLabel,
            'filters' => ['statut' => $filtreStatuts, 'nom' => $filtreNom, 'telephone' => $filtreTelephone],
            'sites' => $siteGroups,
            'show_validation_columns' => true,
            'printed_by' => auth()->user()->name ?? '—',
            'generated_at' => now(),
        ])->setPaper('a4', 'landscape')->setCallbacks(CommissionPdfFooter::callbacks());

        return $pdf->download('commissions-proprietaires-'.now()->format('Y-m-d').'.pdf');
    }

    /**
     * @param  array<int, string>  $filtrePeriodes
     * @param  array<int, string>  $filtreProcessus
     * @return array{0: Collection<int, CommissionEnveloppePart>, 1: array<string, float>, 2: array<string, string>}
     */
    private function loadPartsForExport(
        string $orgId,
        array $filtrePeriodes,
        array $filtreSiteIds = [],
        bool $restreindreAuxSites = false,
        array $filtreProcessus = [],
    ): array {
        $query = CommissionEnveloppePart::with(['enveloppe.source.vehicule:id,site_id,nom_vehicule,immatriculation'])
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_PROPRIETAIRE)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('enveloppe', function ($q) use ($orgId, $filtrePeriodes) {
                $q->where('organization_id', $orgId);
                CommissionPeriodeFilter::appliquer($q, $filtrePeriodes, 'earned_at');
            });

        if ($restreindreAuxSites) {
            CommissionSiteResponsableFilter::appliquer($query, $filtreSiteIds);
        }

        CommissionProcessusFilter::appliquer($query, $filtreProcessus);

        $parts = $query->get();

        $proprioIds = $parts->pluck('beneficiaire_id')->filter()->unique();
        $fraisParProprio = [];
        $motifsParProprio = [];

        if ($proprioIds->isNotEmpty()) {
            $vehiculesByProprio = Vehicule::whereIn('proprietaire_id', $proprioIds)
                ->where('organization_id', $orgId)
                ->get(['id', 'proprietaire_id', 'nom_vehicule', 'immatriculation'])
                ->groupBy('proprietaire_id');

            $allVehiculeIds = $vehiculesByProprio->flatten()->pluck('id');

            $applyPeriode = fn ($query) => CommissionPeriodeFilter::appliquer($query, $filtrePeriodes, 'date_depense', colonneDate: true);

            if ($allVehiculeIds->isNotEmpty()) {
                $depQuery = Depense::with('depenseType:id,libelle')
                    ->where('beneficiaire_type', 'vehicule')
                    ->whereIn('beneficiaire_id', $allVehiculeIds)
                    ->where('statut', StatutDepense::VALIDE->value)
                    ->where('organization_id', $orgId);
                $applyPeriode($depQuery);

                $depenses = $depQuery->get()->groupBy('beneficiaire_id');

                foreach ($vehiculesByProprio as $proprioId => $vehicules) {
                    $proprioDeps = $vehicules->flatMap(fn ($v) => $depenses->get($v->id, collect()));
                    $fraisParProprio[(string) $proprioId] = (float) $proprioDeps->sum('montant');
                    $motifsParProprio[(string) $proprioId] = $proprioDeps
                        ->pluck('depenseType.libelle')->filter()->unique()->implode(', ');
                }
            }

            $depProprioQuery = Depense::with('depenseType:id,libelle')
                ->where('beneficiaire_type', 'proprietaire')
                ->whereIn('beneficiaire_id', $proprioIds)
                ->where('statut', StatutDepense::VALIDE->value)
                ->where('organization_id', $orgId);
            $applyPeriode($depProprioQuery);

            foreach ($depProprioQuery->get()->groupBy('beneficiaire_id') as $proprioId => $depenses) {
                $proprioId = (string) $proprioId;
                $fraisParProprio[$proprioId] = ($fraisParProprio[$proprioId] ?? 0.0) + (float) $depenses->sum('montant');
                $motifs = $depenses->pluck('depenseType.libelle')->filter()->unique();
                $motifsParProprio[$proprioId] = trim(
                    ($motifsParProprio[$proprioId] ?? '').(($motifsParProprio[$proprioId] ?? '') !== '' && $motifs->isNotEmpty() ? ', ' : '').$motifs->implode(', '),
                    ', ',
                );
            }
        }

        return [$parts, $fraisParProprio, $motifsParProprio];
    }

    /**
     * @param  array<int, string>  $filtrePeriodes
     * @param  array<int, string>  $filtreStatuts
     * @return Collection<int, array<string, mixed>>
     */
    private function buildExportRows(Collection $parts, array $fraisParProprio, array $motifsParProprio, array $filtrePeriodes, array $filtreStatuts, string $filtreNom, string $filtreTelephone): Collection
    {
        $nomsSites = Site::whereIn('id', $parts->map(fn (CommissionEnveloppePart $p) => $p->enveloppe?->siteResponsableId())->filter()->unique()->values())
            ->pluck('nom', 'id');
        $beneficiairesPrecharges = CommissionEnveloppePart::beneficiairesPrecharges($parts);
        $rows = $parts->groupBy('beneficiaire_id')->map(function (Collection $propParts, string $proprioId) use ($beneficiairesPrecharges, $fraisParProprio, $motifsParProprio, $filtrePeriodes, $nomsSites) {
            $first = $propParts->first();
            $beneficiaire = $beneficiairesPrecharges[$first->beneficiaire_type.'|'.$first->beneficiaire_id] ?? null;
            $partsValidees = $propParts->filter(
                fn (CommissionEnveloppePart $part) => $part->statut !== StatutCommission::CREEE
            );
            $totalBrut = (float) $partsValidees->sum('montant_brut');
            $totalAPayer = (float) $partsValidees->sum(fn (CommissionEnveloppePart $p) => $p->montant_a_payer);
            $totalFrais = $fraisParProprio[$proprioId] ?? 0.0;
            $totalNet = max(0.0, $totalAPayer - $totalFrais);
            $totalVerse = (float) $partsValidees->sum('montant_verse');
            $solde = max(0.0, $totalNet - $totalVerse);
            $buckets = CommissionKpiBuckets::calculer($propParts);

            $vehicules = $propParts->pluck('enveloppe.source.vehicule')
                ->filter()->unique('id')
                ->map(fn ($v) => ['nom' => $v->nom_vehicule, 'immatriculation' => $v->immatriculation])
                ->values();

            $agence = self::agencesResponsables($propParts, $nomsSites);

            $motifs = $motifsParProprio[$proprioId] ?? null;

            $periodeUnique = CommissionPeriodeFilter::codeUnique($filtrePeriodes);
            $periodeLabel = $periodeUnique !== null
                ? PeriodeComptableService::labelForCode($periodeUnique)
                : $propParts->pluck('enveloppe.earned_at')
                    ->filter()
                    ->map(fn ($d) => PeriodeComptableService::labelForCode(
                        PeriodeComptableService::codeForProprietaire(Carbon::parse($d))
                    ))
                    ->unique()->implode(', ');

            $statutCode = match (true) {
                $partsValidees->isEmpty() && $buckets['en_attente_periode'] > 0.009 => StatutCommission::CREEE->value,
                $totalNet > 0 && $totalVerse >= $totalNet => StatutCommission::PAYE->value,
                $totalVerse > 0 => StatutCommission::PARTIEL->value,
                default => StatutCommission::IMPAYE->value,
            };

            return [
                'beneficiaire_id' => $proprioId,
                'beneficiaire_nom' => $beneficiaire?->nom_complet ?? '—',
                'telephone' => $beneficiaire?->telephone,
                'vehicules' => $vehicules->all(),
                'agence' => $agence ?: null,
                'periode' => $periodeLabel,
                'total_genere' => $buckets['total_genere'],
                'total_cumule' => $totalBrut,
                'frais' => $totalFrais,
                'net_valide' => $totalNet,
                'motifs_frais' => $motifs ?: null,
                'deja_paye' => $totalVerse,
                'reste' => $solde,
                'statut_code' => $statutCode,
                'statut' => $statutCode === StatutCommission::CREEE->value
                    ? 'À valider'
                    : StatutCommission::from($statutCode)->label(),
            ];
        });

        $rows = CommissionStatutFilter::appliquer($rows, $filtreStatuts, 'statut_code');

        if ($filtreNom !== '') {
            $s = mb_strtolower($filtreNom);
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['beneficiaire_nom']), $s));
        }

        if ($filtreTelephone !== '') {
            $t = preg_replace('/\s/', '', $filtreTelephone);
            $rows = $rows->filter(fn ($r) => str_contains(preg_replace('/\s/', '', (string) ($r['telephone'] ?? '')), $t));
        }

        return $rows->sortBy('beneficiaire_nom')->values();
    }

    private static function periodesProprietaireBetween(Carbon $from, Carbon $to): array
    {
        $periodes = [];
        $cursor = $from->copy()->startOfMonth();
        $limit = $to->copy()->startOfMonth();

        while ($cursor->lte($limit)) {
            $code = $cursor->format('Y-m').'-M';
            $periodes[] = [
                'code' => $code,
                'label' => PeriodeComptableService::labelForCode($code),
            ];
            $cursor->addMonth();
        }

        return array_reverse($periodes);
    }
}
