<?php

namespace App\Services\Depenses;

use App\Enums\CategorieDepense;
use App\Enums\StatutDepense;
use App\Models\Site;
use App\Models\User;
use App\Models\Vehicule;
use App\Support\Depenses\DepensePerimetre;
use App\Support\Depenses\SuiviCarburantPneus;
use App\Support\Periodes\Periode;
use App\Support\Periodes\TranchesPeriode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tableau de bord Stat-Carburant & Pneus (docs/tableau-de-bord-carburant-pneus.md) : strictement
 * consultatif, il lit les dépenses des types suivis (SuiviCarburantPneus, codes exacts) et ne
 * modifie ni leur circuit de validation ni leur comptabilisation.
 *
 * Règles (V1, 02/12/2026) :
 * - montants et nombres financiers : dépenses **validées** seulement ; les dépenses **soumises**
 *   sont affichées à part (en attente) ; brouillons, rejetées, annulées et supprimées exclues ;
 * - date de référence `date_depense`, bornes de la période incluses ; agence = agence de la
 *   dépense (`site_id`) ; véhicule = bénéficiaire Véhicule de la dépense ;
 * - les rubriques d'une section ne se mélangent jamais (achats de pneus et « Pneumatique ») ;
 * - aucune quantité, aucun prix unitaire : la dépense n'en enregistre pas.
 *
 * Périmètre : DepensePerimetre::appliquer, à l'identique de la liste des dépenses et de
 * Stat-Dépenses. Toutes les sommes sont agrégées en SQL ; aucune dépense n'est chargée, sauf la page
 * d'historique affichée.
 */
class TableauDeBordCarburantPneusService
{
    /** Périodes proposées : celles des autres tableaux de bord, dates libres comprises. */
    public const PERIODES = Periode::TABLEAU_DE_BORD;

    /** Lignes par page d'historique. */
    public const PAR_PAGE = 20;

    /** Index (organization_id, statut, date_depense, …), couvrant pour les sommes (cf. Stat-Dépenses). */
    private const INDEX_PERIODE = 'depenses_organization_id_statut_date_depense_index';

    public function __construct(
        private readonly DepensePerimetre $perimetre,
    ) {}

    /**
     * Agences du filtre : celles du filtre Agence de la liste des dépenses. Seule liste acceptée
     * pour `site_id`.
     *
     * @return list<array{value: string, label: string}>
     */
    public function agencesProposees(User $user): array
    {
        return array_map(
            fn (array $s) => ['value' => $s['id'], 'label' => $s['nom']],
            $this->perimetre->sitesProposes($user),
        );
    }

    /** Vrai si l'utilisateur voit les dépenses de toutes les agences (sinon : périmètre limité). */
    public function voitToutesLesAgences(User $user): bool
    {
        return $this->perimetre->voitToutesLesAgences($user);
    }

    /**
     * Véhicules du filtre : ceux de l'organisation (non supprimés). Seule liste acceptée pour
     * `vehicule_id` ; le filtre ne fait que restreindre le périmètre des dépenses.
     *
     * @return list<array{value: string, label: string}>
     */
    public function vehiculesProposes(User $user): array
    {
        return Vehicule::query()
            ->where('organization_id', $user->organization_id)
            ->orderBy('nom_vehicule')
            ->get(['id', 'nom_vehicule', 'immatriculation'])
            ->map(fn (Vehicule $v) => [
                'value' => (string) $v->id,
                'label' => $v->immatriculation ? "{$v->nom_vehicule} · {$v->immatriculation}" : (string) $v->nom_vehicule,
            ])
            ->values()
            ->all();
    }

    /**
     * Types suivis de l'organisation, par section puis rubrique, retrouvés par leur code exact.
     * Types désactivés ou supprimés compris : une dépense ancienne garde son type.
     *
     * @return array<string, array<string, array{ids: list<string>, libelles: list<string>}>>
     */
    public function typesSuivis(string $organizationId): array
    {
        $types = DB::table('depense_types')
            ->where('organization_id', $organizationId)
            ->whereIn('code', SuiviCarburantPneus::codes())
            ->orderBy('libelle')
            ->get(['id', 'code', 'libelle']);

        $resultat = [];
        foreach (SuiviCarburantPneus::SECTIONS as $section => $definition) {
            foreach ($definition['rubriques'] as $rubrique) {
                $trouves = $types->whereIn('code', $rubrique['codes']);
                $resultat[$section][$rubrique['cle']] = [
                    'ids' => $trouves->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
                    'libelles' => $trouves->pluck('libelle')->unique()->values()->all(),
                ];
            }
        }

        return $resultat;
    }

    /**
     * Cartes, évolution, agences et véhicules d'une section. Le filtre véhicule ne s'applique
     * qu'aux sections par véhicule (le groupe électrogène n'en a pas).
     *
     * @param  array<string, array{ids: list<string>, libelles: list<string>}>  $rubriques  typesSuivis()[$section]
     * @return array<string, mixed>
     */
    public function section(
        User $user,
        string $section,
        array $rubriques,
        Periode $periode,
        ?string $agence,
        ?string $vehicule,
        ?CarbonImmutable $maintenant = null,
    ): array {
        $maintenant ??= CarbonImmutable::now();
        $definition = SuiviCarburantPneus::SECTIONS[$section];
        $vehicule = $definition['par_vehicule'] ? $vehicule : null;
        $rubriqueDuType = self::rubriqueDuType($rubriques);
        $typeIds = array_keys($rubriqueDuType);
        $decoupage = TranchesPeriode::pour($periode);

        $parRubrique = array_fill_keys(array_keys($rubriques), ['montant' => 0.0, 'nombre' => 0]);
        $enAttente = ['montant' => 0.0, 'nombre' => 0];
        $parTranche = [];
        $agences = [];
        $vehicules = $definition['par_vehicule'] ? [] : null;

        if ($typeIds !== []) {
            foreach ($this->sommesParJour($user, $periode, $agence, $vehicule, $typeIds) as $ligne) {
                $rubrique = $rubriqueDuType[(string) $ligne->type_id];
                $montant = (float) $ligne->montant;
                $nombre = (int) $ligne->nombre;

                if ($ligne->statut === StatutDepense::VALIDE->value) {
                    $parRubrique[$rubrique]['montant'] += $montant;
                    $parRubrique[$rubrique]['nombre'] += $nombre;
                    // Jour de la dépense (Y-m-d, quel que soit le stockage de la colonne date).
                    $tranche = $decoupage->cle(substr((string) $ligne->jour, 0, 10));
                    $parTranche[$tranche][$rubrique] = ($parTranche[$tranche][$rubrique] ?? 0.0) + $montant;
                } else {
                    $enAttente['montant'] += $montant;
                    $enAttente['nombre'] += $nombre;
                }
            }

            $agences = $this->parAgence($user, $periode, $agence, $vehicule, $typeIds);
            if ($definition['par_vehicule']) {
                $vehicules = $this->parVehicule($user, $periode, $agence, $vehicule, $typeIds, $rubriqueDuType);
            }
        }

        return [
            'cle' => $section,
            'titre' => $definition['titre'],
            'par_vehicule' => $definition['par_vehicule'],
            'types_trouves' => $typeIds !== [],
            'rubriques' => array_map(fn (array $r) => [
                'cle' => $r['cle'],
                'libelle' => $r['libelle'],
                // Libellés exacts des types de l'organisation comptés dans la rubrique.
                'types' => $rubriques[$r['cle']]['libelles'],
                'montant' => round($parRubrique[$r['cle']]['montant'], 2),
                'nombre' => $parRubrique[$r['cle']]['nombre'],
            ], $definition['rubriques']),
            'validees' => [
                'montant' => round(array_sum(array_column($parRubrique, 'montant')), 2),
                'nombre' => (int) array_sum(array_column($parRubrique, 'nombre')),
            ],
            'en_attente' => [
                'montant' => round($enAttente['montant'], 2),
                'nombre' => $enAttente['nombre'],
            ],
            'evolution' => [
                'granularite' => $decoupage->granularite(),
                'tranches' => array_map(fn (array $tranche) => [
                    ...$tranche,
                    'montants' => array_map(
                        fn (string $cle) => round($parTranche[$tranche['cle']][$cle] ?? 0.0, 2),
                        array_combine(array_keys($rubriques), array_keys($rubriques)),
                    ),
                ], $decoupage->tranches($periode, array_map('strval', array_keys($parTranche)), $maintenant)),
            ],
            'agences' => $agences,
            'vehicules' => $vehicules,
        ];
    }

    /**
     * Page d'historique d'une section : dépenses validées et soumises, les plus récentes d'abord,
     * chacune avec le lien vers sa fiche dans le module Dépenses.
     *
     * @param  array<string, array{ids: list<string>, libelles: list<string>}>  $rubriques
     * @return array{lignes: list<array<string, mixed>>, page: int, par_page: int, total: int}
     */
    public function historique(
        User $user,
        string $section,
        array $rubriques,
        Periode $periode,
        ?string $agence,
        ?string $vehicule,
        int $page,
    ): array {
        $definition = SuiviCarburantPneus::SECTIONS[$section];
        $vehicule = $definition['par_vehicule'] ? $vehicule : null;
        $rubriqueDuType = self::rubriqueDuType($rubriques);

        if ($rubriqueDuType === []) {
            return ['lignes' => [], 'page' => 1, 'par_page' => self::PAR_PAGE, 'total' => 0];
        }

        $requete = $this->base($user, $periode, $agence, $vehicule, array_keys($rubriqueDuType), [StatutDepense::VALIDE->value, StatutDepense::SOUMIS->value])
            ->leftJoin('depense_types as t', 't.id', '=', 'd.depense_type_id')
            ->leftJoin('sites as s', 's.id', '=', 'd.site_id')
            ->leftJoin('vehicules as v', function ($jointure) {
                $jointure->on('v.id', '=', 'd.beneficiaire_id')
                    ->where('d.beneficiaire_type', '=', CategorieDepense::VEHICULE->value);
            })
            ->leftJoin('commandes_ventes as cv', 'cv.id', '=', 'd.commande_vente_id')
            ->leftJoin('transferts_logistiques as tl', 'tl.id', '=', 'd.transfert_logistique_id')
            ->select([
                'd.id', 'd.date_depense', 'd.depense_type_id', 'd.montant', 'd.statut', 'd.commentaire',
                't.libelle as type_libelle', 's.nom as agence',
                'v.id as vehicule_id', 'v.nom_vehicule', 'v.immatriculation', 'v.deleted_at as vehicule_supprime_le',
                'cv.reference as reference_vente', 'tl.reference as reference_transfert',
            ])
            ->orderByDesc('d.date_depense')
            ->orderByDesc('d.created_at')
            ->orderByDesc('d.id');

        $paginateur = $requete->paginate(self::PAR_PAGE, ['*'], 'page', max(1, $page));

        return [
            'lignes' => collect($paginateur->items())->map(fn (object $l) => [
                'id' => (string) $l->id,
                'date' => substr((string) $l->date_depense, 0, 10),
                'rubrique' => $rubriqueDuType[(string) $l->depense_type_id],
                'type' => (string) ($l->type_libelle ?? 'Type inconnu'),
                'vehicule' => $l->vehicule_id === null ? null : [
                    'id' => (string) $l->vehicule_id,
                    'nom' => (string) $l->nom_vehicule,
                    'immatriculation' => $l->immatriculation,
                    'supprime' => $l->vehicule_supprime_le !== null,
                ],
                'agence' => $l->agence ?? 'Sans agence',
                'montant' => round((float) $l->montant, 2),
                'statut' => (string) $l->statut,
                'statut_label' => StatutDepense::from((string) $l->statut)->label(),
                'commande' => $l->reference_vente ?? $l->reference_transfert,
                'commentaire' => $l->commentaire,
            ])->values()->all(),
            'page' => $paginateur->currentPage(),
            'par_page' => self::PAR_PAGE,
            'total' => $paginateur->total(),
        ];
    }

    /**
     * Dépenses visibles de l'utilisateur sur la période, des types donnés, aux statuts donnés.
     *
     * @param  list<string>  $typeIds
     * @param  list<string>  $statuts
     */
    private function base(User $user, Periode $periode, ?string $agence, ?string $vehicule, array $typeIds, array $statuts): Builder
    {
        $requete = DB::table('depenses as d');

        // Même plan imposé que Stat-Dépenses : l'index (organization_id, statut, date_depense, …) ne
        // lit que les statuts et la plage de dates utiles et couvre les sommes par type et agence.
        // FORCE INDEX est compris par MySQL et MariaDB ; SQLite (tests) garde son propre plan.
        if (in_array($requete->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $requete->forceIndex(self::INDEX_PERIODE);
        }

        $requete->where('d.organization_id', $user->organization_id)
            ->whereNull('d.deleted_at')
            ->whereIn('d.statut', $statuts)
            ->whereIn('d.depense_type_id', $typeIds);

        // Bornes semi-ouvertes sur une colonne DATE (ADR 0057).
        $periode->appliquer($requete, 'd.date_depense', true);
        $this->perimetre->appliquer($requete, $user, 'd.site_id', 'd.user_id');

        if ($agence !== null) {
            $requete->where('d.site_id', $agence);
        }
        if ($vehicule !== null) {
            $requete->where('d.beneficiaire_type', CategorieDepense::VEHICULE->value)
                ->where('d.beneficiaire_id', $vehicule);
        }

        return $requete;
    }

    /**
     * Montants et nombres validés et soumis, par jour, type et statut (au plus jours × types × 2
     * lignes).
     *
     * @param  list<string>  $typeIds
     * @return Collection<int, object>
     */
    private function sommesParJour(User $user, Periode $periode, ?string $agence, ?string $vehicule, array $typeIds): Collection
    {
        return $this->base($user, $periode, $agence, $vehicule, $typeIds, [StatutDepense::VALIDE->value, StatutDepense::SOUMIS->value])
            ->select('d.date_depense as jour', 'd.depense_type_id as type_id', 'd.statut')
            ->selectRaw('SUM(d.montant) as montant')
            ->selectRaw('COUNT(*) as nombre')
            ->groupBy('d.date_depense', 'd.depense_type_id', 'd.statut')
            ->get();
    }

    /**
     * Dépenses validées par agence de la dépense, du plus gros au plus petit. Une dépense sans
     * agence forme « Sans agence ».
     *
     * @param  list<string>  $typeIds
     * @return list<array{id: ?string, label: string, montant: float}>
     */
    private function parAgence(User $user, Periode $periode, ?string $agence, ?string $vehicule, array $typeIds): array
    {
        $lignes = $this->base($user, $periode, $agence, $vehicule, $typeIds, [StatutDepense::VALIDE->value])
            ->select('d.site_id')
            ->selectRaw('SUM(d.montant) as montant')
            ->groupBy('d.site_id')
            ->get();

        $noms = Site::query()
            ->where('organization_id', $user->organization_id)
            ->whereIn('id', $lignes->pluck('site_id')->filter()->values()->all())
            ->pluck('nom', 'id');

        return $lignes
            ->map(fn (object $l) => [
                'id' => $l->site_id === null ? null : (string) $l->site_id,
                'label' => $l->site_id === null ? 'Sans agence' : (string) ($noms[$l->site_id] ?? 'Agence inconnue'),
                'montant' => round((float) $l->montant, 2),
            ])
            ->filter(fn (array $l) => $l['montant'] > 0)
            ->sortByDesc('montant')
            ->values()
            ->all();
    }

    /**
     * Dépenses validées par véhicule bénéficiaire, du plus gros montant au plus petit : montant,
     * nombre et date de la dernière dépense, au total et par rubrique. Véhicules supprimés compris
     * (sans lien vers leur fiche).
     *
     * @param  list<string>  $typeIds
     * @param  array<string, string>  $rubriqueDuType
     * @return list<array<string, mixed>>
     */
    private function parVehicule(User $user, Periode $periode, ?string $agence, ?string $vehicule, array $typeIds, array $rubriqueDuType): array
    {
        $lignes = $this->base($user, $periode, $agence, $vehicule, $typeIds, [StatutDepense::VALIDE->value])
            ->where('d.beneficiaire_type', CategorieDepense::VEHICULE->value)
            ->whereNotNull('d.beneficiaire_id')
            ->select('d.beneficiaire_id as vehicule_id', 'd.depense_type_id as type_id')
            ->selectRaw('SUM(d.montant) as montant')
            ->selectRaw('COUNT(*) as nombre')
            ->selectRaw('MAX(d.date_depense) as dernier')
            ->groupBy('d.beneficiaire_id', 'd.depense_type_id')
            ->get();

        if ($lignes->isEmpty()) {
            return [];
        }

        $vehicules = Vehicule::withTrashed()
            ->where('organization_id', $user->organization_id)
            ->whereIn('id', $lignes->pluck('vehicule_id')->unique()->values()->all())
            ->get(['id', 'nom_vehicule', 'immatriculation', 'deleted_at'])
            ->keyBy(fn (Vehicule $v) => (string) $v->id);
        $rubriques = array_values(array_unique($rubriqueDuType));

        return $lignes
            ->groupBy(fn (object $l) => (string) $l->vehicule_id)
            ->map(function (Collection $parType, string $id) use ($vehicules, $rubriqueDuType, $rubriques) {
                $parRubrique = array_fill_keys($rubriques, ['montant' => 0.0, 'nombre' => 0, 'dernier' => null]);
                foreach ($parType as $l) {
                    $cle = $rubriqueDuType[(string) $l->type_id];
                    $dernier = substr((string) $l->dernier, 0, 10);
                    $parRubrique[$cle]['montant'] += (float) $l->montant;
                    $parRubrique[$cle]['nombre'] += (int) $l->nombre;
                    $parRubrique[$cle]['dernier'] = max($parRubrique[$cle]['dernier'] ?? '', $dernier);
                }
                foreach ($parRubrique as $cle => $r) {
                    $parRubrique[$cle]['montant'] = round($r['montant'], 2);
                }
                $v = $vehicules->get($id);

                return [
                    'id' => $id,
                    'nom' => $v?->nom_vehicule ?? 'Véhicule inconnu',
                    'immatriculation' => $v?->immatriculation,
                    'supprime' => $v === null || $v->trashed(),
                    'montant' => round(array_sum(array_column($parRubrique, 'montant')), 2),
                    'nombre' => (int) array_sum(array_column($parRubrique, 'nombre')),
                    'dernier' => max(array_map(fn (array $r) => $r['dernier'] ?? '', $parRubrique)) ?: null,
                    'rubriques' => $parRubrique,
                ];
            })
            ->sortBy([['montant', 'desc'], ['nom', 'asc']])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, array{ids: list<string>, libelles: list<string>}>  $rubriques
     * @return array<string, string> identifiant du type => clé de sa rubrique
     */
    private static function rubriqueDuType(array $rubriques): array
    {
        $resultat = [];
        foreach ($rubriques as $cle => $rubrique) {
            foreach ($rubrique['ids'] as $id) {
                $resultat[$id] = $cle;
            }
        }

        return $resultat;
    }
}
