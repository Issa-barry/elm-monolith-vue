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
use App\Models\SortieStockOperation;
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
use App\Services\Stock\RetenuesSortiesStockService;
use App\Services\Stock\SortieStockService;
use App\Services\Stock\ValorisationStockService;
use App\Support\Documents\BonSortieStockDocument;
use App\Support\Documents\DocumentPdf;
use App\Support\Paiements\OperationPaiement;
use App\Support\Stock\Sorties\OperationSortieStock;
use App\Support\Stock\Sorties\ReglesValidationSorties;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        return $this->actingAs($user ?? $this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.store'), $this->saisie($surcharges, $produit, $quantite));
    }

    private function cleOperation(): string
    {
        return (string) Str::uuid();
    }

    private function demanderAvecCle(string $cle, array $surcharges = [], int $quantite = 3): TestResponse
    {
        return $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $cle)
            ->post(route('stock.sorties.store'), $this->saisie($surcharges, quantite: $quantite));
    }

    private function retournerAvecCle(SortieStock $sortie, string $cle, int $quantite = 1, string $motif = 'Pièce non montée'): TestResponse
    {
        return $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $cle)
            ->post(route('stock.sorties.retours.store', $sortie), [
                'ligne_id' => $sortie->lignes()->first()->id, 'quantite' => $quantite, 'date' => '2026-12-18', 'motif' => $motif,
            ]);
    }

    private function journalDe(SortieStock $sortie, string $action): int
    {
        return AuditLog::where('auditable_id', $sortie->id)->where('meta->action', $action)->count();
    }

    private function derniereSortie(): SortieStock
    {
        return SortieStock::latest('created_at')->latest('numero')->firstOrFail();
    }

    private function valider(SortieStock $sortie, ?User $user = null, ?string $cle = null): TestResponse
    {
        return $this->actingAs($user ?? $this->superAdmin)->withHeader(OperationPaiement::ENTETE, $cle ?? $this->cleOperation())
            ->patch(route('stock.sorties.valider', $sortie));
    }

    private function remettre(SortieStock $sortie, ?User $user = null, string $date = '2026-12-18', ?string $cle = null): TestResponse
    {
        return $this->actingAs($user ?? $this->magasinier)->withHeader(OperationPaiement::ENTETE, $cle ?? $this->cleOperation())
            ->patch(route('stock.sorties.remettre', $sortie), ['date_remise' => $date]);
    }

    private function annuler(SortieStock $sortie, string $motif = 'Doublon', ?string $cle = null, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->magasinier)->withHeader(OperationPaiement::ENTETE, $cle ?? $this->cleOperation())
            ->patch(route('stock.sorties.annuler', $sortie), ['motif' => $motif]);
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
        $this->actingAs($user)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.store'), $this->saisie(['site_id' => $site->id]))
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

        $this->actingAs($this->superAdmin->fresh())->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.valider', $sortie));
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

        $this->actingAs($this->superAdmin)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.store'), $this->saisie(['lignes' => [$ligne]]))
            ->assertSessionHasErrors(['lignes.0.quantite' => 'Stock insuffisant à Kaloum : 0 disponible, 1 demandé.']);
        $this->actingAs($this->superAdmin)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.store'), $this->saisie(['site_id' => $this->autreSite->id, 'lignes' => [$ligne]]))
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

    public function test_la_remise_ne_peut_pas_etre_datee_d_avant_le_jour_de_la_validation(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-20 09:00:00');

        $this->remettre($sortie, date: '2026-12-17')
            ->assertSessionHasErrors(['date_remise' => 'La date de remise ne peut pas précéder la validation du 18/12/2026.']);
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
        $this->assertSame(0, MouvementStock::where('source_type', SortieStockLigne::class)->count());
        $this->get(route('stock.sorties.show', $sortie))
            ->assertInertia(fn ($page) => $page->where('sortie.date_validation', '2026-12-18'));

        $this->remettre($sortie, date: '2026-12-18')->assertSessionHasNoErrors();
        $this->assertSame('2026-12-18', $sortie->fresh()->date_remise->toDateString());
    }

    // ── Annulation et retours ─────────────────────────────────────────────────

    public function test_l_annulation_libere_les_reservations(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();

        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.annuler', $sortie), ['motif' => ''])->assertSessionHasErrors('motif');
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'Pièce trouvée ailleurs'])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Sortie annulée : les quantités réservées sont libérées.');

        $sortie->refresh();
        $this->assertSame(StatutSortieStock::ANNULEE, $sortie->statut);
        $this->assertSame('Pièce trouvée ailleurs', $sortie->motif_annulation);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(10, (int) $this->stock($this->pneu)->qte_stock);

        // La fiche annulée garde sa valeur estimée, comme le bon PDF ; aucun disponible affiché.
        [$estime] = app(SortieStockService::class)->montantEstime($sortie->lignes);
        $this->assertGreaterThan(0, $estime);
        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))
            ->assertInertia(fn ($page) => $page->where('sortie.montant_estime', fn ($valeur) => (float) $valeur === $estime)
                ->where('sortie.montant_estime_partiel', false)
                ->where('sortie.lignes.0.disponible', null));
    }

    /** Demande non validée : rien n'est réservé, le message n'annonce aucune libération, rejeu compris. */
    public function test_l_annulation_d_une_demande_n_annonce_aucune_reservation_liberee(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $this->annuler($sortie, 'Doublon', 'cle-annulation-demande')->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Sortie annulée.');
        $this->annuler($sortie, 'Doublon', 'cle-annulation-demande')->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Sortie annulée.');
        $this->assertSame(StatutSortieStock::ANNULEE, $sortie->fresh()->statut);
    }

    public function test_une_sortie_remise_ne_s_annule_pas(): void
    {
        $sortie = $this->sortieRemise();

        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'Erreur'])->assertSessionHasErrors('annulation');
        $this->assertSame(StatutSortieStock::REMISE, $sortie->fresh()->statut);
    }

    public function test_la_purge_des_transactions_efface_les_bons_de_sortie_et_libere_leurs_reservations(): void
    {
        $remise = $this->sortieRemise();
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.retours.store', $remise), [
            'ligne_id' => $remise->lignes->first()->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
        ])->assertSessionHasNoErrors();
        $this->demander(quantite: 2)->assertSessionHasNoErrors();
        $validee = $this->derniereSortie();
        $this->valider($validee)->assertSessionHasNoErrors();
        $this->assertSame(2, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(3, SortieStockOperation::count(), 'Validation et remise du premier bon, validation du second.');

        $this->artisan('transactions:purge', ['--organization' => $this->org->id, '--force' => true])->assertSuccessful();

        $this->assertSame(0, SortieStock::count());
        $this->assertSame(0, SortieStockLigne::count());
        $this->assertSame(0, SortieStockRetour::count());
        $this->assertSame(0, SortieStockOperation::count());
        $this->assertSame(0, MouvementStock::whereIn('source_type', [SortieStockLigne::class, SortieStockRetour::class])->count());
        $this->assertSame(0, StockReservation::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
    }

    public function test_un_retour_reintegre_le_stock_a_la_valeur_de_la_sortie(): void
    {
        $sortie = $this->sortieRemise(3);
        $ligne = $sortie->lignes()->first();
        VarianteValorisation::where('produit_variante_id', $this->varianteId($this->pneu))->update(['cump' => 1800]);

        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.retours.store', $sortie), [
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
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $ligne->id, 'quantite' => 3, 'date' => '2026-12-18', 'motif' => 'Trop',
        ])->assertSessionHasErrors('quantite');
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $ligne->id, 'quantite' => 1, 'date' => '2026-12-17', 'motif' => 'Avant',
        ])->assertSessionHasErrors('date');
        $this->assertSame(1, SortieStockRetour::count());
    }

    /**
     * Décision du 31/12/2026 (cahier de recette RT-04) : le statut reste « Remise » après un retour ;
     * une mention « Retour partiel » puis « Retour intégral », calculée sur les quantités
     * retournées, s'affiche dans la liste, sur la fiche et sur le bon PDF. La valeur remise ne
     * change pas ; la fiche donne la valeur retournée à part.
     */
    public function test_la_mention_de_retour_suit_les_quantites_retournees_sans_changer_le_statut(): void
    {
        $sortie = $this->sortieRemise(3);
        $ligne = $sortie->lignes()->first();
        $retourner = fn (int $quantite) => $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())
            ->post(route('stock.sorties.retours.store', $sortie), [
                'ligne_id' => $ligne->id, 'quantite' => $quantite, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
            ])->assertSessionHasNoErrors();
        $ligneListe = fn () => $this->actingAs($this->magasinier)->get(route('stock.sorties.index', ['statut' => 'remise']))
            ->assertOk()->viewData('page')['props']['sorties']['data'][0];
        $fiche = fn () => $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))
            ->assertOk()->viewData('page')['props']['sortie'];
        $metaRetours = fn () => collect(BonSortieStockDocument::depuis($sortie->fresh(), $this->org)->metadonnees)
            ->firstWhere('cle', 'RETOURS');

        $this->assertNull($ligneListe()['etat_retour_label']);
        $this->assertNull($fiche()['montant_retourne']);
        $this->assertNull($metaRetours());

        $retourner(1);
        $liste = $ligneListe();
        $this->assertSame('remise', $liste['statut']);
        $this->assertSame('Retour partiel', $liste['etat_retour_label']);
        $this->assertSame([3, 1], [$liste['qte_remise'], $liste['qte_retournee']]);
        $this->assertEquals(3000, $liste['montant'], 'La valeur remise ne change pas.');
        $this->assertEquals(1000, $fiche()['montant_retourne']);
        $this->assertSame(['cle' => 'RETOURS', 'valeur' => 'Retour partiel'], $metaRetours());

        $retourner(2);
        $liste = $ligneListe();
        $this->assertSame('remise', $liste['statut']);
        $this->assertSame('Retour intégral', $liste['etat_retour_label']);
        $this->assertEquals(3000, $liste['montant']);
        $this->assertEquals(3000, $fiche()['montant_retourne']);
        $this->assertSame(['cle' => 'RETOURS', 'valeur' => 'Retour intégral'], $metaRetours());
        $this->assertFalse($fiche()['actions']['retour']);
    }

    public function test_une_remise_une_annulation_ou_un_retour_incomplets_sont_refuses_par_le_serveur(): void
    {
        $envoyer = fn (string $methode, string $route, SortieStock $sortie, array $saisie) => $this->actingAs($this->magasinier)
            ->withHeader(OperationPaiement::ENTETE, $this->cleOperation())
            ->{$methode}(route($route, $sortie), $saisie);

        $this->demander()->assertSessionHasNoErrors();
        $validee = $this->derniereSortie();
        $this->valider($validee)->assertSessionHasNoErrors();
        $envoyer('patch', 'stock.sorties.remettre', $validee, ['date_remise' => ''])->assertSessionHasErrors('date_remise');
        foreach (['', '   ', str_repeat('a', 501)] as $motif) {
            $envoyer('patch', 'stock.sorties.annuler', $validee, ['motif' => $motif])->assertSessionHasErrors('motif');
        }
        $this->assertSame(StatutSortieStock::VALIDEE, $validee->fresh()->statut);

        $remise = $this->sortieRemise();
        $complet = ['ligne_id' => $remise->lignes->first()->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée'];
        foreach (['ligne_id' => '', 'quantite' => 0, 'date' => '2026-12-19', 'motif' => '   '] as $champ => $invalide) {
            $envoyer('post', 'stock.sorties.retours.store', $remise, [...$complet, $champ => $invalide])->assertSessionHasErrors($champ);
        }
        $this->assertSame(0, SortieStockRetour::count());
    }

    public function test_les_mouvements_portent_leur_motif_et_le_numero_du_bon(): void
    {
        $sortie = $this->sortieRemise(2);
        $ligne = $sortie->lignes()->first();
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.retours.store', $sortie), [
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
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.annuler', $annulee), ['motif' => 'Doublon'])->assertSessionHasNoErrors();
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

    /**
     * Cahier de recette DR-05 et DR-06 : un Manager (consulter + demander) imprime le bon d'une
     * sortie non validée. Le bon porte « NON VALIDÉ » et reprend exactement la demande affichée sur
     * la fiche : numéro, statut, dates, site, bénéficiaire, propriétaire, motif, demandeur, pièces,
     * quantités et montants (chaque ligne estimée au coût moyen du jour, total = fiche). Validée, la
     * mention disparaît et les lignes restent estimées.
     */
    public function test_le_bon_pdf_d_une_sortie_non_validee_porte_non_valide_et_reprend_la_demande(): void
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web'])
            ->givePermissionTo(['sorties-stock.read', 'sorties-stock.create']);
        $manager = $this->utilisateur('manager', $this->site);
        $this->vehicule->update(['nom_vehicule' => 'Abarry', 'immatriculation' => 'AI3462']);
        $proprietaire = $this->vehicule->fresh()->proprietaire->nom_affichage;

        $this->demander($manager, ['observations' => 'test issa'], quantite: 2)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $fiche = $this->actingAs($manager)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->viewData('page')['props']['sortie'];
        $this->assertSame('Demandée', $fiche['statut_label']);
        $this->assertSame('Abarry — AI3462', $fiche['beneficiaire']);
        $this->assertEquals(2000, $fiche['montant_estime']);

        $pdf = $this->actingAs($manager)->get(route('stock.sorties.pdf', $sortie));
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));

        $document = BonSortieStockDocument::depuis($sortie->fresh(), $this->org);
        $html = view($document->vue, ['document' => $document])->render();

        // Mention « NON VALIDÉ » (filigrane) et encadré d'attente.
        $this->assertSame('NON VALIDÉ', $document->filigrane);
        $this->assertStringContainsString('NON VALIDÉ', $html);
        $this->assertSame('En attente de validation', $document->encadre['titre']);

        // Numéros, statut, dates et site : ceux de la fiche.
        $this->assertSame($fiche['numero'], $document->reference);
        $this->assertSame([
            ['cle' => 'DATE D’INTERVENTION', 'valeur' => $fiche['date_intervention']],
            ['cle' => 'DATE DE REMISE', 'valeur' => '—'],
            ['cle' => 'BON N°', 'valeur' => $fiche['numero']],
            ['cle' => 'STATUT', 'valeur' => $fiche['statut_label']],
        ], $document->metadonnees);
        $this->assertSame(['Site de sortie : '.$fiche['site_nom']], $document->lignesAgence);

        // Interlocuteurs : bénéficiaire, propriétaire, motif et demandeur de la fiche.
        $this->assertSame([
            ['titre' => 'BÉNÉFICIAIRE', 'lignes' => ['Véhicule : '.$fiche['beneficiaire'], 'Propriétaire : '.$proprietaire]],
            ['titre' => 'MOTIF', 'lignes' => [$fiche['motif_label'], 'Demandé par '.$fiche['demandeur']]],
        ], $document->parties);
        $this->assertStringContainsString('Demandée le '.$fiche['demandee_le'].' par '.$fiche['demandeur'], $html);
        $this->assertSame('test issa', $document->notes);

        // Pièces, quantités et montants : chaque ligne estimée au coût moyen, total = fiche.
        $ligne = $fiche['lignes'][0];
        $this->assertCount(1, $document->lignes);
        $this->assertSame([$ligne['libelle'], '2', '1 000 GNF', '2 000 GNF'], $document->lignes[0]['cellules']);
        $this->assertStringContainsString('Réf. '.$ligne['reference'], (string) $document->lignes[0]['detail']);
        $this->assertSame([['cle' => 'TOTAL ESTIMÉ', 'valeur' => DocumentPdf::montant($fiche['montant_estime'])]], $document->totaux);

        // Validée : plus de mention « NON VALIDÉ », lignes toujours estimées.
        $this->valider($sortie)->assertSessionHasNoErrors();
        $valide = BonSortieStockDocument::depuis($sortie->fresh(), $this->org);
        $this->assertNull($valide->filigrane);
        $this->assertStringNotContainsString('NON VALIDÉ', view($valide->vue, ['document' => $valide])->render());
        $this->assertSame('Sortie validée, à remettre', $valide->encadre['titre']);
        $this->assertSame([$ligne['libelle'], '2', '1 000 GNF', '2 000 GNF'], $valide->lignes[0]['cellules']);
    }

    /**
     * Cahier de recette S-18 : montants du bon cohérents dans les quatre états. Non remis (demandé,
     * validé, annulé — décision du 26/12/2026) : chaque ligne estimée au coût moyen, total estimé =
     * somme des lignes ; remis : valeurs figées à la remise. L'annulé garde le filigrane « ANNULÉ »
     * et ne crée aucun mouvement.
     */
    public function test_les_montants_du_bon_sont_coherents_demande_valide_remis_et_annule(): void
    {
        $bon = fn (SortieStock $s) => BonSortieStockDocument::depuis($s->fresh(), $this->org);
        $lignes = fn ($document) => array_map(fn (array $l) => array_slice($l['cellules'], -2), $document->lignes);

        $this->demander(quantite: 3)->assertSessionHasNoErrors();
        $demandee = $this->derniereSortie();
        $this->assertSame([['1 000 GNF', '3 000 GNF']], $lignes($bon($demandee)));
        $this->assertSame([['cle' => 'TOTAL ESTIMÉ', 'valeur' => '3 000 GNF']], $bon($demandee)->totaux);

        $this->valider($demandee)->assertSessionHasNoErrors();
        $this->assertSame([['1 000 GNF', '3 000 GNF']], $lignes($bon($demandee)));
        $this->assertSame([['cle' => 'TOTAL ESTIMÉ', 'valeur' => '3 000 GNF']], $bon($demandee)->totaux);

        $this->annuler($demandee, 'Erreur de saisie')->assertSessionHasNoErrors();
        $annulee = $bon($demandee);
        $this->assertSame('ANNULÉ', $annulee->filigrane);
        $this->assertSame('Sortie annulée', $annulee->encadre['titre']);
        $this->assertCount(1, $annulee->lignes);
        $this->assertSame(['3', '1 000 GNF', '3 000 GNF'], array_slice($annulee->lignes[0]['cellules'], 1));
        $this->assertSame([['cle' => 'TOTAL ESTIMÉ', 'valeur' => '3 000 GNF']], $annulee->totaux);
        $this->assertSame(0, MouvementStock::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(10.0, (float) $this->stock($this->pneu)->qte_stock);

        $remise = $this->sortieRemise(2);
        $this->assertSame([['1 000 GNF', '2 000 GNF']], $lignes($bon($remise)));
        $this->assertSame([['cle' => 'TOTAL', 'valeur' => '2 000 GNF']], $bon($remise)->totaux);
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
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.retours.store', $sortie), [
            'ligne_id' => $sortie->lignes()->first()->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
        ])->assertSessionHasNoErrors();

        $this->demander(quantite: 1)->assertSessionHasNoErrors();
        $autre = $this->derniereSortie();
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.annuler', $autre), ['motif' => 'Erreur de saisie'])->assertSessionHasNoErrors();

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

    // ── Idempotence et double envoi (ADR 0069, STK-052) ─────────────────────────

    public function test_un_double_envoi_de_la_meme_demande_ne_cree_qu_un_bon(): void
    {
        $premiere = $this->demanderAvecCle('cle-demande-0001')->assertSessionHasNoErrors();
        $seconde = $this->demanderAvecCle('cle-demande-0001')->assertSessionHasNoErrors();

        $sortie = $this->derniereSortie();
        $this->assertSame(1, SortieStock::count());
        $premiere->assertRedirect(route('stock.sorties.show', $sortie));
        $seconde->assertRedirect(route('stock.sorties.show', $sortie));
        $this->assertSame('cle-demande-0001', $sortie->operation_id);
        $this->assertSame(1, $sortie->lignes()->count());
        $this->assertSame(1, $this->journalDe($sortie, 'demande'));
    }

    public function test_le_rejeu_d_une_demande_rend_le_bon_meme_si_le_stock_a_change_depuis(): void
    {
        $this->demanderAvecCle('cle-demande-0002', quantite: 10)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        VarianteStock::where('site_id', $this->site->id)->update(['qte_stock' => 0]);

        $this->demanderAvecCle('cle-demande-0002', quantite: 10)
            ->assertSessionHasNoErrors()->assertRedirect(route('stock.sorties.show', $sortie));
        $this->assertSame(1, SortieStock::count());
    }

    public function test_une_cle_reutilisee_pour_une_autre_saisie_est_refusee_sans_rien_creer(): void
    {
        $this->demanderAvecCle('cle-demande-0003')->assertSessionHasNoErrors();
        $this->demanderAvecCle('cle-demande-0003', quantite: 2)
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_REUTILISEE]);

        $this->assertSame(1, SortieStock::count());
        $this->assertSame(3, $this->derniereSortie()->lignes()->first()->quantite);
    }

    public function test_deux_cles_differentes_creent_deux_demandes_distinctes(): void
    {
        $this->demanderAvecCle('cle-demande-0004')->assertSessionHasNoErrors();
        $this->demanderAvecCle('cle-demande-0005')->assertSessionHasNoErrors();

        $this->assertSame(2, SortieStock::count());
        $this->assertEqualsCanonicalizing(['cle-demande-0004', 'cle-demande-0005'], SortieStock::pluck('operation_id')->all());
    }

    public function test_sans_cle_la_demande_et_le_retour_sont_refuses_sans_rien_enregistrer(): void
    {
        $this->actingAs($this->magasinier)->post(route('stock.sorties.store'), $this->saisie())
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_ABSENTE]);
        $this->assertSame(0, SortieStock::count());

        $sortie = $this->sortieRemise();
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, 'court')
            ->post(route('stock.sorties.retours.store', $sortie), [
                'ligne_id' => $sortie->lignes()->first()->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
            ])->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_ABSENTE]);
        $this->assertSame(0, SortieStockRetour::count());
    }

    public function test_un_double_retour_ne_reintegre_le_stock_et_ne_reduit_la_retenue_qu_une_fois(): void
    {
        $sortie = $this->sortieRemise();
        $retenues = app(RetenuesSortiesStockService::class);
        $this->assertSame(3000.0, $retenues->montantRetenu($sortie->fresh()));

        $this->retournerAvecCle($sortie, 'cle-retour-0001')->assertSessionHasNoErrors();
        $this->retournerAvecCle($sortie, 'cle-retour-0001')->assertSessionHasNoErrors();

        $this->assertSame(1, SortieStockRetour::count());
        $this->assertSame(1, MouvementStock::where('source_type', SortieStockRetour::class)->count());
        $this->assertSame(8, (int) $this->stock($this->pneu)->qte_stock);
        $this->assertSame(1, $sortie->lignes()->first()->qte_retournee);
        $this->assertSame(2000.0, $retenues->montantRetenu($sortie->fresh()));
        $this->assertSame(1, $this->journalDe($sortie, 'retour'));
        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('sortie.historique', 4)
                ->where('sortie.historique.0.action', 'Retour de pièces'));
    }

    public function test_un_retour_rejoue_apres_epuisement_de_la_quantite_rend_le_retour_d_origine(): void
    {
        $sortie = $this->sortieRemise(1);
        $this->retournerAvecCle($sortie, 'cle-retour-0002')->assertSessionHasNoErrors();

        // La quantité retournable est épuisée : le rejeu ne doit pas être pris pour un nouveau retour refusé.
        $this->retournerAvecCle($sortie, 'cle-retour-0002')->assertSessionHasNoErrors();
        $this->retournerAvecCle($sortie, 'cle-retour-0002', motif: 'Autre motif')
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_REUTILISEE]);
        $this->retournerAvecCle($sortie, 'cle-retour-0003')->assertSessionHasErrors('quantite');

        $this->assertSame(1, SortieStockRetour::count());
        $this->assertSame(10, (int) $this->stock($this->pneu)->qte_stock);
    }

    public function test_deux_retours_distincts_avec_deux_cles_sont_tous_deux_enregistres(): void
    {
        $sortie = $this->sortieRemise();
        $this->retournerAvecCle($sortie, 'cle-retour-0004')->assertSessionHasNoErrors();
        $this->retournerAvecCle($sortie, 'cle-retour-0005')->assertSessionHasNoErrors();

        $this->assertSame(2, SortieStockRetour::count());
        $this->assertSame(9, (int) $this->stock($this->pneu)->qte_stock);
        $this->assertSame(1000.0, app(RetenuesSortiesStockService::class)->montantRetenu($sortie->fresh()));
    }

    public function test_deux_envois_simultanes_de_la_meme_demande_rendent_le_meme_bon(): void
    {
        // Saisie de référence : donne l'empreinte de ces paramètres.
        $this->demanderAvecCle('cle-reference-0001')->assertSessionHasNoErrors();
        $reference = $this->derniereSortie();

        // L'envoi jumeau s'enregistre entre la relecture de la clé et la création (envois simultanés).
        $jumeau = null;
        DB::listen(function ($requete) use ($reference, &$jumeau) {
            if ($jumeau === null && str_contains($requete->sql, 'sorties_stock') && str_contains($requete->sql, 'operation_id') && in_array('cle-simultanee-0001', $requete->bindings, true)) {
                $jumeau = false;
                $jumeau = $reference->replicate()->fill(['numero' => 'BS-JUMEAU', 'operation_id' => 'cle-simultanee-0001']);
                $jumeau->save();
            }
        });

        $this->demanderAvecCle('cle-simultanee-0001')
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('stock.sorties.show', $jumeau));
        $this->assertSame(2, SortieStock::count(), 'Le second envoi ne crée aucun bon : il rend celui du premier.');
        $this->assertSame(0, AuditLog::where('meta->action', 'demande')->where('auditable_id', '!=', $reference->id)->count(), 'Aucune trace de création pour l’envoi refusé.');
    }

    public function test_l_index_unique_refuse_deux_documents_de_la_meme_operation(): void
    {
        $this->demanderAvecCle('cle-demande-0006')->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $this->expectException(UniqueConstraintViolationException::class);
        $sortie->replicate()->fill(['numero' => 'BS-DOUBLON'])->save();
    }

    public function test_une_double_validation_ne_reserve_qu_une_fois(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->valider($sortie)->assertSessionHasErrors(['validation' => 'Cette sortie n’est pas en attente de validation.']);

        $this->assertSame(3, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(1, StockReservation::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(1, $this->journalDe($sortie, 'validation'));
    }

    public function test_une_double_remise_ne_sort_le_stock_qu_une_fois(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();

        $this->remettre($sortie)->assertSessionHasNoErrors();
        $this->remettre($sortie)->assertSessionHasErrors(['remise' => 'Seule une sortie validée peut être remise.']);

        $this->assertSame(7, (int) $this->stock($this->pneu)->qte_stock);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(1, MouvementStock::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(1, $this->journalDe($sortie, 'remise'));
        $this->assertSame(3000.0, app(RetenuesSortiesStockService::class)->montantRetenu($sortie->fresh()));
    }

    public function test_une_double_annulation_ne_libere_la_reservation_qu_une_fois(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();

        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'Doublon'])->assertSessionHasNoErrors();
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'Doublon'])
            ->assertSessionHasErrors('annulation');

        $this->assertSame(10, (int) $this->stock($this->pneu)->qte_stock);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(1, $this->journalDe($sortie, 'annulation'));
        $this->assertSame(StatutSortieStock::ANNULEE, $sortie->fresh()->statut);
    }

    // ── Idempotence des étapes : même clé (STK-052) ─────────────────────────────

    private function operationsDe(SortieStock $sortie, string $action): int
    {
        return SortieStockOperation::where('sortie_stock_id', $sortie->id)->where('action', $action)->count();
    }

    public function test_un_double_clic_sur_valider_avec_la_meme_cle_ne_valide_qu_une_fois_sans_message_d_erreur(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $this->valider($sortie, cle: 'cle-validation-01')->assertSessionHasNoErrors();
        $this->valider($sortie, cle: 'cle-validation-01')->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
        $this->assertSame(3, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(1, StockReservation::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(1, $this->journalDe($sortie, 'validation'));
        $this->assertSame(1, $this->operationsDe($sortie, 'validation'));
    }

    public function test_une_validation_rejouee_apres_la_remise_ne_produit_ni_erreur_ni_second_effet(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, cle: 'cle-validation-02')->assertSessionHasNoErrors();
        $this->remettre($sortie)->assertSessionHasNoErrors();

        $this->valider($sortie, cle: 'cle-validation-02')->assertSessionHasNoErrors();

        $this->assertSame(StatutSortieStock::REMISE, $sortie->fresh()->statut);
        $this->assertSame(7, (int) $this->stock($this->pneu)->qte_stock);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(1, $this->journalDe($sortie, 'validation'));
        $this->assertSame(1, $this->journalDe($sortie, 'remise'));
    }

    public function test_une_cle_de_validation_reutilisee_pour_une_autre_sortie_ou_une_autre_etape_est_refusee(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $premiere = $this->derniereSortie();
        $this->demander(quantite: 2)->assertSessionHasNoErrors();
        $seconde = $this->derniereSortie();
        $this->valider($premiere, cle: 'cle-validation-03')->assertSessionHasNoErrors();

        $this->valider($seconde, cle: 'cle-validation-03')
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_REUTILISEE]);
        $this->assertSame(StatutSortieStock::DEMANDEE, $seconde->fresh()->statut);
        $this->assertSame(0, $this->journalDe($seconde, 'validation'));

        $this->remettre($premiere, cle: 'cle-validation-03')
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_REUTILISEE]);
        $this->assertSame(StatutSortieStock::VALIDEE, $premiere->fresh()->statut);
        $this->assertSame(0, MouvementStock::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(3, (int) $this->stock($this->pneu)->qte_reservee);
    }

    public function test_un_double_clic_sur_remettre_avec_la_meme_cle_ne_sort_le_stock_qu_une_fois(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();

        $this->remettre($sortie, cle: 'cle-remise-0001')->assertSessionHasNoErrors();
        $this->remettre($sortie, cle: 'cle-remise-0001')->assertSessionHasNoErrors();

        $this->assertSame(StatutSortieStock::REMISE, $sortie->fresh()->statut);
        $this->assertSame(7, (int) $this->stock($this->pneu)->qte_stock);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(1, MouvementStock::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(1, $this->journalDe($sortie, 'remise'));
        $this->assertSame(1, $this->operationsDe($sortie, 'remise'));
        $this->assertSame(3000.0, app(RetenuesSortiesStockService::class)->montantRetenu($sortie->fresh()));
    }

    public function test_une_cle_de_remise_rejouee_avec_une_autre_date_est_refusee_sans_rien_changer(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->remettre($sortie, cle: 'cle-remise-0002')->assertSessionHasNoErrors();

        $this->remettre($sortie, date: '2026-12-17', cle: 'cle-remise-0002')
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_REUTILISEE]);

        $this->assertSame('2026-12-18', $sortie->fresh()->date_remise->toDateString());
        $this->assertSame(1, MouvementStock::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(1, $this->journalDe($sortie, 'remise'));
    }

    public function test_une_remise_refusee_pour_plafond_rejouee_rend_le_meme_refus_meme_apres_un_plafond_releve(): void
    {
        Role::firstOrCreate(['name' => 'chef_atelier', 'guard_name' => 'web'])->givePermissionTo(['sorties-stock.read', 'sorties-stock.valider']);
        $chef = $this->utilisateur('chef_atelier', $this->site);
        RegleValidationRole::create([
            'organization_id' => $this->org->id, 'domaine' => RegleValidationRole::DOMAINE_SORTIES_STOCK, 'role_name' => 'chef_atelier',
            'plafond' => 2500, 'plafond_illimite' => false, 'perimetre' => 'toutes_agences', 'peut_valider_ses_propres_sorties' => false,
        ]);
        $this->demander(quantite: 2)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, $chef)->assertSessionHasNoErrors();
        VarianteValorisation::where('produit_variante_id', $this->varianteId($this->pneu))->update(['cump' => 1500]);

        $this->remettre($sortie, cle: 'cle-remise-0003')->assertSessionHasErrors('remise');
        $message = session('errors')->first('remise');
        $this->assertStringContainsString('dépasse le plafond', $message);

        $this->remettre($sortie, cle: 'cle-remise-0003')->assertSessionHasErrors(['remise' => $message]);
        $this->assertSame(1, $this->journalDe($sortie, 'retour_a_demandee'), 'Le rejeu ne retrace pas un second retour à « Demandée ».');
        $this->assertSame(1, $this->operationsDe($sortie, 'remise'));
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);

        // Même clé = même résultat initial : le plafond est relevé et la sortie revalidée, le rejeu de
        // l'ancienne clé rend toujours le refus d'origine. La nouvelle tentative est une nouvelle
        // opération, avec la nouvelle clé que l'écran prend à la réouverture de la fenêtre.
        RegleValidationRole::where('organization_id', $this->org->id)->where('role_name', 'chef_atelier')->update(['plafond' => 10000]);
        $this->valider($sortie, $chef)->assertSessionHasNoErrors();
        $this->assertSame(10000.0, (float) $sortie->fresh()->regle_validation_snapshot['plafond']);
        $this->remettre($sortie, cle: 'cle-remise-0003')->assertSessionHasErrors(['remise' => $message]);
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
        $this->remettre($sortie, cle: 'cle-remise-0004')->assertSessionHasNoErrors();
        $this->assertSame(StatutSortieStock::REMISE, $sortie->fresh()->statut);
        $this->assertSame(8, (int) $this->stock($this->pneu)->qte_stock);
    }

    public function test_un_double_clic_sur_annuler_avec_la_meme_cle_n_annule_qu_une_fois(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie)->assertSessionHasNoErrors();

        $this->annuler($sortie, 'Doublon', 'cle-annulation-1')->assertSessionHasNoErrors();
        // Le rejeu rend le même message que l'annulation d'origine.
        $this->annuler($sortie, 'Doublon', 'cle-annulation-1')->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Sortie annulée : les quantités réservées sont libérées.');

        $this->assertSame(StatutSortieStock::ANNULEE, $sortie->fresh()->statut);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
        $this->assertSame(10, (int) $this->stock($this->pneu)->qte_stock);
        $this->assertSame(1, StockReservation::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(1, $this->journalDe($sortie, 'annulation'));
        $this->assertSame(1, $this->operationsDe($sortie, 'annulation'));
    }

    public function test_une_cle_d_annulation_rejouee_avec_un_autre_motif_est_refusee_sans_rien_changer(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->annuler($sortie, 'Doublon', 'cle-annulation-2')->assertSessionHasNoErrors();

        $this->annuler($sortie, 'Pièce trouvée ailleurs', 'cle-annulation-2')
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_REUTILISEE]);

        $this->assertSame('Doublon', $sortie->fresh()->motif_annulation);
        $this->assertSame(1, $this->journalDe($sortie, 'annulation'));
    }

    public function test_un_rejeu_d_etape_reste_soumis_aux_permissions_et_a_l_organisation(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, cle: 'cle-validation-04')->assertSessionHasNoErrors();

        // Le magasinier n'a pas la permission de valider : le rejeu de la clé ne la lui donne pas.
        $this->valider($sortie, $this->magasinier, 'cle-validation-04')->assertForbidden();

        $autreOrg = Organization::factory()->create();
        $etranger = $this->utilisateur('super_admin', Site::factory()->for($autreOrg)->create(), $autreOrg);
        $this->valider($sortie, $etranger, 'cle-validation-04')->assertNotFound();

        $this->remettre($sortie, cle: 'cle-remise-0005')->assertSessionHasNoErrors();
        Role::firstOrCreate(['name' => 'lecteur_sorties', 'guard_name' => 'web'])->givePermissionTo(['sorties-stock.read']);
        $sansRemise = $this->utilisateur('lecteur_sorties', $this->site);
        $this->remettre($sortie, $sansRemise, cle: 'cle-remise-0005')->assertForbidden();
        $this->annuler($sortie, 'Doublon', 'cle-annulation-3', $sansRemise)->assertForbidden();
        $this->assertSame(1, $this->journalDe($sortie, 'validation'));
        $this->assertSame(1, $this->journalDe($sortie, 'remise'));
    }

    public function test_sans_cle_valide_aucune_etape_n_est_executee(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $this->flushHeaders();
        $this->actingAs($this->superAdmin)->patch(route('stock.sorties.valider', $sortie))
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_ABSENTE]);
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);

        $this->valider($sortie)->assertSessionHasNoErrors();
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, 'court')
            ->patch(route('stock.sorties.remettre', $sortie), ['date_remise' => '2026-12-18'])
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_ABSENTE]);
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, 'cle avec espaces')
            ->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'Doublon'])
            ->assertSessionHasErrors(['operation' => OperationSortieStock::MESSAGE_CLE_ABSENTE]);

        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
        $this->assertSame(0, MouvementStock::where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(0, SortieStockOperation::whereIn('action', ['remise', 'annulation'])->count());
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
                    'verrouille' => false, 'valide' => false, 'perimetre' => 'son_agence', 'sites' => [], 'sans_limite' => false, 'plafond' => null,
                ] && collect($regles)->firstWhere('role_name', 'super_admin')['sans_limite'] === true
                    && collect($regles)->firstWhere('role_name', 'super_admin')['verrouille'] === true)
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

    // ── Plafonds de validation (SOR-006, SOR-008, STK-044, STK-046) ─────────

    public function test_sans_regle_pour_son_role_le_detenteur_de_la_permission_voit_pourquoi_il_ne_valide_pas(): void
    {
        $responsable = $this->responsable();
        $this->demander($responsable, quantite: 1)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $message = "Aucun plafond de validation n'est configuré pour votre rôle.";

        $this->actingAs($responsable)->get(route('stock.sorties.show', $sortie))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sortie.actions.valider', false)->where('sortie.actions.motif_non_validable', $message));
        $this->valider($sortie, $responsable)->assertSessionHasErrors(['validation' => $message]);

        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);
        $this->assertSame(0, (int) $this->stock($this->pneu)->qte_reservee);
    }

    public function test_le_plafond_est_inclus_et_son_depassement_est_explique_avec_le_montant_du_plafond(): void
    {
        $responsable = $this->responsable();
        $this->regler([$this->regle('responsable_agence')])->assertSessionHasNoErrors(); // 5 000 GNF

        // 6 pneus au coût moyen de 1 000 : 6 000 > 5 000.
        $this->demander($responsable, quantite: 6)->assertSessionHasNoErrors();
        $tropChere = $this->derniereSortie();
        $message = 'Montant supérieur à votre plafond de validation (5 000 GNF).';
        $this->actingAs($responsable)->get(route('stock.sorties.show', $tropChere))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sortie.actions.valider', false)->where('sortie.actions.motif_non_validable', $message));
        $this->valider($tropChere, $responsable)->assertSessionHasErrors(['validation' => $message]);
        $this->assertSame(StatutSortieStock::DEMANDEE, $tropChere->fresh()->statut);

        // 5 pneus : 5 000 = plafond, la validation passe.
        $this->demander($responsable, quantite: 5)->assertSessionHasNoErrors();
        $egale = $this->derniereSortie();
        $this->actingAs($responsable)->get(route('stock.sorties.show', $egale))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sortie.actions.valider', true)->where('sortie.actions.motif_non_validable', null));
        $this->valider($egale, $responsable)->assertSessionHasNoErrors();
        $this->assertSame(StatutSortieStock::VALIDEE, $egale->fresh()->statut);
        $this->assertSame(5, (int) $this->stock($this->pneu)->qte_reservee);
    }

    public function test_les_agences_couvertes_par_la_regle_decident_ou_l_on_valide(): void
    {
        $responsable = $this->responsable(); // rattaché à Kaloum
        VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $this->varianteId($this->pneu), 'site_id' => $this->autreSite->id, 'qte_stock' => 4]);
        $this->demander($this->superAdmin, ['site_id' => $this->autreSite->id], quantite: 1)->assertSessionHasNoErrors();
        $aMatoto = $this->derniereSortie();
        $this->demander($responsable, quantite: 1)->assertSessionHasNoErrors();
        $aKaloum = $this->derniereSortie();
        $horsAgence = 'Votre plafond de validation ne couvre pas cette agence.';

        // « Ses agences » : son agence de rattachement seulement.
        $this->regler([$this->regle('responsable_agence', ['sans_limite' => true])])->assertSessionHasNoErrors();
        $this->valider($aMatoto, $responsable)->assertSessionHasErrors(['validation' => $horsAgence]);

        // « Agences choisies » : seulement les agences cochées, même hors de son rattachement, et
        // plus son agence de rattachement si elle n'est pas cochée.
        $this->regler([$this->regle('responsable_agence', ['sans_limite' => true, 'perimetre' => 'agences_selectionnees', 'sites' => [$this->autreSite->id]])])
            ->assertSessionHasNoErrors();
        $this->valider($aKaloum, $responsable)->assertSessionHasErrors(['validation' => $horsAgence]);
        $this->valider($aMatoto, $responsable)->assertSessionHasNoErrors();

        $this->assertSame(StatutSortieStock::VALIDEE, $aMatoto->fresh()->statut);
        $this->assertSame(StatutSortieStock::DEMANDEE, $aKaloum->fresh()->statut);
        $this->assertSame([$this->autreSite->id], $aMatoto->fresh()->regle_validation_snapshot['sites']);
    }

    public function test_avec_plusieurs_roles_la_regle_la_plus_favorable_s_applique_et_est_figee(): void
    {
        $responsable = $this->responsable();
        Role::firstOrCreate(['name' => 'chef_atelier', 'guard_name' => 'web'])->givePermissionTo(['sorties-stock.read', 'sorties-stock.valider']);
        $responsable->assignRole('chef_atelier');
        foreach (['responsable_agence' => 2000, 'chef_atelier' => 8000] as $role => $plafond) {
            RegleValidationRole::create([
                'organization_id' => $this->org->id, 'domaine' => RegleValidationRole::DOMAINE_SORTIES_STOCK, 'role_name' => $role,
                'plafond' => $plafond, 'plafond_illimite' => false, 'perimetre' => 'son_agence', 'peut_valider_ses_propres_sorties' => false,
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $responsable = $responsable->fresh();

        // 9 000 dépasse même la meilleure règle : le message cite son plafond.
        $this->demander(quantite: 9)->assertSessionHasNoErrors();
        $this->valider($this->derniereSortie(), $responsable)->assertSessionHasErrors(['validation' => 'Montant supérieur à votre plafond de validation (8 000 GNF).']);

        // 6 000 : au-delà du plafond de 2 000, mais couvert par celui de 8 000.
        $this->demander(quantite: 6)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, $responsable)->assertSessionHasNoErrors();
        $snapshot = $sortie->fresh()->regle_validation_snapshot;
        $this->assertSame('chef_atelier', $snapshot['role']);
        $this->assertSame(8000.0, (float) $snapshot['plafond']);
    }

    public function test_une_valeur_inconnue_ne_se_valide_qu_avec_une_regle_sans_limite(): void
    {
        $responsable = $this->responsable();
        $fournitures = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Fournitures', 'sorties_autorisees' => 'interne']);
        $ramette = $this->produit('Ramette', $fournitures, 5, null);
        $this->regler([$this->regle('responsable_agence', ['plafond' => 1000000])])->assertSessionHasNoErrors();

        $this->demander($responsable, ['destination' => 'interne', 'vehicule_id' => null, 'site_beneficiaire_id' => $this->autreSite->id], $ramette, 1)
            ->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, $responsable)->assertSessionHasErrors([
            'validation' => 'Une partie des produits n’a pas de valeur connue : seul un rôle sans limite de plafond peut valider cette sortie.',
        ]);
        $this->assertSame(StatutSortieStock::DEMANDEE, $sortie->fresh()->statut);

        $this->regler([$this->regle('responsable_agence', ['sans_limite' => true])])->assertSessionHasNoErrors();
        $this->valider($sortie, $responsable)->assertSessionHasNoErrors();
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
        $this->assertTrue($sortie->fresh()->regle_validation_snapshot['plafond_illimite']);
    }

    public function test_le_reglage_refuse_un_role_coche_sans_plafond_ni_sans_limite(): void
    {
        $this->responsable();

        $this->regler([$this->regle('responsable_agence', ['plafond' => null])])
            ->assertSessionHasErrors(['regles.0.plafond' => 'Saisissez un plafond ou cochez « Sans limite ».']);
        $this->assertFalse(RegleValidationRole::where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->where('role_name', 'responsable_agence')->exists());

        $this->regler([$this->regle('responsable_agence', ['plafond' => null, 'sans_limite' => true])])->assertSessionHasNoErrors();
        $this->regler([$this->regle('responsable_agence', ['plafond' => 0])])->assertSessionHasNoErrors();
        $this->assertSame('0.00', (string) RegleValidationRole::where('role_name', 'responsable_agence')->value('plafond'));
    }

    public function test_un_plafond_baisse_apres_la_validation_ne_bloque_pas_la_remise_au_meme_cout(): void
    {
        $responsable = $this->responsable();
        $this->regler([$this->regle('responsable_agence')])->assertSessionHasNoErrors(); // 5 000 GNF
        $this->demander($responsable, quantite: 3)->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, $responsable)->assertSessionHasNoErrors();

        // La remise compare la valeur du jour au plafond figé à la validation, pas au réglage actuel.
        $this->regler([$this->regle('responsable_agence', ['plafond' => 1000])])->assertSessionHasNoErrors();
        $this->remettre($sortie)->assertSessionHasNoErrors();

        $this->assertSame(StatutSortieStock::REMISE, $sortie->fresh()->statut);
        $this->assertSame('3000.00', (string) $sortie->fresh()->montant);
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

    public function test_la_regle_du_super_administrateur_ne_se_decroche_pas_et_le_serveur_refuse_toute_modification(): void
    {
        $this->responsable();
        $fixe = ['perimetre' => 'toutes_agences', 'sans_limite' => true, 'plafond' => null];

        foreach ([
            ['valide' => false],
            ['perimetre' => 'son_agence'],
            ['perimetre' => 'agences_selectionnees', 'sites' => [$this->site->id]],
            ['sans_limite' => false, 'plafond' => 1000],
        ] as $tentative) {
            $this->regler([$this->regle('super_admin', array_merge($fixe, $tentative))])
                ->assertSessionHasErrors(['regles.0.valide' => ReglesValidationSorties::MESSAGE_REGLE_FIXE]);
        }
        // Refusé en bloc : la règle d'un autre rôle envoyée avec la tentative n'est pas enregistrée.
        $this->regler([$this->regle('responsable_agence'), $this->regle('super_admin', ['valide' => false])])
            ->assertSessionHasErrors('regles.1.valide');
        $this->assertFalse(RegleValidationRole::where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->where('role_name', 'responsable_agence')->exists());

        $this->regler([$this->regle('super_admin', $fixe)])->assertSessionHasNoErrors();
        $regle = RegleValidationRole::where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->where('role_name', 'super_admin')->sole();
        $this->assertSame('toutes_agences', $regle->perimetre);
        $this->assertTrue((bool) $regle->plafond_illimite);
        $this->assertNull($regle->plafond);
    }

    public function test_la_regle_du_super_administrateur_est_retablie_si_elle_avait_ete_modifiee_ou_supprimee(): void
    {
        $this->responsable();
        $requete = fn () => RegleValidationRole::where('organization_id', $this->org->id)
            ->where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->where('role_name', 'super_admin');

        // Restreinte avant la décision du 25/12/2026 : le super administrateur ne validait plus rien.
        $requete()->update(['perimetre' => 'son_agence', 'plafond_illimite' => false, 'plafond' => 0]);
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();
        $this->valider($sortie, $this->superAdmin)->assertSessionHasErrors('validation');

        // N'importe quel enregistrement de l'écran la rétablit.
        $this->regler([$this->regle('responsable_agence')])->assertSessionHasNoErrors();
        $this->assertSame('toutes_agences', $requete()->sole()->perimetre);
        $this->valider($sortie, $this->superAdmin)->assertSessionHasNoErrors();
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);

        // Supprimée : la migration de données la recrée pour chaque organisation.
        $requete()->delete();
        $migration = require database_path('migrations/2026_12_25_120000_garantir_regle_super_admin_sorties_stock.php');
        $migration->up();
        $regle = $requete()->sole();
        $this->assertSame('toutes_agences', $regle->perimetre);
        $this->assertTrue((bool) $regle->plafond_illimite);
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

    public function test_consulter_seul_ne_permet_aucune_action_puis_demander_ouvre_la_seule_demande_dans_son_agence(): void
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web'])->givePermissionTo('sorties-stock.read');
        $manager = $this->utilisateur('manager', $this->site);
        $remise = $this->sortieRemise();
        $this->demander()->assertSessionHasNoErrors();
        $demandee = $this->derniereSortie();
        $avant = SortieStock::count();

        // Consulter seul : la liste montre les bons de son agence, sans aucune action proposée.
        $this->actingAs($manager)->get(route('stock.sorties.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sorties.total', 2)
                ->where('sorties.data.0.actions.modifier', false)->where('sorties.data.0.actions.valider', false)
                ->where('sorties.data.0.actions.annuler', false)->where('sorties.data.1.actions.retour', false));
        $this->actingAs($manager)->get(route('stock.sorties.create'))->assertForbidden();
        $this->demander($manager)->assertForbidden();
        $this->actingAs($manager)->put(route('stock.sorties.update', $demandee), $this->saisie(quantite: 1))->assertForbidden();
        $this->valider($demandee, $manager)->assertForbidden();
        $this->annuler($demandee, user: $manager)->assertForbidden();
        $this->actingAs($manager)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())
            ->post(route('stock.sorties.retours.store', $remise), [
                'ligne_id' => $remise->lignes()->first()->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée',
            ])->assertForbidden();
        $this->assertSame($avant, SortieStock::count());
        $this->assertSame(StatutSortieStock::DEMANDEE, $demandee->fresh()->statut);

        // Droit « demander une sortie » ajouté au rôle : la demande s'ouvre, sur son agence seulement.
        Role::findByName('manager', 'web')->givePermissionTo('sorties-stock.create');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $manager = $manager->fresh();
        $this->actingAs($manager)->get(route('stock.sorties.create'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('options.sites', 1)->where('options.sites.0.value', $this->site->id));
        $this->demander($manager, ['site_id' => $this->autreSite->id])->assertSessionHasErrors('site_id');
        $this->demander($manager, quantite: 1)->assertSessionHasNoErrors();
        $sienne = $this->derniereSortie();
        $this->assertSame($manager->id, $sienne->created_by);

        // Il ne fait rien d'autre sur sa propre demande sans la permission correspondante.
        $this->valider($sienne, $manager)->assertForbidden();
        $this->annuler($sienne, user: $manager)->assertForbidden();
        $this->actingAs($manager)->put(route('stock.sorties.update', $sienne), $this->saisie(quantite: 2))->assertForbidden();
    }

    public function test_isolation_entre_organisations(): void
    {
        $this->demander()->assertSessionHasNoErrors();
        $sortie = $this->derniereSortie();

        $autreOrg = Organization::factory()->create();
        $site = Site::factory()->for($autreOrg)->create();
        $intrus = $this->utilisateur('super_admin', $site, $autreOrg);

        $this->actingAs($intrus)->get(route('stock.sorties.show', $sortie))->assertNotFound();
        $this->actingAs($intrus)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.valider', $sortie))->assertNotFound();
        $this->actingAs($intrus)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.remettre', $sortie), ['date_remise' => '2026-12-18'])->assertNotFound();
        $this->actingAs($intrus)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'x'])->assertNotFound();
        $this->actingAs($intrus)->get(route('stock.sorties.pdf', $sortie))->assertNotFound();
        $this->actingAs($intrus)->get(route('stock.sorties.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sorties.total', 0));

        // Les références d'une autre organisation sont refusées à la saisie.
        $this->actingAs($intrus)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.store'), $this->saisie(['site_id' => $site->id]))->assertSessionHasErrors();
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
        $this->actingAs($this->magasinier)->withHeader(OperationPaiement::ENTETE, $this->cleOperation())->post(route('stock.sorties.retours.store', $sortie), [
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
