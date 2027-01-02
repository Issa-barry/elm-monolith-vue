<?php

namespace App\Services\Stock;

use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Models\ProduitVariante;
use App\Models\TransfertActivite;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Support\Periodes\Periode;
use App\Support\Periodes\TranchesPeriode;
use App\Support\Stock\EtatStock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tableau de bord des écarts de stock, Stat-Écarts (docs/tableau-de-bord-ecarts.md) : strictement
 * consultatif, il lit les transferts reçus et le journal du stock sans rien modifier (ADR 0032 :
 * un écart n'est jamais remis en stock automatiquement).
 *
 * - **Ligne retenue** : ligne d'un transfert reçu sur la période (date d'arrivée réelle), non annulé,
 *   dont l'agence de départ ou de réception est dans le périmètre (agences de l'utilisateur).
 * - **Écart physique** : reçu + retourné − chargé ≠ 0, la règle de Stat-Stock (TransfertLigne::ecart).
 *   Manquants et surplus sont sommés ligne par ligne, jamais compensés entre lignes.
 * - **Anomalie informatique** : le journal du stock ne correspond pas aux quantités déclarées —
 *   sortie active au départ ≠ chargé, ou entrée active à la réception ≠ reçu (mouvements annulés
 *   exclus). Elle se lit indépendamment de l'écart physique.
 * - Les quantités ne s'additionnent jamais entre articles : cartes, évolution et agences portent
 *   sur l'article choisi ; seuls les nombres de transferts, de lignes et d'anomalies se comptent
 *   tous articles confondus.
 */
class TableauDeBordEcartsService
{
    public const PERIODES = Periode::TABLEAU_DE_BORD;

    public const PAR_PAGE = 25;

    /** Filtres de la liste détaillée. */
    public const TYPES = ['manquant', 'surplus', 'informatique'];

    private const ECART = 'tl.quantite_recue + COALESCE(tl.quantite_retournee, 0) - tl.quantite_chargee';

    /** Libellés des actions absentes de TransfertActivite::$labels. */
    private const LIBELLES_ACTIONS = [
        'reception_invalidee' => 'a invalidé la réception',
    ];

    public function agencesProposees(User $user): array
    {
        return EtatStock::sitesConsultables($user, (string) $user->organization_id)
            ->map(fn ($site) => ['value' => (string) $site->id, 'label' => $site->nom])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{value: string, label: string}>  $agences  agences proposées
     * @param  ?string  $agence  agence choisie, déjà vérifiée ; null = tout le périmètre
     * @param  ?string  $article  variante choisie ; refusée si elle n'a aucune ligne retenue
     * @param  ?string  $type  filtre de la liste détaillée (TYPES)
     * @return array<string, mixed>
     */
    public function calculer(User $user, Periode $periode, array $agences, ?string $agence, ?string $article, ?string $type, int $page = 1, ?CarbonImmutable $maintenant = null): array
    {
        $maintenant ??= CarbonImmutable::now();
        $orgId = (string) $user->organization_id;
        $siteIds = $agence !== null ? [$agence] : array_column($agences, 'value');

        // addSelect, jamais get([...]) : get() ignore ses colonnes quand la requête en a déjà.
        $lignes = $siteIds === [] ? collect() : $this->lignesRetenues($orgId, $siteIds, $periode)
            ->addSelect(['tl.id', 'tl.variante_id', 't.id as transfert_id', 't.site_destination_id', 't.date_arrivee_reelle'])
            ->get()
            ->map(function ($l) {
                $l->ecart = (int) $l->ecart;
                $l->informatique = (bool) $l->informatique;

                return $l;
            })
            ->filter(fn ($l) => $l->ecart !== 0 || $l->informatique)
            ->values();

        $libelles = $this->libellesArticles($orgId, $lignes->pluck('variante_id')->unique()->all());
        $parArticle = $this->parArticle($lignes, $libelles);
        $articles = array_map(fn (array $a) => ['value' => $a['id'], 'label' => $a['label'], 'produit_id' => ''], $parArticle);

        if ($article !== null && ! in_array($article, array_column($articles, 'value'), true)) {
            throw ValidationException::withMessages(['article' => 'Article sans écart sur la période ou hors de votre périmètre.']);
        }
        $article ??= $articles[0]['value'] ?? null;

        $detail = $siteIds === [] ? null : $this->detail($orgId, $siteIds, $periode, $type, $page, $libelles);

        return [
            'periode' => [...$periode->pourFront(self::PERIODES), 'libelle' => $periode->libelle()],
            'agences' => $agences,
            'agence' => $agence,
            'perimetre_limite' => ! $user->voitToutesLesAgences(),
            'articles' => $articles,
            'article' => $article,
            'type' => $type,
            'cartes' => $this->cartes($lignes, $article),
            'evolution' => $this->evolution($lignes, $periode, $article, $maintenant),
            'par_agence' => $this->parAgence($orgId, $lignes, $article),
            'par_article' => $parArticle,
            'lignes' => $detail['lignes'] ?? [],
            'pagination' => $detail['pagination'] ?? ['page' => 1, 'par_page' => self::PAR_PAGE, 'total' => 0, 'derniere_page' => 1, 'tri' => null, 'sens' => null],
        ];
    }

    /**
     * Lignes des transferts reçus sur la période, avec leur écart et l'indicateur d'anomalie
     * informatique calculés en SQL.
     *
     * @param  list<string>  $siteIds
     */
    private function lignesRetenues(string $orgId, array $siteIds, Periode $periode): Builder
    {
        $source = TransfertLigne::class;
        $entree = "(SELECT COALESCE(SUM(m.quantite), 0) FROM mouvements_stock m WHERE m.source_type = ? AND m.source_id = tl.id AND m.site_id = t.site_destination_id AND m.type = 'entree' AND m.annule_par_id IS NULL)";
        $sortie = "(SELECT COALESCE(SUM(m.quantite), 0) FROM mouvements_stock m WHERE m.source_type = ? AND m.source_id = tl.id AND m.site_id = t.site_source_id AND m.type = 'sortie' AND m.annule_par_id IS NULL)";

        $requete = DB::table('transfert_lignes as tl')
            ->join('transferts_logistiques as t', 't.id', '=', 'tl.transfert_logistique_id')
            ->where('t.organization_id', $orgId)
            ->whereNull('t.deleted_at')
            ->where('t.statut', '!=', StatutTransfert::ANNULE->value)
            ->whereNotNull('t.date_arrivee_reelle')
            ->whereNotNull('tl.quantite_chargee')
            ->whereNotNull('tl.quantite_recue')
            ->where(fn (Builder $q) => $q->whereIn('t.site_destination_id', $siteIds)->orWhereIn('t.site_source_id', $siteIds))
            ->selectRaw(self::ECART.' as ecart')
            ->selectRaw("{$entree} as entree_active", [$source])
            ->selectRaw("{$sortie} as sortie_active", [$source])
            ->selectRaw("CASE WHEN {$entree} <> tl.quantite_recue OR {$sortie} <> tl.quantite_chargee THEN 1 ELSE 0 END as informatique", [$source, $source]);
        $periode->appliquer($requete, 't.date_arrivee_reelle', true);

        return $requete;
    }

    /**
     * @param  list<string>  $varianteIds
     * @return array<string, string>
     */
    private function libellesArticles(string $orgId, array $varianteIds): array
    {
        if ($varianteIds === []) {
            return [];
        }

        return ProduitVariante::with(['produit:id,nom', 'valeurs.option'])
            ->where('organization_id', $orgId)
            ->whereIn('id', $varianteIds)
            ->get()
            ->mapWithKeys(fn (ProduitVariante $v) => [(string) $v->id => $v->combo_hash === ProduitVariante::COMBO_HASH_DEFAUT
                ? (string) $v->produit?->nom
                : $v->produit?->nom.' — '.EtatStock::libelleVariante($v)])
            ->all();
    }

    /**
     * Un article par variante concernée, classé du plus grand volume d'écart au plus petit.
     *
     * @param  array<string, string>  $libelles
     * @return list<array{id: string, label: string, lignes: int, manquants: int, surplus: int, informatiques: int}>
     */
    private function parArticle(Collection $lignes, array $libelles): array
    {
        return $lignes->groupBy('variante_id')
            ->map(fn (Collection $g, $id) => [
                'id' => (string) $id,
                'label' => $libelles[(string) $id] ?? '—',
                'lignes' => $g->where('ecart', '!=', 0)->count(),
                'manquants' => (int) $g->where('ecart', '<', 0)->sum(fn ($l) => -$l->ecart),
                'surplus' => (int) $g->where('ecart', '>', 0)->sum('ecart'),
                'informatiques' => $g->where('informatique', true)->count(),
            ])
            ->sortBy([['manquants', 'desc'], ['surplus', 'desc'], ['label', 'asc']])
            ->values()
            ->all();
    }

    /** @return array{transferts: int, lignes: int, manquants: int, surplus: int, informatiques: int, transferts_informatiques: int} */
    private function cartes(Collection $lignes, ?string $article): array
    {
        $ecarts = $lignes->where('ecart', '!=', 0);
        $duArticle = $lignes->where('variante_id', $article);
        $informatiques = $lignes->where('informatique', true);

        return [
            'transferts' => $ecarts->pluck('transfert_id')->unique()->count(),
            'lignes' => $ecarts->count(),
            'manquants' => (int) $duArticle->where('ecart', '<', 0)->sum(fn ($l) => -$l->ecart),
            'surplus' => (int) $duArticle->where('ecart', '>', 0)->sum('ecart'),
            'informatiques' => $informatiques->count(),
            'transferts_informatiques' => $informatiques->pluck('transfert_id')->unique()->count(),
        ];
    }

    /**
     * Manquants et surplus de l'article par tranche (jour ou mois, TranchesPeriode).
     *
     * @return array{granularite: string, tranches: list<array{cle: string, label: string}>, manquants: list<int>, surplus: list<int>}
     */
    private function evolution(Collection $lignes, Periode $periode, ?string $article, CarbonImmutable $maintenant): array
    {
        $decoupage = TranchesPeriode::pour($periode);
        $manquants = [];
        $surplus = [];
        foreach ($lignes->where('variante_id', $article) as $l) {
            $cle = $decoupage->cle(substr((string) $l->date_arrivee_reelle, 0, 10));
            if ($l->ecart < 0) {
                $manquants[$cle] = ($manquants[$cle] ?? 0) - $l->ecart;
            } elseif ($l->ecart > 0) {
                $surplus[$cle] = ($surplus[$cle] ?? 0) + $l->ecart;
            }
        }

        $tranches = array_map(
            fn (array $t) => ['cle' => (string) $t['cle'], 'label' => (string) $t['label']],
            $decoupage->tranches($periode, array_map('strval', array_keys($manquants + $surplus)), $maintenant),
        );

        return [
            'granularite' => $decoupage->granularite(),
            'tranches' => $tranches,
            'manquants' => array_map(fn (array $t) => (int) ($manquants[$t['cle']] ?? 0), $tranches),
            'surplus' => array_map(fn (array $t) => (int) ($surplus[$t['cle']] ?? 0), $tranches),
        ];
    }

    /**
     * Manquants et surplus de l'article par agence de réception, du plus grand manquant au plus petit.
     *
     * @return list<array{id: string, label: string, lignes: int, manquants: int, surplus: int}>
     */
    private function parAgence(string $orgId, Collection $lignes, ?string $article): array
    {
        $duArticle = $lignes->where('variante_id', $article)->where('ecart', '!=', 0);
        if ($duArticle->isEmpty()) {
            return [];
        }
        $noms = DB::table('sites')->where('organization_id', $orgId)
            ->whereIn('id', $duArticle->pluck('site_destination_id')->unique()->all())
            ->pluck('nom', 'id');

        return $duArticle->groupBy('site_destination_id')
            ->map(fn (Collection $g, $id) => [
                'id' => (string) $id,
                'label' => (string) ($noms[$id] ?? '—'),
                'lignes' => $g->count(),
                'manquants' => (int) $g->where('ecart', '<', 0)->sum(fn ($l) => -$l->ecart),
                'surplus' => (int) $g->where('ecart', '>', 0)->sum('ecart'),
            ])
            ->sortBy([['manquants', 'desc'], ['surplus', 'desc'], ['label', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Liste paginée des lignes en écart (tous articles), avec les intervenants, l'historique du
     * transfert et les mouvements de stock de la ligne, chargés par lots pour la page affichée.
     *
     * @param  list<string>  $siteIds
     * @param  array<string, string>  $libelles
     * @return array{lignes: list<array<string, mixed>>, pagination: array<string, mixed>}
     */
    private function detail(string $orgId, array $siteIds, Periode $periode, ?string $type, int $page, array $libelles): array
    {
        $base = $this->lignesRetenues($orgId, $siteIds, $periode)
            ->join('sites as so', 'so.id', '=', 't.site_source_id')
            ->join('sites as sd', 'sd.id', '=', 't.site_destination_id')
            ->leftJoin('vehicules as v', 'v.id', '=', 't.vehicule_id')
            ->addSelect([
                'tl.id', 'tl.variante_id', 'tl.quantite_demandee', 'tl.quantite_chargee', 'tl.quantite_recue',
                'tl.quantite_retournee', 'tl.ecart_type', 'tl.ecart_motif',
                't.id as transfert_id', 't.reference', 't.statut', 't.date_arrivee_reelle', 't.validation_reception',
                't.validation_motif', 'so.nom as source', 'sd.nom as destination', 'v.nom_vehicule', 'v.immatriculation',
            ]);

        $filtree = DB::query()->fromSub($base, 'x')->where(fn ($q) => match ($type) {
            'manquant' => $q->where('x.ecart', '<', 0),
            'surplus' => $q->where('x.ecart', '>', 0),
            'informatique' => $q->where('x.informatique', 1),
            default => $q->where('x.ecart', '!=', 0)->orWhere('x.informatique', 1),
        });

        $total = (clone $filtree)->count();
        $dernierePage = max(1, (int) ceil($total / self::PAR_PAGE));
        $page = min(max(1, $page), $dernierePage);
        $rangs = (clone $filtree)
            ->orderByDesc('x.date_arrivee_reelle')->orderBy('x.reference')->orderBy('x.id')
            ->forPage($page, self::PAR_PAGE)
            ->get();

        $transfertIds = $rangs->pluck('transfert_id')->unique()->values()->all();
        $activites = $this->activites($transfertIds);
        $livreurs = $this->livreurs($transfertIds);
        $mouvements = $this->mouvements($rangs->pluck('id')->all());

        $lignes = $rangs->map(function ($r) use ($libelles, $activites, $livreurs, $mouvements) {
            $historique = $activites[$r->transfert_id] ?? [];
            $derniere = fn (string $prefixe) => collect($historique)->filter(fn ($a) => str_starts_with($a['action'], $prefixe))->last();
            $validation = $derniere('validation_admin');
            $typeEcart = TypeEcartLogistique::tryFrom((string) $r->ecart_type);

            return [
                'id' => (string) $r->id,
                'transfert_id' => (string) $r->transfert_id,
                'reference' => $r->reference,
                'date_arrivee' => Carbon::parse($r->date_arrivee_reelle)->format('d/m/Y'),
                'source' => $r->source,
                'destination' => $r->destination,
                'article' => $libelles[(string) $r->variante_id] ?? '—',
                'demandee' => $r->quantite_demandee !== null ? (int) $r->quantite_demandee : null,
                'chargee' => (int) $r->quantite_chargee,
                'recue' => (int) $r->quantite_recue,
                'retournee' => (int) $r->quantite_retournee,
                'ecart' => (int) $r->ecart,
                'ecart_type' => $typeEcart?->value,
                'ecart_type_label' => $typeEcart?->label(),
                'ecart_motif' => $r->ecart_motif,
                'validation_motif' => $r->validation_motif,
                'vehicule' => $r->nom_vehicule !== null ? trim($r->nom_vehicule.' '.($r->immatriculation ? '('.$r->immatriculation.')' : '')) : null,
                'livreurs' => $livreurs[$r->transfert_id] ?? [],
                'charge_par' => $derniere('chargement_valide')['par'] ?? null,
                'recu_par' => $derniere('reception_validee')['par'] ?? null,
                'valide_par' => $validation['par'] ?? null,
                'validation' => match ($validation['action'] ?? null) {
                    'validation_admin_accord' => 'Approuvée',
                    'validation_admin_refus' => 'Refusée',
                    'validation_admin_auto' => 'Approbation non requise',
                    'validation_admin_auto_sans_ecart' => 'Accord automatique',
                    default => null,
                },
                'invalidations' => collect($historique)->where('action', 'reception_invalidee')->count(),
                'anomalies' => $this->anomalies($r),
                'historique' => $historique,
                'mouvements' => $mouvements[(string) $r->id] ?? [],
            ];
        })->values()->all();

        return [
            'lignes' => $lignes,
            'pagination' => ['page' => $page, 'par_page' => self::PAR_PAGE, 'total' => $total, 'derniere_page' => $dernierePage, 'tri' => null, 'sens' => null],
        ];
    }

    /** @return list<string> */
    private function anomalies(object $r): array
    {
        $anomalies = [];
        if ((int) $r->sortie_active !== (int) $r->quantite_chargee) {
            $anomalies[] = "Sortie au départ : {$r->sortie_active} au journal pour {$r->quantite_chargee} chargés";
        }
        if ((int) $r->entree_active !== (int) $r->quantite_recue) {
            $anomalies[] = "Entrée à la réception : {$r->entree_active} au journal pour {$r->quantite_recue} reçus";
        }

        return $anomalies;
    }

    /**
     * @param  list<string>  $transfertIds
     * @return array<string, list<array{action: string, label: string, par: ?string, le: string}>>
     */
    private function activites(array $transfertIds): array
    {
        if ($transfertIds === []) {
            return [];
        }

        return TransfertActivite::with('user.personne:id,prenom,nom,nom_complet')
            ->whereIn('transfert_logistique_id', $transfertIds)
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->groupBy('transfert_logistique_id')
            ->map(fn (Collection $g) => $g->map(fn (TransfertActivite $a) => [
                'action' => $a->action,
                'label' => self::LIBELLES_ACTIONS[$a->action] ?? $a->action_label,
                'par' => $this->nomPersonne($a->user),
                'le' => $a->created_at?->format('d/m/Y H:i'),
            ])->values()->all())
            ->all();
    }

    /**
     * Livreurs commissionnés sur le transfert : figés à la génération de la commission, alors que la
     * composition de l'équipe n'est pas historisée.
     *
     * @param  list<string>  $transfertIds
     * @return array<string, list<string>>
     */
    private function livreurs(array $transfertIds): array
    {
        if ($transfertIds === []) {
            return [];
        }

        return DB::table('commission_enveloppes as ce')
            ->join('commission_enveloppe_parts as cp', 'cp.enveloppe_id', '=', 'ce.id')
            ->join('livreurs as l', 'l.id', '=', 'cp.beneficiaire_id')
            ->leftJoin('personnes as p', 'p.id', '=', 'l.personne_id')
            ->where('ce.source_type', TransfertLogistique::class)
            ->whereIn('ce.source_id', $transfertIds)
            ->where('cp.beneficiaire_type', 'livreur')
            ->get(['ce.source_id', 'l.nom_complet', 'p.prenom', 'p.nom'])
            ->groupBy('source_id')
            ->map(fn (Collection $g) => $g->map(fn ($l) => trim((string) ($l->nom_complet ?: trim(($l->prenom ?? '').' '.($l->nom ?? '')))))
                ->filter()->unique()->values()->all())
            ->all();
    }

    /**
     * @param  list<string>  $ligneIds
     * @return array<string, list<array{type: string, site: string, quantite: int, le: string, annule: bool}>>
     */
    private function mouvements(array $ligneIds): array
    {
        if ($ligneIds === []) {
            return [];
        }

        return DB::table('mouvements_stock as m')
            ->join('sites as s', 's.id', '=', 'm.site_id')
            ->where('m.source_type', TransfertLigne::class)
            ->whereIn('m.source_id', $ligneIds)
            ->orderBy('m.created_at')->orderBy('m.id')
            ->get(['m.source_id', 'm.type', 's.nom', 'm.quantite', 'm.created_at', 'm.annule_par_id', 'm.notes'])
            ->groupBy('source_id')
            ->map(fn (Collection $g) => $g->map(fn ($m) => [
                'type' => $m->type === 'entree' ? 'Entrée' : 'Sortie',
                'site' => $m->nom,
                'quantite' => (int) $m->quantite,
                'le' => Carbon::parse($m->created_at)->format('d/m/Y H:i'),
                'annule' => $m->annule_par_id !== null,
                'contre_mouvement' => str_starts_with((string) $m->notes, 'Contre-mouvement'),
            ])->values()->all())
            ->all();
    }

    private function nomPersonne(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }
        $p = $user->personne;
        $nom = trim(($p->prenom ?? '').' '.($p->nom ?? ''));

        return $nom !== '' ? $nom : ($p->nom_complet ?? $user->name ?? null);
    }
}
