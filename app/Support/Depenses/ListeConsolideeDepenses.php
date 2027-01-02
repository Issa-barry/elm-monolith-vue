<?php

namespace App\Support\Depenses;

use App\Enums\CategorieDepense;
use App\Enums\StatutDepense;
use App\Models\Depense;
use App\Models\DroitCreationDepense;
use App\Models\SortieStock;
use App\Models\User;
use App\Support\Periodes\Periode;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Liste des dépenses avec les imputations issues du stock (ADR 0083), pour les origines `stock` et
 * `toutes`. L'origine `saisies` (par défaut) ne passe jamais par ici : elle garde le code de la
 * liste actuelle, à l'identique (DEPIMP-001).
 *
 * - `toutes` : fusion des deux familles par date décroissante ; à date égale, la dépense saisie
 *   d'abord ; chaque famille garde son propre ordre. Chaque famille ne lit que les `page × 30`
 *   premières lignes de son tri avant la fusion : aucune union non bornée sur les dépenses (§ 8).
 * - Les indicateurs des deux familles restent séparés, jamais additionnés (DEPIMP-031).
 * - Un filtre propre à une famille exclut l'autre (§ 6) : « Statut d'imputation » exclut les
 *   dépenses saisies ; type, statut autre que « Validée », catégorie autre que « Véhicule » excluent
 *   les lignes automatiques (ImputationsStockListing::exclueParLesFiltres).
 */
final class ListeConsolideeDepenses
{
    public const SAISIES = 'saisies';

    public const STOCK = 'stock';

    public const TOUTES = 'toutes';

    public const ORIGINES = [self::SAISIES, self::STOCK, self::TOUTES];

    public const PAR_PAGE = 30;

    public function __construct(
        private readonly DepenseListingService $listing,
        private readonly ImputationsStockListing $stock,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  filtres de la liste, `statut_imputation` compris
     * @param  ?array<int, string>  $siteIdsDepenses  agences croisées avec le périmètre des dépenses
     * @param  array<int, mixed>  $siteIdsDemandes  agences demandées par le navigateur
     * @return array{
     *     paginator: LengthAwarePaginator,
     *     stats: array{total: int, montant_total: float, en_attente: int, validees: int},
     *     stats_imputations_stock: array{total: int, valeur_remise: float, valeur_retournee: float, net_imputable: float}
     * }
     */
    public function lister(
        string $origine,
        User $user,
        array $filters,
        ?array $siteIdsDepenses,
        array $siteIdsDemandes,
        Periode $periode,
        int $page,
        ?DroitCreationDepense $droitValidation,
    ): array {
        $page = max(1, $page);
        $avecDepenses = $origine === self::TOUTES && empty($filters['statut_imputation']);
        $stockQuery = $this->stock->query($user, $filters, $siteIdsDemandes, $periode);

        $stats = $avecDepenses ? $this->statistiquesDepenses($user, $filters, $siteIdsDepenses, $periode) : self::statistiquesVides();
        $statsStock = $this->stock->statistiques($stockQuery);

        $borne = $page * self::PAR_PAGE;
        $cles = [
            'saisie' => $avecDepenses
                ? $this->listing->query($user, $filters, $siteIdsDepenses, $periode)
                    ->limit($borne)->get(['depenses.id', 'depenses.date_depense'])
                    ->map(fn (Depense $d) => ['origine' => 'saisie', 'id' => $d->id, 'date' => $d->date_depense->toDateString()])->all()
                : [],
            'stock' => $stockQuery !== null
                ? ImputationsStockListing::trier(clone $stockQuery)
                    ->limit($borne)->get(['sorties_stock.id', 'sorties_stock.date_remise'])
                    ->map(fn (SortieStock $s) => ['origine' => 'stock', 'id' => $s->id, 'date' => $s->date_remise?->toDateString() ?? ''])->all()
                : [],
        ];

        $pageCles = array_slice(self::fusionner($cles['saisie'], $cles['stock']), ($page - 1) * self::PAR_PAGE, self::PAR_PAGE);

        $paginator = new LengthAwarePaginator(
            $this->lignes($pageCles, $user, $droitValidation),
            $stats['total'] + $statsStock['total'],
            self::PAR_PAGE,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page'],
        );

        return ['paginator' => $paginator, 'stats' => $stats, 'stats_imputations_stock' => $statsStock];
    }

    /**
     * Toutes les lignes d'une origine `stock` ou `toutes`, sans pagination, pour l'export et
     * l'impression (DEPIMP-033, DEPIMP-034) : mêmes filtres, même périmètre et même ordre que la
     * liste. Rien n'est créé ni modifié (DEPIMP-010).
     *
     * @param  array<string, mixed>  $filters  filtres de la liste, `statut_imputation` compris
     * @param  ?array<int, string>  $siteIdsDepenses  agences croisées avec le périmètre des dépenses
     * @param  array<int, mixed>  $siteIdsDemandes  agences demandées par le navigateur
     * @return array{saisies: list<array<string, mixed>>, stock: list<array<string, mixed>>, fusion: list<array<string, mixed>>}
     */
    public function toutesLesLignes(
        string $origine,
        User $user,
        array $filters,
        ?array $siteIdsDepenses,
        array $siteIdsDemandes,
        Periode $periode,
    ): array {
        $saisies = [];
        if ($origine === self::TOUTES && empty($filters['statut_imputation'])) {
            $depenses = $this->listing->query($user, $filters, $siteIdsDepenses, $periode)
                ->with(['depenseType', 'site', 'user', 'validateur', 'commandeVente:id,reference', 'transfertLogistique:id,reference'])
                ->get();
            [$labelCache, $vehiculeInfoCache] = $this->listing->preloadBeneficiaires($depenses->all());
            $saisies = $depenses
                ->map(fn (Depense $d) => self::ligneSaisie($d, $this->listing->transform($d, $labelCache, $vehiculeInfoCache)))
                ->values()->all();
        }

        $stockQuery = $this->stock->query($user, $filters, $siteIdsDemandes, $periode);
        $stock = $stockQuery === null ? [] : $this->stock->lignes(ImputationsStockListing::trier($stockQuery)->get());

        $cle = fn (array $ligne) => ['origine' => $ligne['origine'], 'id' => $ligne['cle'], 'date' => (string) $ligne['date_depense']];
        $parCle = collect([...$saisies, ...$stock])->keyBy('cle');
        $fusion = array_map(
            fn (array $c) => $parCle[$c['id']],
            self::fusionner(array_map($cle, $saisies), array_map($cle, $stock)),
        );

        return ['saisies' => $saisies, 'stock' => $stock, 'fusion' => $fusion];
    }

    /**
     * Fusion de deux listes déjà triées par date décroissante ; à date égale, la dépense saisie
     * d'abord. L'ordre interne de chaque liste est conservé.
     *
     * @param  list<array{origine: string, id: string, date: string}>  $saisies
     * @param  list<array{origine: string, id: string, date: string}>  $stock
     * @return list<array{origine: string, id: string, date: string}>
     */
    public static function fusionner(array $saisies, array $stock): array
    {
        $resultat = [];
        $i = $j = 0;
        while ($i < count($saisies) || $j < count($stock)) {
            if ($j >= count($stock) || ($i < count($saisies) && $saisies[$i]['date'] >= $stock[$j]['date'])) {
                $resultat[] = $saisies[$i++];
            } else {
                $resultat[] = $stock[$j++];
            }
        }

        return $resultat;
    }

    /**
     * @param  list<array{origine: string, id: string, date: string}>  $cles
     * @return list<array<string, mixed>>
     */
    private function lignes(array $cles, User $user, ?DroitCreationDepense $droitValidation): array
    {
        $idsSaisies = array_column(array_filter($cles, fn (array $c) => $c['origine'] === 'saisie'), 'id');
        $idsStock = array_column(array_filter($cles, fn (array $c) => $c['origine'] === 'stock'), 'id');

        $depenses = $idsSaisies === [] ? collect() : Depense::whereIn('id', $idsSaisies)
            ->with(['depenseType', 'site', 'user', 'validateur', 'commandeVente:id,reference', 'transfertLogistique:id,reference'])
            ->get()->keyBy('id');
        [$labelCache, $vehiculeInfoCache] = $this->listing->preloadBeneficiaires($depenses->values()->all());

        $sorties = $idsStock === [] ? collect() : SortieStock::whereIn('id', $idsStock)->get()->keyBy('id');
        $lignesStock = collect($this->stock->lignes($sorties->values()))->keyBy('sortie_stock_id');

        return array_values(array_filter(array_map(function (array $c) use ($depenses, $labelCache, $vehiculeInfoCache, $user, $droitValidation, $lignesStock) {
            if ($c['origine'] === 'stock') {
                return $lignesStock[$c['id']] ?? null;
            }
            $depense = $depenses[$c['id']] ?? null;

            return $depense ? self::ligneSaisie($depense, $this->listing->transform($depense, $labelCache, $vehiculeInfoCache, $user, $droitValidation)) : null;
        }, $cles)));
    }

    /**
     * Ligne d'une dépense saisie hors origine `saisies` : colonnes de la liste actuelle, plus
     * l'origine et le net imputable (DEPIMP-030) — son montant si elle est validée et imputée à un
     * tiers, « — » (null) sinon ; valeur remise et valeur retournée sans objet.
     *
     * @param  array<string, mixed>  $ligne
     * @return array<string, mixed>
     */
    private static function ligneSaisie(Depense $depense, array $ligne): array
    {
        $imputee = $depense->statut === StatutDepense::VALIDE
            && $depense->depenseType?->categorie !== null
            && $depense->depenseType->categorie !== CategorieDepense::INTERNE;

        return [
            ...$ligne,
            'cle' => 'depense-'.$depense->id,
            'origine' => 'saisie',
            'origine_label' => 'Saisie',
            'valeur_remise' => null,
            'valeur_retournee' => null,
            'net_imputable' => $imputee ? (float) $depense->montant : null,
            'statut_imputation' => null,
            'statut_imputation_label' => null,
        ];
    }

    /**
     * Indicateurs des dépenses saisies (nombre, montant total, en attente, validées), pour toutes les
     * origines : une seule requête, celle de la liste actuelle, pour que « Toutes » donne les mêmes
     * chiffres que « Dépenses saisies ».
     *
     * @param  array<string, mixed>  $filters
     * @param  ?array<int, string>  $siteIds
     * @return array{total: int, montant_total: float, en_attente: int, validees: int}
     */
    public function statistiquesDepenses(User $user, array $filters, ?array $siteIds, Periode $periode): array
    {
        $ligne = $this->listing->queryStatistiques($user, $filters, $siteIds, $periode)
            ->selectRaw(
                'COUNT(*) as total,
                COALESCE(SUM(montant), 0) as montant_total,
                SUM(CASE WHEN statut = ? THEN 1 ELSE 0 END) as en_attente,
                SUM(CASE WHEN statut = ? THEN 1 ELSE 0 END) as validees',
                [StatutDepense::SOUMIS->value, StatutDepense::VALIDE->value]
            )
            ->first();

        return [
            'total' => (int) $ligne->total,
            'montant_total' => (float) $ligne->montant_total,
            'en_attente' => (int) $ligne->en_attente,
            'validees' => (int) $ligne->validees,
        ];
    }

    /** @return array{total: int, montant_total: float, en_attente: int, validees: int} */
    private static function statistiquesVides(): array
    {
        return ['total' => 0, 'montant_total' => 0.0, 'en_attente' => 0, 'validees' => 0];
    }
}
