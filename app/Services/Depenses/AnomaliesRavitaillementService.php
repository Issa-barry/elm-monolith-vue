<?php

namespace App\Services\Depenses;

use App\Enums\StatutCommandeVente;
use App\Enums\StatutDepense;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\ModuleService;
use App\Services\SiteScopeService;
use App\Support\Depenses\CompteurCommandesRavitaillement as Compteur;
use App\Support\Depenses\DepensePerimetre;
use App\Support\Depenses\RegleRavitaillement;
use App\Support\Periodes\Periode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Carte « Anomalies de ravitaillement » de Stat-Carburant & Pneus (docs/anomalies-ravitaillement.md) :
 * pleins faits avant le nombre de commandes requis depuis le plein précédent. Mesure de la règle
 * DEPCARB-009 (ADR 0080) : le compte vient **uniquement** du compteur partagé
 * (CompteurCommandesRavitaillement : rang de la commande rattachée, ADR 0031) et le seuil de
 * RegleRavitaillement ; jamais de la convention du jour de la fréquence de ravitaillement.
 *
 * Classes d'un plein de la période (date de la dépense), évalué un par un :
 * - **indéterminée** : plein sans commande ; plein précédent sans commande (le dernier plein avant
 *   lui n'a pas de commande, ou un plein sans commande se trouve entre les deux) ; ou compte sous le
 *   seuil alors qu'une vente de l'intervalle a été annulée après le jour du plein ;
 * - **conforme** : premier plein du véhicule, ou compte ≥ seuil ;
 * - **avérée** : compte < seuil, dépense **saisie** après l'activation du contrôle serveur ;
 * - **potentielle** : compte < seuil, saisie avant (tout l'historique antérieur au contrôle).
 *
 * Lecture : les pleins de la période et ceux du **dernier jour de plein** de chaque véhicule avant la
 * période (le plein précédent s'y trouve, et un plein sans commande ce jour-là rend le suivant
 * indéterminé) ; puis, **par lots de véhicules**, leurs commandes depuis la plus ancienne commande de
 * plein précédent utilisée. Le nombre de requêtes ne dépend ni des pleins ni des commandes, seulement
 * du nombre de lots ; la mémoire est bornée par lot.
 *
 * Le compteur suit le véhicule toutes agences confondues ; le filtre agence ne retient que les pleins
 * dont la dépense est de cette agence. Droits D3 (dépenses, ventes, logistique) ; périmètre limité :
 * un véhicule dont un plein ou une commande utilisés sortent du périmètre est exclu entièrement.
 * Seuil actuel appliqué à tout l'historique tant que le paramètre n'est pas historisé.
 */
class AnomaliesRavitaillementService
{
    public const PAR_PAGE = 20;

    /** Véhicules traités ensemble : borne la mémoire des commandes chargées. */
    public const LOT_VEHICULES = 25;

    /**
     * Au-delà de cette fenêtre de commandes (jours), la lecture passe par l'index du véhicule
     * (CompteurCommandesRavitaillement::parVehicule) ; en deçà, MySQL garde son plan (organisation +
     * date de création), plus rapide sur une fenêtre courte.
     */
    public const FENETRE_LONGUE_JOURS = 62;

    public const CONFORME = 'conforme';

    public const AVEREE = 'averee';

    public const POTENTIELLE = 'potentielle';

    public const INDETERMINEE = 'indeterminee';

    public const SANS_COMMANDE = 'sans_commande';

    public const PRECEDENT_SANS_COMMANDE = 'precedent_sans_commande';

    public const ANNULATION_APRES = 'annulation_apres';

    /** @var array<string, array<string, mixed>> une seule évaluation par requête */
    private array $memo = [];

    public function __construct(
        private readonly DepensePerimetre $perimetreDepenses,
        private readonly SiteScopeService $siteScope,
    ) {}

    /** @return array<string, mixed> */
    public function statistiques(User $user, Periode $periode, ?string $agence, ?string $vehicule): array
    {
        $donnees = $this->donnees($user, $periode, $agence, $vehicule);
        if ($donnees['etat'] !== 'ok') {
            return ['etat' => $donnees['etat']];
        }

        $pleins = collect($donnees['pleins']);
        $anomalies = $pleins->whereIn('classe', [self::AVEREE, self::POTENTIELLE]);
        $libelles = $this->libellesAgences($anomalies->pluck('site_id')->filter()->unique()->values()->all());

        return [
            ...$donnees['regle'],
            'etat' => 'ok',
            'vehicules' => $anomalies->pluck('vehicule_id')->unique()->count(),
            'pleins_sous_seuil' => $anomalies->count(),
            'averees' => $anomalies->where('classe', self::AVEREE)->count(),
            'potentielles' => $anomalies->where('classe', self::POTENTIELLE)->count(),
            'indeterminees' => $pleins->where('classe', self::INDETERMINEE)->count(),
            // Dénominateur : pleins dont le compte a été établi (hors premiers pleins et indéterminés).
            'evaluables' => $pleins->where('evaluable', true)->count(),
            'pleins' => $pleins->count(),
            'agences' => $anomalies->groupBy(fn (array $p) => $p['site_id'] ?? '')
                ->map(fn (Collection $l, string $site) => ['label' => $site === '' ? 'Sans agence' : ($libelles[$site] ?? '—'), 'nombre' => $l->count()])
                ->sortByDesc('nombre')->values()->all(),
            'vehicules_exclus' => $donnees['vehicules_exclus'],
        ];
    }

    /**
     * Anomalies et indéterminés de la période, du plus récent au plus ancien, paginés.
     *
     * @return ?array{lignes: list<array<string, mixed>>, page: int, par_page: int, total: int}
     */
    public function detail(User $user, Periode $periode, ?string $agence, ?string $vehicule, int $page = 1): ?array
    {
        $donnees = $this->donnees($user, $periode, $agence, $vehicule);
        if ($donnees['etat'] !== 'ok') {
            return null;
        }

        $lignes = collect($donnees['pleins'])
            ->where('classe', '!=', self::CONFORME)
            ->sortBy([['date', 'desc'], ['depense_id', 'desc']])
            ->values();
        $page = max(1, $page);

        return [
            'lignes' => $this->presenter($lignes->slice(($page - 1) * self::PAR_PAGE, self::PAR_PAGE)->values()->all(), $donnees['regle']['seuil']),
            'page' => $page,
            'par_page' => self::PAR_PAGE,
            'total' => $lignes->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function donnees(User $user, Periode $periode, ?string $agence, ?string $vehicule): array
    {
        $cle = implode('|', [$user->id, $periode->debut?->toDateString(), $periode->fin?->toDateString(), $agence, $vehicule]);

        return $this->memo[$cle] ??= $this->calculer($user, $periode, $agence, $vehicule);
    }

    /** @return array<string, mixed> */
    private function calculer(User $user, Periode $periode, ?string $agence, ?string $vehicule): array
    {
        if (! $this->aLesDroits($user)) {
            return ['etat' => 'droits'];
        }

        $orgId = (string) $user->organization_id;
        $seuil = RegleRavitaillement::seuil($orgId);
        $controleDepuis = RegleRavitaillement::controleEnVigueurDepuis($orgId);
        $resultat = [
            'etat' => 'ok',
            'regle' => [
                'seuil' => $seuil,
                'seuil_historise' => false,
                'controle_actif' => RegleRavitaillement::actif($orgId),
                'controle_depuis' => $controleDepuis?->toDateString(),
            ],
            'pleins' => [],
            'vehicules_exclus' => false,
        ];

        $types = Compteur::typesControles($orgId);
        $parVehicule = $this->chronologie($orgId, $types, $periode, $vehicule);
        $limite = ! $user->voitToutesLesAgences();
        $sites = $limite ? $this->siteScope->accessibleSiteIds($user)->map(fn ($id) => (string) $id)->flip() : collect();
        $depuisControle = $controleDepuis?->toDateTimeString();

        // Ventes annulées : peu nombreuses, lues en une fois (index organisation + statut).
        $annuleesParVehicule = $this->ventesAnnulees($orgId, $parVehicule->keys()->map(fn ($v) => (string) $v)->values()->all());

        $evalues = [];
        foreach ($parVehicule->keys()->chunk(self::LOT_VEHICULES) as $lot) {
            $lot = $lot->map(fn ($v) => (string) $v)->values()->all();
            $precedents = [];
            foreach ($lot as $v) {
                $precedents += $this->precedents($parVehicule->get($v));
            }
            // Périmètre limité : un véhicule dont un plein utilisé (plein de la période ou plein
            // précédent) est invisible est exclu avant toute lecture de ses commandes.
            if ($limite) {
                $visibles = $this->pleinsVisibles($user, $orgId, $types, $parVehicule->only($lot));
                $lot = array_values(array_filter($lot, function (string $v) use ($parVehicule, $precedents, $visibles, &$resultat) {
                    $dePeriode = collect($parVehicule->get($v))->where('periode', true);
                    $visible = $dePeriode->pluck('depense_id')
                        ->concat($dePeriode->map(fn ($p) => $precedents[$p['depense_id']]['depense_id'] ?? null)->filter())
                        ->every(fn ($id) => $visibles->has($id));
                    $resultat['vehicules_exclus'] = $resultat['vehicules_exclus'] || ! $visible;

                    return $visible;
                }));
                if ($lot === []) {
                    continue;
                }
            }
            $plusAncien = collect($lot)->flatMap(fn ($v) => collect($parVehicule->get($v))->where('periode', true)
                ->map(fn ($p) => $precedents[$p['depense_id']]['rang'] ?? null))->filter()->min();
            $depuis = $plusAncien === null ? null : CarbonImmutable::parse(substr($plusAncien, 0, 19));
            $longue = $depuis === null || $depuis->lt(CarbonImmutable::now()->subDays(self::FENETRE_LONGUE_JOURS));
            $commandes = Compteur::commandes($orgId, $lot, $depuis, $longue);
            $horsAgences = $limite ? $this->commandesHorsAgences($orgId, $lot, $depuis, $longue, $sites->keys()->all()) : collect();

            foreach ($lot as $v) {
                $evalues[$v] = [];
                $rangs = array_column($commandes->get($v, []), 'rang');
                $sansCommande = collect($parVehicule->get($v))->whereNull('rang')->pluck('date')->all();
                $utilises = ['pleins' => [], 'de' => null, 'a' => null];
                foreach ($parVehicule->get($v) as $p) {
                    if (! $p['periode']) {
                        continue;
                    }
                    $q = $precedents[$p['depense_id']] ?? null;
                    [$classe, $motif, $compte, $evaluable] = $this->classer($p, $q, $sansCommande, $commandes->get($v, []), $rangs, $annuleesParVehicule->get($v, collect()), $seuil, $depuisControle);
                    $utilises['pleins'][] = $p['depense_id'];
                    if ($q !== null && $p['rang'] !== null) {
                        $utilises['pleins'][] = $q['depense_id'];
                        $utilises['de'] = $utilises['de'] === null ? $q['rang'] : min($utilises['de'], $q['rang']);
                        $utilises['a'] = $utilises['a'] === null ? $p['rang'] : max($utilises['a'], $p['rang']);
                    }
                    $evalues[$v][] = [...$p, 'classe' => $classe, 'motif' => $motif, 'compte' => $compte, 'evaluable' => $evaluable];
                }
                if ($limite && $this->commandeHorsPerimetre($utilises, $horsAgences->get($v, collect()))) {
                    $resultat['vehicules_exclus'] = true;
                    unset($evalues[$v]);
                }
            }
        }

        $resultat['pleins'] = array_values(array_filter(
            array_merge(...array_values($evalues)),
            fn (array $p) => $agence === null || $p['site_id'] === $agence,
        ));

        return $resultat;
    }

    /**
     * Pleins de la période et pleins du dernier jour de plein de chaque véhicule avant la période,
     * avec le rang et la référence de leur commande rattachée, groupés par véhicule.
     *
     * @param  list<string>  $types
     * @return Collection<string, list<array<string, mixed>>>
     */
    private function chronologie(string $orgId, array $types, Periode $periode, ?string $vehicule): Collection
    {
        $lire = fn (Builder $q, bool $dansPeriode) => $q
            ->leftJoin('commandes_ventes as cv', 'cv.id', '=', 'd.commande_vente_id')
            ->leftJoin('transferts_logistiques as tl', 'tl.id', '=', 'd.transfert_logistique_id')
            ->get([
                'd.id', 'd.beneficiaire_id', 'd.date_depense', 'd.montant', 'd.site_id', 'd.statut', 'd.created_at',
                'cv.id as cv_id', 'cv.created_at as cv_cree', 'cv.reference as cv_ref',
                'tl.id as tl_id', 'tl.created_at as tl_cree', 'tl.reference as tl_ref',
            ])
            ->map(fn (object $l) => self::ligne($l, $dansPeriode));

        $dansPeriode = $lire($periode->appliquer(Compteur::pleins($orgId, $types), 'd.date_depense', true)
            ->when($vehicule, fn (Builder $q) => $q->where('d.beneficiaire_id', $vehicule)), true);
        $vehicules = $dansPeriode->pluck('vehicule_id')->unique()->values()->all();

        $avant = collect();
        if ($periode->debut !== null && $vehicules !== []) {
            $derniersJours = Compteur::pleins($orgId, $types)
                ->whereIn('d.beneficiaire_id', $vehicules)
                ->where('d.date_depense', '<', $periode->debut->toDateString())
                ->groupBy('d.beneficiaire_id')
                ->selectRaw('d.beneficiaire_id as vehicule, MAX(d.date_depense) as jour')
                ->get();
            if ($derniersJours->isNotEmpty()) {
                $avant = $lire(Compteur::pleins($orgId, $types)->where(function (Builder $q) use ($derniersJours) {
                    foreach ($derniersJours as $d) {
                        // Valeur exacte rendue par MAX (SQLite stocke aussi l'heure de la date).
                        $q->orWhere(fn (Builder $w) => $w->where('d.beneficiaire_id', $d->vehicule)->where('d.date_depense', $d->jour));
                    }
                }), false);
            }
        }

        return $avant->concat($dansPeriode)->groupBy('vehicule_id')->map(fn (Collection $l) => $l->values()->all());
    }

    /** @return array<string, mixed> */
    private static function ligne(object $l, bool $dansPeriode): array
    {
        [$commande, $cree, $reference] = $l->cv_id !== null
            ? [(string) $l->cv_id, $l->cv_cree, $l->cv_ref]
            : [$l->tl_id !== null ? (string) $l->tl_id : null, $l->tl_cree, $l->tl_ref];

        return [
            'depense_id' => (string) $l->id,
            'vehicule_id' => (string) $l->beneficiaire_id,
            'date' => substr((string) $l->date_depense, 0, 10),
            'montant' => (float) $l->montant,
            'site_id' => $l->site_id === null ? null : (string) $l->site_id,
            'statut' => (string) $l->statut,
            'cree_le' => substr((string) $l->created_at, 0, 19),
            'rang' => $commande === null ? null : Compteur::rang($cree, $commande),
            'reference' => $reference,
            'periode' => $dansPeriode,
        ];
    }

    /**
     * Plein rattaché précédent (dans l'ordre des rangs) de chaque plein rattaché de la période.
     *
     * @param  list<array<string, mixed>>  $pleins  pleins chargés d'un véhicule
     * @return array<string, array<string, mixed>> par identifiant de dépense
     */
    private function precedents(array $pleins): array
    {
        $rattaches = collect($pleins)->whereNotNull('rang')->sortBy([['rang', 'asc'], ['depense_id', 'asc']])->values()->all();
        $precedents = [];
        foreach ($rattaches as $i => $p) {
            if ($p['periode'] && $i > 0) {
                $precedents[$p['depense_id']] = $rattaches[$i - 1];
            }
        }

        return $precedents;
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  ?array<string, mixed>  $q  plein rattaché précédent
     * @param  list<string>  $sansCommande  dates des pleins sans commande chargés du véhicule
     * @param  list<array{type: string, id: string, rang: string}>  $commandes
     * @param  list<string>  $rangs  rangs des commandes, triés
     * @param  Collection<int, array{rang: string, annulee_le: string}>  $annulees
     * @return array{0: string, 1: ?string, 2: ?int, 3: bool}
     */
    private function classer(array $p, ?array $q, array $sansCommande, array $commandes, array $rangs, Collection $annulees, int $seuil, ?string $depuisControle): array
    {
        if ($p['rang'] === null) {
            return [self::INDETERMINEE, self::SANS_COMMANDE, null, false];
        }
        if ($q === null) {
            // Aucun plein rattaché avant lui : premier plein, sauf si un plein sans commande le précède.
            $avant = array_filter($sansCommande, fn (string $d) => $d <= $p['date']);

            return $avant === [] ? [self::CONFORME, null, null, false] : [self::INDETERMINEE, self::PRECEDENT_SANS_COMMANDE, null, false];
        }
        if (array_filter($sansCommande, fn (string $d) => $d >= $q['date'] && $d <= $p['date']) !== []) {
            return [self::INDETERMINEE, self::PRECEDENT_SANS_COMMANDE, null, false];
        }

        // Compte du compteur partagé, sur les seules commandes de l'intervalle (rangs triés).
        $de = self::positionApres($rangs, $q['rang']);
        $a = self::positionApres($rangs, $p['rang']);
        $compte = Compteur::compter(array_slice($commandes, $de, max(0, $a - $de)), $q['rang'], $p['rang']);
        if ($compte >= $seuil) {
            return [self::CONFORME, null, $compte, true];
        }
        // Une vente de l'intervalle annulée après le jour du plein comptait à sa saisie.
        if ($annulees->contains(fn (array $c) => $c['rang'] > $q['rang'] && $c['rang'] <= $p['rang'] && $c['annulee_le'] > $p['date'])) {
            return [self::INDETERMINEE, self::ANNULATION_APRES, $compte, false];
        }
        $averee = $depuisControle !== null && $p['cree_le'] >= $depuisControle;

        return [$averee ? self::AVEREE : self::POTENTIELLE, null, $compte, true];
    }

    /** Nombre de rangs ≤ `$rang` dans la liste triée (recherche dichotomique). */
    private static function positionApres(array $rangs, string $rang): int
    {
        [$bas, $haut] = [0, count($rangs)];
        while ($bas < $haut) {
            $milieu = intdiv($bas + $haut, 2);
            if ($rangs[$milieu] <= $rang) {
                $bas = $milieu + 1;
            } else {
                $haut = $milieu;
            }
        }

        return $bas;
    }

    /**
     * Ventes annulées des véhicules, avec leur rang et le jour de leur annulation.
     *
     * @param  list<string>  $vehicules
     * @return Collection<string, Collection<int, array{rang: string, annulee_le: string}>>
     */
    private function ventesAnnulees(string $orgId, array $vehicules): Collection
    {
        return DB::table('commandes_ventes')
            ->where('organization_id', $orgId)
            ->whereIn('vehicule_id', $vehicules)
            ->whereNull('deleted_at')
            ->whereIn('statut', [StatutCommandeVente::ANNULEE->value, StatutCommandeVente::ANNULEE_ERREUR_SAISIE->value])
            ->whereNotNull('annulee_at')
            ->get(['id', 'vehicule_id', 'created_at', 'annulee_at'])
            ->map(fn (object $l) => [
                'vehicule' => (string) $l->vehicule_id,
                'rang' => Compteur::rang($l->created_at, (string) $l->id),
                'annulee_le' => substr((string) $l->annulee_at, 0, 10),
            ])
            ->groupBy('vehicule');
    }

    /**
     * Pleins chargés du lot que l'utilisateur peut voir (DepensePerimetre).
     *
     * @param  list<string>  $types
     * @param  Collection<string, list<array<string, mixed>>>  $pleins
     * @return Collection<string, int> identifiants visibles (clés)
     */
    private function pleinsVisibles(User $user, string $orgId, array $types, Collection $pleins): Collection
    {
        $ids = $pleins->flatten(1)->pluck('depense_id')->all();

        return $this->perimetreDepenses->appliquer(Compteur::pleins($orgId, $types)->whereIn('d.id', $ids), $user, 'd.site_id', 'd.user_id')
            ->pluck('d.id')->map(fn ($id) => (string) $id)->flip();
    }

    /**
     * Commandes comptées des véhicules dont l'agence est hors des agences de l'utilisateur (vente :
     * son agence ; transfert : agence de départ, comme la fréquence de ravitaillement et
     * Stat-Véhicules). Seules ces commandes sont rapatriées : le filtre est fait par la base.
     *
     * @param  list<string>  $vehicules
     * @param  list<string>  $sites  agences de l'utilisateur
     * @return Collection<string, Collection<int, string>> rangs par véhicule
     */
    private function commandesHorsAgences(string $orgId, array $vehicules, ?CarbonImmutable $depuis, bool $longue, array $sites): Collection
    {
        $lire = fn (string $table, string $colonne, array $annules) => DB::table($table)
            ->when($longue, fn (Builder $q) => Compteur::parVehicule($q, $table))
            ->where('organization_id', $orgId)
            ->whereIn('vehicule_id', $vehicules)
            ->whereNull('deleted_at')
            ->whereNotIn('statut', $annules)
            ->when($depuis, fn (Builder $q) => $q->where('created_at', '>=', $depuis->toDateTimeString()))
            ->where(fn (Builder $q) => $q->whereNull($colonne)->orWhereNotIn($colonne, $sites === [] ? [''] : $sites))
            ->get(['id', 'vehicule_id', 'created_at'])
            ->map(fn (object $l) => ['vehicule' => (string) $l->vehicule_id, 'rang' => Compteur::rang($l->created_at, (string) $l->id)]);

        return $lire('commandes_ventes', 'site_id', [StatutCommandeVente::ANNULEE->value, StatutCommandeVente::ANNULEE_ERREUR_SAISIE->value])
            ->concat($lire('transferts_logistiques', 'site_source_id', [StatutTransfert::ANNULE->value]))
            ->groupBy('vehicule')
            ->map(fn (Collection $l) => $l->pluck('rang'));
    }

    /**
     * Vrai si une commande hors des agences de l'utilisateur se trouve dans l'intervalle de rangs
     * utilisé par le calcul du véhicule.
     *
     * @param  array{pleins: list<string>, de: ?string, a: ?string}  $utilises
     * @param  Collection<int, string>  $horsAgences  rangs des commandes hors de ses agences
     */
    private function commandeHorsPerimetre(array $utilises, Collection $horsAgences): bool
    {
        return $utilises['de'] !== null
            && $horsAgences->contains(fn (string $rang) => $rang > $utilises['de'] && $rang <= $utilises['a']);
    }

    /**
     * Lignes affichées d'une page : véhicule, agence et statut lisibles, compte, seuil et écart.
     *
     * @param  list<array<string, mixed>>  $pleins
     * @return list<array<string, mixed>>
     */
    private function presenter(array $pleins, int $seuil): array
    {
        if ($pleins === []) {
            return [];
        }
        $vehicules = Vehicule::withTrashed()->whereIn('id', array_unique(array_column($pleins, 'vehicule_id')))
            ->get(['id', 'nom_vehicule', 'immatriculation', 'deleted_at'])->keyBy(fn (Vehicule $v) => (string) $v->id);
        $agences = $this->libellesAgences(array_values(array_filter(array_unique(array_column($pleins, 'site_id')))));

        return array_map(function (array $p) use ($vehicules, $agences, $seuil) {
            $v = $vehicules->get($p['vehicule_id']);
            $anomalie = in_array($p['classe'], [self::AVEREE, self::POTENTIELLE], true);

            return [
                'depense_id' => $p['depense_id'],
                'date' => $p['date'],
                'montant' => $p['montant'],
                'statut' => $p['statut'],
                'statut_label' => StatutDepense::from($p['statut'])->label(),
                'vehicule' => $v === null ? null : [
                    'id' => (string) $v->id,
                    'nom' => (string) $v->nom_vehicule,
                    'immatriculation' => $v->immatriculation,
                    'supprime' => $v->deleted_at !== null,
                ],
                'agence' => $p['site_id'] === null ? 'Sans agence' : ($agences[$p['site_id']] ?? '—'),
                'reference' => $p['reference'],
                'compte' => $p['compte'],
                'seuil' => $seuil,
                // Commandes manquantes : seulement pour une anomalie (compte établi sous le seuil).
                'ecart' => $anomalie ? $seuil - $p['compte'] : null,
                'classe' => $p['classe'],
                'motif' => $p['motif'],
            ];
        }, $pleins);
    }

    /**
     * @param  list<string>  $sites
     * @return array<string, string>
     */
    private function libellesAgences(array $sites): array
    {
        return $sites === [] ? [] : DB::table('sites')->whereIn('id', $sites)->pluck('nom', 'id')
            ->mapWithKeys(fn ($nom, $id) => [(string) $id => (string) $nom])->all();
    }

    /** D3 : les trois domaines lus par le calcul, permission et module actif (comme la fréquence). */
    private function aLesDroits(User $user): bool
    {
        $organisation = $user->organization;

        return $organisation !== null
            && $user->can('depenses.read') && ModuleService::isActive(ModuleFeature::DEPENSES, $organisation)
            && $user->can('ventes.read') && ModuleService::isActive(ModuleFeature::VENTES, $organisation)
            && $user->can('logistique.read') && ModuleService::isActive(ModuleFeature::LOGISTIQUE, $organisation);
    }
}
