<?php

namespace App\Http\Middleware;

use App\Enums\NatureMouvementFonds;
use App\Enums\StatutAnomalieEncaissement;
use App\Enums\StatutMouvementFonds;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Features\TableauDeBordFeature;
use App\Models\AnomalieEncaissement;
use App\Models\ContactMessage;
use App\Models\MouvementFonds;
use App\Models\Organization;
use App\Models\PropositionVehicule;
use App\Models\Site;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Notifications\AnomalieEncaissementNotification;
use App\Notifications\DestinationTransfertChangeeNotification;
use App\Notifications\EcartReceptionTransfertNotification;
use App\Services\ModuleService;
use App\Services\StockStatutService;
use App\Services\TableauDeBordService;
use App\Services\ThemePolicyService;
use App\Services\Tresorerie\ApprovisionnementsAgentService;
use App\Support\AppVersion;
use App\Support\Periodes\Periode;
use App\Support\Permissions\RoleVisibility;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Middleware;
use Laravel\Pennant\Feature;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /** @var array<string, Collection<int, Site>> */
    private array $sitesParUtilisateur = [];

    /**
     * Sites rattachés à l'utilisateur, lus une seule fois par requête : les badges, le périmètre
     * et l'agence par défaut s'en servent tous.
     *
     * @return Collection<int, Site>
     */
    private function sitesUtilisateur(User $user): Collection
    {
        return $this->sitesParUtilisateur[$user->id] ??= $user->sites()
            ->orderBy('nom')
            ->get(['sites.id', 'sites.nom', 'sites.type']);
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    /**
     * Compteur global (badge sidebar) — délègue à StockStatutService::compterAlertesPourOrganisation()
     * (source unique de la règle, une seule requête agrégée en SQL) plutôt que de réimplémenter
     * la comparaison qte/seuil ici. Ce calcul s'exécute à chaque chargement de page (middleware
     * Inertia partagé) : un N+1 par produit serait inacceptable en performance.
     */
    private function stockAlertes(Request $request): array
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return ['ruptures' => 0, 'faibles' => 0, 'total' => 0];
        }

        return app(StockStatutService::class)->compterAlertesPourOrganisation($user->organization_id);
    }

    /**
     * Thème global (preset PrimeVue / couleur principale / surface), partagé à
     * chaque page — pas seulement l'écran de réglages, cf. docs/theming.md.
     * Résolu même pour un visiteur non authentifié (cf.
     * ThemePolicyService::sharedPayloadForRequest()).
     */
    private function theme(Request $request): array
    {
        return app(ThemePolicyService::class)->sharedPayloadForRequest($request);
    }

    private function moduleFlags(Request $request): array
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return [];
        }

        // loadMissing est idempotent : pas de requête supplémentaire si déjà chargé
        $org = $user->loadMissing('organization')->organization;
        if (! $org) {
            return [];
        }

        $this->prechargerFlagsPennant($org);

        // Les clés sont simplifiées (sans préfixe 'module.')
        // pour éviter les problèmes de dot-notation dans les assertions Inertia/Vue
        $raw = ModuleService::allForOrg($org);
        $flags = [];
        foreach ($raw as $key => $value) {
            $flags[str_replace('module.', '', $key)] = $value;
        }

        return $flags;
    }

    /**
     * Tableaux de bord « Stat- » activés pour l'organisation (ADR 0071) : pilotent le groupe
     * « Tableau de bord » du menu. Clés courtes (`ventes`, `stock`…). Le serveur refuse de toute
     * façon la route d'un tableau désactivé (middleware `tableau-de-bord:`).
     *
     * @return array<string, bool>
     */
    private function tableauxDeBord(Request $request): array
    {
        $org = $request->user()?->organization_id
            ? $request->user()->loadMissing('organization')->organization
            : null;
        if (! $org) {
            return [];
        }

        $this->prechargerFlagsPennant($org);

        $etats = [];
        foreach (TableauDeBordService::allForOrg($org) as $tableau => $actif) {
            $etats[TableauDeBordFeature::cleCourte($tableau)] = $actif;
        }

        return $etats;
    }

    /** Modules et tableaux de bord lus en une seule requête Pennant par page ; idempotent. */
    private function prechargerFlagsPennant(Organization $org): void
    {
        Feature::for($org)->loadMissing([...ModuleFeature::ALL, ...TableauDeBordFeature::ALL]);
    }

    /**
     * Nombre de transferts en TRANSIT destinés aux sites de l'utilisateur.
     * Affiché comme badge sur le menu Réceptions.
     */
    private function transfertsAReceptionner(Request $request): int
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return 0;
        }
        if (! $user->can('logistique.read')) {
            return 0;
        }

        $query = TransfertLogistique::where('organization_id', $user->organization_id)
            ->where('statut', StatutTransfert::TRANSIT->value);

        // Notification uniquement pour les utilisateurs lies au site de destination.
        $siteIds = $this->sitesUtilisateur($user)->pluck('id');
        if ($siteIds->isEmpty()) {
            return 0;
        }

        return $query->whereIn('site_destination_id', $siteIds)->count();
    }

    /**
     * Mouvements de fonds ENVOYÉS entre agences (nature `inter_sites` — un versement de caisse
     * dédiée `interne_caisses` suit son propre workflow, déjà traité par sa page dédiée) destinés
     * à un site de l'utilisateur et qu'il est habilité à confirmer — ainsi que les règlements
     * inter-agences et les dépôts en banque de son agence (ADR 0026). Affiché comme badge sur le
     * menu Mouvements (Comptabilité > Trésorerie). Le badge disparaît de lui-même dès la
     * confirmation (ENVOYE -> RECU) : ce compteur relit l'état réel du mouvement, il ne mémorise
     * aucun état de lecture séparé.
     *
     * Un admin ou un superviseur (`agitSurToutesLesAgences()`) voit le compteur org-wide, sans restriction de site — pas seulement
     * pour ses propres sites rattachés. C'est nécessaire pour rester cohérent avec le reste de la
     * fonctionnalité : `MouvementFondsPolicy::recevoir()` laisse déjà un admin confirmer un
     * mouvement même sans y être personnellement affecté, et `MouvementFondsController::
     * mouvementsVisibles()` lui montre déjà tous les mouvements de l'organisation. Un admin
     * pourrait donc déjà AGIR sur un mouvement sans jamais être PRÉVENU qu'une action l'attend —
     * incident constaté le 22/09/2026 (super admin rattaché uniquement au siège, mouvement envoyé
     * vers une autre agence, badge resté à 0). Volontairement différent de
     * transfertsAReceptionner() ci-dessus, qui n'a pas cette dérogation (non corrigé, hors
     * périmètre de ce chantier).
     */
    private function mouvementsFondsAConfirmer(Request $request): int
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return 0;
        }
        if (! $user->can('tresorerie.recevoir')) {
            return 0;
        }

        // Mouvements entre agences ET règlements inter-agences (ADR 0012) : l'agence destinataire doit
        // confirmer la réception des deux. Dépôts en banque (ADR 0026) : la banque n'est créditée
        // qu'à la confirmation, par l'agence elle-même. Transferts Mobile Money d'un agent (ADR 0027) :
        // le compte de l'agence n'est crédité qu'à sa confirmation. Les versements de caisse (même agence)
        // restent à part, de même que les approvisionnements, réservés à l'agent
        // (approvisionnementsAConfirmer()).
        $query = MouvementFonds::where('organization_id', $user->organization_id)
            ->whereIn('nature', [NatureMouvementFonds::INTER_SITES->value, NatureMouvementFonds::REGLEMENT_AGENCES->value, NatureMouvementFonds::DEPOT_BANQUE->value, NatureMouvementFonds::TRANSFERT_MOBILE_MONEY->value])
            ->where('statut', StatutMouvementFonds::ENVOYE->value);

        if (! $user->agitSurToutesLesAgences()) {
            $siteIds = $this->sitesUtilisateur($user)->pluck('id');
            if ($siteIds->isEmpty()) {
                return 0;
            }
            $query->whereIn('site_destination_id', $siteIds);
        }

        return $query->count();
    }

    /**
     * Approvisionnements de SA caisse (ADR 0018) envoyés et pas encore confirmés : seul l'agent
     * bénéficiaire peut les confirmer, aucune permission n'est requise — il doit donc être prévenu
     * même sans accès à la trésorerie (badge « Ma situation »).
     */
    private function approvisionnementsAConfirmer(Request $request): int
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return 0;
        }

        return app(ApprovisionnementsAgentService::class)->nombreAConfirmer($user);
    }

    private function propositionsATraiter(Request $request): int
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return 0;
        }
        if (! $user->can('propositions.read')) {
            return 0;
        }

        return PropositionVehicule::where('organization_id', $user->organization_id)
            ->whereIn('statut', ['soumise', 'en_revision', 'a_completer'])
            ->count();
    }

    private function contactMessagesNonLus(Request $request): int
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return 0;
        }

        if (! $user->hasAnyRole(['super_admin', 'admin_entreprise', 'manager'])) {
            return 0;
        }

        return ContactMessage::where('organization_id', $user->organization_id)
            ->whereNull('read_at')
            ->count();
    }

    /**
     * Signalements d'écart de réception non lus de l'utilisateur (ADR 0032) — notification
     * événementielle, à la différence des compteurs d'état ci-dessus : elle sort de la cloche une
     * fois ouverte (OuvrirEcartReceptionController) ou quand la réception est invalidée.
     */
    private function ecartsReception(Request $request): array
    {
        $user = $request->user();
        if (! $user) {
            return ['total' => 0, 'recents' => []];
        }

        $query = $user->unreadNotifications()->where('type', EcartReceptionTransfertNotification::class);

        return [
            'total' => (clone $query)->count(),
            'recents' => $query->latest()->limit(5)->get()
                ->map(fn ($n) => [
                    'id' => $n->id,
                    'message' => $n->data['message'] ?? '',
                    'created_at' => $n->created_at?->format('d/m/Y H:i'),
                ])
                ->all(),
        ];
    }

    /**
     * Changements de destination non lus de l'utilisateur (ADR 0077) : notification événementielle
     * comme les écarts de réception. Elle sort de la cloche une fois ouverte
     * (OuvrirTransfertRedirigeController), avec les autres redirections non lues du même transfert.
     * Réservée aux détenteurs de logistique.read : sans elle, la fiche ne s'ouvrirait pas.
     */
    private function transfertsRediriges(Request $request): array
    {
        $user = $request->user();
        if (! $user || ! $user->can('logistique.read')) {
            return ['total' => 0, 'recents' => []];
        }

        $query = $user->unreadNotifications()->where('type', DestinationTransfertChangeeNotification::class);

        return [
            'total' => (clone $query)->count(),
            'recents' => $query->latest()->limit(5)->get()
                ->map(fn ($n) => [
                    'id' => $n->id,
                    'titre' => $n->data['titre'] ?? '',
                    'message' => $n->data['message'] ?? '',
                    'created_at' => $n->created_at?->format('d/m/Y H:i'),
                ])
                ->all(),
        ];
    }

    /**
     * Contrôle des encaissements (ADR 0036) : alertes non lues de l'utilisateur (cloche) et
     * anomalies « Nouvelle » de son périmètre (badge du menu). Une alerte sort de la cloche quand
     * la fiche de l'anomalie est ouverte (ControleEncaissementsController::show()).
     */
    private function anomaliesEncaissement(Request $request): array
    {
        $user = $request->user();
        if (! $user) {
            return ['total' => 0, 'recents' => [], 'a_traiter' => 0];
        }

        $query = $user->unreadNotifications()->where('type', AnomalieEncaissementNotification::class);

        $aTraiter = 0;
        if ($user->can('encaissements.surveiller')) {
            $siteIds = $user->voitToutesLesAgences() ? null : $this->sitesUtilisateur($user)->pluck('id')->all();
            $aTraiter = AnomalieEncaissement::query()
                ->where('organization_id', $user->organization_id)
                ->where('statut', StatutAnomalieEncaissement::NOUVELLE->value)
                ->when($siteIds !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('site_id', $siteIds)->orWhereNull('site_id')))
                ->count();
        }

        return [
            'total' => (clone $query)->count(),
            'recents' => $query->latest()->limit(5)->get()
                ->map(fn ($n) => [
                    'id' => $n->id,
                    'message' => $n->data['message'] ?? '',
                    'gravite' => $n->data['gravite'] ?? null,
                    'url' => $n->data['url'] ?? null,
                    'created_at' => $n->created_at?->format('d/m/Y H:i'),
                ])
                ->all(),
            'a_traiter' => $aTraiter,
        ];
    }

    private function orgSites(Request $request): array
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return [];
        }

        return Site::where('organization_id', $user->organization_id)
            ->orderBy('nom')
            ->get(['id', 'nom'])
            ->toArray();
    }

    private function seoDefaults(): array
    {
        return [
            'siteName' => config('seo.site_name'),
            'baseUrl' => rtrim(config('app.url'), '/'),
            'defaultImage' => config('seo.default_image'),
            'locale' => config('seo.locale'),
            'twitterSite' => config('seo.twitter_site'),
            'organization' => config('seo.organization'),
        ];
    }

    private function userSites(Request $request): array
    {
        $user = $request->user();
        if (! $user || ! $user->organization_id) {
            return [];
        }
        if ($user->voitToutesLesAgences()) {
            return []; // Admin ou vision 360° (ADR 0025) = pas de restriction de périmètre en consultation
        }

        return $this->sitesUtilisateur($user)
            ->map(fn ($s) => ['id' => (string) $s->id, 'nom' => $s->nom])
            ->values()
            ->toArray();
    }

    /**
     * Contrat frontend explicite pour `auth.user` (cf. resources/js/types/index.d.ts,
     * interface User) — jamais le modèle Eloquent brut. `$request->user()` porte
     * potentiellement, selon ce qui a été chargé ailleurs dans la requête (policies,
     * gates, middlewares), les relations `organization`, `personne`, `authIdentities`
     * (avec `verification_token`/`verification_expires_at`), `roles` (avec pivot),
     * `permissions` — une sérialisation directe du modèle les expose TOUTES au
     * navigateur, quelle que soit leur sensibilité (incident 2026-08-25 : payload JSON
     * affiché brut sur /backoffice/achats/{id}, révélant ces relations en clair).
     * `$hidden` sur User ne protège que ses propres colonnes, jamais les relations
     * chargées — d'où cette liste blanche explicite, seule protection fiable.
     */
    private function authUserPayload(Request $request): ?array
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        $organization = $user->organization;

        return [
            'id' => $user->id,
            'prenom' => $user->prenom,
            'nom' => $user->nom,
            'name' => $user->name,
            'email' => $user->email,
            'telephone' => $user->telephone,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
            'organization' => $organization ? [
                'id' => $organization->id,
                'name' => $organization->name,
                'slug' => $organization->slug,
                'logo_url' => $organization->logo_url,
            ] : null,
        ];
    }

    /**
     * Libellé humain de chaque rôle visible par l'organisation courante (système ∪ propres à
     * l'organisation), par nom technique. Remplace les dictionnaires ROLE_LABELS figés
     * individuellement dans RoleBadges.vue/UserInfo.vue/HeaderWidget.vue/UserForm.vue/
     * Profile.vue/ProduitParametrage.vue/DepenseParametrage.vue/Sites/Show.vue/
     * client/Dashboard.vue (2026-09-06) — un rôle personnalisé d'organisation ou un libellé
     * modifié depuis /backoffice/roles est désormais reflété partout via cette seule source,
     * jamais recopié localement.
     */
    private function roleLabels(Request $request): array
    {
        $user = $request->user();
        if (! $user) {
            return [];
        }

        return RoleVisibility::query($user->organization_id)->pluck('label', 'name')->all();
    }

    private function defaultSite(Request $request): ?array
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        $site = $this->sitesUtilisateur($user)->first(fn (Site $s) => (bool) $s->pivot->is_default);

        if (! $site) {
            return null;
        }

        return [
            'id' => $site->id,
            'nom' => $site->nom,
            'type' => $site->type instanceof \BackedEnum ? $site->type->value : (string) $site->type,
            'type_label' => $site->type_label,
            'label' => $site->label,
        ];
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'pwaName' => config('pwa.name'),
            'appVersion' => AppVersion::current(),
            'appVersionLabel' => AppVersion::label(),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            // Calculés seulement quand une page Inertia est rendue : une réponse JSON ou une
            // redirection (après un enregistrement) n'en a pas besoin.
            'auth' => fn () => [
                'user' => $this->authUserPayload($request),
                'permissions' => $request->user()?->permissionsMap() ?? [],
                'roles' => $request->user()?->getRoleNames() ?? [],
                'role_labels' => $this->roleLabels($request),
                'default_site' => $this->defaultSite($request),
                'user_sites' => $this->userSites($request),
                // Filtre Agence libre (DataFilters.vue) : périmètre de consultation, jamais un droit d'écriture.
                'voit_toutes_agences' => (bool) $request->user()?->voitToutesLesAgences(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'stock_alertes' => fn () => $this->stockAlertes($request),
            'contact_messages_non_lus' => fn () => $this->contactMessagesNonLus($request),
            'transferts_a_receptionner' => fn () => $this->transfertsAReceptionner($request),
            'mouvements_fonds_a_confirmer' => fn () => $this->mouvementsFondsAConfirmer($request),
            'approvisionnements_a_confirmer' => fn () => $this->approvisionnementsAConfirmer($request),
            'propositions_a_traiter' => fn () => $this->propositionsATraiter($request),
            'ecarts_reception' => fn () => $this->ecartsReception($request),
            'transferts_rediriges' => fn () => $this->transfertsRediriges($request),
            'anomalies_encaissement' => fn () => $this->anomaliesEncaissement($request),
            'module_flags' => fn () => $this->moduleFlags($request),
            'tableaux_de_bord' => fn () => $this->tableauxDeBord($request),
            'theme' => fn () => $this->theme($request),
            'org_sites' => fn () => $this->orgSites($request),
            // Choix du champ « Période » de DataFilters : une seule liste pour tout le back-office (ADR 0057).
            'periodes' => fn () => Periode::options(),
            'seoDefaults' => $this->seoDefaults(),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
                'pdv_commande' => $request->session()->get('pdv_commande'),
                'created_categorie_id' => $request->session()->get('created_categorie_id'),
                'created_option_catalogue_id' => $request->session()->get('created_option_catalogue_id'),
                'created_option_catalogue_valeur_id' => $request->session()->get('created_option_catalogue_valeur_id'),
                'created_fournisseur_id' => $request->session()->get('created_fournisseur_id'),
                'created_fonction_rh_id' => $request->session()->get('created_fonction_rh_id'),
            ],
        ];
    }
}
