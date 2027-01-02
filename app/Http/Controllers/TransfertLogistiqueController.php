<?php

namespace App\Http\Controllers;

use App\Enums\MotifChangementDestination;
use App\Enums\MotifRetourTransfert;
use App\Enums\ProduitStatut;
use App\Enums\SiteStatut;
use App\Enums\StatutCommission;
use App\Enums\StatutTransfert;
use App\Jobs\NotifierLivreursTransfertJob;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionLogistique;
use App\Models\CommissionProcessus;
use App\Models\EquipeLivraison;
use App\Models\Livreur;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\TransfertLogistique;
use App\Models\TransfertRetour;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\Commission\CommissionPartageLivraisonCategorieChecker;
use App\Services\TransfertActiviteService;
use App\Services\TransfertLogistiqueService;
use App\Services\VehiculeCapaciteService;
use App\Services\Vehicules\BlocageChargementVehiculeService;
use App\Support\Commission\EligibiliteCommissionTransfert;
use App\Support\Periodes\Periode;
use App\Support\Stock\Ecarts\FicheRegularisations;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TransfertLogistiqueController extends Controller
{
    private const DATE_DISPLAY_FORMAT = 'd/m/Y';

    /**
     * Dates prévues du formulaire web : AAAA-MM-JJ seulement. Un « 05/01/2027 » serait lu à
     * l'américaine (1er mai) et enregistré sans message.
     */
    private const MESSAGES_DATES_PREVUES = [
        'date_depart_prevue.date_format' => 'La date de départ prévue n\'est pas valide (format attendu : AAAA-MM-JJ).',
        'date_arrivee_prevue.date_format' => 'La date d\'arrivée prévue n\'est pas valide (format attendu : AAAA-MM-JJ).',
        'date_arrivee_prevue.after_or_equal' => 'La date d\'arrivée doit être postérieure ou égale à la date de départ.',
    ];

    public function __construct(private readonly VehiculeCapaciteService $vehiculeCapaciteService) {}

    // ── Index (rétro-compatibilité — redirect géré dans routes/web.php) ──────

    // ── Index Transferts ──────────────────────────────────────────────────────

    public function indexTransferts(Request $request): Response
    {
        $this->authorize('viewAny', TransfertLogistique::class);

        return $this->buildIndex($request, 'transferts');
    }

    // ── Index Réceptions ──────────────────────────────────────────────────────

    public function indexReceptions(Request $request): Response
    {
        $this->authorize('viewAny', TransfertLogistique::class);

        return $this->buildIndex($request, 'receptions');
    }

    // ── Logique partagée des deux index ──────────────────────────────────────

    private function buildIndex(Request $request, string $vue): Response
    {
        $user = auth()->user();
        $orgId = $user->organization_id;
        $statut = $request->input('statut');
        $search = $request->input('search');
        $departSiteIds = array_values(array_filter((array) $request->input('depart_site_ids', [])));
        $arriveeSiteIds = array_values(array_filter((array) $request->input('arrivee_site_ids', [])));
        // Liste = consultation : toutes les agences pour un admin ou la vision 360° (ADR 0025).
        $toutesAgences = $user->voitToutesLesAgences();
        $siteIds = $toutesAgences ? collect() : $user->sites()->pluck('sites.id');
        $sites = Site::where('organization_id', $orgId)
            ->select('id', 'nom')
            ->orderBy('nom')
            ->get();
        $orgSiteIds = $sites->pluck('id');

        // Éliminer les IDs hors périmètre organisation
        $departSiteIds = collect($departSiteIds)->filter(fn ($id) => $orgSiteIds->contains($id))->values()->all();
        $arriveeSiteIds = collect($arriveeSiteIds)->filter(fn ($id) => $orgSiteIds->contains($id))->values()->all();

        // ── Requête principale ─────────────────────────────────────────────────
        $query = TransfertLogistique::with([
            'siteSource:id,nom',
            'siteDestination:id,nom',
            'vehicule:id,nom_vehicule,immatriculation',
            'equipeLivraison:id,vehicule_id',
            'equipeLivraison.vehicule:id,nom_vehicule',
            'commission:id,transfert_logistique_id,statut,montant_total,montant_verse',
            'lignes:id,transfert_logistique_id,variante_id,quantite_demandee,quantite_chargee,quantite_recue,quantite_retournee,ecart_type,ecart_motif',
            'lignes.variante:id,produit_id,sku',
            // image_url est un accesseur (dérivé de produit_medias, pas une colonne) : on charge
            // la relation medias plutôt que de la lister dans un select() limité aux colonnes.
            'lignes.variante.produit:id,nom',
            'lignes.variante.produit.medias',
        ])->where('organization_id', $orgId);

        if ($vue === 'receptions') {
            $statutsVue = [StatutTransfert::TRANSIT->value, StatutTransfert::RECEPTION->value, StatutTransfert::CLOTURE->value];
            $query->when($statut, fn ($q) => $q->where('statut', $statut))
                ->when(! $statut, fn ($q) => $q->whereIn('statut', $statutsVue));

            if (! $toutesAgences) {
                // Périmètre limité à ses agences : destination verrouillée sur ses sites, peut filtrer le départ
                $query->whereIn('site_destination_id', $siteIds);
                if (! empty($departSiteIds)) {
                    $query->whereIn('site_source_id', $departSiteIds);
                }
            } else {
                if (! empty($departSiteIds)) {
                    $query->whereIn('site_source_id', $departSiteIds);
                }
                if (! empty($arriveeSiteIds)) {
                    $query->whereIn('site_destination_id', $arriveeSiteIds);
                }
            }
        } else {
            // Vue Transferts
            $statutsVue = [
                StatutTransfert::BROUILLON->value,
                StatutTransfert::CHARGEMENT->value,
                StatutTransfert::TRANSIT->value,
                StatutTransfert::RECEPTION->value,
                StatutTransfert::CLOTURE->value,
                StatutTransfert::ANNULE->value,
                StatutTransfert::RETOURNE->value,
            ];
            $query->when($statut, fn ($q) => $q->where('statut', $statut))
                ->when(! $statut, fn ($q) => $q->whereIn('statut', $statutsVue));

            if (! $toutesAgences) {
                // Périmètre limité à ses agences : départ verrouillé sur ses sites, peut filtrer l'arrivée
                $query->whereIn('site_source_id', $siteIds);
                if (! empty($arriveeSiteIds)) {
                    $query->whereIn('site_destination_id', $arriveeSiteIds);
                }
            } else {
                if (! empty($departSiteIds)) {
                    $query->whereIn('site_source_id', $departSiteIds);
                }
                if (! empty($arriveeSiteIds)) {
                    $query->whereIn('site_destination_id', $arriveeSiteIds);
                }
            }
        }

        $query->when($search, fn ($q) => $q->where('reference', 'like', "%{$search}%"));
        $filtres = $this->appliquerFiltresIndex($query, $request);
        $query->orderByDesc('created_at');

        $transferts = $query->get();

        // ── Dropdown statuts ───────────────────────────────────────────────────
        $statutsFiltre = array_values(array_filter(
            StatutTransfert::options(),
            fn ($o) => in_array($o['value'], $statutsVue, true)
        ));

        // Dans la vue réceptions, TRANSIT s'affiche "À réceptionner" (perspective destinataire)
        if ($vue === 'receptions') {
            $statutsFiltre = array_map(function ($o) {
                if ($o['value'] === StatutTransfert::TRANSIT->value) {
                    $o['label'] = 'À réceptionner';
                }

                return $o;
            }, $statutsFiltre);
        }

        // ── KPIs ──────────────────────────────────────────────────────────────
        if ($vue === 'receptions') {
            $clotureQuery = TransfertLogistique::where('organization_id', $orgId)
                ->where('statut', StatutTransfert::CLOTURE->value)
                ->tap(fn ($q) => Periode::rapide('ce_mois', CarbonImmutable::now())->appliquer($q, 'updated_at'));
            if (! $toutesAgences && $siteIds->isNotEmpty()) {
                $clotureQuery->whereIn('site_destination_id', $siteIds);
            }
            $kpis = [
                'en_attente' => $transferts->filter(
                    fn ($t) => $t->statut === StatutTransfert::TRANSIT
                        || $t->statut === StatutTransfert::RECEPTION
                )->count(),
                'clotures_mois' => $clotureQuery->count(),
            ];
        } else {
            $kpis = [
                'brouillons' => $transferts->where('statut', StatutTransfert::BROUILLON)->count(),
                'en_chargement' => $transferts->where('statut', StatutTransfert::CHARGEMENT)->count(),
                'en_transit' => $transferts->where('statut', StatutTransfert::TRANSIT)->count(),
            ];
        }

        // Statut de commission (colonne "Commission" de la liste) : batché en une seule requête
        // pour toute la page plutôt qu'un mapTransfert() par ligne (N+1), cf. commentaire de
        // mapTransfert() sur l'origine de ce recalcul à la volée.
        $enveloppesParTransfert = CommissionEnveloppe::where('source_type', TransfertLogistique::class)
            ->whereIn('source_id', $transferts->pluck('id'))
            ->with('parts:id,enveloppe_id,montant_net,montant_verse')
            ->get()
            ->groupBy('source_id');

        return Inertia::render('Logistique/Index', [
            'transferts' => $transferts->map(fn ($t) => $this->mapTransfert($t, $enveloppesParTransfert->get($t->id, collect())))->values(),
            'kpis' => $kpis,
            'statuts' => $statutsFiltre,
            'sites' => $sites->map(fn ($site) => ['id' => $site->id, 'nom' => $site->nom])->values(),
            'filtre_statut' => $statut,
            'filtre_depart_site_ids' => $departSiteIds,
            'filtre_arrivee_site_ids' => $arriveeSiteIds,
            'filtres' => $filtres,
            'vue' => $vue,
            'is_admin' => $toutesAgences,
            'user_site_ids' => $toutesAgences ? [] : $siteIds->values()->map(fn ($id) => (string) $id)->all(),
            'can_create' => auth()->user()->can('create', TransfertLogistique::class),
            // Motifs d'écart proposés selon l'étape et le sens calculé (ADR 0081).
            'motifs_ecart' => MotifEcart::catalogue(),
            // Traitements proposables pour un surplus de réception (révision du 20/12/2026).
            'traitements_surplus' => TraitementSurplus::options(),
        ]);
    }

    /**
     * Filtres Période / Véhicule / Livreur des listes Transferts et Réceptions.
     * Période = date de création du transfert (celle de sa référence TRF-JJMMAA-NNN).
     * Livreur = membre de l'équipe du transfert, ou à défaut de l'équipe actuelle du véhicule.
     *
     * @return array{periode: string, date_debut: ?string, date_fin: ?string, vehicule: ?string, livreur: ?string}
     */
    private function appliquerFiltresIndex(Builder $query, Request $request): array
    {
        $periode = Periode::depuisRequeteValidee($request);
        $periode->appliquer($query, 'created_at');
        $texte = fn (string $cle) => trim((string) $request->input($cle, '')) ?: null;

        $filtres = [
            ...$periode->valeursFiltre(),
            'vehicule' => $texte('vehicule'),
            'livreur' => $texte('livreur'),
        ];

        if ($vehicule = $filtres['vehicule']) {
            $like = "%{$vehicule}%";
            $query->whereHas('vehicule', fn ($v) => $v->where(fn ($v) => $v
                ->where('nom_vehicule', 'like', $like)
                ->orWhere('immatriculation', 'like', $like)));
        }

        if ($livreur = $filtres['livreur']) {
            $like = "%{$livreur}%";
            $correspond = fn ($l) => $l->where(fn ($l) => $l
                ->where('livreurs.nom_complet', 'like', $like)
                ->orWhereHas('personne', fn ($p) => $p->where(fn ($p) => $p
                    ->where('nom', 'like', $like)
                    ->orWhere('prenom', 'like', $like)
                    ->orWhere('telephone', 'like', $like))));

            $query->where(fn ($q) => $q
                ->whereHas('equipeLivraison.livreurs', $correspond)
                ->orWhere(fn ($q) => $q
                    ->whereNull('equipe_livraison_id')
                    ->whereHas('vehicule.equipe.livreurs', $correspond)));
        }

        return $filtres;
    }

    // ── Create ────────────────────────────────────────────────────────────────

    public function create(): Response
    {
        $this->authorize('create', TransfertLogistique::class);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $isAdmin = $user->agitSurToutesLesAgences();

        // Admins et superviseur : site source libre (null ici, sélectionné dans le formulaire)
        // Autres rôles : site par défaut de l'utilisateur (ou premier site affecté)
        if ($isAdmin) {
            $siteSource = null;
        } else {
            $siteSourceModel = $user->sites()->where('is_default', true)->select('sites.id', 'sites.nom')->first()
                ?? $user->sites()->select('sites.id', 'sites.nom')->first();
            $siteSource = $siteSourceModel ? ['id' => $siteSourceModel->id, 'nom' => $siteSourceModel->nom] : null;
        }

        return Inertia::render('Logistique/Create', [
            'site_source' => $siteSource,
            'is_admin' => $isAdmin,
            'sites' => Site::where('organization_id', $orgId)
                ->select('id', 'nom')
                ->orderBy('nom')
                ->get(),
            'vehicules' => $this->vehiculesProposes($orgId),
            'equipes' => EquipeLivraison::with('vehicule:id,nom_vehicule')
                ->where('organization_id', $orgId)
                ->where('is_active', true)
                ->select('id', 'vehicule_id')
                ->get()
                ->sortBy(fn ($e) => $e->vehicule?->nom_vehicule)
                ->values(),
            'produits' => $this->produitsAvecStock($orgId),
        ]);
    }

    /**
     * Véhicules proposés à la création et à la modification d'un transfert. Un véhicule bloqué (surplus
     * non régularisé, ADR 0081 ; retour non réceptionné, ADR 0082) reste dans la liste, avec la raison
     * du blocage.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function vehiculesProposes(string $orgId): Collection
    {
        $blocages = BlocageChargementVehiculeService::messagesParVehicule($orgId);

        return Vehicule::where('organization_id', $orgId)
            ->where('is_active', true)
            ->livraisonLogistique()
            ->with(['equipe:id,vehicule_id', 'capacites.categorie'])
            ->select('id', 'nom_vehicule', 'immatriculation', 'type_vehicule_id')
            ->get()
            ->toBase()
            ->map(fn (Vehicule $v) => [
                'id' => $v->id,
                'nom_vehicule' => $v->nom_vehicule,
                'immatriculation' => $v->immatriculation,
                'equipe_livraison_id' => $v->equipe?->id,
                'equipe_nom' => $v->equipe ? $v->nom_vehicule : null,
                // Plafonds par catégorie de produit, propres à ce véhicule — même calcul que le
                // contrôle serveur (VehiculeCapaciteService). Vide = véhicule non limité.
                'capacites' => $this->vehiculeCapaciteService->capacitesParCategorieAvecNoms($v),
                'blocage_surplus' => $blocages->get($v->id),
            ]);
    }

    // ── Store ─────────────────────────────────────────────────────────────────

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', TransfertLogistique::class);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $isAdmin = $user->agitSurToutesLesAgences();

        $rules = [
            'site_destination_id' => ['required', 'string', Rule::exists('sites', 'id')->where('organization_id', $orgId)],
            'vehicule_id' => ['required', 'string', Rule::exists('vehicules', 'id')->where('organization_id', $orgId)->where('livraison_logistique', true)],
            'equipe_livraison_id' => ['nullable', 'string', Rule::exists('equipes_livraison', 'id')->where('organization_id', $orgId)],
            'date_depart_prevue' => ['nullable', 'date_format:Y-m-d'],
            'date_arrivee_prevue' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_depart_prevue'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.produit_id' => ['required', 'string', Rule::exists('produits', 'id')->where('organization_id', $orgId)],
            'lignes.*.variante_id' => ['nullable', 'string', Rule::exists('produit_variantes', 'id')->where('organization_id', $orgId)],
            'lignes.*.quantite_demandee' => ['required', 'integer', 'min:1'],
            'lignes.*.notes' => ['nullable', 'string', 'max:250'],
        ];

        // Admins et superviseur : site source soumis librement depuis le formulaire
        if ($isAdmin) {
            $rules['site_source_id'] = ['required', 'string', Rule::exists('sites', 'id')->where('organization_id', $orgId)];
        }

        $data = $request->validate($rules, [
            'site_source_id.required' => 'Le site source est obligatoire.',
            'site_source_id.exists' => 'Le site source sélectionné n\'appartient pas à votre organisation.',
            'vehicule_id.required' => 'Le véhicule est obligatoire.',
            'vehicule_id.exists' => 'Seuls les véhicules autorisés pour la logistique peuvent réaliser un transfert.',
            ...self::MESSAGES_DATES_PREVUES,
            'lignes.required' => 'Au moins une ligne produit est requise.',
            'lignes.*.produit_id.required' => 'Chaque ligne doit avoir un produit.',
            'lignes.*.quantite_demandee.min' => 'La quantité doit être supérieure à 0.',
        ]);

        if ($isAdmin) {
            // Admins et superviseur : site source validé depuis le formulaire
            if ($data['site_source_id'] === $data['site_destination_id']) {
                return back()->withErrors(['site_destination_id' => 'Le site destination doit être différent du site source.']);
            }
        } else {
            // Autres rôles : site source forcé depuis le site par défaut de l'utilisateur
            $siteSource = $user->sites()->where('is_default', true)->first()
                ?? $user->sites()->first();

            if (! $siteSource) {
                return back()->withErrors(['site_source_id' => 'Vous n\'êtes affecté à aucun site.']);
            }

            $data['site_source_id'] = $siteSource->id;

            if ($data['site_destination_id'] === $siteSource->id) {
                return back()->withErrors(['site_destination_id' => 'Le site destination doit être différent du site source.']);
            }
        }

        BlocageChargementVehiculeService::exigerChargeable($orgId, $data['vehicule_id']);
        $this->ensureQuantiteMatchesVehiculeCapacity($data);
        $this->ensurePartageLivraisonCategorieConfigure($data, $orgId);

        $transfert = DB::transaction(function () use ($data, $orgId) {
            // Résoudre + dédoublonner les lignes AVANT toute création, pour vérifier le stock
            // disponible du site source avant de committer quoi que ce soit — même pattern que
            // Ventes\StoreCommandeVenteController (CommandeVenteFormBuilder::buildLignesDataAndTotal()
            // puis assertStockDisponiblePourLignes(), avant CommandeVente::create()).
            $lignesData = [];
            $seen = [];
            foreach ($data['lignes'] as $ligne) {
                $variante = $this->resolveVariante($ligne);
                if (isset($seen[$variante->id])) {
                    continue;
                }
                $seen[$variante->id] = true;

                $lignesData[] = [
                    'variante_id' => $variante->id,
                    'quantite_demandee' => $ligne['quantite_demandee'],
                    'notes' => $ligne['notes'] ?? null,
                ];
            }

            $this->assertStockDisponiblePourLignes($data['site_source_id'], $lignesData);

            $transfert = TransfertLogistique::create([
                'organization_id' => $orgId,
                'site_source_id' => $data['site_source_id'],
                'site_destination_id' => $data['site_destination_id'],
                'vehicule_id' => $data['vehicule_id'] ?? null,
                'equipe_livraison_id' => $data['equipe_livraison_id'] ?? null,
                'date_depart_prevue' => $data['date_depart_prevue'] ?? null,
                'date_arrivee_prevue' => $data['date_arrivee_prevue'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($lignesData as $ligneDatum) {
                $transfert->lignes()->create($ligneDatum);
            }

            return $transfert;
        });

        TransfertActiviteService::log($transfert, 'creation');

        if ($transfert->equipe_livraison_id) {
            NotifierLivreursTransfertJob::dispatch($transfert->id, $transfert->reference);
        }

        return redirect()->route('logistique.show', $transfert)
            ->with('success', 'Transfert créé avec succès.');
    }

    // ── Show ──────────────────────────────────────────────────────────────────

    public function show(TransfertLogistique $transfert_logistique): Response
    {
        $this->authorize('view', $transfert_logistique);

        $transfert_logistique->load([
            'siteSource:id,nom',
            'siteDestination:id,nom',
            'vehicule:id,nom_vehicule,immatriculation',
            'vehicule.equipe:id,vehicule_id',
            'vehicule.proprietaire:id,personne_id',
            'vehicule.proprietaire.personne',
            'equipeLivraison:id,vehicule_id',
            'equipeLivraison.vehicule:id,nom_vehicule',
            'lignes.variante:id,produit_id,sku',
            'lignes.variante.produit:id,nom',
            'lignes.variante.produit.medias',
            'commission.parts.versements.createur:id,personne_id',
            'commission.parts.versements.createur.personne',
            'createur:id,personne_id',
            'createur.personne',
            'validateur:id,personne_id',
            'validateur.personne',
            'activites.user:id,personne_id',
            'activites.user.personne',
            'retours.lignes',
            'retours.site:id,nom',
            'retours.createdBy:id,personne_id',
            'retours.createdBy.personne',
        ]);
        $transfert_logistique->lignes->each->setRelation('transfert', $transfert_logistique);

        // Contexte de navigation : transferts ou réceptions
        $user = auth()->user();
        $statut = $transfert_logistique->statut;
        $toutesAgences = $user->voitToutesLesAgences();

        if ($toutesAgences) {
            $contexte = in_array($statut, [StatutTransfert::RECEPTION, StatutTransfert::CLOTURE])
                ? 'receptions' : 'transferts';
        } else {
            $siteIds = $user->sites()->pluck('sites.id');
            $isDestination = $siteIds->contains($transfert_logistique->site_destination_id);
            $contexte = ($isDestination && in_array($statut, [
                StatutTransfert::TRANSIT,
                StatutTransfert::RECEPTION,
                StatutTransfert::CLOTURE,
            ])) ? 'receptions' : 'transferts';
        }

        return Inertia::render('Logistique/Show', [
            'transfert' => $this->mapTransfertDetail($transfert_logistique),
            'contexte' => $contexte,
            'statuts' => StatutTransfert::options(),
            'motifs_ecart' => MotifEcart::catalogue(),
            'traitements_surplus' => TraitementSurplus::options(),
            // Écarts à régulariser, décisions et compensations (ADR 0081, REGUL-001 à 006).
            'regularisations' => FicheRegularisations::pour($transfert_logistique, $user),
            'can_avancer' => $user->can('avancerStatut', $transfert_logistique),
            'can_valider_reception' => $user->can('validerReception', $transfert_logistique),
            // État revérifié ici : Gate::before laisse passer le super admin quel que soit le statut.
            'can_annuler' => $transfert_logistique->isAnnulable() && $user->can('annuler', $transfert_logistique),
            'can_update' => $user->can('update', $transfert_logistique),
            'can_verser_commission' => $user->can('verserCommission', $transfert_logistique),
            'can_valider_reception_admin' => $user->can('validerReceptionAdmin', $transfert_logistique),
            // État revérifié ici : Gate::before laisse passer le super admin quel que soit le statut.
            'can_enregistrer_retour' => $transfert_logistique->isRetournable() && $user->can('enregistrerRetour', $transfert_logistique),
            'motifs_retour' => MotifRetourTransfert::options(),
            // Changement de destination (ADR 0077). État revérifié ici : Gate::before laisse passer
            // le super admin quel que soit le statut.
            'can_changer_destination' => $peutChangerDestination = $transfert_logistique->isRedirigeable()
                && $user->can('changerDestination', $transfert_logistique),
            'destinations_possibles' => $peutChangerDestination ? $this->destinationsPossibles($transfert_logistique) : [],
            'motifs_changement_destination' => $peutChangerDestination ? MotifChangementDestination::options() : [],
            // Borne basse de la date d'arrivée prévue, selon l'horloge du serveur (CHG-DEST-003).
            'date_du_jour' => now()->toDateString(),
            'activites' => $transfert_logistique->activites->map(fn ($a) => [
                'id' => $a->id,
                'action' => $a->action,
                'action_label' => $a->action_label,
                'user_nom' => $a->user ? trim($a->user->prenom.' '.$a->user->nom) : 'Système',
                'details' => $a->details,
                'created_at' => $a->created_at->format('d/m/Y H:i'),
            ])->values(),
        ]);
    }

    // ── Edit ──────────────────────────────────────────────────────────────────

    public function edit(TransfertLogistique $transfert_logistique): Response
    {
        $this->authorize('update', $transfert_logistique);

        $orgId = auth()->user()->organization_id;

        $transfert_logistique->load(['lignes.variante.produit:id,nom', 'siteSource:id,nom', 'siteDestination:id,nom']);

        $siteSourceModel = $transfert_logistique->siteSource;

        // Le formulaire renvoie les dates telles quelles : AAAA-MM-JJ, jamais le format d'affichage.
        $transfert = [
            ...$this->mapTransfertDetail($transfert_logistique),
            'date_depart_prevue' => $transfert_logistique->date_depart_prevue?->format('Y-m-d'),
            'date_arrivee_prevue' => $transfert_logistique->date_arrivee_prevue?->format('Y-m-d'),
        ];

        return Inertia::render('Logistique/Create', [
            'transfert' => $transfert,
            'site_source' => $siteSourceModel ? ['id' => $siteSourceModel->id, 'nom' => $siteSourceModel->nom] : null,
            'is_admin' => false,
            'sites' => Site::where('organization_id', $orgId)->select('id', 'nom')->orderBy('nom')->get(),
            'vehicules' => $this->vehiculesProposes($orgId),
            'equipes' => EquipeLivraison::with('vehicule:id,nom_vehicule')
                ->where('organization_id', $orgId)
                ->where('is_active', true)
                ->select('id', 'vehicule_id')
                ->get()
                ->sortBy(fn ($e) => $e->vehicule?->nom_vehicule)
                ->values(),
            'produits' => $this->produitsAvecStock($orgId),
        ]);
    }

    // ── Update ────────────────────────────────────────────────────────────────

    public function update(Request $request, TransfertLogistique $transfert_logistique): RedirectResponse
    {
        $this->authorize('update', $transfert_logistique);

        $orgId = auth()->user()->organization_id;

        $data = $request->validate([
            'site_destination_id' => ['required', 'string', Rule::exists('sites', 'id')->where('organization_id', $orgId)],
            'vehicule_id' => ['required', 'string', Rule::exists('vehicules', 'id')->where('organization_id', $orgId)->where('livraison_logistique', true)],
            'equipe_livraison_id' => ['nullable', 'string', Rule::exists('equipes_livraison', 'id')->where('organization_id', $orgId)],
            'date_depart_prevue' => ['nullable', 'date_format:Y-m-d'],
            'date_arrivee_prevue' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_depart_prevue'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.produit_id' => ['required', 'string', Rule::exists('produits', 'id')->where('organization_id', $orgId)],
            'lignes.*.variante_id' => ['nullable', 'string', Rule::exists('produit_variantes', 'id')->where('organization_id', $orgId)],
            'lignes.*.quantite_demandee' => ['required', 'integer', 'min:1'],
            'lignes.*.notes' => ['nullable', 'string', 'max:250'],
        ], [
            'vehicule_id.required' => 'Le véhicule est obligatoire.',
            'vehicule_id.exists' => 'Seuls les véhicules autorisés pour la logistique peuvent réaliser un transfert.',
            ...self::MESSAGES_DATES_PREVUES,
            'lignes.*.produit_id.required' => 'Chaque ligne doit avoir un produit.',
            'lignes.*.quantite_demandee.min' => 'La quantité doit être supérieure à 0.',
        ]);

        // Le site source est immuable : on garde la valeur existante
        $data['site_source_id'] = $transfert_logistique->site_source_id;

        if ($data['site_destination_id'] === $data['site_source_id']) {
            return back()->withErrors(['site_destination_id' => 'Le site destination doit être différent du site source.']);
        }

        BlocageChargementVehiculeService::exigerChargeable($orgId, $data['vehicule_id']);
        $this->ensureQuantiteMatchesVehiculeCapacity($data);

        DB::transaction(function () use ($data, $transfert_logistique) {
            // Résoudre + dédoublonner les lignes AVANT toute modification, pour vérifier le
            // stock disponible du site source avant de committer quoi que ce soit — même
            // pattern que store().
            $lignesData = [];
            $seen = [];
            foreach ($data['lignes'] as $ligne) {
                $variante = $this->resolveVariante($ligne);
                if (isset($seen[$variante->id])) {
                    continue;
                }
                $seen[$variante->id] = true;

                $lignesData[] = [
                    'variante_id' => $variante->id,
                    'quantite_demandee' => $ligne['quantite_demandee'],
                    'notes' => $ligne['notes'] ?? null,
                ];
            }

            $this->assertStockDisponiblePourLignes($data['site_source_id'], $lignesData);

            $transfert_logistique->update([
                'site_source_id' => $data['site_source_id'],
                'site_destination_id' => $data['site_destination_id'],
                'vehicule_id' => $data['vehicule_id'] ?? null,
                'equipe_livraison_id' => $data['equipe_livraison_id'] ?? null,
                'date_depart_prevue' => $data['date_depart_prevue'] ?? null,
                'date_arrivee_prevue' => $data['date_arrivee_prevue'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            // Remplacer toutes les lignes
            $transfert_logistique->lignes()->delete();

            foreach ($lignesData as $ligneDatum) {
                $transfert_logistique->lignes()->create($ligneDatum);
            }
        });

        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('success', 'Transfert mis à jour.');
    }

    // ── Destroy ───────────────────────────────────────────────────────────────

    public function destroy(TransfertLogistique $transfert_logistique): RedirectResponse
    {
        $this->authorize('delete', $transfert_logistique);

        $transfert_logistique->delete();

        return redirect()->route('logistique.index')
            ->with('success', 'Transfert supprimé.');
    }

    // ── Mapping ───────────────────────────────────────────────────────────────

    /**
     * $enveloppesGeneriques : enveloppes déjà chargées (avec leur relation `parts`) pour ce
     * transfert — passées par l'appelant pour éviter un N+1 sur une liste (cf. buildIndex()) ;
     * requêtées à la volée si omises (usage isolé, ex: mapTransfertDetail()).
     *
     * @param  Collection<int, CommissionEnveloppe>|null  $enveloppesGeneriques
     */
    private function mapTransfert(TransfertLogistique $t, ?Collection $enveloppesGeneriques = null): array
    {
        $user = auth()->user();
        $enveloppesGeneriques ??= CommissionEnveloppe::where('source_type', TransfertLogistique::class)
            ->where('source_id', $t->id)
            ->with('parts:id,enveloppe_id,montant_net,montant_verse')
            ->get();
        $commissionStatut = $this->commissionStatutGenerique($enveloppesGeneriques);

        return [
            'id' => $t->id,
            'reference' => $t->reference,
            'site_source_nom' => $t->siteSource?->nom,
            'site_destination_nom' => $t->siteDestination?->nom,
            // Destination vue par la liste, renvoyée à la réception (ADR 0077).
            'site_destination_id' => $t->site_destination_id,
            'vehicule_nom' => $t->vehicule?->nom_vehicule,
            'immatriculation' => $t->vehicule?->immatriculation,
            'equipe_nom' => $t->equipeLivraison?->nom,
            'statut' => $t->statut?->value,
            'statut_label' => $t->statut_label,
            'statut_dot_class' => $t->statut instanceof StatutTransfert ? $this->statutDotClass($t->statut) : 'bg-zinc-400',
            'date_depart_prevue' => $t->date_depart_prevue?->format(self::DATE_DISPLAY_FORMAT),
            'date_arrivee_prevue' => $t->date_arrivee_prevue?->format(self::DATE_DISPLAY_FORMAT),
            'date_depart_reelle' => $t->date_depart_reelle?->format(self::DATE_DISPLAY_FORMAT),
            'date_arrivee_reelle' => $t->date_arrivee_reelle?->format(self::DATE_DISPLAY_FORMAT),
            'commission_statut' => $commissionStatut?->value,
            'commission_statut_label' => $commissionStatut?->label(),
            'is_brouillon' => $t->isBrouillon(),
            'is_cloture' => $t->isCloture(),
            'is_terminal' => $t->isTerminal(),
            'is_annule' => $t->isAnnule(),
            'is_retourne' => $t->isRetourne(),
            'is_editable' => $t->isEditable(),
            'can_annuler' => $t->isAnnulable() && $user->can('annuler', $t),
            'can_valider_reception' => $user->can('validerReception', $t),
            'created_at' => $t->created_at?->format(self::DATE_DISPLAY_FORMAT),
            // Quantité la plus avancée connue par ligne (reçue > chargée > demandée), sommée sur
            // tout le transfert — permet d'afficher un total unique quel que soit le statut.
            'quantite_totale' => $t->lignes->sum(fn ($l) => $l->quantite_recue ?? $l->quantite_chargee ?? $l->quantite_demandee ?? 0),
            'lignes_reception' => $t->statut === StatutTransfert::TRANSIT
                ? $t->lignes->map(fn ($l) => [
                    'id' => $l->id,
                    'produit_nom' => $l->variante?->produit?->nom,
                    'variante_libelle' => $l->variante?->libelle,
                    'quantite_chargee' => $l->quantite_chargee,
                    'quantite_recue' => $l->quantite_recue,
                    'quantite_retournee' => (int) $l->quantite_retournee,
                    'quantite_recevable_max' => $l->quantite_recevable_max,
                    'ecart_type' => $l->ecart_type?->value,
                    'ecart_motif' => $l->ecart_motif,
                ])->values()->all()
                : [],
        ];
    }

    /**
     * Choix proposés par la fenêtre « Changer la destination » (ADR 0077, CHG-DEST-001) : sites non
     * supprimés de l'organisation, quel que soit leur statut, hors site source et destination
     * actuelle. Simple confort d'affichage : le service refait le contrôle sous verrou.
     *
     * @return list<array{id: string, nom: string, statut_label: string|null}>
     */
    private function destinationsPossibles(TransfertLogistique $transfert): array
    {
        return Site::where('organization_id', $transfert->organization_id)
            ->whereKeyNot(array_filter([$transfert->site_source_id, $transfert->site_destination_id]))
            ->orderBy('nom')
            ->get(['id', 'nom', 'statut'])
            ->map(fn (Site $s) => [
                'id' => $s->id,
                'nom' => $s->nom,
                // Statut affiché seulement s'il n'est pas actif : le site reste un choix valide.
                'statut_label' => $s->statut !== null && $s->statut !== SiteStatut::ACTIVE ? $s->statut->label() : null,
            ])
            ->values()
            ->all();
    }

    private function mapTransfertDetail(TransfertLogistique $t): array
    {
        // Chargée une seule fois ici et transmise à mapTransfert() : évite de requêter deux fois
        // les mêmes CommissionEnveloppe (statut agrégé du stepper + genere/montant_total ci-dessous).
        $enveloppesGeneriques = CommissionEnveloppe::where('source_type', TransfertLogistique::class)
            ->where('source_id', $t->id)
            ->with('parts')
            ->get();

        $base = $this->mapTransfert($t, $enveloppesGeneriques);

        $base['notes'] = $t->notes;
        $base['vehicule_id'] = $t->vehicule_id;
        $base['equipe_livraison_id'] = $t->equipe_livraison_id;
        $base['site_source_id'] = $t->site_source_id;
        $base['site_destination_id'] = $t->site_destination_id;
        $base['createur'] = $t->createur ? trim($t->createur->prenom.' '.$t->createur->nom) : null;

        $base['validation_reception'] = $t->validation_reception;
        $base['validated_by_nom'] = $t->validateur ? trim($t->validateur->prenom.' '.$t->validateur->nom) : null;
        $base['validated_at'] = $t->validated_at?->format('d/m/Y H:i');
        $base['validation_motif'] = $t->validation_motif;

        $base['lignes'] = $t->lignes->map(fn ($l) => [
            'id' => $l->id,
            'variante_id' => $l->variante_id,
            'produit_id' => $l->variante?->produit_id,
            'produit_nom' => $l->variante?->produit?->nom,
            'variante_libelle' => $l->variante?->libelle,
            'sku' => $l->variante?->sku,
            'produit_image_url' => $l->variante?->produit?->image_url,
            'quantite_demandee' => $l->quantite_demandee,
            'quantite_chargee' => $l->quantite_chargee,
            'quantite_recue' => $l->quantite_recue,
            'quantite_retournee' => (int) $l->quantite_retournee,
            'quantite_retournable' => $l->quantite_retournable,
            'quantite_recevable_max' => $l->quantite_recevable_max,
            'ecart' => $l->ecart,
            'ecart_type' => $l->ecart_type?->value,
            'ecart_label' => $l->ecart_label,
            'ecart_dot_class' => $l->ecart_dot_class,
            'ecart_motif' => $l->ecart_motif,
            'notes' => $l->notes,
            'est_reception_complete' => $l->estReceptionComplete(),
        ])->values()->all();

        $base['retours'] = $t->retours->map(fn (TransfertRetour $r) => [
            'id' => $r->id,
            'motif' => $r->motif->value,
            'motif_label' => $r->motif->label(),
            'commentaire' => $r->commentaire,
            'quantite_totale' => $r->quantite_totale,
            'retour_total' => $r->retour_total,
            'site_nom' => $r->site?->nom,
            'auteur_nom' => $r->createdBy ? trim($r->createdBy->prenom.' '.$r->createdBy->nom) : null,
            'created_at' => $r->created_at?->format('d/m/Y H:i'),
            'lignes' => $r->lignes->map(fn ($l) => [
                'transfert_ligne_id' => $l->transfert_ligne_id,
                'libelle' => $l->libelle_snapshot,
                'quantite' => $l->quantite_retournee,
            ])->values()->all(),
        ])->values()->all();

        if ($t->commission) {
            $base['commission'] = $this->mapCommission($t->commission);
        } else {
            $base['commission'] = null;
        }

        // Moteur générique (seul moteur depuis le 03/09/2026) : la commission n'est JAMAIS écrite
        // dans $t->commission (relation vers l'ancien CommissionLogistique, table conservée vide
        // pour l'historique) — elle vit dans CommissionEnveloppe/CommissionEnveloppePart, générée
        // par CommissionEnveloppeGenerator::genererPourTransfertLogistique(). Sans ce bloc,
        // l'onglet "Commission logistique" affichait indéfiniment "en attente de validation
        // admin" même après une génération réussie, la case ci-dessus restant toujours null
        // (régression constatée le 02/09/2026, cf. incident production).
        $base['commission_generique_genere'] = $enveloppesGeneriques->isNotEmpty();
        $base['commission_generique_montant_total'] = (float) $enveloppesGeneriques->sum('montant_total');
        $base['commission_generique_livreurs'] = $this->mapCommissionLivreursGeneriques($enveloppesGeneriques);

        return $base;
    }

    /**
     * Détail par livreur (moteur générique CommissionEnveloppe/Part, seul moteur depuis le
     * 03/09/2026) pour l'onglet "Commission logistique" du transfert : Livreur / part unitaire /
     * montant réellement gagné. Ne remonte QUE le bénéficiaire "livreur" — jamais propriétaire,
     * site ou consultant, qui restent des cibles distinctes de la même opération (cf.
     * CommissionEnveloppeGenerator::genererDepuisContexte()) — le total de ce tableau ne
     * correspond donc volontairement pas à `commission_generique_montant_total` (qui agrège
     * toutes les cibles) : la vue Vue.js explicite les deux totaux séparément pour ne jamais
     * laisser croire à une incohérence de calcul.
     *
     * `montant_unitaire_snapshot` est un instantané de la RÈGLE appliquée (montant_unitaire_snapshot
     * peut ne refléter qu'une des catégories de produit si le transfert en mélange plusieurs —
     * cf. CommissionEnveloppeGenerator, `$montantUnitaireParBeneficiaire` retient la dernière
     * catégorie traitée) : affiché tel quel, jamais recalculé ici (montant / quantité ne serait
     * pas fiable dans ce cas).
     *
     * @return array<int, array{id: string, nom: string, montant_unitaire: int, montant: float, statut_label: string, statut_dot_class: string}>
     */
    private function mapCommissionLivreursGeneriques(Collection $enveloppesGeneriques): array
    {
        $parts = $enveloppesGeneriques
            ->flatMap(fn (CommissionEnveloppe $e) => $e->parts)
            ->filter(fn (CommissionEnveloppePart $p) => $p->beneficiaire_type === CommissionEnveloppePart::TYPE_LIVREUR
                && $p->statut !== StatutCommission::ANNULEE)
            ->values();

        if ($parts->isEmpty()) {
            return [];
        }

        $livreurs = Livreur::with('personne')
            ->whereIn('id', $parts->pluck('beneficiaire_id')->unique())
            ->get()
            ->keyBy('id');

        return $parts
            ->map(fn (CommissionEnveloppePart $p) => [
                'id' => $p->beneficiaire_id,
                'nom' => $livreurs->get($p->beneficiaire_id)?->libelleAffichage() ?? '—',
                'montant_unitaire' => (int) $p->montant_unitaire_snapshot,
                'montant' => (float) $p->montant_a_payer,
                'statut_label' => $p->statut->label(),
                'statut_dot_class' => $p->statut->dotClass(),
            ])
            ->values()
            ->all();
    }

    private function mapCommission(CommissionLogistique $c): array
    {
        return [
            'id' => $c->id,
            'base_calcul' => $c->base_calcul?->value,
            'base_calcul_label' => $c->base_calcul?->label(),
            'valeur_base' => (float) $c->valeur_base,
            'quantite_reference' => $c->quantite_reference,
            'montant_total' => (float) $c->montant_total,
            'montant_verse' => (float) $c->montant_verse,
            'montant_restant' => (float) $c->montant_restant,
            'statut' => $c->statut?->value,
            'statut_label' => $c->statut_label,
            'statut_dot_class' => $c->statut_dot_class,
            'is_versee' => $c->isVersee(),
            'parts' => $c->relationLoaded('parts') ? $c->parts->map(fn ($p) => [
                'id' => $p->id,
                'type_beneficiaire' => $p->type_beneficiaire,
                'beneficiaire_nom' => $p->beneficiaire_nom,
                'taux_commission' => (float) $p->taux_commission,
                'montant_brut' => (float) $p->montant_brut,
                'frais_supplementaires' => (float) $p->frais_supplementaires,
                'montant_net' => (float) $p->montant_net,
                'montant_a_payer' => $p->montant_a_payer,
                'montant_verse' => (float) $p->montant_verse,
                'montant_restant' => (float) $p->montant_restant,
                'statut' => $p->statut?->value,
                'statut_label' => $p->statut_label,
                'statut_dot_class' => $p->statut_dot_class,
                'is_versee' => $p->isVersee(),
                'versements' => $p->versements->map(fn ($v) => [
                    'id' => $v->id,
                    'montant' => (float) $v->montant,
                    'date_versement' => $v->date_versement?->format(self::DATE_DISPLAY_FORMAT),
                    'enregistre_le' => $v->created_at?->format('d/m/Y H:i'),
                    'mode_paiement' => $v->mode_paiement,
                    'note' => $v->note,
                    'created_by' => $v->createur ? trim($v->createur->prenom.' '.$v->createur->nom) : null,
                ])->values()->all(),
            ])->values()->all() : [],
        ];
    }

    private function statutDotClass(StatutTransfert $statut): string
    {
        return $statut->dotClass();
    }

    /**
     * Statut agrégé (impayé/partiel/payé) de la commission générique d'un transfert.
     * Contrairement à l'ancien CommissionLogistique::statut (colonne stockée, recalculée par
     * recalculStatutGlobal()), CommissionEnveloppe ne porte aucun statut propre — seules ses
     * parts (CommissionEnveloppePart::statut) en portent un — donc recalculé à la volée ici avec
     * la même règle d'agrégation que l'ancien modèle, pour préserver le même comportement visuel
     * (badge "Commission" de Logistique/Index.vue et étape "Commission" du stepper de
     * Logistique/Show.vue). Retourne null tant qu'aucune part n'existe (rien à afficher).
     *
     * @param  Collection<int, CommissionEnveloppe>  $enveloppes  Doit avoir sa relation `parts` chargée.
     */
    private function commissionStatutGenerique(Collection $enveloppes): ?StatutCommission
    {
        $parts = $enveloppes->flatMap(fn (CommissionEnveloppe $e) => $e->parts);
        if ($parts->isEmpty()) {
            return null;
        }

        $totalNet = (float) $parts->sum('montant_net');
        $totalVerse = (float) $parts->sum('montant_verse');

        return match (true) {
            $totalNet > 0 && $totalVerse >= $totalNet => StatutCommission::PAYE,
            $totalVerse > 0 => StatutCommission::PARTIEL,
            default => StatutCommission::IMPAYE,
        };
    }

    /**
     * Contrôle de disponibilité au moment de CRÉER ou MODIFIER un transfert (04/09/2026) — avant
     * ce correctif, un transfert pouvait être créé avec une quantité demandée supérieure au
     * stock, le seul contrôle existant intervenait au chargement (cf. TransfertLogistiqueService::
     * checkDisponibiliteStockSource()). Délègue entièrement à TransfertLogistiqueService::
     * verifierDisponibiliteLignes() — jamais de logique dupliquée ici, ce contrôleur ne fait que
     * traduire le résultat en ValidationException affichée dans le formulaire. $lignesData est le
     * format déjà résolu (variante_id + quantite_demandee), jamais recalculé. Même mécanique que
     * CommandeVenteFormBuilder::assertStockDisponiblePourLignes() — clé d'erreur 'lignes' comprise.
     *
     * @param  array<int, array{variante_id: string, quantite_demandee: int}>  $lignesData
     *
     * @throws ValidationException si au moins une ligne dépasse le disponible
     */
    private function assertStockDisponiblePourLignes(string $siteSourceId, array $lignesData): void
    {
        $errors = [];

        TransfertLogistiqueService::verifierDisponibiliteLignes(
            $siteSourceId,
            array_map(fn (array $l) => ['variante_id' => $l['variante_id'], 'quantite' => $l['quantite_demandee']], $lignesData),
            $errors,
        );

        if (! empty($errors)) {
            throw ValidationException::withMessages(['lignes' => $errors]);
        }
    }

    /**
     * Même contrôle que la vente web/PDV (VehiculeCapaciteService), mais sans exigence de
     * chargement complet : un transfert peut charger moins que la capacité du véhicule, il ne
     * peut simplement jamais la dépasser. $lignes utilise 'quantite_demandee' (pas 'qte' comme la
     * vente), seule différence avec l'appel équivalent de CommandeVenteFormBuilder.
     *
     * @throws ValidationException
     */
    private function ensureQuantiteMatchesVehiculeCapacity(array $data): void
    {
        $vehicule = Vehicule::query()->find($data['vehicule_id'] ?? null);
        if (! $vehicule) {
            return;
        }

        $this->vehiculeCapaciteService->verifier($vehicule, $data['lignes'] ?? [], 'quantite_demandee', false);
    }

    /**
     * Garde-fou préventif, symétrique à CommandeVenteFormBuilder::ensurePartageLivraisonCategorieConfigure()
     * — réduit le risque qu'un transfert apparaisse chargé/réceptionné mais reste bloqué "à
     * régulariser" faute de partage Livreur configuré pour une catégorie transférée (cf. incident
     * CMD-300826-007, 30/08/2026, même famille de problème côté vente). S'applique désormais à
     * toute organisation (moteur générique devenu le seul moteur, décision du 03/09/2026) — plus
     * de garde conditionnel à un état "migré/non migré". La configuration de partage peut encore
     * changer entre cette création et la génération réelle (chargement validé/réception) — ce
     * contrôle réduit le risque, il ne l'élimine pas.
     */
    private function ensurePartageLivraisonCategorieConfigure(array $data, string $orgId): void
    {
        $vehicule = Vehicule::query()->with('equipe')->find($data['vehicule_id'] ?? null);
        if (! $vehicule || ! $vehicule->equipe) {
            return;
        }

        // Seules les lignes Fabricable ouvrent droit à commission (ADR 0078) : le partage d'une
        // catégorie de matériel n'est jamais exigé.
        $categorieIds = CommissionPartageLivraisonCategorieChecker::categorieIdsDepuisLignes(
            EligibiliteCommissionTransfert::lignesSaisiesEligibles($data['lignes'] ?? []),
        );

        // Partage CONFORME exigé (somme exacte + chaque membre actif présent), plus seulement
        // existant — décision du 24/09/2026, même juge que la vente.
        $nonConformites = CommissionPartageLivraisonCategorieChecker::nonConformites(
            $orgId,
            $vehicule->equipe,
            CommissionProcessus::CODE_LOGISTIQUE_TRANSFERT,
            $vehicule->type_vehicule_id,
            $categorieIds,
            Carbon::today(),
        );

        if ($nonConformites->isEmpty()) {
            return;
        }

        throw ValidationException::withMessages([
            'vehicule_id' => sprintf(
                'Impossible de créer ce transfert : le partage de commission du véhicule %s n\'est pas conforme pour le processus « Transfert logistique ». %s Corrigez la répartition de l\'équipe avant de continuer.',
                $vehicule->nom_vehicule,
                $nonConformites->map(fn (array $nc) => CommissionPartageLivraisonCategorieChecker::libelleNonConformite($nc))->implode(' '),
            ),
        ]);
    }

    /**
     * Produits proposés au formulaire de transfert (create()/edit()), enrichis du stock
     * disponible PAR SITE (04/09/2026) — le formulaire ne propose qu'un sélecteur de produit
     * (pas encore de variante, cf. resolveVariante() ci-dessous), donc le stock est calculé sur
     * la variante par défaut/unique, même résolution que resolveVariante(). Contrairement au
     * dropdown vente (CommandeVenteFormBuilder::produitsActifs()), TOUS les sites de
     * l'organisation sont renvoyés en une fois (pas seulement le site source courant) : le site
     * source peut changer côté client (sélecteur admin, cf. Logistique/Create.vue) sans
     * round-trip serveur, jamais un stock par défaut implicite pour un site non encore choisi.
     * Même formule que MouvementStockService::quantiteDisponible() (qte_stock − qte_reservee),
     * appliquée en bulk ici pour éviter un N+1 par (produit, site) — même pattern que
     * CommandeVenteFormBuilder::produitsActifs(). Un produit non géré en stock (type service)
     * n'est jamais plafonné (gere_stock=false, aucune entrée stocks_par_site) : Logistique/
     * Create.vue doit le traiter comme toujours disponible, à l'image de
     * TransfertLogistiqueService::verifierDisponibiliteLignes() qui l'ignore côté serveur.
     *
     * Éligibilité (04/09/2026) : ACTIF + produitType.code === 'fabricable' uniquement. Un
     * transfert logistique déplace le produit fini entre sites (dépôt → point de vente) ; le
     * matériel, la matière de production et les produits Achat/Vente ne transitent pas par ce
     * circuit (décision confirmée le 04/09/2026, revient sur l'élargissement à tout
     * gere_stock=true tenté plus tôt le même jour).
     *
     * @return array<int, array{id: string, nom: string, categorie_id: ?string, gere_stock: bool, stocks_par_site: array<string, int>}>
     */
    private function produitsAvecStock(string $orgId): array
    {
        $produits = Produit::where('organization_id', $orgId)
            ->where('statut', ProduitStatut::ACTIF)
            ->whereHas('produitType', fn ($q) => $q->where('code', 'fabricable'))
            ->with(['variantes', 'produitType'])
            ->orderBy('nom')
            ->get();

        $varianteIdParProduit = $produits->mapWithKeys(
            fn (Produit $p) => [$p->id => ($p->variantes->firstWhere('is_default', true) ?? $p->variantes->first())?->id]
        );
        $stocksParVariante = VarianteStock::whereIn('produit_variante_id', $varianteIdParProduit->filter()->values())
            ->get(['produit_variante_id', 'site_id', 'qte_stock', 'qte_reservee'])
            ->groupBy('produit_variante_id');

        return $produits->map(function (Produit $p) use ($varianteIdParProduit, $stocksParVariante) {
            $gereStock = (bool) $p->produitType?->gere_stock;
            $varianteId = $varianteIdParProduit->get($p->id);

            $stocksParSite = [];
            if ($gereStock && $varianteId) {
                foreach ($stocksParVariante->get($varianteId, collect()) as $s) {
                    $stocksParSite[(string) $s->site_id] = (int) $s->qte_stock - (int) $s->qte_reservee;
                }
            }

            return [
                'id' => $p->id,
                'nom' => $p->nom,
                'categorie_id' => $p->categorie_id,
                'gere_stock' => $gereStock,
                'stocks_par_site' => $stocksParSite,
            ];
        })->values()->all();
    }

    /**
     * Résout la variante à transférer. Le formulaire actuel ne propose qu'un sélecteur de
     * produit (pas encore de sélecteur de variante — Phase 3) ; si le produit n'a qu'une
     * seule variante (cas normal), on la prend directement.
     */
    private function resolveVariante(array $ligne): ProduitVariante
    {
        if (! empty($ligne['variante_id'])) {
            return ProduitVariante::findOrFail($ligne['variante_id']);
        }

        $produit = Produit::with('variantes')->findOrFail($ligne['produit_id']);

        if ($produit->variantes->count() === 1) {
            return $produit->variantes->first();
        }

        if ($produit->variantes->count() > 1) {
            throw ValidationException::withMessages([
                'lignes' => "Le produit « {$produit->nom} » a plusieurs déclinaisons — précisez la variante à transférer.",
            ]);
        }

        throw ValidationException::withMessages([
            'lignes' => "Le produit « {$produit->nom} » n'a aucune variante disponible.",
        ]);
    }
}
