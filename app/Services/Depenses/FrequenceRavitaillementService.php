<?php

namespace App\Services\Depenses;

use App\Enums\CategorieDepense;
use App\Enums\StatutDepense;
use App\Features\ModuleFeature;
use App\Models\User;
use App\Services\ModuleService;
use App\Services\SiteScopeService;
use App\Support\Depenses\DepensePerimetre;
use App\Support\Periodes\Periode;
use App\Support\Vehicules\RotationsVehicule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fréquence de ravitaillement d'un véhicule, Stat-Carburant & Pneus (docs/tableau-de-bord-carburant-pneus.md,
 * règles FREQ-001 à FREQ-008) : nombre de voyages effectués entre deux pleins **enregistrés dans
 * Dépenses**. Ce n'est pas une mesure de consommation (ni litres, ni distance).
 *
 * - Plein : dépense **validée** d'un type Carburant véhicules, bénéficiaire le véhicule ; les pleins
 *   d'un même jour forment un seul ravitaillement journalier, montants additionnés (D4).
 * - Voyage : rotation de Stat-Véhicules (RotationsVehicule), sans regroupement de départs (D1).
 * - Convention du jour (D2) : les voyages d'un intervalle sont ceux des jours [plein précédent,
 *   plein suivant[ ; les dépenses et les transferts n'ont pas d'heure.
 * - Un intervalle appartient à la période par son plein de fin ; son plein de début peut précéder la
 *   période. L'intervalle en cours (dernier plein → aujourd'hui) n'est jamais compté.
 * - Signalement (D5) : intervalle de plus de SEUIL_JOURS jours ou sans voyage ; toujours compté.
 * - Droits (D3) : `depenses.read`, `ventes.read`, `logistique.read` et les trois modules. Sans la
 *   vision de toutes les agences, le calcul n'est rendu que si chaque plein et chaque rotation
 *   utilisés sont dans le périmètre de l'utilisateur ; sinon aucun chiffre n'est renvoyé.
 */
class FrequenceRavitaillementService
{
    /** Intervalle signalé au-delà de ce nombre de jours (strictement supérieur, D5). */
    public const SEUIL_JOURS = 7;

    public const PAR_PAGE = 20;

    public const ETAT_OK = 'ok';

    public const ETAT_DROITS = 'droits';

    public const ETAT_HORS_PERIMETRE = 'hors_perimetre';

    /** @var array<string, array<string, mixed>> données d'un véhicule, calculées une fois par requête */
    private array $memo = [];

    public function __construct(
        private readonly DepensePerimetre $perimetreDepenses,
        private readonly SiteScopeService $siteScope,
    ) {}

    /**
     * Statistiques : médiane, moyenne, répartition de toutes les valeurs constatées, signalements et
     * intervalle en cours. Hors droits ou hors périmètre : l'état seul, sans aucun chiffre.
     *
     * @param  list<string>  $types  identifiants des types Carburant véhicules de l'organisation
     * @return array<string, mixed>
     */
    public function statistiques(User $user, string $vehicule, array $types, Periode $periode, ?CarbonImmutable $maintenant = null): array
    {
        $donnees = $this->donnees($user, $vehicule, $types, $periode, $maintenant ?? CarbonImmutable::now());
        if ($donnees['etat'] !== self::ETAT_OK) {
            return ['etat' => $donnees['etat']];
        }

        $voyages = array_column($donnees['intervalles'], 'voyages');
        sort($voyages);
        $repartition = array_count_values($voyages);
        ksort($repartition);

        return [
            'etat' => self::ETAT_OK,
            'intervalles' => count($voyages),
            'mediane' => self::mediane($voyages),
            'moyenne' => $voyages === [] ? null : round(array_sum($voyages) / count($voyages), 1),
            'repartition' => array_map(
                fn (int $v, int $n) => ['voyages' => $v, 'nombre' => $n],
                array_keys($repartition),
                array_values($repartition),
            ),
            'longs' => count(array_filter($donnees['intervalles'], fn ($i) => $i['long'])),
            'sans_voyage' => count(array_filter($donnees['intervalles'], fn ($i) => $i['sans_voyage'])),
            'en_cours' => $donnees['en_cours'],
            'seuil_jours' => self::SEUIL_JOURS,
        ];
    }

    /**
     * Historique des intervalles, du plus récent au plus ancien, paginé. null hors droits ou hors
     * périmètre.
     *
     * @param  list<string>  $types
     * @return ?array{lignes: list<array<string, mixed>>, page: int, par_page: int, total: int}
     */
    public function intervalles(User $user, string $vehicule, array $types, Periode $periode, int $page = 1, ?CarbonImmutable $maintenant = null): ?array
    {
        $donnees = $this->donnees($user, $vehicule, $types, $periode, $maintenant ?? CarbonImmutable::now());
        if ($donnees['etat'] !== self::ETAT_OK) {
            return null;
        }

        $lignes = array_reverse($donnees['intervalles']);
        $page = max(1, $page);

        return [
            'lignes' => array_values(array_slice($lignes, ($page - 1) * self::PAR_PAGE, self::PAR_PAGE)),
            'page' => $page,
            'par_page' => self::PAR_PAGE,
            'total' => count($lignes),
        ];
    }

    /**
     * Pleins journaliers, rotations par jour, contrôle du périmètre et intervalles du véhicule.
     *
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    private function donnees(User $user, string $vehicule, array $types, Periode $periode, CarbonImmutable $maintenant): array
    {
        $cle = implode('|', [$user->id, $vehicule, implode(',', $types), $periode->debut?->toDateString(), $periode->fin?->toDateString(), $maintenant->toDateString()]);

        return $this->memo[$cle] ??= $this->calculer($user, $vehicule, $types, $periode, $maintenant);
    }

    /**
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    private function calculer(User $user, string $vehicule, array $types, Periode $periode, CarbonImmutable $maintenant): array
    {
        if (! $this->aLesDroits($user)) {
            return ['etat' => self::ETAT_DROITS];
        }

        $orgId = (string) $user->organization_id;
        $aujourdhui = $maintenant->startOfDay();
        $pleins = $this->pleinsJournaliers($orgId, $vehicule, $types, $periode);
        $enCours = $pleins !== [] && ($periode->fin === null || $periode->fin->startOfDay()->gte($aujourdhui));

        // Rien à calculer ni à montrer : aucun chiffre n'est lu au-delà des pleins eux-mêmes.
        if ($pleins === [] || (! $enCours && count($pleins) < 2)) {
            return ['etat' => self::ETAT_OK, 'intervalles' => [], 'en_cours' => null];
        }

        // Fenêtre des voyages utilisés : du premier plein à la veille du dernier (les voyages du jour
        // du dernier plein appartiennent à l'intervalle suivant), ou jusqu'à aujourd'hui avec
        // l'intervalle en cours.
        $debut = CarbonImmutable::parse($pleins[0]['date']);
        $fin = $enCours ? $aujourdhui : CarbonImmutable::parse($pleins[array_key_last($pleins)]['date'])->subDay();
        $fenetre = Periode::entre($debut, $fin->lt($debut) ? $debut : $fin);
        $rotations = $this->rotations($orgId, $vehicule, $fenetre);

        if (! $user->voitToutesLesAgences() && $this->horsPerimetre($user, $orgId, $vehicule, $types, $fenetre, $pleins, $rotations)) {
            return ['etat' => self::ETAT_HORS_PERIMETRE];
        }

        $parJour = [];
        foreach ($rotations as $r) {
            $parJour[$r['jour']] = ($parJour[$r['jour']] ?? 0) + $r['nombre'];
        }
        $voyagesEntre = fn (string $de, ?string $avant) => array_sum(array_filter(
            $parJour,
            fn (string $jour) => $jour >= $de && ($avant === null || $jour < $avant),
            ARRAY_FILTER_USE_KEY,
        ));

        $intervalles = [];
        for ($i = 1; $i < count($pleins); $i++) {
            $precedent = $pleins[$i - 1];
            $suivant = $pleins[$i];
            $jours = (int) CarbonImmutable::parse($precedent['date'])->diffInDays(CarbonImmutable::parse($suivant['date']));
            $voyages = $voyagesEntre($precedent['date'], $suivant['date']);
            $intervalles[] = [
                'precedent' => $precedent,
                'suivant' => $suivant,
                'jours' => $jours,
                'voyages' => $voyages,
                'long' => $jours > self::SEUIL_JOURS,
                'sans_voyage' => $voyages === 0,
            ];
        }

        $dernier = $pleins[array_key_last($pleins)];

        return [
            'etat' => self::ETAT_OK,
            'intervalles' => $intervalles,
            'en_cours' => $enCours ? [
                'depuis' => $dernier['date'],
                'jours' => (int) CarbonImmutable::parse($dernier['date'])->diffInDays($aujourdhui),
                'voyages' => $voyagesEntre($dernier['date'], null),
            ] : null,
        ];
    }

    /** D3 : les trois domaines lus par le calcul, permission et module actif. */
    private function aLesDroits(User $user): bool
    {
        $organisation = $user->organization;

        return $organisation !== null
            && $user->can('depenses.read') && ModuleService::isActive(ModuleFeature::DEPENSES, $organisation)
            && $user->can('ventes.read') && ModuleService::isActive(ModuleFeature::VENTES, $organisation)
            && $user->can('logistique.read') && ModuleService::isActive(ModuleFeature::LOGISTIQUE, $organisation);
    }

    /**
     * Pleins validés du véhicule regroupés par jour (D4), triés : ceux de la période, précédés du
     * dernier jour de plein avant la période (plein de début du premier intervalle).
     *
     * @param  list<string>  $types
     * @return list<array{date: string, montant: float, nombre: int, depense_id: string}>
     */
    private function pleinsJournaliers(string $orgId, string $vehicule, array $types, Periode $periode): array
    {
        if ($types === []) {
            return [];
        }

        $parJour = fn (Builder $q) => $q
            ->groupBy('d.date_depense')
            ->select('d.date_depense')
            ->selectRaw('SUM(d.montant) as montant, COUNT(*) as nombre, MIN(d.id) as depense_id');

        $avant = null;
        if ($periode->debut !== null) {
            $avant = $parJour($this->pleins($orgId, $vehicule, $types))
                ->where('d.date_depense', '<', $periode->debut->toDateString())
                ->orderByDesc('d.date_depense')
                ->first();
        }

        $dansPeriode = $parJour($periode->appliquer($this->pleins($orgId, $vehicule, $types), 'd.date_depense', true))
            ->orderBy('d.date_depense')
            ->get();

        return collect($avant ? [$avant] : [])
            ->concat($dansPeriode)
            ->map(fn ($l) => [
                'date' => substr((string) $l->date_depense, 0, 10),
                'montant' => (float) $l->montant,
                'nombre' => (int) $l->nombre,
                'depense_id' => (string) $l->depense_id,
            ])
            ->values()
            ->all();
    }

    /** @param  list<string>  $types */
    private function pleins(string $orgId, string $vehicule, array $types): Builder
    {
        return DB::table('depenses as d')
            ->where('d.organization_id', $orgId)
            ->where('d.beneficiaire_type', CategorieDepense::VEHICULE->value)
            ->where('d.beneficiaire_id', $vehicule)
            ->whereNull('d.deleted_at')
            ->where('d.statut', StatutDepense::VALIDE->value)
            ->whereIn('d.depense_type_id', $types);
    }

    /**
     * Rotations du véhicule dans la fenêtre, par jour et agence de l'opération (vente : agence de la
     * vente ; transfert : agence de départ, comme Stat-Véhicules).
     *
     * @return Collection<int, array{jour: string, site_id: ?string, nombre: int}>
     */
    private function rotations(string $orgId, string $vehicule, Periode $fenetre): Collection
    {
        $ventes = DB::table('commandes_ventes as cv')
            ->where('cv.organization_id', $orgId)
            ->where('cv.vehicule_id', $vehicule);
        RotationsVehicule::ventesPartiesDans($ventes, $fenetre);
        $ventes = $ventes
            ->selectRaw('DATE('.RotationsVehicule::departVente().') as jour, cv.site_id as site_id, COUNT(*) as nombre')
            ->groupBy('jour', 'cv.site_id')
            ->get();

        $transferts = DB::table('transferts_logistiques as t')
            ->where('t.organization_id', $orgId)
            ->where('t.vehicule_id', $vehicule);
        RotationsVehicule::transfertsPartisDans($transferts, $fenetre);
        $transferts = $transferts
            ->selectRaw('t.date_depart_reelle as jour, t.site_source_id as site_id, COUNT(*) as nombre')
            ->groupBy('t.date_depart_reelle', 't.site_source_id')
            ->get();

        return $ventes->concat($transferts)->map(fn ($l) => [
            'jour' => substr((string) $l->jour, 0, 10),
            'site_id' => $l->site_id === null ? null : (string) $l->site_id,
            'nombre' => (int) $l->nombre,
        ])->values();
    }

    /**
     * Vrai si un plein ou une rotation utilisés sortent du périmètre de l'utilisateur : pleins hors
     * DepensePerimetre, ventes ou transferts d'une agence hors de ses agences (SiteScopeService).
     *
     * @param  list<string>  $types
     * @param  list<array{date: string, montant: float, nombre: int, depense_id: string}>  $pleins
     * @param  Collection<int, array{jour: string, site_id: ?string, nombre: int}>  $rotations
     */
    private function horsPerimetre(User $user, string $orgId, string $vehicule, array $types, Periode $fenetre, array $pleins, Collection $rotations): bool
    {
        $sites = $this->siteScope->accessibleSiteIds($user)->map(fn ($id) => (string) $id)->all();
        if ($rotations->contains(fn ($r) => $r['site_id'] === null || ! in_array($r['site_id'], $sites, true))) {
            return true;
        }

        $visibles = $this->perimetreDepenses->appliquer(
            Periode::entre(CarbonImmutable::parse($pleins[0]['date']), CarbonImmutable::parse($pleins[array_key_last($pleins)]['date']))
                ->appliquer($this->pleins($orgId, $vehicule, $types), 'd.date_depense', true),
            $user,
            'd.site_id',
            'd.user_id',
        )->count();

        return $visibles !== array_sum(array_column($pleins, 'nombre'));
    }

    /** @param  list<int>  $valeurs  triées */
    private static function mediane(array $valeurs): ?float
    {
        $n = count($valeurs);
        if ($n === 0) {
            return null;
        }
        $milieu = intdiv($n, 2);

        return $n % 2 === 1 ? (float) $valeurs[$milieu] : ($valeurs[$milieu - 1] + $valeurs[$milieu]) / 2;
    }
}
