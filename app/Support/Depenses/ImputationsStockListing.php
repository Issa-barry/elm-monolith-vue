<?php

namespace App\Support\Depenses;

use App\Enums\CategorieDepense;
use App\Enums\StatutDepense;
use App\Enums\StatutSortieStock;
use App\Models\Proprietaire;
use App\Models\SortieStock;
use App\Models\User;
use App\Services\Stock\RetenuesSortiesStockService;
use App\Support\Periodes\Periode;
use App\Support\Stock\Sorties\PerimetreConsultationSorties;
use App\Support\Stock\Sorties\RechercheSorties;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Imputations issues du stock affichées dans la liste des dépenses (ADR 0083) : les sorties remises
 * et imputées au propriétaire du véhicule, lues depuis les bons, en lecture seule. Rien n'est créé
 * en base : ni dépense, ni imputation, ni écriture (DEPIMP-010).
 *
 * - Droit : `sorties-stock.read`, sans le repli « ses propres demandes » (DEPIMP-021), puis le
 *   périmètre exact de la liste des bons (PerimetreConsultationSorties, DEPIMP-022).
 * - Montants : valeur figée à la remise, retours, net imputable (DEPIMP-004). Le net d'une ligne est
 *   celui de RetenuesSortiesStockService::montantRetenu ; l'expression SQL ne sert qu'aux filtres et
 *   aux totaux, et donne le même résultat (test).
 * - Filtres : un filtre propre aux dépenses saisies exclut les lignes automatiques (ADR 0083, § 6).
 */
final class ImputationsStockListing
{
    public const STATUTS_IMPUTATION = [
        RetenuesSortiesStockService::STATUT_NON_COMPTABILISEE,
        RetenuesSortiesStockService::STATUT_EN_ATTENTE,
        RetenuesSortiesStockService::STATUT_RETENUE,
    ];

    public function __construct(
        private readonly PerimetreConsultationSorties $perimetre,
        private readonly RetenuesSortiesStockService $retenues,
    ) {}

    /**
     * Choix du filtre « Statut d'imputation », fournis par le serveur.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function optionsStatutsImputation(): array
    {
        return [
            ['value' => RetenuesSortiesStockService::STATUT_NON_COMPTABILISEE, 'label' => 'Non comptabilisée'],
            ['value' => RetenuesSortiesStockService::STATUT_EN_ATTENTE, 'label' => 'En attente de retenue'],
            ['value' => RetenuesSortiesStockService::STATUT_RETENUE, 'label' => 'Retenue sur une fiche'],
        ];
    }

    /** DEPIMP-021 : aucune ligne automatique sans la permission de consulter les bons. */
    public function peutVoir(User $user): bool
    {
        return $user->can('sorties-stock.read');
    }

    /**
     * Sorties à afficher, sans tri ni colonne calculée ; null quand l'utilisateur ne peut pas les
     * voir ou qu'un filtre propre aux dépenses saisies les exclut.
     *
     * @param  array<string, mixed>  $filters  filtres de la liste des dépenses
     * @param  array<int, mixed>  $siteIdsDemandes  agences demandées (`site_ids[]`), qui ne font que
     *                                              restreindre le périmètre des bons
     * @return ?Builder<SortieStock>
     */
    public function query(User $user, array $filters, array $siteIdsDemandes, ?Periode $periode): ?Builder
    {
        if (! $this->peutVoir($user) || self::exclueParLesFiltres($filters)) {
            return null;
        }

        $query = $this->perimetre->appliquer(SortieStock::query(), $user)
            ->where('sorties_stock.statut', StatutSortieStock::REMISE->value)
            ->where('sorties_stock.imputation', SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE);

        $siteIds = array_values(array_filter(array_map('strval', $siteIdsDemandes)));
        if ($siteIds !== []) {
            $query->whereIn('sorties_stock.site_id', $siteIds);
        }
        $periode?->appliquer($query, 'sorties_stock.date_remise', colonneDate: true);

        RechercheSorties::appliquer($query, (string) ($filters['search'] ?? ''));

        if (! empty($filters['concerne'])) {
            $query->where('sorties_stock.proprietaire_nom', 'like', '%'.$filters['concerne'].'%');
        }
        if (! empty($filters['telephone_concerne'])) {
            $digits = preg_replace('/\D/', '', (string) $filters['telephone_concerne']);
            $likeTel = '%'.($digits ?: $filters['telephone_concerne']).'%';
            $query->whereIn('sorties_stock.proprietaire_id', Proprietaire::withTrashed()
                ->where('organization_id', $user->organization_id)
                ->whereHas('personne', fn ($p) => $p->whereRaw("REPLACE(REPLACE(telephone, ' ', ''), '-', '') LIKE ?", [$likeTel]))
                ->select('id'));
        }
        if (! empty($filters['proprietaire_id'])) {
            $query->where('sorties_stock.proprietaire_id', $filters['proprietaire_id']);
        }
        $vehiculeIds = array_values(array_filter((array) ($filters['vehicule_ids'] ?? [])));
        if ($vehiculeIds !== []) {
            $query->whereIn('sorties_stock.vehicule_id', $vehiculeIds);
        }
        if (! empty($filters['vehicule'])) {
            $likeVeh = '%'.$filters['vehicule'].'%';
            $likeImmat = '%'.preg_replace('/[\s\-]/', '', (string) $filters['vehicule']).'%';
            $query->where(fn (Builder $q) => $q
                ->whereRaw("REPLACE(REPLACE(sorties_stock.vehicule_immatriculation, '-', ''), ' ', '') LIKE ?", [$likeImmat])
                ->orWhereHas('vehicule', fn (Builder $v) => $v->where('nom_vehicule', 'LIKE', $likeVeh)));
        }
        if (isset($filters['montant']) && $filters['montant'] !== '') {
            // Valeur convertie en décimal : SQLite comparerait sinon un nombre à un texte.
            $query->whereRaw(self::sqlNet().' = CAST(? AS DECIMAL(15,2))', [round((float) $filters['montant'], 2)]);
        }
        if (! empty($filters['statut_imputation'])) {
            $this->retenues->filtrerParStatut($query, (string) $filters['statut_imputation']);
        }

        return $query;
    }

    /**
     * Vrai quand un filtre propre aux dépenses saisies est renseigné (ADR 0083, § 6) : type de
     * dépense ; statut autre que « Validée » (une sortie remise compte comme validée) ; catégorie
     * autre que « Véhicule ».
     *
     * @param  array<string, mixed>  $filters
     */
    public static function exclueParLesFiltres(array $filters): bool
    {
        if (! empty($filters['type'])) {
            return true;
        }
        if (! empty($filters['statut']) && ! in_array(StatutDepense::VALIDE->value, (array) $filters['statut'], true)) {
            return true;
        }

        return ! empty($filters['categorie']) && ! in_array(CategorieDepense::VEHICULE->value, (array) $filters['categorie'], true);
    }

    /**
     * Ordre de la liste : date de remise décroissante (DEPIMP-008), puis saisie de la remise.
     *
     * @param  Builder<SortieStock>  $query
     * @return Builder<SortieStock>
     */
    public static function trier(Builder $query): Builder
    {
        return $query->orderByDesc('sorties_stock.date_remise')
            ->orderByDesc('sorties_stock.remise_at')
            ->orderByDesc('sorties_stock.id');
    }

    /**
     * Totaux des lignes automatiques, jamais additionnés à ceux des dépenses saisies (DEPIMP-031).
     *
     * @param  ?Builder<SortieStock>  $query
     * @return array{total: int, valeur_remise: float, valeur_retournee: float, net_imputable: float}
     */
    public function statistiques(?Builder $query): array
    {
        if ($query === null) {
            return ['total' => 0, 'valeur_remise' => 0.0, 'valeur_retournee' => 0.0, 'net_imputable' => 0.0];
        }

        $ligne = (clone $query)->reorder()->toBase()
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(sorties_stock.montant), 0) as valeur_remise, '
                .'COALESCE(SUM('.self::sqlRetours().'), 0) as valeur_retournee, COALESCE(SUM('.self::sqlNet().'), 0) as net_imputable')
            ->first();

        return [
            'total' => (int) $ligne->total,
            'valeur_remise' => round((float) $ligne->valeur_remise, 2),
            'valeur_retournee' => round((float) $ligne->valeur_retournee, 2),
            'net_imputable' => round((float) $ligne->net_imputable, 2),
        ];
    }

    /**
     * Lignes de la liste pour ces sorties, dans l'ordre reçu.
     *
     * @param  Collection<int, SortieStock>  $sorties
     * @return list<array<string, mixed>>
     */
    public function lignes(Collection $sorties): array
    {
        if ($sorties->isEmpty()) {
            return [];
        }

        $sorties->load([
            'lignes' => fn ($q) => $q->orderBy('id')->select(['id', 'sortie_stock_id', 'libelle_snapshot', 'quantite', 'qte_retournee']),
            'retours:id,sortie_stock_id,montant',
            'vehicule:id,nom_vehicule',
            'site:id,nom',
            'demandeur.personne',
            'validateur.personne',
        ]);
        $statuts = $this->retenues->statuts($sorties);
        $telephones = Proprietaire::withTrashed()->with('personne')
            ->findMany($sorties->pluck('proprietaire_id')->filter()->unique()->values())
            ->mapWithKeys(fn (Proprietaire $p) => [$p->id => $p->telephone]);

        return $sorties->map(fn (SortieStock $s) => $this->ligne($s, $statuts[$s->id], $telephones[$s->proprietaire_id] ?? null))->values()->all();
    }

    /**
     * @param  array{statut: string, fiche_reference: ?string}  $statut
     * @return array<string, mixed>
     */
    private function ligne(SortieStock $s, array $statut, ?string $telephone): array
    {
        $nombreProduits = $s->lignes->count();
        $premiere = $s->lignes->first();
        $materiel = $premiere?->libelle_snapshot;
        if ($materiel !== null && $nombreProduits > 1) {
            $autres = $nombreProduits - 1;
            $materiel .= ' et '.$autres.' '.($autres > 1 ? 'autres' : 'autre');
        }
        $valeurRetournee = round((float) $s->retours->sum('montant'), 2);
        $comptabilisee = $s->comptabilisee_at !== null;

        return [
            // Jamais l'identifiant d'une dépense : une ligne automatique n'ouvre que son bon (DEPIMP-009).
            'id' => 'stock-'.$s->id,
            'cle' => 'stock-'.$s->id,
            'origine' => 'stock',
            'origine_label' => 'Sortie de stock',
            'sortie_stock_id' => $s->id,
            'numero' => $s->numero,
            'date_depense' => $s->date_remise?->toDateString(),
            'date_remise' => $s->date_remise?->toDateString(),
            'date_intervention' => $s->date_intervention?->toDateString(),
            // Aucun montant de dépense : les montants sont dans les colonnes propres (DEPIMP-033).
            'montant' => null,
            'statut' => $s->statut->value,
            'statut_label' => $s->statut_label,
            'commentaire' => null,
            'type' => [
                'id' => null,
                'libelle' => 'Sortie de stock',
                'categorie' => CategorieDepense::VEHICULE->value,
                'categorie_label' => CategorieDepense::VEHICULE->label(),
            ],
            'beneficiaire_type' => 'proprietaire',
            'beneficiaire_id' => $s->proprietaire_id,
            'beneficiaire_label' => $s->proprietaire_nom,
            'beneficiaire_telephone' => $telephone,
            'proprietaire_id' => $s->proprietaire_id,
            'proprietaire_nom' => $s->proprietaire_nom,
            'vehicule_id' => $s->vehicule_id,
            'vehicule_nom' => $s->vehicule?->nom_vehicule,
            'vehicule_immatriculation' => $s->vehicule_immatriculation,
            'site' => $s->site_id ? ['id' => $s->site_id, 'nom' => $s->site_nom ?? $s->site?->nom] : null,
            'user' => $s->demandeur ? ['id' => $s->demandeur->id, 'name' => $s->demandeur->name] : null,
            'validateur' => $s->validateur ? ['id' => $s->validateur->id, 'name' => $s->validateur->name] : null,
            'commande_reference' => null,
            'sans_commande' => false,
            'can_valider' => false,
            'can_rejeter' => false,
            'nombre_produits' => $nombreProduits,
            'materiel' => $materiel,
            'quantite_remise' => $nombreProduits === 1 ? (int) $premiere->quantite : null,
            'quantite_retournee' => $nombreProduits === 1 ? (int) $premiere->qte_retournee : null,
            'etat_retour' => $s->libelleEtatRetour(),
            'valeur_remise' => round((float) $s->montant, 2),
            'valeur_retournee' => $valeurRetournee,
            'net_imputable' => $this->retenues->montantRetenu($s),
            'statut_imputation' => $statut['statut'],
            'statut_imputation_label' => $this->retenues->libelleDuStatut($statut),
            'statut_comptable' => $comptabilisee ? 'comptabilisee' : 'non_comptabilisee',
            'statut_comptable_label' => $comptabilisee ? 'Comptabilisée' : 'En attente du paramétrage comptable',
        ];
    }

    /** Somme des retours d'une sortie (requête sur `sorties_stock`). */
    private static function sqlRetours(): string
    {
        return '(SELECT COALESCE(SUM(ssr.montant), 0) FROM sortie_stock_retours ssr WHERE ssr.sortie_stock_id = sorties_stock.id)';
    }

    /** Net imputable en SQL : valeur remise moins retours, jamais négatif (RetenuesSortiesStockService::montantRetenu). */
    private static function sqlNet(): string
    {
        $difference = 'ROUND(sorties_stock.montant - '.self::sqlRetours().', 2)';

        return "(CASE WHEN {$difference} > 0 THEN {$difference} ELSE 0 END)";
    }
}
