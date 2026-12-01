<?php

namespace App\Support\Depenses;

use App\Enums\StatutDepense;
use App\Models\Client;
use App\Models\Depense;
use App\Models\DroitCreationDepense;
use App\Models\Employe;
use App\Models\Livreur;
use App\Models\Parrain;
use App\Models\Prestataire;
use App\Models\Proprietaire;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\DroitCreationDepenseService;
use App\Support\Periodes\Periode;
use Illuminate\Database\Eloquent\Builder;

/**
 * Requête filtrée, préchargement des bénéficiaires et sérialisation d'une ligne de dépense —
 * extrait de DepenseController::buildQuery()/preloadBeneficiaires()/transformDepense(), partagé
 * à l'identique par Index/ExportCsv/Imprimer (les 3 seules actions qui listent des dépenses).
 * Le préchargement en masse (preloadBeneficiaires) évite le N+1 que produirait une résolution
 * bénéficiaire par bénéficiaire pendant la sérialisation de chaque ligne.
 */
final class DepenseListingService
{
    /**
     * Index (organization_id, statut, date_depense, …) de depenses, couvrant pour les sommes depuis la
     * migration du 25/11/2026 (même nom, mêmes trois premières colonnes).
     */
    public const INDEX_STATUT_DATE = 'depenses_organization_id_statut_date_depense_index';

    /** Filtres qui ont leur propre index : en leur présence, l'index n'est jamais imposé aux statistiques. */
    private const FILTRES_AVEC_INDEX_PROPRE = ['type', 'categorie', 'vehicule', 'vehicule_ids', 'proprietaire_id', 'concerne', 'telephone_concerne'];

    public function __construct(
        private readonly DroitCreationDepenseService $droitCreationDepense,
        private readonly DepensePerimetre $perimetre,
    ) {}

    /**
     * @param  ?array<int, string>  $siteIds  agences du filtre déjà croisées avec le périmètre
     *                                        (DepensePerimetre::sitesFiltres) : null = tout le périmètre
     * @param  ?Periode  $periode  période résolue par le contrôleur (Periode::depuisRequeteValidee)
     */
    public function query(User $user, array $filters, ?array $siteIds = null, ?Periode $periode = null): Builder
    {
        $orgId = $user->organization_id;
        // L'identifiant (ULID, croissant avec la saisie) départage les dépenses de même date et de même
        // seconde de saisie : sans lui, leur ordre dépendait du plan d'exécution, et une dépense à la
        // frontière de deux pages pouvait apparaître deux fois ou pas du tout.
        $query = $this->perimetre->appliquer(Depense::forOrg($orgId), $user)
            ->orderByDesc('date_depense')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['type'])) {
            $query->whereIn('depense_type_id', (array) $filters['type']);
        }
        if (! empty($filters['statut'])) {
            $query->whereIn('statut', (array) $filters['statut']);
        }
        if (! empty($filters['categorie'])) {
            $query->whereHas('depenseType', fn ($q) => $q->whereIn('categorie', (array) $filters['categorie']));
        }
        if ($siteIds !== null) {
            $query->whereIn('site_id', $siteIds);
        }
        $periode?->appliquer($query, 'date_depense', colonneDate: true);

        if (! empty($filters['vehicule'])) {
            $likeVeh = '%'.$filters['vehicule'].'%';
            $likeImmat = '%'.preg_replace('/[\s\-]/', '', $filters['vehicule']).'%';
            $query->where('beneficiaire_type', 'vehicule')
                ->whereHas('vehiculeBeneficiaire', fn ($q) => $q
                    ->where('nom_vehicule', 'LIKE', $likeVeh)
                    ->orWhereRaw("REPLACE(REPLACE(immatriculation, '-', ''), ' ', '') LIKE ?", [$likeImmat])
                );
        }

        // Propriétaire → véhicules (cf. docs/depenses-filtres.md) : le propriétaire ne sert qu'à
        // désigner un parc de véhicules, jamais la personne concernée de la dépense. Seules les
        // dépenses imputées à l'un de ces véhicules remontent, même si le propriétaire n'est le
        // concerné d'aucune dépense.
        $vehiculeIds = array_values(array_filter((array) ($filters['vehicule_ids'] ?? [])));
        if (! empty($filters['proprietaire_id']) || $vehiculeIds !== []) {
            $query->where('beneficiaire_type', 'vehicule');

            if ($vehiculeIds !== []) {
                $query->whereIn('beneficiaire_id', $vehiculeIds);
            }
            if (! empty($filters['proprietaire_id'])) {
                $query->whereIn('beneficiaire_id', Vehicule::withTrashed()
                    ->where('organization_id', $orgId)
                    ->where('proprietaire_id', $filters['proprietaire_id'])
                    ->select('id'));
            }
        }

        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $digits = preg_replace('/\D/', '', $filters['search']);
            $likeTel = $digits ? '%'.$digits.'%' : null;
            $likeImmat = '%'.preg_replace('/[\s\-]/', '', $filters['search']).'%';

            $query->where(function ($w) use ($like, $likeTel, $likeImmat) {
                $norm = "REPLACE(REPLACE(telephone, ' ', ''), '-', '')";

                $w->where('commentaire', 'LIKE', $like)
                    ->orWhereHas('depenseType', fn ($q) => $q->where('libelle', 'LIKE', $like))
                    ->orWhere(fn ($w2) => $w2
                        ->where('beneficiaire_type', 'vehicule')
                        ->whereHas('vehiculeBeneficiaire', fn ($q) => $q
                            ->where('nom_vehicule', 'LIKE', $like)
                            ->orWhereRaw("REPLACE(REPLACE(immatriculation, '-', ''), ' ', '') LIKE ?", [$likeImmat])
                        )
                    )
                    ->orWhere(fn ($w2) => $w2
                        ->where('beneficiaire_type', 'employe')
                        ->whereHas('employeBeneficiaire', fn ($q) => $q->whereHas('personne', function ($p) use ($like, $likeTel, $norm) {
                            $p->where('nom', 'LIKE', $like)
                                ->orWhere('prenom', 'LIKE', $like)
                                ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", [$like]);
                            if ($likeTel) {
                                $p->orWhereRaw("{$norm} LIKE ?", [$likeTel]);
                            }
                        }))
                    )
                    ->orWhere(fn ($w2) => $w2
                        ->where('beneficiaire_type', 'livreur')
                        ->whereHas('livreurBeneficiaire', function ($q) use ($like, $likeTel, $norm) {
                            $q->where('livreurs.nom_complet', 'LIKE', $like)
                                ->orWhereHas('personne', function ($p) use ($like, $likeTel, $norm) {
                                    $p->where('nom', 'LIKE', $like)
                                        ->orWhere('prenom', 'LIKE', $like)
                                        ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", [$like]);
                                    if ($likeTel) {
                                        $p->orWhereRaw("{$norm} LIKE ?", [$likeTel]);
                                    }
                                });
                        })
                    )
                    ->orWhere(fn ($w2) => $w2
                        ->where('beneficiaire_type', 'proprietaire')
                        ->whereHas('proprietaireBeneficiaire', fn ($q) => $q->whereHas('personne', function ($p) use ($like, $likeTel, $norm) {
                            $p->where('nom', 'LIKE', $like)
                                ->orWhere('prenom', 'LIKE', $like)
                                ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", [$like]);
                            if ($likeTel) {
                                $p->orWhereRaw("{$norm} LIKE ?", [$likeTel]);
                            }
                        }))
                    )
                    ->orWhere(fn ($w2) => $w2
                        ->where('beneficiaire_type', 'prestataire')
                        ->whereHas('prestataireBeneficiaire', $this->matchPrestataireIdentite($like, $likeTel, $norm))
                    )
                    ->orWhere(fn ($w2) => $w2
                        ->where('beneficiaire_type', 'parrain')
                        ->whereHas('parrainBeneficiaire', fn ($q) => $q->whereHas('personne', function ($p) use ($like, $likeTel, $norm) {
                            $p->where('nom', 'LIKE', $like)
                                ->orWhere('prenom', 'LIKE', $like)
                                ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", [$like]);
                            if ($likeTel) {
                                $p->orWhereRaw("{$norm} LIKE ?", [$likeTel]);
                            }
                        }))
                    )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'client')
                    ->whereHas('clientBeneficiaire', fn ($q) => $q
                        ->where('nom', 'LIKE', $like)
                        ->orWhere('prenom', 'LIKE', $like)
                        ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", [$like])
                        ->when($likeTel, fn ($query) => $query->orWhereRaw("{$norm} LIKE ?", [$likeTel]))
                    )
                    );
            });
        }

        if (! empty($filters['concerne'])) {
            $like = '%'.$filters['concerne'].'%';
            $digits = preg_replace('/\D/', '', $filters['concerne']);
            $likeTel = $digits ? '%'.$digits.'%' : null;
            $norm = "REPLACE(REPLACE(telephone, ' ', ''), '-', '')";

            $query->where(function ($w) use ($like, $likeTel, $norm) {
                $matchPersonne = function ($q) use ($like, $likeTel, $norm) {
                    $q->whereHas('personne', function ($p) use ($like, $likeTel, $norm) {
                        $p->where('nom', 'LIKE', $like)
                            ->orWhere('prenom', 'LIKE', $like)
                            ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", [$like]);
                        if ($likeTel) {
                            $p->orWhereRaw("{$norm} LIKE ?", [$likeTel]);
                        }
                    });
                };

                $w->where(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'employe')
                    ->whereHas('employeBeneficiaire', $matchPersonne)
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'livreur')
                    ->whereHas('livreurBeneficiaire', fn ($q) => $q
                        ->where('livreurs.nom_complet', 'LIKE', $like)
                        ->orWhere($matchPersonne))
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'proprietaire')
                    ->whereHas('proprietaireBeneficiaire', $matchPersonne)
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'vehicule')
                    ->whereHas('vehiculeBeneficiaire', fn ($q) => $q->where('nom_vehicule', 'LIKE', $like))
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'prestataire')
                    ->whereHas('prestataireBeneficiaire', $this->matchPrestataireIdentite($like, $likeTel, $norm))
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'parrain')
                    ->whereHas('parrainBeneficiaire', $matchPersonne)
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'client')
                    ->whereHas('clientBeneficiaire', fn ($q) => $q
                        ->where('nom', 'LIKE', $like)
                        ->orWhere('prenom', 'LIKE', $like)
                        ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", [$like])
                        ->when($likeTel, fn ($query) => $query->orWhereRaw("{$norm} LIKE ?", [$likeTel]))
                    )
                );
            });
        }

        if (! empty($filters['telephone_concerne'])) {
            $digits = preg_replace('/\D/', '', $filters['telephone_concerne']);
            $likeTel = '%'.($digits ?: $filters['telephone_concerne']).'%';
            $query->where(function ($w) use ($likeTel) {
                $norm = "REPLACE(REPLACE(telephone, ' ', ''), '-', '')";
                $matchTel = fn ($q) => $q->whereHas('personne', fn ($p) => $p->whereRaw("{$norm} LIKE ?", [$likeTel]));

                $w->where(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'employe')
                    ->whereHas('employeBeneficiaire', $matchTel)
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'livreur')
                    ->whereHas('livreurBeneficiaire', $matchTel)
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'proprietaire')
                    ->whereHas('proprietaireBeneficiaire', $matchTel)
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'prestataire')
                    ->whereHas('prestataireBeneficiaire', fn ($q) => $q
                        ->whereHas('personne', fn ($p) => $p->whereRaw("{$norm} LIKE ?", [$likeTel]))
                        ->orWhereHas('entrepriseTierce', fn ($e) => $e->whereRaw("REPLACE(REPLACE(telephone, ' ', ''), '-', '') LIKE ?", [$likeTel]))
                    )
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'parrain')
                    ->whereHas('parrainBeneficiaire', $matchTel)
                )->orWhere(fn ($w2) => $w2
                    ->where('beneficiaire_type', 'client')
                    ->whereHas('clientBeneficiaire', fn ($q) => $q->whereRaw("{$norm} LIKE ?", [$likeTel]))
                );
            });
        }

        if (isset($filters['montant']) && $filters['montant'] !== '') {
            $query->where('montant', (float) $filters['montant']);
        }

        // Aucune indication d'index pour les lignes (page, export, impression) : l'index de tri
        // (organization_id, date_depense, created_at) donne l'ordre de la liste sans tri, et MySQL comme
        // MariaDB le choisissent seuls (docs/depenses-filtres.md, « Performances »).
        return $query;
    }

    /**
     * Requête des statistiques de la liste (totaux et compteurs) : les filtres de query(), sans tri.
     * Avec un filtre de statut, MySQL choisit sinon un index qui ne filtre que l'organisation et relit
     * chaque dépense (5 s pour « Validées · Cette année » sur 200 000 dépenses) : on lui impose l'index
     * couvrant (organization_id, statut, date_depense, …), jamais avec un filtre qui a son propre index
     * (imposeIndexStatut). FORCE INDEX est compris par MySQL et MariaDB ; les autres moteurs gardent
     * leur plan.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $siteIds
     */
    public function queryStatistiques(User $user, array $filters, ?array $siteIds = null, ?Periode $periode = null): Builder
    {
        $query = $this->query($user, $filters, $siteIds, $periode)->reorder();

        if (self::imposeIndexStatut($filters, $siteIds)
            && in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->getQuery()->forceIndex(self::INDEX_STATUT_DATE);
        }

        return $query;
    }

    /**
     * Vrai si les statistiques de la liste doivent imposer l'index (organization_id, statut,
     * date_depense, …) : un filtre de statut est actif et aucun filtre n'a son propre index — agence
     * (`site_id`), type et catégorie (`depense_type_id`), personne concernée (`dep_org_ben_idx`).
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $siteIds  agences filtrées ; null = aucune sélection
     */
    public static function imposeIndexStatut(array $filters, ?array $siteIds): bool
    {
        if (empty($filters['statut']) || $siteIds !== null) {
            return false;
        }

        foreach (self::FILTRES_AVEC_INDEX_PROPRE as $filtre) {
            if (! empty($filters[$filtre])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Un Prestataire porte son identité soit via Personne (physique) soit via EntrepriseTierce
     * (morale) — jamais les deux, cf. Prestataire::$appends. Les recherches "concerne"/"search"
     * doivent matcher les deux chemins, contrairement à employe/livreur/proprietaire qui n'ont
     * qu'une seule identité possible (Personne).
     */
    private function matchPrestataireIdentite(string $like, ?string $likeTel, string $norm): \Closure
    {
        return function ($q) use ($like, $likeTel, $norm) {
            $q->whereHas('personne', function ($p) use ($like, $likeTel, $norm) {
                $p->where('nom', 'LIKE', $like)
                    ->orWhere('prenom', 'LIKE', $like)
                    ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", [$like]);
                if ($likeTel) {
                    $p->orWhereRaw("{$norm} LIKE ?", [$likeTel]);
                }
            })->orWhereHas('entrepriseTierce', function ($e) use ($like, $likeTel) {
                $e->where('raison_sociale', 'LIKE', $like);
                if ($likeTel) {
                    $e->orWhereRaw("REPLACE(REPLACE(telephone, ' ', ''), '-', '') LIKE ?", [$likeTel]);
                }
            });
        };
    }

    public function transform(Depense $d, array $labelCache, array $vehiculeInfoCache, ?User $user = null, ?DroitCreationDepense $droitValidation = null): array
    {
        $categorie = $d->depenseType?->categorie;
        $cacheKey = "{$d->beneficiaire_type}:{$d->beneficiaire_id}";

        $vehiculeNom = null;
        $concerneReelLabel = $labelCache[$cacheKey] ?? null;
        $impactMessage = $categorie?->impactMessage() ?? '';
        $traitable = $user !== null && $d->statut === StatutDepense::SOUMIS
            && $this->droitCreationDepense->peutValiderSurSite($user, $droitValidation, $d->site_id);

        if ($d->beneficiaire_type === 'vehicule' && $d->beneficiaire_id) {
            $vehiculeNom = $labelCache[$cacheKey] ?? null;
            $extra = $vehiculeInfoCache[$d->beneficiaire_id] ?? null;
            if ($extra) {
                $concerneReelLabel = $extra['concerne_reel_label'];
                $impactMessage = $extra['impact_message'];
            }
        }

        $beneficiaireTelephone = null;
        $vehiculeImmatriculation = null;

        if ($d->beneficiaire_type === 'vehicule' && $d->beneficiaire_id) {
            $extra = $vehiculeInfoCache[$d->beneficiaire_id] ?? null;
            if ($extra) {
                $vehiculeImmatriculation = $extra['immatriculation'] ?? null;
                $beneficiaireTelephone = $extra['telephone'] ?? null;
            }
        } else {
            $beneficiaireTelephone = $labelCache["tel:{$d->beneficiaire_type}:{$d->beneficiaire_id}"] ?? null;
        }

        return [
            'id' => $d->id,
            'montant' => (float) $d->montant,
            'date_depense' => $d->date_depense->toDateString(),
            'statut' => $d->statut->value,
            'statut_label' => $d->statut->label(),
            'commentaire' => $d->commentaire,
            'type' => $d->depenseType ? [
                'id' => $d->depenseType->id,
                'libelle' => $d->depenseType->libelle,
                'categorie' => $categorie?->value,
                'categorie_label' => $categorie?->label(),
                'impact_message' => $impactMessage,
                'commentaire_obligatoire' => $d->depenseType->commentaire_obligatoire,
                'justificatif_obligatoire' => $d->depenseType->justificatif_obligatoire,
            ] : null,
            'beneficiaire_type' => $d->beneficiaire_type,
            'beneficiaire_id' => $d->beneficiaire_id,
            'beneficiaire_label' => $concerneReelLabel,
            'beneficiaire_telephone' => $beneficiaireTelephone,
            'vehicule_nom' => $vehiculeNom,
            'vehicule_id' => ($d->beneficiaire_type === 'vehicule') ? $d->beneficiaire_id : null,
            'vehicule_immatriculation' => $vehiculeImmatriculation,
            // ADR 0031 : identifie une ancienne dépense carburant enregistrée « sans commande » (exception
            // supprimée le 17/10/2026, historique conservé).
            'commande_reference' => $d->commandeVente?->reference ?? $d->transfertLogistique?->reference,
            'sans_commande' => $d->motif_sans_commande !== null,
            'site' => $d->site ? ['id' => $d->site->id, 'nom' => $d->site->nom] : null,
            'user' => ['id' => $d->user->id, 'name' => $d->user->name],
            'validateur' => $d->validateur ? ['id' => $d->validateur->id, 'name' => $d->validateur->name] : null,
            'can_valider' => $traitable && $user->can('depenses.valider')
                && $this->droitCreationDepense->peutValiderMontant($user, $droitValidation, (float) $d->montant),
            'can_rejeter' => $traitable && $user->can('depenses.rejeter'),
        ];
    }

    /**
     * Options du filtre Propriétaire : tout propriétaire possédant au moins un véhicule, qu'il
     * soit ou non le concerné d'une dépense. `recherche` porte le téléphone sans séparateurs pour
     * qu'une saisie « 623164833 » retrouve « +224 623 16 48 33 ».
     *
     * @return list<array{value: string, label: string, recherche: string}>
     */
    public function optionsProprietaires(string $orgId): array
    {
        return Proprietaire::where('organization_id', $orgId)
            ->whereHas('vehicules')
            ->with('personne')
            ->get()
            ->map(fn (Proprietaire $p) => [
                'value' => $p->id,
                'label' => $p->telephone ? $p->nom_affichage.' — '.$p->telephone : $p->nom_affichage,
                'recherche' => trim($p->nom_complet.' '.preg_replace('/\D/', '', (string) $p->telephone)),
            ])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Options du filtre Véhicule, chacune rattachée à son propriétaire actuel (relation
     * Propriétaire → Véhicules) pour que l'écran restreigne la liste au propriétaire choisi.
     * Les véhicules inactifs restent proposés : leurs dépenses passées restent consultables.
     *
     * @return list<array{value: string, label: string, proprietaire_id: ?string}>
     */
    public function optionsVehicules(string $orgId): array
    {
        return Vehicule::where('organization_id', $orgId)
            ->orderBy('nom_vehicule')
            ->get(['id', 'nom_vehicule', 'immatriculation', 'proprietaire_id'])
            ->map(fn (Vehicule $v) => [
                'value' => $v->id,
                'label' => $v->immatriculation ? $v->nom_vehicule.' — '.$v->immatriculation : $v->nom_vehicule,
                'proprietaire_id' => $v->proprietaire_id,
            ])
            ->all();
    }

    public function preloadBeneficiaires(array $depenses): array
    {
        $labelCache = [];
        $vehiculeInfoCache = [];

        $byType = collect($depenses)
            ->filter(fn ($d) => $d->beneficiaire_type && $d->beneficiaire_id)
            ->groupBy('beneficiaire_type');

        foreach ($byType as $type => $items) {
            $ids = $items->pluck('beneficiaire_id')->unique()->values()->all();

            if ($type === 'vehicule') {
                $models = Vehicule::with(['proprietaire:id,personne_id', 'proprietaire.personne'])
                    ->findMany($ids, ['id', 'nom_vehicule', 'immatriculation', 'proprietaire_id']);

                foreach ($models as $model) {
                    $labelCache["vehicule:{$model->id}"] = $model->nom_vehicule;

                    if ($model->proprietaire_id) {
                        $propNom = trim("{$model->proprietaire->prenom} {$model->proprietaire->nom}");
                        $vehiculeInfoCache[$model->id] = [
                            'concerne_reel_label' => $propNom,
                            'impact_message' => "Cette dépense sera déduite de la commission de {$propNom}.",
                            'immatriculation' => $model->immatriculation,
                            'telephone' => $model->proprietaire->telephone,
                        ];
                    } else {
                        $vehiculeInfoCache[$model->id] = [
                            'concerne_reel_label' => 'Agence ELM',
                            'impact_message' => 'Ce véhicule est interne ELM. La dépense sera comptabilisée comme charge entreprise.',
                            'immatriculation' => $model->immatriculation,
                            'telephone' => null,
                        ];
                    }
                }
            } else {
                // Identité civile portée par Personne (nom/prenom/telephone) — nom_complet
                // reste une colonne propre au livreur, utilisée en repli par libelleAffichage().
                // Prestataire est à part : identité physique (Personne) OU morale
                // (EntrepriseTierce), jamais une colonne directe — d'où fields=null (toutes
                // colonnes) et les accesseurs nom_complet/phone plutôt que nom/prenom/telephone.
                $fields = match (true) {
                    $type === 'livreur' => ['id', 'personne_id', 'nom_complet'],
                    $type === 'prestataire' => null,
                    $type === 'client' => ['id', 'nom', 'prenom', 'nom_complet', 'telephone'],
                    default => ['id', 'personne_id'],
                };

                $models = match ($type) {
                    'employe' => Employe::with('personne')->findMany($ids, $fields),
                    'livreur' => Livreur::with('personne')->findMany($ids, $fields),
                    'proprietaire' => Proprietaire::with('personne')->findMany($ids, $fields),
                    'prestataire' => Prestataire::with(['personne', 'entrepriseTierce'])->findMany($ids),
                    'client' => Client::findMany($ids, $fields),
                    'parrain' => Parrain::with('personne')->findMany($ids, $fields),
                    default => collect(),
                };

                foreach ($models as $model) {
                    if ($type === 'prestataire') {
                        $labelCache["prestataire:{$model->id}"] = $model->nom_complet;
                        $labelCache["tel:prestataire:{$model->id}"] = $model->phone;

                        continue;
                    }

                    if ($type === 'client') {
                        $labelCache["client:{$model->id}"] = $model->nom_complet;
                        $labelCache["tel:client:{$model->id}"] = $model->telephone;

                        continue;
                    }

                    $labelCache["{$type}:{$model->id}"] = $type === 'livreur'
                        ? $model->libelleAffichage()
                        : trim("{$model->prenom} {$model->nom}");
                    $labelCache["tel:{$type}:{$model->id}"] = $model->telephone ?? null;
                }
            }
        }

        return [$labelCache, $vehiculeInfoCache];
    }
}
