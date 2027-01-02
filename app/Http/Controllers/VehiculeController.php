<?php

namespace App\Http\Controllers;

use App\Enums\CategorieVehicule;
use App\Enums\CommissionScopeType;
use App\Enums\CommissionUniteCalcul;
use App\Features\ModuleFeature;
use App\Http\Controllers\Settings\CommissionRegleController;
use App\Models\Categorie;
use App\Models\CommissionCibleType;
use App\Models\CommissionProcessus;
use App\Models\CommissionRegle;
use App\Models\Depense;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivraisonPartageCategorie;
use App\Models\EquipeLivreur;
use App\Models\Parametre;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\TypeVehicule;
use App\Models\User;
use App\Models\Vehicule;
use App\Models\VehiculeFrais;
use App\Services\Commission\CommissionPartageLivraisonCategorieChecker;
use App\Services\Commission\CommissionPartageLivraisonValidator;
use App\Services\Commission\CommissionProcessusDefaults;
use App\Services\Commission\PartageConformiteVehiculesService;
use App\Services\Commission\PartParrainService;
use App\Services\DerogationImpayesService;
use App\Services\ImageService;
use App\Services\ImportVehiculesMaj\ExportVehiculesMajExport;
use App\Services\ModuleService;
use App\Services\SavedFilterService;
use App\Services\VehiculeCapaciteService;
use App\Services\Vehicules\VehiculeListExport;
use App\Services\Vehicules\VehiculeSituationVentesService;
use App\Support\Depenses\DepensePerimetre;
use App\Support\Periodes\Periode;
use App\Support\SavedFilters\SavedFilterScopes;
use App\Support\Vehicules\ListeVehicules;
use App\Support\Vehicules\VehiculeIndexFilters;
use App\Support\Ventes\CommandeVenteFormBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;

class VehiculeController extends Controller
{
    public function __construct(
        private readonly VehiculeCapaciteService $vehiculeCapaciteService,
        private readonly VehiculeSituationVentesService $situationVentesService,
    ) {}

    /** Relations lues par les filtres, la recherche, les tris et les compteurs de la liste. */
    private const RELATIONS_LISTE = ['typeVehicule', 'proprietaire.personne', 'proprietaire.user.sites', 'equipe', 'capacites'];

    /** Relations complémentaires des seules lignes affichées (vehiculeData). */
    private const RELATIONS_LIGNE = ['site', 'parrain.personne', 'equipe.membres.livreur.personne', 'capacites.categorie'];

    /** Agence du propriétaire : site par défaut de son compte, sinon son premier site. */
    private function agenceProprietaire(Vehicule $v): ?Site
    {
        $proprietaireUser = $v->proprietaire?->user;

        return $proprietaireUser
            ? (($proprietaireUser->sites->firstWhere('pivot.is_default', true)) ?? $proprietaireUser->sites->first())
            : null;
    }

    /**
     * Champs de la liste lus par les filtres, la recherche, les tris, les compteurs et les options,
     * calculés pour TOUS les véhicules : mêmes valeurs que vehiculeData() (vérifié par
     * VehiculeListePagineeTest), sans les données des seules lignes affichées.
     */
    private function ligneListe(Vehicule $v): array
    {
        $agence = $this->agenceProprietaire($v);

        return [
            'id' => $v->id,
            'nom_vehicule' => $v->nom_vehicule,
            'immatriculation' => $v->immatriculation,
            'type_vehicule_id' => $v->type_vehicule_id,
            'type_label' => $v->type_label,
            'capacites' => $v->capacites->map(fn ($c) => ['capacite_max' => $c->capacite_max])->values()->all(),
            'site_id' => $v->site_id,
            'proprietaire_nom' => $v->proprietaire ? trim($v->proprietaire->prenom.' '.$v->proprietaire->nom) : null,
            'proprietaire_telephone' => $v->proprietaire?->telephone,
            'agence_nom' => $agence?->nom,
            'agence_id' => $agence?->id,
            'equipe_nom' => $v->equipe ? $v->nom_vehicule : null,
            'livraison_vente' => $v->livraison_vente,
            'livraison_logistique' => $v->livraison_logistique,
            'livraison_grossiste' => $v->livraison_grossiste,
            'usage_label' => $v->usage_label,
            'is_active' => $v->is_active,
        ];
    }

    private function vehiculeData(Vehicule $v): array
    {
        $equipe = $v->equipe;
        $membres = $equipe ? $equipe->loadMissing('membres.livreur')->membres : collect();
        $agence = $this->agenceProprietaire($v);

        return [
            'id' => $v->id,
            'nom_vehicule' => $v->nom_vehicule,
            'marque' => $v->marque,
            'modele' => $v->modele,
            'immatriculation' => $v->immatriculation,
            'type_vehicule_id' => $v->type_vehicule_id,
            'type_label' => $v->type_label,
            // Capacités maximales de chargement, propres à CE véhicule (aucun héritage depuis
            // le type — cf. VehiculeCapaciteService).
            'capacites' => $this->vehiculeCapaciteService->capacitesParCategorieAvecNoms($v),
            'charge_utile_kg' => $v->charge_utile_kg,
            'volume_utile_m3' => $v->volume_utile_m3,
            // Catégories exigeant une capacité pour être vendues, absentes de ce véhicule (ADR 0042).
            'capacites_manquantes' => $this->vehiculeCapaciteService->capacitesObligatoiresManquantes($v),
            'site_id' => $v->site_id,
            'site_nom' => $v->relationLoaded('site') ? $v->site?->nom : null,
            'categorie' => $v->categorie?->value,
            'categorie_label' => $v->categorie_label,
            'proprietaire_id' => $v->proprietaire_id,
            'proprietaire_nom' => $v->proprietaire ? trim($v->proprietaire->prenom.' '.$v->proprietaire->nom) : null,
            // Libellé d'affichage unique (raison sociale pour une entreprise, sinon identité
            // civile) — utilisé partout où le propriétaire est montré, y compris pour le
            // propriétaire interne par défaut (peut lui aussi être une entreprise).
            'proprietaire_nom_affichage' => $v->proprietaire?->nom_affichage,
            'proprietaire_est_entreprise' => $v->proprietaire?->est_entreprise ?? false,
            'proprietaire_telephone' => $v->proprietaire?->telephone,
            'proprietaire_code_phone_pays' => $v->proprietaire?->code_phone_pays,
            'agence_nom' => $agence?->nom,
            'agence_id' => $agence?->id,
            // Parrainage (phase 1, sans commission ni historique — cf.
            // docs/parrainage-vehicule.md). code_pays exposé (contrairement à proprietaire_*)
            // car édité en place depuis cette fiche, pas via une page dédiée avec splitPhone().
            'parrain_id' => $v->parrain_id,
            'parrain_nom_complet' => $v->parrain?->nom_complet,
            'parrain_telephone' => $v->parrain?->telephone,
            'parrain_code_phone_pays' => $v->parrain?->code_phone_pays,
            'parrain_code_pays' => $v->parrain?->code_pays,
            'parrain_pays' => $v->parrain?->pays,
            'parrain_ville' => $v->parrain?->ville,
            'parrain_adresse' => $v->parrain?->adresse,
            'equipe_id' => $equipe?->id,
            'equipe_nom' => $equipe ? $v->nom_vehicule : null,
            'livreur_principal_nom' => $membres->first()
                ? $this->membreLabel($membres->first())
                : null,
            // Jamais de prenom/nom affiché côté Eau La Maman : le libellé
            // (nom_complet, ou "Chauffeur-1" en filet de sécurité pour les
            // données historiques sans nom_complet) est déjà composé ici pour
            // ne pas dupliquer cette logique côté frontend — voir self::membreLabel().
            'equipe_membres' => $this->membresAvecLabel($membres)->map(fn ($m) => [
                'livreur_id' => $m['membre']->livreur_id,
                'livreur_nom' => $m['label'],
                'telephone' => $m['membre']->livreur?->telephone ?? null,
                'role' => $m['membre']->role,
                // Un livreur inactif (désactivé ou auto-inscrit non approuvé) peut rester membre :
                // sans ce statut, l'équipe paraît complète alors que la distribution est refusée.
                'livreur_actif' => (bool) ($m['membre']->livreur?->is_active ?? false),
                'livreur_a_un_compte' => $m['membre']->livreur?->user_id !== null,
                'taux_commission' => (float) $m['membre']->taux_commission,
                'montant_par_pack' => (int) $m['membre']->montant_par_pack,
            ])->values()->all(),
            'frais' => $v->relationLoaded('frais')
                ? $v->frais->map(fn (VehiculeFrais $f) => [
                    'id' => $f->id,
                    'montant' => (float) $f->montant,
                    'type' => $f->type,
                    'commentaire' => $f->commentaire,
                    'created_at' => $f->created_at?->format('d/m/Y H:i'),
                    'createur_nom' => $f->relationLoaded('createur') ? $f->createur?->name : null,
                ])->values()->all()
                : [],
            'frais_total' => $v->relationLoaded('frais') ? (float) $v->frais->sum('montant') : 0.0,
            'livraison_vente' => $v->livraison_vente,
            'livraison_logistique' => $v->livraison_logistique,
            'livraison_grossiste' => $v->livraison_grossiste,
            'usage_label' => $v->usage_label,
            'photo_url' => $v->photo_url,
            'is_active' => $v->is_active,
            // Dérogation de contrôle des impayés : plafond individuel, propre à CE véhicule
            // (cf. SolvabiliteService::seuilApplicableVehicule()) — jamais hérité de son type.
            'derogation_impayes_autorisee' => $v->derogation_impayes_autorisee,
            'seuil_derogation_impayes' => $v->seuil_derogation_impayes,
        ];
    }

    /**
     * Libellé = nom_complet du livreur — jamais construit depuis prenom/nom,
     * qui ne sont jamais affichés côté Eau La Maman. nom_complet est désormais
     * toujours renseigné à la création d'un livreur (repli automatique sur une
     * désignation "Chauffeur-1 {véhicule}", cf. Livreur::designationParDefaut()),
     * donc PAS de préfixe "Chauffeur-1 — " ajouté ici : ça doublonnerait ce que
     * nom_complet porte déjà. Le calcul d'ordinal ne sert plus que de filet de
     * sécurité pour les données historiques créées avant ce repli automatique
     * (nom_complet encore vide en base).
     *
     * @return Collection<int, array{membre: EquipeLivreur, label: string}>
     */
    private function membresAvecLabel(Collection $membres): Collection
    {
        $roleCounts = [];

        return $membres->map(function (EquipeLivreur $m) use (&$roleCounts) {
            $nomComplet = trim((string) ($m->livreur?->nom_complet ?? ''));

            if ($nomComplet !== '') {
                return ['membre' => $m, 'label' => $nomComplet];
            }

            $roleCounts[$m->role] = ($roleCounts[$m->role] ?? 0) + 1;
            $ordinal = ($m->role === 'chauffeur' ? 'Chauffeur-' : 'Convoyeur-').$roleCounts[$m->role];

            return ['membre' => $m, 'label' => $ordinal];
        });
    }

    private function membreLabel(EquipeLivreur $m): string
    {
        return $this->membresAvecLabel(collect([$m]))->first()['label'];
    }

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Vehicule::class);

        $request->validate([
            'saved_view' => ['nullable', 'ulid'],
            'tri' => ['nullable', 'in:'.implode(',', ListeVehicules::TRIS)],
            'sens' => ['nullable', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $savedViews = app(SavedFilterService::class);
        $savedView = $savedViews->applyToRequest($request, 'vehicules');
        $filters = $request->only($savedViews->filterKeys($request->user(), 'vehicules'));
        $filters = array_filter($filters, fn ($value) => $value !== null);
        $filters = validator($filters, [
            ...SavedFilterScopes::all($request->user())['vehicules']['criteria'],
            'site_ids' => ['array'],
            'site_ids.*' => ['ulid'],
        ])->validate();

        $orgId = auth()->user()->organization_id;
        // Les statuts Partages / Part du parrain ne sont calculés pour tous les véhicules que si un
        // filtre en dépend ; sinon seulement pour la page affichée (un statut ne dépend que de son
        // véhicule).
        $filtrePartage = ! empty($filters['partage']);
        $filtreParrain = ! empty($filters['parrain_part']);
        $modeles = Vehicule::with($filtrePartage ? [...self::RELATIONS_LISTE, 'equipe.membres.livreur'] : self::RELATIONS_LISTE)
            ->where('organization_id', $orgId)
            ->orderBy('nom_vehicule')
            ->get();
        $partages = $filtrePartage ? PartageConformiteVehiculesService::statuts($orgId, $modeles) : null;
        $partsParrain = $filtreParrain ? PartParrainService::statuts($modeles) : null;

        $lignes = $modeles->map(fn (Vehicule $v) => [
            ...$this->ligneListe($v),
            ...($partages !== null ? ['partages_commission' => $partages[$v->id] ?? []] : []),
            ...($partsParrain !== null ? ['parrain_part' => $partsParrain[$v->id] ?? null] : []),
        ]);

        $tri = $request->input('tri');
        $sens = $request->input('sens') === 'asc' ? 'asc' : 'desc';
        $page = (int) $request->input('page', 1);
        $filtrees = ListeVehicules::trier(VehiculeIndexFilters::apply($lignes, $filters), $tri, $sens);
        $total = $filtrees->count();

        // Données complètes des seules lignes affichées.
        $modelesParId = $modeles->keyBy('id');
        $affiches = new EloquentCollection(
            $filtrees->forPage($page, ListeVehicules::PAR_PAGE)->map(fn (array $l) => $modelesParId[$l['id']])->values()->all(),
        );
        $affiches->loadMissing(self::RELATIONS_LIGNE);
        $partagesAffiches = $partages ?? PartageConformiteVehiculesService::statuts($orgId, $affiches);
        $parrainAffiches = $partsParrain ?? PartParrainService::statuts($affiches);

        return Inertia::render('Vehicules/Index', [
            'saved_view' => $savedView,
            'filters' => $filters,
            'vehicules' => $affiches->map(fn (Vehicule $v) => [
                ...$this->vehiculeData($v),
                'partages_commission' => $partagesAffiches[$v->id] ?? [],
                'parrain_part' => $parrainAffiches[$v->id] ?? null,
            ])->values()->all(),
            'pagination' => [
                'page' => $page,
                'par_page' => ListeVehicules::PAR_PAGE,
                'total' => $total,
                'derniere_page' => max(1, (int) ceil($total / ListeVehicules::PAR_PAGE)),
                'tri' => $tri,
                'sens' => $tri !== null ? $sens : null,
            ],
            // Vue d'ensemble indépendante des filtres, sur tous les véhicules.
            'vehicule_stats' => VehiculeIndexFilters::stats($lignes),
            'types_options' => $lignes->unique('type_vehicule_id')->sortBy('type_label')
                ->map(fn ($v) => ['value' => $v['type_vehicule_id'], 'label' => $v['type_label']])->values(),
            'agences_proprietaires_options' => $lignes->whereNotNull('agence_id')->unique('agence_id')->sortBy('agence_nom')
                ->map(fn ($v) => ['value' => $v['agence_id'], 'label' => $v['agence_nom']])->values(),
        ]);
    }

    /**
     * Export "Exporter les véhicules" — instantané en lecture seule de la liste (mêmes colonnes
     * que Vehicules/Index.vue), jamais réimportable — à ne pas confondre avec exportMaj()
     * ci-dessous ("Exporter pour mise à jour"), qui produit un gabarit réimportable restreint aux
     * seuls champs modifiables.
     */
    public function export()
    {
        $this->authorize('viewAny', Vehicule::class);

        $vehicules = Vehicule::with(['typeVehicule', 'site', 'proprietaire', 'equipe.membres.livreur', 'capacites.categorie'])
            ->where('organization_id', auth()->user()->organization_id)
            ->orderBy('nom_vehicule')
            ->get();

        return Excel::download(
            new VehiculeListExport($vehicules),
            'vehicules-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    /**
     * Export "Exporter pour mise à jour" — une ligne par véhicule de l'organisation, préremplie
     * avec son état réel (site, capacités, usages), destinée à être réimportée telle quelle via
     * ImportVehiculesMajController après modification des seules colonnes autorisées. Gardée sur
     * ce contrôleur (et non ImportVehiculesMajController) car c'est un export de l'état courant
     * des véhicules, symétrique de l'action "Exporter" déjà présente sur d'autres pages de
     * liste — jamais un import flotte : ces deux imports/exports restent des chemins séparés.
     */
    public function exportMaj()
    {
        $this->authorize('viewAny', Vehicule::class);

        $orgId = auth()->user()->organization_id;

        $vehicules = Vehicule::with(['site', 'capacites'])
            ->where('organization_id', $orgId)
            ->orderBy('nom_vehicule')
            ->get();

        $categories = Categorie::where('organization_id', $orgId)
            ->orderBy('nom')
            ->get();

        return Excel::download(
            new ExportVehiculesMajExport($vehicules, $categories),
            'export-vehicules-maj.xlsx'
        );
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $this->authorize('create', Vehicule::class);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $initialProprietaireId = null;

        if ($request->filled('proprietaire_id')) {
            $initialProprietaireId = Proprietaire::query()
                ->where('organization_id', $orgId)
                ->where('is_active', true)
                ->whereKey($request->string('proprietaire_id')->toString())
                ->value('id');
        }

        $canChangeSite = $user->agitSurToutesLesAgences();
        $defaultSiteId = $this->defaultSiteId();

        // Un admin arrivant depuis une page de site (ex: ?site_id=... depuis
        // Sites/Show) voit ce site pré-sélectionné au lieu de son propre site
        // par défaut. Un non-admin ne peut de toute façon choisir que son site
        // (verrouillé côté formulaire), donc ce contexte ne s'applique pas à lui.
        if ($canChangeSite && $request->filled('site_id')) {
            $contextSiteId = Site::query()
                ->where('organization_id', $orgId)
                ->whereKey($request->string('site_id')->toString())
                ->value('id');
            if ($contextSiteId) {
                $defaultSiteId = $contextSiteId;
            }
        }

        return Inertia::render('Vehicules/Create', [
            'proprietaires' => $this->proprietairesOptions(),
            'types' => $this->typesOptions(),
            'categories_vehicule' => CategorieVehicule::options(),
            'categories_produit' => $this->categoriesProduitOptions(),
            'initial_proprietaire_id' => $initialProprietaireId,
            'sites' => $this->sitesOptions($user, $orgId),
            'default_site_id' => $defaultSiteId,
            'can_change_site' => $canChangeSite,
            'default_proprietaire_id' => Proprietaire::interneParDefautId($orgId),
            'seuil_global_impayes' => Parametre::getVentesSeuilImpayesMax($orgId),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Vehicule::class);

        $user = auth()->user();
        $orgId = $user->organization_id;
        abort_if(! $orgId, 403, "Votre compte n'est associé à aucune organisation.");

        $data = $request->validate($this->validationRules($orgId), $this->messages());
        $this->ensureAuMoinsUnUsage($data);

        // Non-admin : ne peut créer que sur son(ses) propre(s) site(s) — un
        // admin peut choisir n'importe quel site de l'organisation.
        if (! $user->agitSurToutesLesAgences()) {
            $allowedSiteIds = $user->sites()->pluck('sites.id')->all();
            abort_unless(
                in_array($data['site_id'], $allowedSiteIds, true),
                403,
                'Vous ne pouvez créer un véhicule que pour votre site.'
            );
        }

        $data = $this->normalizeStrings($data);

        // Propriété (qui possède) est indépendante de l'usage (vente/logistique) : sans
        // propriétaire tiers explicitement choisi, le véhicule est réputé appartenir à
        // l'organisation elle-même (propriétaire par défaut).
        $data['proprietaire_id'] ??= Proprietaire::interneParDefautId($orgId);
        $this->ensureCategorieCoherente($data, $orgId);
        $this->ensureDerogationCoherente($data, $orgId);

        if ($request->hasFile('photo')) {
            $data['photo_path'] = (new ImageService)->storeAsWebp($request->file('photo'), 'vehicules');
        }

        $capacites = $data['capacites'] ?? [];
        unset($data['photo'], $data['capacites']);
        $data['is_active'] = false; // inactif jusqu'à attribution d'une équipe

        $vehicule = DB::transaction(function () use ($data, $orgId, $capacites) {
            $vehicule = Vehicule::create([...$data, 'organization_id' => $orgId]);
            $this->vehiculeCapaciteService->syncCapacites($vehicule, $capacites, $orgId);

            return $vehicule;
        });

        return redirect()->route('vehicules.show', $vehicule)
            ->with('success', 'Véhicule créé avec succès.');
    }

    public function show(Request $request, Vehicule $vehicule, CommandeVenteFormBuilder $commandeFormBuilder): Response
    {
        $this->authorize('view', $vehicule);

        // "Processus disponible" ≠ "processus obligatoire" (révisé le 31/08/2026) : un véhicule
        // Vente-only n'a jamais Distribution client/Transfert logistique à configurer, et
        // inversement un véhicule Logistique-only n'a jamais Vente — cf.
        // CommissionProcessusDefaults::codesApplicablesPourVehicule(), source unique partagée avec
        // EquipeLivraisonController. Un véhicule sans aucun usage actif (cas transitoire) retombe
        // sur la liste complète pour ne jamais afficher un écran cassé — aucun partage n'y sera de
        // toute façon jamais exigé (CommissionPartageLivraisonCategorieChecker reste la garde réelle).
        // Plus l'onglet Distribution d'un véhicule parrainé à usage Logistique : partage propre (le
        // parrain y est rémunéré), barème Logistique — cf. ADR 0035.
        $codesApplicables = CommissionProcessusDefaults::codesPartageEquipePourVehicule($vehicule);
        if (empty($codesApplicables)) {
            $codesApplicables = CommissionRegleController::processusCodesDisponibles();
        }

        $processusCode = $request->query('processus', $codesApplicables[0]);
        if (! in_array($processusCode, $codesApplicables, true)) {
            $processusCode = $codesApplicables[0];
        }

        $vehicule->load(['typeVehicule', 'site', 'proprietaire', 'parrain.personne', 'equipe.membres.livreur', 'equipe.proprietaire', 'capacites.categorie']);

        $depenses = $this->depensesDuVehicule($request->user(), $vehicule);

        $situationPeriode = Periode::depuisRequeteValidee($request, parametre: 'situation_periode');
        $situationVentes = $this->situationVentesService->pourConsulteur($request->user(), $vehicule, $situationPeriode);

        $equipe = $vehicule->equipe;
        $equipeData = null;
        if ($equipe) {
            $roleCounts = [];
            $membres = $equipe->membres->sortBy('ordre')->map(function ($m) use (&$roleCounts) {
                $role = $m->role;
                $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;

                return [
                    'livreur_id' => $m->livreur_id,
                    'nom_complet' => $m->livreur?->nom_complet,
                    'telephone' => $m->livreur?->telephone ?? '',
                    'role' => $role,
                    'montant_par_pack' => (float) $m->montant_par_pack,
                    'taux_commission' => (float) $m->taux_commission,
                    'ordre' => $m->ordre,
                    'numero' => $roleCounts[$role],
                ];
            })->values()->all();

            $equipeData = [
                'id' => $equipe->id,
                'is_active' => $equipe->is_active,
                'commission_unitaire_par_pack' => (float) $equipe->commission_unitaire_par_pack,
                'montant_par_pack_proprietaire' => $equipe->montant_par_pack_proprietaire !== null ? (float) $equipe->montant_par_pack_proprietaire : null,
                'taux_commission_proprietaire' => $equipe->taux_commission_proprietaire !== null ? (float) $equipe->taux_commission_proprietaire : null,
                'proprietaire_id' => $equipe->proprietaire_id,
                'proprietaire_nom' => $equipe->proprietaire ? trim("{$equipe->proprietaire->prenom} {$equipe->proprietaire->nom}") : null,
                'membres' => $membres,
                // Partage Livraison PAR CATÉGORIE existant (V2) — clé par livreur_id,
                // la popup résout elle-même l'index membre correspondant côté client.
                // Scopé au processus actif : vente/distribution_client/logistique_transfert
                // ont chacun leur propre partage, jamais un fallback silencieux entre eux.
                'partages_categorie' => $this->partagesCategorieExistants($equipe->id, $vehicule->organization_id, $processusCode),
            ];
        }

        return Inertia::render('Vehicules/Show', [
            'vehicule' => $this->vehiculeData($vehicule),
            // Même règle que le refus serveur d'une distribution (CommandeVenteFormBuilder) :
            // la fiche annonce le blocage avant qu'une commande ne soit tentée.
            'distribution_chauffeur_motif' => $vehicule->livraison_logistique
                ? $commandeFormBuilder->motifChauffeurIndisponible(
                    $commandeFormBuilder->resolveVehiculeAvecEquipe($vehicule->id, $vehicule->organization_id),
                )
                : null,
            // null sans `depenses.read` ou sans le module Dépenses : l'onglet Dépenses est masqué.
            'depenses' => $depenses,
            'equipe' => $equipeData,
            // null sans `ventes.read` ou sans le module Ventes : l'onglet Situation est masqué.
            'situation_ventes' => $situationVentes,
            'situation_periode' => $situationPeriode->pourFront(),
            'proprietaires' => $this->proprietairesOptions(),
            'default_proprietaire_id' => Proprietaire::interneParDefautId($vehicule->organization_id),
            'seuil_global_impayes' => Parametre::getVentesSeuilImpayesMax($vehicule->organization_id),
            // Barème Propriétaire + Livraison PAR CATÉGORIE (V2) — seule source de
            // vérité utilisée à la fois par la popup équipe et par la fiche véhicule
            // (cf. décision AMOA post-Phase 2 : plus de montant global blended, un
            // barème par cible peut différer d'une catégorie à l'autre).
            'baremes_commission_categories' => $this->baremesCommissionParCategorie($vehicule->organization_id, $vehicule->type_vehicule_id, $processusCode),
            'statuts_partage_commission' => $equipe
                ? $this->statutsPartageCommission($equipe->id, $vehicule->organization_id, $vehicule->type_vehicule_id, $codesApplicables)
                : [],
            'processus_actif' => $processusCode,
            // Filtré aux processus applicables à cet usage véhicule : un onglet/une colonne
            // "Distribution client" ou "Transfert logistique" n'a jamais de sens pour un véhicule
            // Vente-only, ni "Vente" pour un véhicule Logistique-only (cf.
            // CommissionProcessusDefaults::codesApplicablesPourVehicule()).
            'processus_options' => array_map(
                fn (string $code) => ['value' => $code, 'label' => CommissionRegleController::processusLabel($code)],
                $codesApplicables,
            ),
            // Onglet Parrain : sa part actuelle par processus et catégorie (lecture seule) ; une part
            // positive impose de refaire la répartition pour le remplacer ou le retirer.
            'parrain_remuneration' => PartParrainService::remuneration($vehicule),
            // PARRAIN-021/022 : part à définir / définie ; à partir de la date d'activation de
            // l'organisation, une part « à répartir » refuse les ventes du partage concerné.
            'parrain_part' => [
                'statut' => PartParrainService::statut($vehicule),
                'repartition_obligatoire_du' => Parametre::getRepartitionParrainObligatoireDu($vehicule->organization_id),
            ],
            // Parrain présenté dans la modale Équipe pour le processus actif (ligne exigée).
            'parrain_partage' => $vehicule->parrain && CommissionProcessusDefaults::remunereLeParrain($processusCode)
                ? ['id' => $vehicule->parrain->id, 'nom_complet' => $vehicule->parrain->nom_complet]
                : null,
        ]);
    }

    /**
     * Onglet Dépenses de la fiche (27/11/2026) : `vehicules.read` ouvre la fiche, jamais les
     * dépenses. Exige `depenses.read` et le module Dépenses actif, comme l'écran Dépenses, et
     * reprend son périmètre de consultation (DepensePerimetre). Sans droit : null, rien n'est lu.
     *
     * @return Collection<int, array<string, mixed>>|null
     */
    private function depensesDuVehicule(User $user, Vehicule $vehicule): ?Collection
    {
        if (! $user->can('depenses.read') || ! ModuleService::isActive(ModuleFeature::DEPENSES, $user->organization)) {
            return null;
        }

        return app(DepensePerimetre::class)->appliquer(Depense::query(), $user)
            ->where('beneficiaire_type', 'vehicule')
            ->where('beneficiaire_id', $vehicule->id)
            ->where('organization_id', $vehicule->organization_id)
            ->with('depenseType:id,libelle')
            ->orderByDesc('date_depense')
            ->get()
            ->map(fn (Depense $d) => [
                'id' => $d->id,
                'libelle' => $d->depenseType?->libelle ?? '—',
                'montant' => (float) $d->montant,
                'date_depense' => $d->date_depense?->format('d/m/Y'),
                'statut' => $d->statut,
                'commentaire' => $d->commentaire,
            ])
            ->values()
            ->toBase();
    }

    public function storeFrais(Request $request, Vehicule $vehicule): RedirectResponse
    {
        $this->authorize('update', $vehicule);

        $data = $request->validate([
            'montant' => 'required|numeric|min:0.01',
            'type' => [
                'required',
                'in:carburant,reparation,autre',
            ],
            'commentaire' => [
                'nullable',
                'string',
                'max:150',
                function ($attribute, $value, $fail) use ($request) {
                    if ($request->input('type') === 'autre' && empty($value)) {
                        $fail('Le commentaire est obligatoire pour le type « Autre ».');
                    }
                },
            ],
        ], [
            'montant.required' => 'Le montant est obligatoire.',
            'montant.min' => 'Le montant doit être supérieur à 0.',
            'type.required' => 'Le type est obligatoire.',
            'type.in' => 'Type de dépense invalide.',
            'commentaire.max' => 'Le commentaire ne peut pas dépasser 150 caractères.',
        ]);

        if ($data['type'] !== 'autre') {
            $data['commentaire'] = null;
        }

        $vehicule->frais()->create([...$data, 'created_by' => auth()->id()]);

        return redirect()
            ->route('vehicules.show', $vehicule)
            ->with('success', 'Dépense ajoutée.');
    }

    public function updateFrais(Request $request, Vehicule $vehicule, VehiculeFrais $frais): RedirectResponse
    {
        $this->authorize('update', $vehicule);
        abort_unless($frais->vehicule_id === $vehicule->id, 403);

        $data = $request->validate([
            'montant' => 'required|numeric|min:0.01',
            'type' => [
                'required',
                'in:carburant,reparation,autre',
            ],
            'commentaire' => [
                'nullable',
                'string',
                'max:150',
                function ($attribute, $value, $fail) use ($request) {
                    if ($request->input('type') === 'autre' && empty($value)) {
                        $fail('Le commentaire est obligatoire pour le type « Autre ».');
                    }
                },
            ],
        ], [
            'montant.required' => 'Le montant est obligatoire.',
            'montant.min' => 'Le montant doit être supérieur à 0.',
            'type.required' => 'Le type est obligatoire.',
            'type.in' => 'Type de dépense invalide.',
            'commentaire.max' => 'Le commentaire ne peut pas dépasser 150 caractères.',
        ]);

        if ($data['type'] !== 'autre') {
            $data['commentaire'] = null;
        }

        $frais->update($data);

        return redirect()
            ->route('vehicules.show', $vehicule)
            ->with('success', 'Dépense modifiée.');
    }

    public function destroyFrais(Vehicule $vehicule, VehiculeFrais $frais): RedirectResponse
    {
        $this->authorize('update', $vehicule);
        abort_unless($frais->vehicule_id === $vehicule->id, 403);

        $frais->delete();

        return redirect()
            ->route('vehicules.show', $vehicule)
            ->with('success', 'Dépense supprimée.');
    }

    public function edit(Vehicule $vehicule): Response
    {
        $this->authorize('update', $vehicule);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $vehicule->load(['typeVehicule', 'site', 'proprietaire', 'parrain.personne', 'equipe.membres.livreur', 'capacites']);

        return Inertia::render('Vehicules/Edit', [
            'vehicule' => $this->vehiculeData($vehicule),
            'proprietaires' => $this->proprietairesOptions(),
            'types' => $this->typesOptions(),
            'categories_vehicule' => CategorieVehicule::options(),
            'categories_produit' => $this->categoriesProduitOptions(),
            'sites' => $this->sitesOptions($user, $orgId),
            'can_change_site' => $user->agitSurToutesLesAgences(),
            'default_proprietaire_id' => Proprietaire::interneParDefautId($orgId),
            'capacites' => $vehicule->capacites->map(fn ($c) => [
                'categorie_id' => $c->categorie_id,
                'capacite_max' => $c->capacite_max,
            ])->values()->all(),
            'seuil_global_impayes' => Parametre::getVentesSeuilImpayesMax($orgId),
        ]);
    }

    /**
     * Catégories du catalogue produit, réutilisées telles quelles comme référence de capacité
     * véhicule (Produit → Catégorie → Capacité véhicule) — pas de second référentiel dédié.
     */
    private function categoriesProduitOptions(): array
    {
        return Categorie::where('organization_id', auth()->user()->organization_id)
            ->orderBy('nom')
            ->get(['id', 'nom', 'capacite_vehicule_obligatoire'])
            ->map(fn (Categorie $c) => [
                'value' => $c->id,
                'label' => $c->nom,
                'obligatoire' => $c->capacite_vehicule_obligatoire,
            ])
            ->toArray();
    }

    public function update(Request $request, Vehicule $vehicule): RedirectResponse
    {
        $this->authorize('update', $vehicule);

        $user = auth()->user();
        $orgId = $user->organization_id;

        $data = $request->validate($this->validationRules($orgId, $vehicule), $this->messages());
        $this->ensureAuMoinsUnUsage($data + ['livraison_grossiste' => $vehicule->livraison_grossiste]);

        // Non-admin : ne peut affecter le véhicule qu'à son(ses) propre(s)
        // site(s) — un admin peut choisir n'importe quel site de l'organisation.
        if (! $user->agitSurToutesLesAgences()) {
            $allowedSiteIds = $user->sites()->pluck('sites.id')->all();
            abort_unless(
                in_array($data['site_id'], $allowedSiteIds, true),
                403,
                'Vous ne pouvez pas choisir ce site.'
            );
        }

        $data = $this->normalizeStrings($data);

        $data['proprietaire_id'] ??= Proprietaire::interneParDefautId($orgId);
        $this->ensureCategorieCoherente($data, $orgId);
        $this->ensureDerogationCoherente($data, $orgId);

        if ($request->hasFile('photo')) {
            $imageService = new ImageService;
            $imageService->delete($vehicule->photo_path);
            $data['photo_path'] = $imageService->storeAsWebp($request->file('photo'), 'vehicules');
        }

        $capacites = $data['capacites'] ?? [];
        unset($data['photo'], $data['capacites']);

        DB::transaction(function () use ($vehicule, $data, $orgId, $capacites) {
            $vehicule->update($data);
            $this->vehiculeCapaciteService->syncCapacites($vehicule, $capacites, $orgId);
        });

        // Un véhicule sans équipe ne peut pas être actif
        $vehicule->load('equipe');
        if (! $vehicule->equipe) {
            $vehicule->update(['is_active' => false]);
        }

        return redirect()->route('vehicules.edit', $vehicule)
            ->with('success', 'Véhicule mis à jour avec succès.');
    }

    /**
     * Active/désactive la dérogation ET son plafond, atomiquement, directement depuis la fiche
     * véhicule (Vehicules/Show.vue) — seuls champs concernés, pas de payload complet ni de
     * redirection vers Edit, contrairement à update(). `seuil_derogation_impayes` est facultatif
     * dans la requête : omis, le plafond déjà enregistré en base est conservé tel quel (ex:
     * réactiver une dérogation précédemment désactivée sans ressaisir son montant) — fourni, il
     * remplace la valeur actuelle. Réutilise ensureDerogationCoherente() tel quel (même règle,
     * jamais dupliquée). Même schéma que ToggleCategorieController.
     */
    public function updateDerogation(Request $request, Vehicule $vehicule): RedirectResponse
    {
        $this->authorize('update', $vehicule);

        $data = $request->validate([
            'derogation_impayes_autorisee' => 'required|boolean',
            'seuil_derogation_impayes' => 'nullable|integer|min:0|max:999999999',
        ]);

        $seuil = array_key_exists('seuil_derogation_impayes', $data) && $request->filled('seuil_derogation_impayes')
            ? $data['seuil_derogation_impayes']
            : $vehicule->seuil_derogation_impayes;

        $this->ensureDerogationCoherente([
            'derogation_impayes_autorisee' => $data['derogation_impayes_autorisee'],
            'seuil_derogation_impayes' => $seuil,
        ], $vehicule->organization_id);

        $vehicule->update([
            'derogation_impayes_autorisee' => $data['derogation_impayes_autorisee'],
            'seuil_derogation_impayes' => $seuil,
        ]);

        $label = $data['derogation_impayes_autorisee'] ? 'activée' : 'désactivée';

        return back()->with('success', "Dérogation impayés {$label}.");
    }

    public function destroy(Vehicule $vehicule): RedirectResponse
    {
        $this->authorize('delete', $vehicule);

        if ($vehicule->photo_path) {
            Storage::disk('public')->delete($vehicule->photo_path);
        }

        // Libérer l'équipe si elle pointe vers ce véhicule
        if ($vehicule->equipe) {
            $vehicule->equipe->update(['vehicule_id' => null]);
        }
        $vehicule->delete();

        return redirect()->route('vehicules.index')
            ->with('success', 'Véhicule supprimé.');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function typesOptions(): array
    {
        return TypeVehicule::where('organization_id', auth()->user()->organization_id)
            ->where('is_active', true)
            ->orderBy('nom')
            ->get()
            ->map(fn (TypeVehicule $t) => [
                'value' => $t->id,
                'label' => $t->nom,
            ])
            ->toArray();
    }

    /**
     * Barème Propriétaire ET Livraison résolus PAR CATÉGORIE (V2) — seule
     * source de vérité utilisée à la fois par la fiche véhicule et par la
     * popup équipe (remplace l'ancien baremeCommissionActuel(), qui ne lisait
     * que le scope GLOBAL et affichait "0 GNF" dès qu'un barème n'existait
     * qu'au niveau catégorie — cf. incident : Bouteille d'eau = 500 GNF
     * Propriétaire configuré par catégorie, popup affichait pourtant "0 GNF").
     * Catégorie exacte prioritaire sur la règle globale (même waterfall que
     * CommissionRegleResolver, restreint au scope catégorie/global puisque la
     * popup équipe ne connaît jamais de variante/produit précis à l'avance).
     *
     * Catégorie incluse dès qu'AU MOINS UN des deux montants résolus est
     * strictement positif — les deux cibles sont indépendantes : Propriétaire
     * peut être positif pendant que Livraison vaut 0 pour la même catégorie
     * (et inversement), 0 GNF restant une valeur métier valide ("configuré,
     * mais rien à distribuer sur cette cible"). Catégorie exclue seulement si
     * les DEUX valent 0 : rien à afficher pour elle nulle part.
     *
     * $typeVehiculeId (nullable) : depuis l'introduction des exceptions par type
     * de véhicule (2026-08-25), plusieurs règles actives peuvent partager le même
     * scope_id (une standard, une ou plusieurs par type de véhicule) — jamais
     * plus une seule ligne par catégorie. Résolution identique à
     * CommissionRegleResolver (type de véhicule exact prioritaire sur le
     * standard, à chaque niveau de portée), restreinte au scope catégorie/global
     * puisque la popup équipe ne connaît jamais de variante/produit précis à
     * l'avance. Incident 2026-08-25 : un simple keyBy('scope_id') gardait une
     * ligne arbitraire (ordre d'insertion) dès qu'une exception existait — la
     * fiche véhicule d'un Tricycle affichait le barème Livreur standard (300)
     * au lieu de son exception (250), menant à un partage équipe incohérent.
     */
    private function baremesCommissionParCategorie(string $orgId, ?string $typeVehiculeId = null, string $processusCode = CommissionProcessus::CODE_VENTE): array
    {
        $processus = CommissionProcessus::where('organization_id', $orgId)
            ->where('code', $processusCode)
            ->first();

        if (! $processus) {
            return [];
        }

        // Distribution : barème Logistique tant qu'elle n'a pas le sien (COMM-005).
        $processus = CommissionProcessusDefaults::processusResolutionBareme($processus);

        $reglesActives = CommissionRegle::where('organization_id', $orgId)
            ->where('processus_id', $processus->id)
            ->whereIn('cible_type', [CommissionCibleType::CODE_PROPRIETAIRE, CommissionCibleType::CODE_EQUIPE_LIVRAISON])
            ->where('unite_calcul', CommissionUniteCalcul::PAR_UNITE_VENDUE->value)
            ->where('statut', 'active')
            ->get();

        $chercher = function (Collection $regles, CommissionScopeType $scopeType, ?string $scopeId) use ($typeVehiculeId): ?float {
            $candidats = $regles->filter(
                fn (CommissionRegle $r) => $r->scope_type === $scopeType && $r->scope_id === $scopeId
            );

            if ($typeVehiculeId !== null) {
                $exact = $candidats->first(fn (CommissionRegle $r) => $r->type_vehicule_id === $typeVehiculeId);
                if ($exact) {
                    return (float) $exact->montant;
                }
            }

            $standard = $candidats->first(fn (CommissionRegle $r) => $r->type_vehicule_id === null);

            return $standard ? (float) $standard->montant : null;
        };

        $resoudre = function (string $cibleType, string $categorieId) use ($reglesActives, $chercher): float {
            $regles = $reglesActives->where('cible_type', $cibleType);

            return $chercher($regles, CommissionScopeType::CATEGORIE, $categorieId)
                ?? $chercher($regles, CommissionScopeType::GLOBAL, null)
                ?? 0.0;
        };

        return Categorie::where('organization_id', $orgId)
            ->where('statut', 'actif')
            ->orderBy('position')
            ->orderBy('nom')
            ->get()
            ->map(function (Categorie $c) use ($resoudre) {
                $montantProprietaire = $resoudre(CommissionCibleType::CODE_PROPRIETAIRE, $c->id);
                $montantLivraison = $resoudre(CommissionCibleType::CODE_EQUIPE_LIVRAISON, $c->id);

                if ($montantProprietaire <= 0 && $montantLivraison <= 0) {
                    return null;
                }

                return [
                    'categorie_id' => $c->id,
                    'categorie_nom' => $c->nom,
                    'montant_proprietaire' => $montantProprietaire,
                    'montant_livraison' => $montantLivraison,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Partage Livraison PAR CATÉGORIE déjà enregistré pour cette équipe —
     * groupé par catégorie, chaque part identifiée par livreur_id (la popup
     * résout elle-même l'index membre correspondant côté client, jamais par
     * membre_ordre ici puisque l'ordre peut légitimement différer d'un
     * chargement à l'autre).
     */
    private function partagesCategorieExistants(string $equipeId, string $orgId, string $processusCode = CommissionProcessus::CODE_VENTE): array
    {
        $processus = CommissionProcessus::where('organization_id', $orgId)
            ->where('code', $processusCode)
            ->first();

        if (! $processus) {
            return [];
        }

        return EquipeLivraisonPartageCategorie::where('equipe_id', $equipeId)
            ->where('processus_id', $processus->id)
            ->whereNull('effective_to')
            ->get()
            ->groupBy('categorie_id')
            ->map(function (Collection $parts, string $categorieId) {
                $ligneParrain = $parts->first(fn (EquipeLivraisonPartageCategorie $p) => $p->estParrain());

                return [
                    'categorie_id' => $categorieId,
                    'parts' => $parts->reject(fn (EquipeLivraisonPartageCategorie $p) => $p->estParrain())->map(fn (EquipeLivraisonPartageCategorie $p) => [
                        'livreur_id' => $p->livreur_id,
                        'montant_unitaire' => (int) $p->montant_unitaire,
                    ])->values()->all(),
                    // Part du parrain du véhicule sur cette catégorie (null : pas de ligne parrain).
                    'part_parrain' => $ligneParrain ? (int) $ligneParrain->montant_unitaire : null,
                    // PARRAIN-022 : part nulle déjà confirmée par une personne (case pré-cochée).
                    'part_parrain_confirmee' => $ligneParrain !== null && ! $ligneParrain->partParrainARepartir(),
                    // PARRAIN-024 : date de début des droits du parrain en attente de cette répartition.
                    'droits_parrain_depuis' => $ligneParrain?->droits_parrain_depuis?->toDateString(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * État du partage Livreur pour chaque catégorie et chaque processus APPLICABLE à l'usage du
     * véhicule ($codesApplicables, cf. show()) — un processus que le véhicule n'est pas autorisé à
     * exercer n'apparaît jamais ici, jamais comme « à faire » (révisé le 31/08/2026). « fait »
     * signifie que les montants fixes actifs passent la même validation stricte que celle
     * utilisée lors de l'enregistrement et de la génération.
     *
     * @param  array<int, string>  $codesApplicables
     */
    private function statutsPartageCommission(string $equipeId, string $orgId, ?string $typeVehiculeId, array $codesApplicables): array
    {
        $codes = $codesApplicables;
        $processus = CommissionProcessus::where('organization_id', $orgId)
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');

        $partages = EquipeLivraisonPartageCategorie::where('equipe_id', $equipeId)
            ->whereIn('processus_id', $processus->pluck('id'))
            ->whereNull('effective_to')
            ->get()
            ->groupBy(fn (EquipeLivraisonPartageCategorie $partage) => $partage->processus_id.'|'.$partage->categorie_id
            );

        $statuts = [];
        // « fait » = même règle que la commande et l'enregistrement de l'équipe (décision du
        // 24/09/2026) : somme exacte ET chaque membre actif présent (0 GNF accepté).
        $equipe = EquipeLivraison::find($equipeId);

        foreach ($codes as $code) {
            $processusCourant = $processus->get($code);
            $membresRequis = $equipe ? CommissionPartageLivraisonCategorieChecker::membresRequis($equipe, $code)->keys() : collect();
            $parrainAttenduId = $equipe ? CommissionPartageLivraisonCategorieChecker::parrainRemunere($equipe, $code)?->id : null;
            $baremes = $this->baremesCommissionParCategorie($orgId, $typeVehiculeId, $code);

            foreach ($baremes as $bareme) {
                $categorieId = $bareme['categorie_id'];
                $enveloppe = (int) $bareme['montant_livraison'];

                if ($enveloppe <= 0) {
                    $statuts[$categorieId][$code] = 'non_requis';

                    continue;
                }

                $lignes = $processusCourant
                    ? $partages->get($processusCourant->id.'|'.$categorieId, collect())
                    : collect();

                try {
                    CommissionPartageLivraisonCategorieChecker::verifierParrainAJour($lignes, $parrainAttenduId);
                    CommissionPartageLivraisonValidator::valider($lignes, $enveloppe, $membresRequis);
                    // PARRAIN-022 : complet, mais part du parrain à 0 GNF jamais confirmée.
                    $statuts[$categorieId][$code] = $parrainAttenduId && CommissionPartageLivraisonCategorieChecker::partParrainARepartir($lignes)
                        ? 'a_repartir'
                        : 'fait';
                } catch (\InvalidArgumentException) {
                    $statuts[$categorieId][$code] = 'a_faire';
                }
            }
        }

        return $statuts;
    }

    private function proprietairesOptions(): array
    {
        return Proprietaire::with('personne')
            ->where('organization_id', auth()->user()->organization_id)
            ->where('is_active', true)
            ->get()
            ->sortBy('nom')
            ->map(fn (Proprietaire $p) => [
                'value' => $p->id,
                'label' => $p->nom_affichage,
                'telephone' => $p->telephone,
            ])
            ->values()
            ->toArray();
    }

    /**
     * Sites sélectionnables pour le formulaire véhicule : un admin voit tous
     * les sites de l'organisation (peut créer/affecter pour n'importe lequel),
     * un non-admin ne voit que le ou les sites auxquels il est rattaché — voir
     * self::store()/self::update() pour l'application côté serveur de cette règle.
     *
     * @return array<int, array{id: string, nom: string}>
     */
    private function sitesOptions(User $user, string $orgId): array
    {
        $sites = $user->agitSurToutesLesAgences()
            ? Site::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom'])
            : $user->sites()->where('sites.organization_id', $orgId)->orderBy('sites.nom')->get(['sites.id', 'sites.nom']);

        return $sites->map(fn (Site $s) => ['id' => $s->id, 'nom' => $s->nom])->values()->all();
    }

    private function defaultSiteId(): ?string
    {
        return auth()->user()->sites()
            ->wherePivot('is_default', true)
            ->select('sites.id')
            ->first()?->id;
    }

    /**
     * Compare sur `immatriculation_normalisee` (tirets/espaces/points/casse ignorés, cf.
     * Vehicule::normaliserImmatriculation()) plutôt que sur `immatriculation` brut : deux
     * saisies qui désignent la même plaque ("BK-4627-02" vs "bk 4627 02") doivent être
     * rejetées comme un doublon, pas seulement une chaîne strictement identique.
     */
    private function immatriculationUniqueRule(string $orgId, ?Vehicule $vehicule): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($orgId, $vehicule) {
            $conflit = Vehicule::where('organization_id', $orgId)
                ->where('immatriculation_normalisee', Vehicule::normaliserImmatriculation((string) $value))
                ->when($vehicule, fn ($q) => $q->where('id', '!=', $vehicule->id))
                ->first();

            if ($conflit) {
                $fail("Ce matricule correspond déjà au véhicule \"{$conflit->nom_vehicule}\" ({$conflit->immatriculation}).");
            }
        };
    }

    private function normalizeStrings(array $data): array
    {
        if (! empty($data['nom_vehicule'])) {
            $data['nom_vehicule'] = mb_convert_case(mb_strtolower($data['nom_vehicule']), MB_CASE_TITLE, 'UTF-8');
        }
        if (! empty($data['immatriculation'])) {
            $data['immatriculation'] = mb_strtoupper(trim($data['immatriculation']), 'UTF-8');
        }

        return $data;
    }

    /**
     * Règles communes à store() et update() — seule la contrainte d'unicité
     * de l'immatriculation diffère (ignore() du véhicule courant en édition).
     * `capacites` : saisies directement dans le même formulaire (pas d'étape séparée après
     * l'enregistrement) — un tableau vide est valide (véhicule non limité).
     */
    private function validationRules(string $orgId, ?Vehicule $vehicule = null): array
    {
        return [
            'nom_vehicule' => 'required|string|max:100',
            'immatriculation' => ['required', 'string', 'max:20', $this->immatriculationUniqueRule($orgId, $vehicule)],
            'type_vehicule_id' => [
                'required', 'string',
                Rule::exists('type_vehicules', 'id')->where('organization_id', $orgId)->whereNull('deleted_at'),
            ],
            // Tout véhicule est rattaché à un site.
            'site_id' => [
                'required', 'string',
                Rule::exists('sites', 'id')->where('organization_id', $orgId),
            ],
            // Propriété toujours facultative : un propriétaire par défaut représentant
            // l'organisation est assigné automatiquement si aucun tiers n'est choisi (cf.
            // store()/update()).
            'proprietaire_id' => [
                'nullable',
                'string',
                Rule::exists('proprietaires', 'id')->where('organization_id', $orgId),
            ],
            'categorie' => ['required', Rule::enum(CategorieVehicule::class)],
            'livraison_vente' => 'required|boolean',
            'livraison_logistique' => 'required|boolean',
            // Facultatif (ADR 0023) : absent = inchangé en modification, non coché à la création
            // — les appels antérieurs à l'usage Grossiste restent valides tels quels.
            'livraison_grossiste' => 'sometimes|boolean',
            'photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:3072',
            'is_active' => 'boolean',
            // Dérogation impayés : gérée exclusivement depuis la fiche véhicule
            // (updateDerogation(), cf. Vehicules/Show.vue), jamais depuis ce formulaire — ces
            // deux champs ne font que transiter tels quels (round-trip, comme le fait déjà
            // derogation_impayes_autorisee), pour ne jamais les écraser lors d'une simple
            // modification d'un autre champ du véhicule (cf. ensureDerogationCoherente()).
            'derogation_impayes_autorisee' => 'boolean',
            'seuil_derogation_impayes' => 'nullable|integer|min:0|max:999999999',
            'capacites' => 'array',
            'capacites.*.categorie_id' => [
                'required', 'string',
                Rule::exists('categories', 'id')->where('organization_id', $orgId),
                'distinct',
            ],
            'capacites.*.capacite_max' => 'required|integer|min:1|max:99999',
            // Charge totale (ADR 0084, TRL-012) : vide = non contrôlée, jamais zéro.
            'charge_utile_kg' => 'nullable|numeric|decimal:0,3|gt:0|max:999999',
            'volume_utile_m3' => 'nullable|numeric|decimal:0,5|gt:0|max:9999',
        ];
    }

    /**
     * Un véhicule doit servir à quelque chose : au moins l'un des trois usages doit être
     * autorisé, sinon il n'a pas sa place dans la flotte gérée (cf. ClientVehicle pour un
     * véhicule partenaire sans usage flotte).
     */
    private function ensureAuMoinsUnUsage(array $data): void
    {
        if (! empty($data['livraison_vente']) || ! empty($data['livraison_logistique']) || ! empty($data['livraison_grossiste'])) {
            return;
        }

        throw ValidationException::withMessages([
            'livraison_vente' => 'Le véhicule doit avoir au moins un usage : vente, logistique ou grossiste.',
        ]);
    }

    /**
     * Cohérence catégorie ↔ propriétaire — appliquée après résolution du propriétaire par
     * défaut (store()/update()), donc $data['proprietaire_id'] est toujours renseigné ici.
     * Règle centralisée dans CategorieVehicule::coherentAvecProprietaireTiers() pour que
     * formulaire, import et conversion de proposition l'appliquent identiquement.
     */
    private function ensureCategorieCoherente(array $data, string $orgId): void
    {
        $categorie = CategorieVehicule::from($data['categorie']);
        $interneId = Proprietaire::interneParDefautId($orgId);

        // Un véhicule "interne" sans propriétaire tiers choisi doit toujours pouvoir retomber
        // sur le propriétaire interne de l'organisation (cf. proprietaire_id ??= plus haut) —
        // s'il n'est pas configuré, ne jamais laisser passer silencieusement proprietaire_id à
        // null : ce serait un véhicule sans propriétaire économique, invisible des commissions.
        if ($categorie === CategorieVehicule::INTERNE && $data['proprietaire_id'] === null && $interneId === null) {
            throw ValidationException::withMessages([
                'categorie' => "Aucun propriétaire interne n'est configuré pour cette organisation. Définissez-le (page Propriétaires) avant d'ajouter des véhicules internes.",
            ]);
        }

        $proprietaireEstTiers = $data['proprietaire_id'] !== null && $data['proprietaire_id'] !== $interneId;

        if ($categorie->coherentAvecProprietaireTiers($proprietaireEstTiers)) {
            return;
        }

        throw ValidationException::withMessages([
            'categorie' => $categorie === CategorieVehicule::PARTENAIRE
                ? 'Un véhicule partenaire doit avoir un véritable propriétaire tiers (le propriétaire interne par défaut ne peut pas être utilisé).'
                : 'Un véhicule interne ne peut pas avoir de propriétaire tiers — laissez le propriétaire vide ou choisissez le propriétaire interne.',
        ]);
    }

    /**
     * Un véhicule ne peut activer la dérogation que si un plafond individuel, valide, est
     * renseigné — sinon le toggle serait un chèque en blanc sans plafond réel
     * (SolvabiliteService::seuilApplicableVehicule() retombe alors sur le seuil global en
     * filet de sécurité, mais l'UI ne doit jamais laisser croire à une dérogation active qui
     * n'en est pas une). Un plafond n'a de sens que s'il augmente réellement la marge par
     * rapport au seuil standard de l'organisation — sinon la dérogation ne dérogerait à rien
     * (même règle que l'ancienne TypeVehiculeController::seuilDerogationRules(), désormais
     * appliquée ici — cf. décision produit du 22/08/2026).
     */
    private function ensureDerogationCoherente(array $data, string $orgId): void
    {
        DerogationImpayesService::validerCoherence(
            (bool) ($data['derogation_impayes_autorisee'] ?? false),
            $data['seuil_derogation_impayes'] ?? null,
            $orgId,
            'ce véhicule',
        );
    }

    private function messages(): array
    {
        return [
            'nom_vehicule.required' => 'Le nom du véhicule est obligatoire.',
            'immatriculation.required' => "L'immatriculation est obligatoire.",
            'type_vehicule_id.required' => 'Le type de véhicule est obligatoire.',
            'type_vehicule_id.exists' => 'Type de véhicule invalide.',
            'site_id.required' => 'Le site est obligatoire.',
            'site_id.exists' => 'Le site sélectionné est introuvable.',
            'proprietaire_id.exists' => 'Le propriétaire sélectionné est introuvable.',
            'categorie.required' => 'La catégorie du véhicule est obligatoire.',
            'photo.image' => 'Le fichier doit être une image.',
            'photo.mimes' => 'La photo doit être au format jpg, jpeg, png ou webp.',
            'photo.max' => 'La photo ne peut pas dépasser 3 Mo.',
            'livraison_vente.required' => 'Veuillez indiquer si ce véhicule est autorisé pour la vente.',
            'livraison_logistique.required' => 'Veuillez indiquer si ce véhicule est autorisé pour la logistique.',
            'capacites.*.categorie_id.required' => 'La catégorie de produit est obligatoire.',
            'capacites.*.categorie_id.exists' => 'Catégorie de produit invalide.',
            'capacites.*.categorie_id.distinct' => 'Chaque catégorie ne peut avoir qu\'une seule ligne de capacité.',
            'capacites.*.capacite_max.required' => 'La capacité est obligatoire.',
            'capacites.*.capacite_max.min' => 'La capacité doit être supérieure à 0.',
            'charge_utile_kg.gt' => 'La charge utile doit être supérieure à 0. Laissez le champ vide pour ne pas la contrôler.',
            'volume_utile_m3.gt' => 'Le volume utile doit être supérieur à 0. Laissez le champ vide pour ne pas le contrôler.',
        ];
    }
}
