<?php

namespace Tests\Feature\Stock;

use App\Enums\AuditEvent;
use App\Enums\StatutReservationStock;
use App\Enums\StatutSortieStock;
use App\Models\AuditLog;
use App\Models\Categorie;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\ProduitVariante;
use App\Models\Proprietaire;
use App\Models\RegleValidationRole;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockRetour;
use App\Models\StockReservation;
use App\Models\TypeVehicule;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Models\Vehicule;
use App\Services\AuditLogService;
use App\Services\MouvementStockMotifService;
use App\Services\ProduitService;
use App\Services\Stock\ActivationSortiesStockService;
use App\Services\Stock\ApercuDestinationsSortieService;
use App\Services\Stock\ValorisationStockService;
use App\Support\Documents\DocumentPdf;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Circuit des bons de sortie de stock (ADR 0079, lot 3, STK-040 à STK-049) : demande, validation
 * réservée au super administrateur (P-DEF V1), réservation, remise revérifiée au coût moyen,
 * annulation, retours, bon PDF, périmètre et isolation entre organisations.
 */
class SortiesStockCircuitTest extends TestCase
{
    use RefreshDatabase;

    private const TOUTES = [
        'sorties-stock.read', 'sorties-stock.create', 'sorties-stock.update', 'sorties-stock.valider',
        'sorties-stock.remettre', 'sorties-stock.annuler', 'sorties-stock.retour', 'sorties-stock.activer',
    ];

    private const MAGASINIER = [
        'sorties-stock.read', 'sorties-stock.create', 'sorties-stock.update',
        'sorties-stock.remettre', 'sorties-stock.annuler', 'sorties-stock.retour',
    ];

    private Organization $org;

    private Site $site;

    private Site $autreSite;

    private User $superAdmin;

    private User $magasinier;

    private Produit $pneu;

    private Vehicule $vehicule;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');

        foreach (self::TOUTES as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web'])->givePermissionTo(self::TOUTES);
        Role::firstOrCreate(['name' => 'magasinier', 'guard_name' => 'web'])->givePermissionTo(self::MAGASINIER);

        $this->org = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        RegleValidationRole::provisionnerSortiesStockParDefaut($this->org->id);

        $this->site = Site::factory()->for($this->org)->create(['nom' => 'Kaloum']);
        $this->autreSite = Site::factory()->for($this->org)->create(['nom' => 'Matoto']);
        $this->superAdmin = $this->utilisateur('super_admin', $this->site);
        $this->magasinier = $this->utilisateur('magasinier', $this->site);

        $pneus = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Pneus', 'sorties_autorisees' => 'vehicule']);
        $this->pneu = $this->produit('Pneu 185', $pneus, 10, 1000);
        $this->vehicule = $this->vehicule();

        app(ActivationSortiesStockService::class)->activer($this->org, $this->superAdmin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function utilisateur(string $role, ?Site $site, ?Organization $org = null): User
    {
        $user = User::factory()->create(['organization_id' => ($org ?? $this->org)->id]);
        $user->assignRole($role);
        if ($site) {
            $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);
        }

        return $user;
    }

    private function produit(string $nom, ?Categorie $categorie, int $stock, ?float $cump, ?Organization $org = null, ?Site $site = null): Produit
    {
        $org ??= $this->org;
        $produit = app(ProduitService::class)->creer([
            'organization_id' => $org->id,
            'nom' => $nom,
            'produit_type_id' => ProduitType::where('organization_id', $org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);
        $produit->updateQuietly(['categorie_id' => $categorie?->id]);
        $variante = $produit->variantePrincipale()->first();

        if ($stock > 0) {
            VarianteStock::create([
                'organization_id' => $org->id,
                'produit_variante_id' => $variante->id,
                'site_id' => ($site ?? $this->site)->id,
                'qte_stock' => $stock,
            ]);
        }
        if ($cump !== null) {
            ValorisationStockService::ouvrir($variante, (string) $cump, 'Inventaire initial', 'Inventaire du 01/12', $stock, $this->superAdmin);
        }

        return $produit->fresh();
    }

    private function vehicule(?Organization $org = null, bool $avecProprietaire = true): Vehicule
    {
        $org ??= $this->org;
        $type = TypeVehicule::create(['organization_id' => $org->id, 'nom' => 'Tricycle '.uniqid(), 'is_active' => true]);

        return Vehicule::factory()->create([
            'organization_id' => $org->id,
            'type_vehicule_id' => $type->id,
            'proprietaire_id' => $avecProprietaire ? Proprietaire::factory()->create(['organization_id' => $org->id])->id : null,
        ]);
    }

    private function varianteId(Produit $produit): string
    {
        return $produit->variantePrincipale()->first()->id;
    }

    /** @param array<string, mixed> $surcharges */
    private function saisie(array $surcharges = [], ?Produit $produit = null, int $quantite = 3): array
    {
        return array_merge([
            'site_id' => $this->site->id,
            'destination' => 'vehicule',
            'vehicule_id' => $this->vehicule->id,
            'motif' => 'crevaison_dommage',
            'date_intervention' => '2026-12-17',
            'observations' => 'Crevaison sur la route de Kindia',
            'lignes' => [['variante_id' => $this->varianteId($produit ?? $this->pneu), 'quantite' => $quantite, 'numero_serie' => 'SN-1', 'repere' => 'AV gauche']],
        ], $surcharges);
    }

    private function demander(?User $user = null, array $surcharges = [], ?Produit $produit = null, int $quantite = 3): TestResponse
    {
        return $this->actingAs($user ?? $this->magasinier)->post(route('stock.sorties.store'), $this->saisie($surcharges, $produit, $quantite));
    }

    private function derniereSortie(): SortieStock
    {
        return SortieStock::latest('created_at')->latest('numero')->firstOrFail();
    }

    private function valider(SortieStock $sortie, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->superAdmin)->patch(route('stock.sorties.valider', $sortie));
    }

    private function remettre(SortieStock $sortie, ?User $user = null, string $date = '2026-12-18'): TestResponse
    {
        return $this->actingAs($user ?? $this->magasinier)->patch(route('stock.sorties.remettre', $sortie), ['date_remise' => $date]);
    }

    private function stock(Produit $produit, ?Site $site = null): VarianteStock
    {
        return VarianteStock::where('produit_variante_id', $this->varianteId($produit))->where('site_id', ($site ?? $this->site)->id)->firstOrFail();
    }

    private function sortieRemise(int $quantite = 3): SortieStock
    {
        $this->demander(quantite: $quantite)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->remettre($sortie)->assertSessionHasNoErrors();

        return $sortie->fresh();
    }

    // ── Circuit complet ───────────────────────────────────────────────────────

    public function test_circuit_complet_vers_un_vehicule(): void
    {
        $this->demander()->assertRedirect()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->statut);
        $this->assertMatchesRegularExpression('/^BS-181226-\d{3}$/', $sortie->numero);
        $this->assertSame($this->magasinier->id, $sortie->created_by);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee, 'Une demande ne réserve rien.');

        $this->valider($sortie)->assertSessionHasNoErrors();
        $sortie->refresh();
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->statut);
        $this->assertSame($this->superAdmin->id, $sortie->validee_par);
        $this->assertSame('3000.00', (string) $sortie->montant_estime_validation);
        $this->assertSame('super_admin', $sortie->regle_validation_snapshot['role']);
        $this->assertTrue($sortie->regle_validation_snapshot['plafond_illimite']);
        $this->assertSame(3, (int) $this->stock($this->pneu)->qte_reservee);
        $ligne = $sortie->lignes()->first();
        $this->assertSame(StatutReservationStock::ACTIVE, StockReservation::where('source_type', SortieStockLigne::class)->where('source_id', $ligne->id)->value('statut'));

        $this->remettre($sortie, date: '2026-12-18')->assertSessionHasNoErrors();
        $sortie->refresh();
        $ligne->refresh();
        $this->assertSame(StatutSortieStock::REMISE, $sortie->statut);
        $this->assertSame('2026-12-18', $sortie->date_remise->toDateString());
        $this->assertSame(SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE, $sortie->imputation);
        $this->assertSame($this->vehicule->proprietaire_id, $sortie->proprietaire_id);
        $this->assertSame($this->vehicule->proprietaire->nom_affichage, $sortie->proprietaire_nom);
        $this->assertSame($this->vehicule->immatriculation, $sortie->vehicule_immatriculation);
        $this->assertSame('Kaloum', $sortie->site_nom);
        $this->assertSame('3000.00', (string) $sortie->montant);

        // Ligne figée à la remise (STK-012) : catégorie, destination, valeur au CUMP.
        $this->assertSame('Pneus', $ligne->categorie_nom);
        $this->assertSame('vehicule', $ligne->destination_resolue);
        $this->assertSame('Pneu 185', $ligne->libelle_snapshot);
        $this->assertEqualsWithDelta(1000, (float) $ligne->valeur_unitaire, 0.0001);
        $this->assertSame('3000.00', (string) $ligne->montant);

        $mouvement = MouvementStock::findOrFail($ligne->mouvement_stock_id);
        $this->assertSame('sortie', $mouvement->type);
        $this->assertSame(3, (int) $mouvement->quantite);
        $this->assertSame('2026-12-18', Carbon::parse($mouvement->date)->toDateString());
        $this->assertSame(SortieStockLigne::class, $mouvement->source_type);

        $stock = $this->stock($this->pneu);
        $this->assertSame(7, (int) $stock->qte_stock);
        $this->assertSame(0, (int) $stock->qte_reservee);
        $this->assertSame(StatutReservationStock::CONSOMMEE, StockReservation::where('source_id', $ligne->id)->value('statut'));

        $actions = AuditLog::where('auditable_type', $sortie->getMorphClass())->where('auditable_id', $sortie->id)->get()
            ->map(fn (AuditLog $log) => $log->meta['action'] ?? null)->all();
        $this->assertEqualsCanonicalizing(['demande', 'validation', 'remise'], array_values(array_filter($actions)));
    }

    public function test_usage_interne_impute_en_charge_interne_meme_sans_valorisation(): void
    {
        $fournitures = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Fournitures', 'sorties_autorisees' => 'interne']);
        $ramette = $this->produit('Ramette', $fournitures, 5, null);

        $this->demander(surcharges: ['destination' => 'interne', 'vehicule_id' => null, 'site_beneficiaire_id' => $this->autreSite->id], produit: $ramette, quantite: 2)
            ->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->remettre($sortie)->assertSessionHasNoErrors();

        $sortie->refresh();
        $this->assertSame(SortieStock::IMPUTATION_CHARGE_INTERNE, $sortie->imputation);
        $this->assertSame('Matoto', $sortie->site_beneficiaire_nom);
        $this->assertNull($sortie->montant, 'Sans valorisation ouverte, la valeur reste inconnue.');
        $this->assertSame(3, (int) $this->stock($ramette)->qte_stock);
    }

    // ── Saisie et règles de la demande ────────────────────────────────────────

    public function test_le_motif_autre_exige_une_precision(): void
    {
        $this->demander(surcharges: ['motif' => 'autre'])->assertSessionHasErrors('motif_precision');

        $this->demander(surcharges: ['motif' => 'autre', 'motif_precision' => 'Remplacement préventif'])->assertSessionHasNoErrors();
        $this->assertSame('Autre : Remplacement préventif', $this->derniereSortie()->libelleMotif());
    }

    public function test_la_date_d_intervention_ne_peut_pas_etre_future(): void
    {
        $this->demander(surcharges: ['date_intervention' => '2026-12-19'])->assertSessionHasErrors('date_intervention');
    }

    public function test_sans_circuit_active_aucune_demande(): void
    {
        $org = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($org->id);
        $site = Site::factory()->for($org)->create();
        $user = $this->utilisateur('magasinier', $site, $org);

        $this->actingAs($user)->get(route('stock.sorties.create'))->assertNotFound();
        $this->actingAs($user)->post(route('stock.sorties.store'), $this->saisie(['site_id' => $site->id]))
            ->assertSessionHasErrors('circuit');
        $this->assertSame(0, SortieStock::where('organization_id', $org->id)->count());

        $this->actingAs($user)->get(route('stock.sorties.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Stock/Sorties/Index')->where('circuit_actif', false));
    }

    public function test_destination_non_autorisee_par_la_categorie_refusee(): void
    {
        $this->demander(surcharges: ['destination' => 'interne', 'vehicule_id' => null, 'site_beneficiaire_id' => $this->autreSite->id])
            ->assertSessionHasErrors('lignes.0.variante_id');

        $sansReglage = $this->produit('Eau 1,5 L', Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Eau']), 10, 1000);
        $this->demander(produit: $sansReglage)->assertSessionHasErrors('lignes.0.variante_id');

        $this->assertSame(0, SortieStock::count());
    }

    public function test_la_destination_est_revérifiee_a_la_validation_et_a_la_remise(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        Categorie::where('nom', 'Pneus')->update(['sorties_autorisees' => 'interne']);
        $this->valider($sortie)->assertSessionHasErrors('lignes');
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);

        Categorie::where('nom', 'Pneus')->update(['sorties_autorisees' => 'vehicule']);
        $this->valider($sortie)->assertSessionHasNoErrors();
        Categorie::where('nom', 'Pneus')->update(['sorties_autorisees' => 'aucune']);
        $this->remettre($sortie)->assertSessionHasErrors('lignes');
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
        $this->assertSame(10, (int) $this->stock($this->pneu)->qte_stock);
    }

    public function test_vers_un_vehicule_une_variante_non_valorisee_est_refusee(): void
    {
        $pneuNonValorise = $this->produit('Pneu 175', Categorie::where('nom', 'Pneus')->first(), 4, null);

        $this->demander(produit: $pneuNonValorise, quantite: 1)->assertSessionHasErrors('lignes.0.variante_id');
    }

    public function test_un_vehicule_sans_proprietaire_est_refuse(): void
    {
        $vehicule = $this->vehicule(avecProprietaire: false);

        $this->demander(surcharges: ['vehicule_id' => $vehicule->id])->assertSessionHasErrors('vehicule_id');
    }

    public function test_une_demande_se_modifie_tant_qu_elle_n_est_pas_validee(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $this->actingAs($this->magasinier)->put(route('stock.sorties.update', $sortie), $this->saisie(quantite: 5))->assertSessionHasNoErrors();
        $sortie->refresh();
        $this->assertSame(5, (int) $sortie->lignes()->value('quantite'));
        $this->assertSame($this->magasinier->id, $sortie->contenu_modifie_par);

        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->actingAs($this->magasinier)->put(route('stock.sorties.update', $sortie), $this->saisie(quantite: 1))->assertSessionHasErrors('sortie');
        $this->assertSame(5, (int) $sortie->lignes()->value('quantite'));
    }

    // ── Validation (P-DEF V1) ─────────────────────────────────────────────────

    public function test_seul_le_super_administrateur_valide(): void
    {
        $chef = $this->utilisateur('magasinier', $this->site);
        $chef->givePermissionTo('sorties-stock.valider');
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        // Permission sans règle de validation pour son rôle : refus explicite.
        $this->valider($sortie, $chef)->assertSessionHasErrors('validation');
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);

        // Sans la permission : 403.
        $this->valider($sortie, $this->magasinier)->assertForbidden();

        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
    }

    public function test_le_demandeur_qui_a_la_permission_valide_sa_propre_demande_et_chaque_etape_est_tracee(): void
    {
        $this->demander($this->superAdmin)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->actingAs($this->superAdmin)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sortie.actions.valider', true)
                ->where('sortie.actions.motif_non_validable', null));

        Carbon::setTestNow('2026-12-18 14:35:00');
        $this->valider($sortie)->assertSessionHasNoErrors();

        $sortie->refresh();
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->statut);
        $this->assertSame($this->superAdmin->id, $sortie->created_by);
        $this->assertSame($this->superAdmin->id, $sortie->validee_par);
        $this->assertTrue($sortie->regle_validation_snapshot['sa_propre_demande']);
        $this->actingAs($this->superAdmin)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sortie.journal.0.etape', 'Demandée')
                ->where('sortie.journal.0.le', '18/12/2026 à 10:00')
                ->where('sortie.journal.1.etape', 'Validée')
                ->where('sortie.journal.1.le', '18/12/2026 à 14:35')
                ->where('sortie.journal.1.par', trim($this->superAdmin->prenom.' '.$this->superAdmin->nom)));
    }

    public function test_le_dernier_modificateur_qui_a_la_permission_valide_aussi(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->actingAs($this->superAdmin)->put(route('stock.sorties.update', $sortie), $this->saisie(quantite: 2))->assertSessionHasNoErrors();

        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->assertSame($this->magasinier->id, $sortie->fresh()->created_by);
        $this->assertSame($this->superAdmin->id, $sortie->fresh()->contenu_modifie_par);
    }

    public function test_sans_la_permission_le_demandeur_ne_valide_jamais_sa_demande(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $this->valider($sortie, $this->magasinier)->assertForbidden();
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);
    }

    public function test_une_permission_retiree_au_role_bloque_aussitot_la_validation(): void
    {
        $this->demander($this->superAdmin)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        Role::findByName('super_admin')->revokePermissionTo('sorties-stock.valider');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->superAdmin->fresh())->patch(route('stock.sorties.valider', $sortie));
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);
        $this->assertNull($sortie->fresh()->validee_par);
    }

    public function test_la_permission_ne_contourne_jamais_le_controle_du_stock(): void
    {
        $this->demander($this->superAdmin, quantite: 8)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->stock($this->pneu)->update(['qte_stock' => 5]);

        $this->valider($sortie)->assertSessionHasErrors(['stock' => 'Stock insuffisant pour réserver : 8 demandés, 5 disponibles.']);
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);
    }

    public function test_la_demande_refuse_un_stock_insuffisant_au_site_de_sortie(): void
    {
        $this->demander(quantite: 11)->assertSessionHasErrors(['lignes.0.quantite' => 'Stock insuffisant à Kaloum : 10 disponibles, 11 demandés.']);
        $this->demander(surcharges: ['site_id' => $this->autreSite->id], user: $this->superAdmin, quantite: 1)
            ->assertSessionHasErrors(['lignes.0.quantite' => 'Stock insuffisant à Matoto : 0 disponible, 1 demandé.']);
        $this->assertSame(0, SortieStock::count());

        $this->demander(quantite: 10)->assertSessionHasNoErrors();
    }

    public function test_le_disponible_est_controle_variante_par_variante(): void
    {
        $variante = ProduitVariante::create([
            'organization_id' => $this->org->id,
            'produit_id' => $this->pneu->id,
            'sku' => 'PNEU-195-R16',
            'combo_hash' => 'pneu-195-r16',
        ]);
        VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $variante->id, 'site_id' => $this->autreSite->id, 'qte_stock' => 4]);
        ValorisationStockService::ouvrir($variante, '500', 'Inventaire initial', 'Inventaire du 01/12', 4, $this->superAdmin);
        $ligne = ['variante_id' => $variante->id, 'quantite' => 1, 'numero_serie' => null, 'repere' => null];

        $this->actingAs($this->superAdmin)->post(route('stock.sorties.store'), $this->saisie(['lignes' => [$ligne]]))
            ->assertSessionHasErrors(['lignes.0.quantite' => 'Stock insuffisant à Kaloum : 0 disponible, 1 demandé.']);
        $this->actingAs($this->superAdmin)->post(route('stock.sorties.store'), $this->saisie(['site_id' => $this->autreSite->id, 'lignes' => [$ligne]]))
            ->assertSessionHasNoErrors();
    }

    public function test_la_modification_refuse_un_stock_insuffisant(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $this->actingAs($this->magasinier)->put(route('stock.sorties.update', $sortie), $this->saisie(quantite: 12))
            ->assertSessionHasErrors(['lignes.0.quantite' => 'Stock insuffisant à Kaloum : 10 disponibles, 12 demandés.']);
        $this->assertSame(3, (int) $sortie->lignes()->value('quantite'));
    }

    public function test_la_validation_refuse_un_stock_devenu_insuffisant(): void
    {
        $this->demander(quantite: 8)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->stock($this->pneu)->update(['qte_stock' => 5]);

        $this->valider($sortie)->assertSessionHasErrors(['stock' => 'Stock insuffisant pour réserver : 8 demandés, 5 disponibles.']);
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
    }

    public function test_les_quantites_reservees_ne_sont_plus_disponibles(): void
    {
        $this->demander(quantite: 8)->assertSessionHasNoErrors();
        $this->valider($this->derniereSortie())->assertSessionHasNoErrors();

        $this->demander(quantite: 3)->assertSessionHasErrors(['lignes.0.quantite' => 'Stock insuffisant à Kaloum : 2 disponibles, 3 demandés.']);
        $this->demander(quantite: 2)->assertSessionHasNoErrors();
        $this->assertSame(8, (int) $this->stock($this->pneu)->qte_reservee);
    }

    public function test_deux_demandes_sur_le_meme_stock_seule_la_premiere_validee_le_reserve(): void
    {
        $this->demander(quantite: 8)->assertSessionHasNoErrors();
        $premiere = $this->derniereSortie();
        $this->demander(quantite: 8)->assertSessionHasNoErrors();
        $seconde = $this->derniereSortie();
        $this->assertNotSame($premiere->id, $seconde->id);

        $this->valider($premiere)->assertSessionHasNoErrors();
        $this->valider($seconde)->assertSessionHasErrors(['stock' => 'Stock insuffisant pour réserver : 8 demandés, 2 disponibles.']);
        $this->assertSame(StatutSortieStock::DEMANDEE, $seconde->fresh()->statut);
        $this->assertSame(8, (int) $this->stock($this->pneu)->qte_reservee);
    }

    // ── Remise revérifiée ─────────────────────────────────────────────────────

    public function test_la_remise_revient_a_demandee_si_le_plafond_est_depasse_puis_revalidation(): void
    {
        Role::firstOrCreate(['name' => 'chef_atelier', 'guard_name' => 'web'])->givePermissionTo(['sorties-stock.read', 'sorties-stock.valider']);
        $chef = $this->utilisateur('chef_atelier', $this->site);
        RegleValidationRole::create([
            'organization_id' => $this->org->id,
            'domaine' => RegleValidationRole::DOMAINE_SORTIES_STOCK,
            'role_name' => 'chef_atelier',
            'plafond' => 2500,
            'plafond_illimite' => false,
            'perimetre' => 'toutes_agences',
            'peut_valider_ses_propres_sorties' => false,
        ]);

        $this->demander(quantite: 2)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, $chef)->assertSessionHasNoErrors();
        $this->assertSame(2500.0, (float) $sortie->fresh()->regle_validation_snapshot['plafond']);

        // Le coût moyen monte entre la validation et la remise : 2 × 1 500 = 3 000 > 2 500.
        VarianteValorisation::where('produit_variante_id', $this->varianteId($this->pneu))->update(['cump' => 1500]);
        $this->remettre($sortie)->assertSessionHasErrors('remise');

        $sortie->refresh();
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->statut);
        $this->assertNull($sortie->validee_par);
        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sortie.historique.0.action', 'Retour à « Demandée »')
                ->where('sortie.historique.0.statut_avant', 'Validée')
                ->where('sortie.historique.0.statut_apres', 'Demandée')
                ->where('sortie.historique.0.detail', 'Valeur du jour '.DocumentPdf::montant(3000).' au-delà du plafond '.DocumentPdf::montant(2500).' : validation à refaire'));
        $this->assertSame(10, (int) $this->stock($this->pneu)->qte_stock);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(0, MouvementStock::where('source_type', SortieStockLigne::class)->count());

        // Nouvelle validation (sans limite) : la réservation libérée est réactivée.
        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->assertSame(2, (int) $this->stock($this->pneu)->qte_reservee);
        $this->remettre($sortie)->assertSessionHasNoErrors();
        $this->assertSame('3000.00', (string) $sortie->fresh()->montant);
        $this->assertSame(8, (int) $this->stock($this->pneu)->qte_stock);
    }

    public function test_la_remise_exige_une_sortie_validee_et_une_date_passee(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->remettre($sortie)->assertSessionHasErrors('remise');

        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->remettre($sortie, date: '2026-12-19')->assertSessionHasErrors('date_remise');
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
    }

    // ── Annulation et retours ─────────────────────────────────────────────────

    public function test_l_annulation_libere_les_reservations(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();

        $this->actingAs($this->magasinier)->patch(route('stock.sorties.annuler', $sortie), ['motif' => ''])->assertSessionHasErrors('motif');
        $this->actingAs($this->magasinier)->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'Pièce trouvée ailleurs'])->assertSessionHasNoErrors();

        $sortie->refresh();
        $this->assertSame(StatutSortieStock::ANNULEE, $sortie->statut);
        $this->assertSame('Pièce trouvée ailleurs', $sortie->motif_annulation);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(10, (int) $this->stock($this->pneu)->qte_stock);
    }

    public function test_une_sortie_remise_ne_s_annule_pas(): void
    {
        $sortie = $this->sortieRemise();

        $this->actingAs($this->magasinier)->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'Erreur'])->assertSessionHasErrors('annulation');
        $this->assertSame(StatutSortieStock::REMISE, $sortie->fresh()->statut);
    }

    public function test_la_purge_des_transactions_efface_les_bons_de_sortie_et_libere_leurs_reservations(): void
    {
        $remise = $this->sortieRemise();
        $this->actingAs($this->magasinier)->post(route('stock.sorties.retours.store', $remise), [
            'ligne_id' => $remise->lignes->first()->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
        ])->assertSessionHasNoErrors();
        $this->demander(quantite: 2)->assertSessionHasNoErrors();
        $validee = $this->derniereSortie();
        $this->valider($validee)->assertSessionHasNoErrors();
        $this->assertSame(2, (int) $this->stock($this->pneu)->qte_reservee);

        $this->artisan('transactions:purge', ['--organization' => $this->org->id, '--force' => true])->assertSuccessful();

        $this->assertSame(0, SortieStock::count());
        $this->assertSame(0, SortieStockLigne::count());
        $this->assertSame(0, SortieStockRetour::count());
        $this->assertSame(0, MouvementStock::whereIn('source_type', [SortieStockLigne::class, SortieStockRetour::class])->count());
        $this->assertSame(0, StockReservation::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
    }

    public function test_un_retour_reintegre_le_stock_a_la_valeur_de_la_sortie(): void
    {
        $sortie = $this->sortieRemise(3);
        $ligne = $sortie->lignes()->first();
        VarianteValorisation::where('produit_variante_id', $this->varianteId($this->pneu))->update(['cump' => 1800]);

        $this->actingAs($this->magasinier)->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $ligne->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
        ])->assertSessionHasNoErrors();

        $retour = SortieStockRetour::firstOrFail();
        $this->assertEqualsWithDelta(1000, (float) $retour->valeur_unitaire, 0.0001);
        $this->assertSame('1000.00', (string) $retour->montant);
        $this->assertSame(1, (int) $ligne->fresh()->qte_retournee);
        $this->assertSame(8, (int) $this->stock($this->pneu)->qte_stock);
        $mouvement = MouvementStock::findOrFail($retour->mouvement_stock_id);
        $this->assertSame('entree', $mouvement->type);
        $this->assertSame(SortieStockRetour::class, $mouvement->source_type);

        // Au plus la quantité encore retournable, jamais avant la remise.
        $this->actingAs($this->magasinier)->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $ligne->id, 'quantite' => 3, 'date' => '2026-12-18', 'motif' => 'Trop',
        ])->assertSessionHasErrors('quantite');
        $this->actingAs($this->magasinier)->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $ligne->id, 'quantite' => 1, 'date' => '2026-12-17', 'motif' => 'Avant',
        ])->assertSessionHasErrors('date');
        $this->assertSame(1, SortieStockRetour::count());
    }

    public function test_les_mouvements_portent_leur_motif_et_le_numero_du_bon(): void
    {
        $sortie = $this->sortieRemise(2);
        $ligne = $sortie->lignes()->first();
        $this->actingAs($this->magasinier)->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $ligne->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Non montée',
        ])->assertSessionHasNoErrors();

        $annotes = MouvementStockMotifService::annoter(MouvementStock::whereIn('source_type', [SortieStockLigne::class, SortieStockRetour::class])->get())
            ->keyBy('source_type');

        $this->assertSame(MouvementStockMotifService::KEY_SORTIE_STOCK, $annotes[SortieStockLigne::class]->motif_type);
        $this->assertSame(MouvementStockMotifService::KEY_RETOUR_SORTIE_STOCK, $annotes[SortieStockRetour::class]->motif_type);
        $this->assertSame('Sortie de stock — '.$sortie->numero, $annotes[SortieStockLigne::class]->motif_label);
        $this->assertSame('Retour de sortie — '.$sortie->numero, $annotes[SortieStockRetour::class]->motif_label);
    }

    public function test_l_apercu_du_catalogue_compte_les_sorties_en_cours_qui_seraient_refusees(): void
    {
        $this->demander(quantite: 1)->assertSessionHasNoErrors();
        $this->demander(quantite: 2)->assertSessionHasNoErrors();
        $validee = $this->derniereSortie();
        $this->valider($validee)->assertSessionHasNoErrors();
        $this->demander(quantite: 1)->assertSessionHasNoErrors();
        $annulee = $this->derniereSortie();
        $this->actingAs($this->magasinier)->patch(route('stock.sorties.annuler', $annulee), ['motif' => 'Doublon'])->assertSessionHasNoErrors();
        $this->sortieRemise(1);

        $pneus = Categorie::where('nom', 'Pneus')->firstOrFail();

        // Demandée + validée ; ni l'annulée ni la remise.
        $this->assertSame(2, ApercuDestinationsSortieService::pourCategorie($pneus, 'interne', null)['sorties_en_cours']);
        $this->assertSame(0, ApercuDestinationsSortieService::pourCategorie($pneus, 'les_deux', null)['sorties_en_cours']);
        $this->assertSame(2, ApercuDestinationsSortieService::pourProduit($this->pneu, null)['sorties_en_cours']);
        $this->assertSame(0, ApercuDestinationsSortieService::pourProduit($this->pneu, $pneus->id)['sorties_en_cours']);
    }

    // ── Écrans, PDF, périmètre et isolation ───────────────────────────────────

    public function test_liste_fiche_et_bon_pdf(): void
    {
        $sortie = $this->sortieRemise();

        $this->actingAs($this->magasinier)->get(route('stock.sorties.index', ['periode' => 'ce_mois', 'statut' => 'remise']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Stock/Sorties/Index')
                ->where('circuit_actif', true)
                ->where('sorties.total', 1)
                ->where('sorties.data.0.numero', $sortie->numero)
                ->where('sorties.data.0.montant', 3000)
                ->where('sorties.data.0.demandeur', $this->magasinier->name));

        $this->actingAs($this->magasinier)->get(route('stock.sorties.index', ['periode' => 'mois_precedent']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sorties.total', 0));

        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Stock/Sorties/Show')
                ->where('sortie.imputation_label', 'Retenue sur le propriétaire')
                ->where('sortie.actions.retour', true)
                ->where('sortie.actions.annuler', false));

        $pdf = $this->actingAs($this->magasinier)->get(route('stock.sorties.pdf', $sortie));
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
    }

    public function test_la_liste_detaille_produits_beneficiaire_demandeur_valideur_et_heures(): void
    {
        $this->vehicule->update(['nom_vehicule' => 'Abarry', 'immatriculation' => 'AA1176']);
        $fournitures = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Fournitures', 'sorties_autorisees' => 'interne']);
        $ramette = $this->produit('Ramette A4', $fournitures, 5, null);
        $cric = $this->produit('Cric', Categorie::where('nom', 'Pneus')->first(), 4, 2000);

        $this->demander(surcharges: ['lignes' => [
            ['variante_id' => $this->varianteId($this->pneu), 'quantite' => 2, 'numero_serie' => null, 'repere' => null],
            ['variante_id' => $this->varianteId($cric), 'quantite' => 1, 'numero_serie' => null, 'repere' => null],
        ]])->assertSessionHasNoErrors();
        $versVehicule = $this->derniereSortie();
        Carbon::setTestNow('2026-12-18 11:20:00');
        $this->demander(surcharges: ['destination' => 'interne', 'vehicule_id' => null, 'site_beneficiaire_id' => $this->autreSite->id], produit: $ramette, quantite: 2)
            ->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-18 15:05:00');
        $this->valider($versVehicule)->assertSessionHasNoErrors();

        $this->actingAs($this->magasinier)->get(route('stock.sorties.index'))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sorties.data.0.beneficiaire', 'Matoto')
                ->where('sorties.data.0.demandee_le', '18/12/2026 à 11:20')
                ->where('sorties.data.0.validateur', null)
                ->where('sorties.data.0.validee_le', null)
                ->where('sorties.data.0.produits', [['libelle' => 'Ramette A4', 'quantite' => 2]])
                ->where('sorties.data.1.beneficiaire', 'Abarry — AA1176')
                ->where('sorties.data.1.demandee_le', '18/12/2026 à 10:00')
                ->where('sorties.data.1.demandeur', $this->magasinier->name)
                ->where('sorties.data.1.validateur', $this->superAdmin->name)
                ->where('sorties.data.1.validee_le', '18/12/2026 à 15:05')
                ->where('sorties.data.1.produits', [['libelle' => 'Pneu 185', 'quantite' => 2], ['libelle' => 'Cric', 'quantite' => 1]]));

        $this->actingAs($this->magasinier)->get(route('stock.sorties.index', ['recherche' => 'Abarry']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sorties.total', 1));
        $this->actingAs($this->magasinier)->get(route('stock.sorties.index', ['recherche' => 'Ramette']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sorties.total', 1));
    }

    // ── Historique de la fiche ──────────────────────────────────────────────────

    public function test_l_historique_retrace_chaque_etape_avec_son_auteur_son_heure_et_l_avant_apres(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        Carbon::setTestNow('2026-12-18 10:30:00');
        $this->actingAs($this->magasinier)->put(route('stock.sorties.update', $sortie), $this->saisie(['observations' => 'Deux roues'], quantite: 5))
            ->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-18 11:00:00');
        $this->valider($sortie)->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-18 14:00:00');
        $this->remettre($sortie)->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-18 15:00:00');
        $this->actingAs($this->magasinier)->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $sortie->lignes()->first()->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
        ])->assertSessionHasNoErrors();

        $this->demander(quantite: 1)->assertSessionHasNoErrors();
        $autre = $this->derniereSortie();
        $this->actingAs($this->magasinier)->patch(route('stock.sorties.annuler', $autre), ['motif' => 'Erreur de saisie'])->assertSessionHasNoErrors();

        $libelle = $this->vehicule->nom_vehicule.' — '.$this->vehicule->immatriculation;
        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('sortie.historique', 5)
                ->where('sortie.historique.0.action', 'Retour de pièces')
                ->where('sortie.historique.0.detail', '1 × Pneu 185 — motif : Pièce non montée')
                ->where('sortie.historique.0.le', '18/12/2026 à 15:00')
                ->where('sortie.historique.1.action', 'Remise des pièces')
                ->where('sortie.historique.1.statut_avant', 'Validée')
                ->where('sortie.historique.1.statut_apres', 'Remise')
                ->where('sortie.historique.2.action', 'Validation')
                ->where('sortie.historique.2.par', $this->superAdmin->name)
                ->where('sortie.historique.2.le', '18/12/2026 à 11:00')
                ->where('sortie.historique.2.statut_avant', 'Demandée')
                ->where('sortie.historique.2.statut_apres', 'Validée')
                ->where('sortie.historique.3.action', 'Modification')
                ->where('sortie.historique.3.par', $this->magasinier->name)
                ->where('sortie.historique.3.detail', 'Observations : Crevaison sur la route de Kindia → Deux roues ; Pièces : Pneu 185 × 3 → Pneu 185 × 5')
                ->where('sortie.historique.4.action', 'Création')
                ->where('sortie.historique.4.le', '18/12/2026 à 10:00')
                ->where('sortie.historique.4.detail', "Demande créée : Pneu 185 × 3 — Kaloum → {$libelle}"));

        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $autre))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('sortie.historique', 2)
                ->where('sortie.historique.0.action', 'Annulation')
                ->where('sortie.historique.0.detail', 'Motif : Erreur de saisie')
                ->where('sortie.historique.0.statut_avant', 'Demandée')
                ->where('sortie.historique.0.statut_apres', 'Annulée'));
    }

    public function test_une_nouvelle_modification_s_ajoute_sans_effacer_les_precedentes(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->actingAs($this->magasinier)->put(route('stock.sorties.update', $sortie), $this->saisie(quantite: 4))->assertSessionHasNoErrors();
        $premiere = AuditLog::where('auditable_id', $sortie->id)->where('meta->action', 'modification')->sole();
        $this->actingAs($this->magasinier)->put(route('stock.sorties.update', $sortie), $this->saisie(quantite: 2))->assertSessionHasNoErrors();

        $this->assertSame(['statut' => 'demandee', 'contenu' => ['pieces' => 'Pneu 185 × 3']], $premiere->fresh()->old_values);
        $this->assertSame(2, AuditLog::where('auditable_id', $sortie->id)->where('meta->action', 'modification')->count());
        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sortie.historique.0.detail', 'Pièces : Pneu 185 × 4 → Pneu 185 × 2')
                ->where('sortie.historique.1.detail', 'Pièces : Pneu 185 × 3 → Pneu 185 × 4'));
    }

    public function test_une_remise_refusee_faute_de_valeur_connue_est_historisee_sans_montant_invente(): void
    {
        Role::firstOrCreate(['name' => 'chef_atelier', 'guard_name' => 'web'])->givePermissionTo(['sorties-stock.read', 'sorties-stock.valider']);
        $chef = $this->utilisateur('chef_atelier', $this->site);
        RegleValidationRole::create([
            'organization_id' => $this->org->id, 'domaine' => RegleValidationRole::DOMAINE_SORTIES_STOCK, 'role_name' => 'chef_atelier',
            'plafond' => 5000, 'plafond_illimite' => false, 'perimetre' => 'toutes_agences', 'peut_valider_ses_propres_sorties' => false,
        ]);
        // Vers un véhicule, un produit sans valeur est refusé avant : seul l'usage interne arrive ici.
        $fournitures = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Fournitures', 'sorties_autorisees' => 'interne']);
        $ramette = $this->produit('Ramette', $fournitures, 5, 1000);
        $this->demander(surcharges: ['destination' => 'interne', 'vehicule_id' => null, 'site_beneficiaire_id' => $this->autreSite->id], produit: $ramette, quantite: 2)
            ->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, $chef)->assertSessionHasNoErrors();

        VarianteValorisation::where('produit_variante_id', $this->varianteId($ramette))->delete();
        $this->remettre($sortie)->assertSessionHasErrors('remise');

        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);
        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sortie.historique.0.action', 'Retour à « Demandée »')
                ->where('sortie.historique.0.detail', 'Une partie des produits n’a plus de valeur connue : validation à refaire'));
    }

    public function test_les_entrees_anciennes_restent_lisibles_sans_detail_ni_statut_invente(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        AuditLog::where('auditable_id', $sortie->id)->delete();
        $audit = app(AuditLogService::class);
        // Format du journal avant le 20/12/2026 : ni contenu, ni statut avant.
        $audit->record($sortie, AuditEvent::CREATED, $this->magasinier, null, ['statut' => 'demandee'], ['action' => 'demande']);
        $audit->record($sortie, AuditEvent::UPDATED, $this->magasinier, null, ['statut' => 'demandee'], ['action' => 'modification']);
        $audit->record($sortie, AuditEvent::CANCELLED, $this->magasinier, null, ['statut' => 'annulee', 'motif' => 'Doublon'], ['action' => 'annulation']);
        $audit->record($sortie, AuditEvent::STATUS_CHANGED, $this->magasinier, null, ['statut' => 'demandee'], ['action' => 'retour_a_demandee']);

        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('sortie.historique', 4)
                ->where('sortie.historique', fn ($lignes) => collect($lignes)->pluck('detail', 'action')->all() === [
                    'Retour à « Demandée »' => 'Validation à refaire',
                    'Annulation' => 'Motif : Doublon',
                    'Modification' => 'Demande modifiée',
                    'Création' => 'Demande créée',
                ] && collect($lignes)->firstWhere('action', 'Annulation')['statut_avant'] === null
                    && collect($lignes)->firstWhere('action', 'Création')['statut_avant'] === null
                    && collect($lignes)->firstWhere('action', 'Modification')['statut_avant'] === 'Demandée'));
    }

    // ── Paramètres → Sorties de stock ───────────────────────────────────────────

    private function responsable(): User
    {
        Permission::firstOrCreate(['name' => 'parametres.update', 'guard_name' => 'web']);
        Role::findByName('super_admin')->givePermissionTo('parametres.update');
        Role::firstOrCreate(['name' => 'responsable_agence', 'guard_name' => 'web'])
            ->givePermissionTo(['sorties-stock.read', 'sorties-stock.create', 'sorties-stock.update', 'sorties-stock.valider']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->utilisateur('responsable_agence', $this->site);
    }

    /** @param list<array<string, mixed>> $regles */
    private function regler(array $regles): TestResponse
    {
        return $this->actingAs($this->superAdmin->fresh())->put(route('settings.sorties-stock.validation'), ['regles' => $regles]);
    }

    private function regle(string $role, array $surcharges = []): array
    {
        return array_merge(['role_name' => $role, 'valide' => true, 'perimetre' => 'son_agence', 'sites' => [], 'sans_limite' => false, 'plafond' => 5000], $surcharges);
    }

    public function test_l_ecran_de_reglage_liste_les_roles_avec_leur_permission_et_leur_regle(): void
    {
        $this->responsable();
        $this->withoutVite();

        $this->actingAs($this->superAdmin->fresh())->get(route('settings.sorties-stock'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('settings/SortiesStockParametrage')
                ->where('regles', fn ($regles) => collect($regles)->firstWhere('role_name', 'responsable_agence') == [
                    'role_name' => 'responsable_agence', 'role_label' => 'responsable_agence', 'a_permission' => true,
                    'valide' => false, 'perimetre' => 'son_agence', 'sites' => [], 'sans_limite' => false, 'plafond' => null,
                ] && collect($regles)->firstWhere('role_name', 'super_admin')['sans_limite'] === true)
                ->has('sites', 2));

        $this->actingAs($this->magasinier)->get(route('settings.sorties-stock'))->assertForbidden();
        $this->actingAs($this->magasinier)->put(route('settings.sorties-stock.validation'), ['regles' => []])->assertForbidden();
    }

    public function test_le_responsable_regle_valide_sa_propre_demande_dans_son_agence_et_sous_son_plafond(): void
    {
        $responsable = $this->responsable();
        $this->regler([$this->regle('responsable_agence')])->assertSessionHasNoErrors();

        $this->demander($responsable)->assertSessionHasNoErrors();
        $sienne = $this->derniereSortie();
        $this->valider($sienne, $responsable)->assertSessionHasNoErrors();
        $snapshot = $sienne->fresh()->regle_validation_snapshot;
        $this->assertSame('responsable_agence', $snapshot['role']);
        $this->assertSame(5000.0, (float) $snapshot['plafond']);
        $this->assertTrue($snapshot['sa_propre_demande']);

        $this->demander(quantite: 6)->assertSessionHasNoErrors();
        $tropChere = $this->derniereSortie();
        $this->valider($tropChere, $responsable)->assertSessionHasErrors('validation');

        VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $this->varianteId($this->pneu), 'site_id' => $this->autreSite->id, 'qte_stock' => 4]);
        $this->demander($this->superAdmin, ['site_id' => $this->autreSite->id], quantite: 1)->assertSessionHasNoErrors();
        $ailleurs = $this->derniereSortie();
        $this->valider($ailleurs, $responsable);

        $this->assertSame(StatutSortieStock::DEMANDEE, $tropChere->fresh()->statut);
        $this->assertSame(StatutSortieStock::DEMANDEE, $ailleurs->fresh()->statut);
    }

    public function test_toutes_les_agences_n_est_jamais_donne_par_defaut_et_ne_vient_que_d_un_choix_explicite(): void
    {
        $responsable = $this->responsable();
        $this->assertSame(['super_admin'], RegleValidationRole::where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)
            ->where('perimetre', 'toutes_agences')->pluck('role_name')->all());

        VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $this->varianteId($this->pneu), 'site_id' => $this->autreSite->id, 'qte_stock' => 4]);
        $this->demander($this->superAdmin, ['site_id' => $this->autreSite->id], quantite: 1)->assertSessionHasNoErrors();
        $ailleurs = $this->derniereSortie();

        $this->regler([$this->regle('responsable_agence', ['sans_limite' => true])])->assertSessionHasNoErrors();
        $this->valider($ailleurs, $responsable)->assertSessionHasErrors('validation');

        $this->regler([$this->regle('responsable_agence', ['sans_limite' => true, 'perimetre' => 'toutes_agences'])])->assertSessionHasNoErrors();
        $this->valider($ailleurs, $responsable)->assertSessionHasNoErrors();
        $this->assertSame(StatutSortieStock::VALIDEE, $ailleurs->fresh()->statut);
    }

    public function test_une_regle_sans_la_permission_ne_donne_aucun_droit_de_valider(): void
    {
        $this->responsable();
        $this->regler([$this->regle('magasinier', ['sans_limite' => true, 'perimetre' => 'toutes_agences'])])->assertSessionHasNoErrors();

        $this->demander()->assertSessionHasNoErrors();
        $this->valider($this->derniereSortie(), $this->magasinier)->assertForbidden();
    }

    public function test_le_reglage_refuse_une_selection_d_agences_vide_et_decocher_retire_la_regle(): void
    {
        $this->responsable();
        $this->regler([$this->regle('responsable_agence', ['perimetre' => 'agences_selectionnees'])])
            ->assertSessionHasErrors(['regles.0.sites' => 'Choisissez au moins une agence.']);
        $this->regler([$this->regle('inconnu')])->assertSessionHasErrors('regles.0.role_name');

        $this->regler([$this->regle('responsable_agence', ['perimetre' => 'agences_selectionnees', 'sites' => [$this->autreSite->id]])])->assertSessionHasNoErrors();
        $regle = RegleValidationRole::where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->where('role_name', 'responsable_agence')->sole();
        $this->assertSame([$this->autreSite->id], $regle->sites);

        $this->regler([$this->regle('responsable_agence', ['valide' => false])])->assertSessionHasNoErrors();
        $this->assertFalse(RegleValidationRole::where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->where('role_name', 'responsable_agence')->exists());
        $this->assertTrue(RegleValidationRole::where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->where('role_name', 'super_admin')->exists());
    }

    public function test_le_formulaire_ne_propose_que_les_produits_sortables(): void
    {
        $this->produit('Eau 1,5 L', null, 10, null);

        $this->actingAs($this->magasinier)->get(route('stock.sorties.create'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Stock/Sorties/Form')
                ->has('options.variantes', 1)
                ->where('options.variantes.0.label', 'Pneu 185')
                ->where('options.variantes.0.vehicule', true)
                ->where('options.variantes.0.interne', false)
                ->where('options.disponibles.'.$this->varianteId($this->pneu).'.'.$this->site->id, 10));
    }

    public function test_le_formulaire_nomme_le_vehicule_pour_le_retrouver_par_son_nom(): void
    {
        $this->vehicule->update(['immatriculation' => 'AI3462', 'nom_vehicule' => 'Abarry']);

        $this->actingAs($this->magasinier)->get(route('stock.sorties.create'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Stock/Sorties/Form')
                ->where('options.vehicules.0.label', 'Abarry — AI3462'));
    }

    public function test_perimetre_d_agence_pour_remettre_et_consulter(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();

        $ailleurs = $this->utilisateur('magasinier', $this->autreSite);
        $this->remettre($sortie, $ailleurs)->assertForbidden();
        $this->actingAs($ailleurs)->get(route('stock.sorties.show', $sortie))->assertForbidden();
        $this->actingAs($ailleurs)->get(route('stock.sorties.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sorties.total', 0));

        // Demander sur un site où l'on n'est pas rattaché : refusé.
        $this->demander($ailleurs)->assertSessionHasErrors('site_id');
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
    }

    public function test_isolation_entre_organisations(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $autreOrg = Organization::factory()->create();
        $site = Site::factory()->for($autreOrg)->create();
        $intrus = $this->utilisateur('super_admin', $site, $autreOrg);

        $this->actingAs($intrus)->get(route('stock.sorties.show', $sortie))->assertNotFound();
        $this->actingAs($intrus)->patch(route('stock.sorties.valider', $sortie))->assertNotFound();
        $this->actingAs($intrus)->patch(route('stock.sorties.remettre', $sortie), ['date_remise' => '2026-12-18'])->assertNotFound();
        $this->actingAs($intrus)->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'x'])->assertNotFound();
        $this->actingAs($intrus)->get(route('stock.sorties.pdf', $sortie))->assertNotFound();
        $this->actingAs($intrus)->get(route('stock.sorties.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sorties.total', 0));

        // Les références d'une autre organisation sont refusées à la saisie.
        $this->actingAs($intrus)->post(route('stock.sorties.store'), $this->saisie(['site_id' => $site->id]))->assertSessionHasErrors();
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);
    }

    public function test_activation_du_circuit_par_permission(): void
    {
        $org = Organization::factory()->create();
        $site = Site::factory()->for($org)->create();
        $magasinier = $this->utilisateur('magasinier', $site, $org);
        $admin = $this->utilisateur('super_admin', $site, $org);

        $this->actingAs($magasinier)->post(route('stock.sorties.activer'))->assertForbidden();
        $this->assertFalse(ActivationSortiesStockService::estActive($org->id));

        $this->actingAs($admin)->post(route('stock.sorties.activer'))->assertSessionHasNoErrors();
        $this->assertTrue(ActivationSortiesStockService::estActive($org->id));
        $this->assertSame($admin->id, $org->fresh()->sorties_stock_activees_par);
    }

    // ── Onglet « Pièces » de la fiche véhicule (STK-068) ─────────────────────

    private function lecteurDeFlotte(Site $site, bool $avecSorties = true): User
    {
        $nomRole = $avecSorties ? 'gestionnaire_flotte' : 'lecteur_vehicules';
        Role::firstOrCreate(['name' => $nomRole, 'guard_name' => 'web'])
            ->syncPermissions(array_filter(['vehicules.read', $avecSorties ? 'sorties-stock.read' : null]));

        return $this->utilisateur($nomRole, $site);
    }

    public function test_onglet_pieces_liste_les_sorties_remises_du_vehicule(): void
    {
        Permission::firstOrCreate(['name' => 'vehicules.read', 'guard_name' => 'web']);
        $sortie = $this->sortieRemise(3);
        $ligne = $sortie->lignes()->first();
        $this->actingAs($this->magasinier)->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $ligne->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
        ])->assertSessionHasNoErrors();
        // Une sortie seulement demandée et une sortie vers un autre véhicule ne sont pas des pièces de ce véhicule.
        $this->demander(quantite: 1)->assertSessionHasNoErrors();
        $autre = $this->vehicule();
        $this->demander(surcharges: ['vehicule_id' => $autre->id], quantite: 1)->assertSessionHasNoErrors();
        $this->valider($this->derniereSortie())->assertSessionHasNoErrors();
        $this->remettre($this->derniereSortie())->assertSessionHasNoErrors();

        $lecteur = $this->lecteurDeFlotte($this->site);
        $this->actingAs($lecteur)->getJson(route('stock.sorties.pieces-vehicule', $this->vehicule))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.numero', $sortie->numero)
            ->assertJsonPath('data.0.date_intervention', '17/12/2026')
            ->assertJsonPath('data.0.produit', 'Pneu 185')
            ->assertJsonPath('data.0.numero_serie', 'SN-1')
            ->assertJsonPath('data.0.repere', 'AV gauche')
            ->assertJsonPath('data.0.quantite', 3)
            ->assertJsonPath('data.0.qte_retournee', 1)
            ->assertJsonPath('data.0.valeur', 3000)
            ->assertJsonPath('data.0.proprietaire_nom', $sortie->proprietaire_nom)
            ->assertJsonPath('periode.cle', 'tout');
        $this->assertNotNull($sortie->proprietaire_nom);

        // Période sur la date d'intervention, par le moteur des périodes ; une période invalide est refusée.
        $this->actingAs($lecteur)->getJson(route('stock.sorties.pieces-vehicule', [$this->vehicule, 'periode' => 'mois_precedent']))
            ->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($lecteur)->getJson(route('stock.sorties.pieces-vehicule', [$this->vehicule, 'date_debut' => '2026-12-17', 'date_fin' => '2026-12-17']))
            ->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($lecteur)->getJson(route('stock.sorties.pieces-vehicule', [$this->vehicule, 'periode' => 'inconnue']))
            ->assertUnprocessable();
    }

    public function test_onglet_pieces_permissions_perimetre_et_isolation(): void
    {
        Permission::firstOrCreate(['name' => 'vehicules.read', 'guard_name' => 'web']);
        $this->sortieRemise(2);
        $url = route('stock.sorties.pieces-vehicule', $this->vehicule);

        // Les deux permissions sont exigées, chacune indépendamment.
        $this->actingAs($this->lecteurDeFlotte($this->site, avecSorties: false))->getJson($url)->assertForbidden();
        $this->actingAs($this->magasinier)->getJson($url)->assertForbidden();

        // Même périmètre que la liste des sorties : une autre agence ne voit rien.
        $this->actingAs($this->lecteurDeFlotte($this->autreSite))->getJson($url)->assertOk()->assertJsonPath('total', 0);

        $autreOrg = Organization::factory()->create();
        $intrus = $this->utilisateur('gestionnaire_flotte', Site::factory()->for($autreOrg)->create(), $autreOrg);
        $this->actingAs($intrus)->getJson($url)->assertForbidden();
    }
}
