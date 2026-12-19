<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutTransfertStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\Site;
use App\Models\TransfertStock;
use App\Models\User;
use App\Models\VarianteStock;
use App\Services\ProduitService;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Écrans et routes des transferts de stock (ADR 0079, lot 5) : liste et périmètre de consultation,
 * formulaire, circuit complet par les routes (demande → validation → expédition → réception),
 * actions proposées selon le site, refus sans permission, isolation entre organisations, bon PDF.
 */
class TransfertsStockHttpTest extends TestCase
{
    use RefreshDatabase;

    private const TOUTES = [
        'transferts-stock.read', 'transferts-stock.create', 'transferts-stock.update', 'transferts-stock.valider',
        'transferts-stock.expedier', 'transferts-stock.receptionner', 'transferts-stock.annuler', 'transferts-stock.cloturer',
    ];

    private Organization $org;

    private Site $kaloum;

    private Site $matoto;

    private Site $dixinn;

    private User $kaloumUser;

    private User $matotoUser;

    private string $variante;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-19 10:00:00');

        foreach (self::TOUTES as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'gestionnaire_stock', 'guard_name' => 'web'])->givePermissionTo(self::TOUTES);
        Role::firstOrCreate(['name' => 'lecteur', 'guard_name' => 'web'])->givePermissionTo('transferts-stock.read');

        $this->org = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        $this->kaloum = Site::factory()->for($this->org)->create(['nom' => 'Kaloum']);
        $this->matoto = Site::factory()->for($this->org)->create(['nom' => 'Matoto']);
        $this->dixinn = Site::factory()->for($this->org)->create(['nom' => 'Dixinn']);
        $this->kaloumUser = $this->utilisateur('gestionnaire_stock', $this->kaloum);
        $this->matotoUser = $this->utilisateur('gestionnaire_stock', $this->matoto);

        $produit = $this->produit('Pneu 185');
        $this->variante = $produit->variantePrincipale()->value('id');
        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->variante,
            'site_id' => $this->kaloum->id,
            'qte_stock' => 10,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_circuit_complet_par_les_routes(): void
    {
        $this->actingAs($this->kaloumUser)
            ->get('/backoffice/stock/transferts/create')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Stock/Transferts/Form')
                ->where('options.sites_source.0.value', $this->kaloum->id)
                ->has('options.sites_destination', 3)
                ->where('options.variantes.0.value', $this->variante));

        $this->actingAs($this->kaloumUser)
            ->post('/backoffice/stock/transferts', $this->saisie(4))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $transfert = TransfertStock::sole();
        $url = "/backoffice/stock/transferts/{$transfert->id}";

        $this->actingAs($this->kaloumUser)->patch("{$url}/valider")->assertSessionHasNoErrors();
        $ligne = $transfert->lignes()->sole();
        $this->actingAs($this->kaloumUser)
            ->patch("{$url}/expedier", ['date_expedition' => '2026-12-19', 'quantites' => [$ligne->id => 4]])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->matotoUser)
            ->get($url)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Stock/Transferts/Show')
                ->where('transfert.statut', StatutTransfertStock::EXPEDIE->value)
                ->where('transfert.actions.receptionner', true)
                ->where('transfert.actions.cloturer', false));

        $this->actingAs($this->matotoUser)
            ->patch("{$url}/receptionner", ['date_reception' => '2026-12-19', 'quantites' => [$ligne->id => 3], 'motifs' => [$ligne->id => 'Un pneu manquant']])
            ->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfertStock::RECU, $transfert->fresh()->statut);
        $this->assertSame(3, (int) VarianteStock::where('site_id', $this->matoto->id)->value('qte_stock'));
    }

    public function test_reception_refusee_au_site_de_depart(): void
    {
        $transfert = $this->transfertExpedie();
        $ligne = $transfert->lignes()->sole();

        $this->actingAs($this->kaloumUser)
            ->patch("/backoffice/stock/transferts/{$transfert->id}/receptionner", ['date_reception' => '2026-12-19', 'quantites' => [$ligne->id => 2]])
            ->assertSessionHasErrors('site');
        $this->assertSame(StatutTransfertStock::EXPEDIE, $transfert->fresh()->statut);
    }

    public function test_liste_limitee_aux_transferts_des_sites_visibles(): void
    {
        $this->transfertExpedie();
        $dixinnUser = $this->utilisateur('gestionnaire_stock', $this->dixinn);

        $this->actingAs($this->matotoUser)
            ->get('/backoffice/stock/transferts')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Stock/Transferts/Index')
                ->where('transferts.total', 1)
                ->where('transferts.data.0.jours_en_transit', 0));

        $this->actingAs($dixinnUser)
            ->get('/backoffice/stock/transferts')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('transferts.total', 0));
    }

    public function test_fiche_refusee_hors_perimetre_et_hors_organisation(): void
    {
        $transfert = $this->transfertExpedie();
        $dixinnUser = $this->utilisateur('gestionnaire_stock', $this->dixinn);
        $autreOrg = Organization::factory()->create();
        $intrus = $this->utilisateur('gestionnaire_stock', Site::factory()->for($autreOrg)->create(), $autreOrg);

        $this->actingAs($dixinnUser)->get("/backoffice/stock/transferts/{$transfert->id}")->assertForbidden();
        $this->actingAs($intrus)->get("/backoffice/stock/transferts/{$transfert->id}")->assertNotFound();
        $this->actingAs($intrus)->patch("/backoffice/stock/transferts/{$transfert->id}/annuler", ['motif' => 'x'])->assertNotFound();
    }

    public function test_actions_refusees_sans_permission(): void
    {
        $lecteur = $this->utilisateur('lecteur', $this->kaloum);
        $this->actingAs($this->kaloumUser)->post('/backoffice/stock/transferts', $this->saisie(2));
        $transfert = TransfertStock::sole();

        $this->actingAs($lecteur)->get('/backoffice/stock/transferts/create')->assertForbidden();
        $this->actingAs($lecteur)->post('/backoffice/stock/transferts', $this->saisie(1))->assertForbidden();
        $this->actingAs($lecteur)->patch("/backoffice/stock/transferts/{$transfert->id}/valider")->assertForbidden();
        $this->actingAs($lecteur)->patch("/backoffice/stock/transferts/{$transfert->id}/annuler", ['motif' => 'x'])->assertForbidden();
        $this->actingAs($lecteur)
            ->get("/backoffice/stock/transferts/{$transfert->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('transfert.actions.valider', false)
                ->where('transfert.actions.annuler', false));
    }

    public function test_modification_et_annulation_par_les_routes(): void
    {
        $this->actingAs($this->kaloumUser)->post('/backoffice/stock/transferts', $this->saisie(2));
        $transfert = TransfertStock::sole();
        $url = "/backoffice/stock/transferts/{$transfert->id}";

        $this->actingAs($this->kaloumUser)->get("{$url}/edit")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('transfert.lignes.0.quantite', 2));
        $this->actingAs($this->kaloumUser)->put($url, $this->saisie(6))->assertSessionHasNoErrors();
        $this->assertSame(6, $transfert->lignes()->sole()->qte_demandee);

        $this->actingAs($this->kaloumUser)->patch("{$url}/annuler", [])->assertSessionHasErrors('motif');
        $this->actingAs($this->kaloumUser)->patch("{$url}/annuler", ['motif' => 'Besoin couvert'])->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfertStock::ANNULE, $transfert->fresh()->statut);
        $this->actingAs($this->kaloumUser)->get("{$url}/edit")->assertNotFound();
    }

    public function test_cloture_non_recu_par_la_route(): void
    {
        $transfert = $this->transfertExpedie();

        $this->actingAs($this->kaloumUser)
            ->patch("/backoffice/stock/transferts/{$transfert->id}/cloturer", ['motif' => 'Colis perdu'])
            ->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfertStock::NON_RECU, $transfert->fresh()->statut);
    }

    public function test_bon_pdf(): void
    {
        $transfert = $this->transfertExpedie();

        $this->actingAs($this->matotoUser)
            ->get("/backoffice/stock/transferts/{$transfert->id}/pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    private function transfertExpedie(): TransfertStock
    {
        $this->actingAs($this->kaloumUser)->post('/backoffice/stock/transferts', $this->saisie(2));
        $transfert = TransfertStock::latest('id')->first();
        $url = "/backoffice/stock/transferts/{$transfert->id}";
        $this->actingAs($this->kaloumUser)->patch("{$url}/valider");
        $ligne = $transfert->lignes()->sole();
        $this->actingAs($this->kaloumUser)->patch("{$url}/expedier", ['date_expedition' => '2026-12-19', 'quantites' => [$ligne->id => 2]]);

        return $transfert->fresh();
    }

    private function saisie(int $quantite): array
    {
        return [
            'site_source_id' => $this->kaloum->id,
            'site_destination_id' => $this->matoto->id,
            'lignes' => [['variante_id' => $this->variante, 'quantite' => $quantite]],
        ];
    }

    private function utilisateur(string $role, Site $site, ?Organization $org = null): User
    {
        $user = User::factory()->create(['organization_id' => ($org ?? $this->org)->id]);
        $user->assignRole($role);
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function produit(string $nom): Produit
    {
        return app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => $nom,
            'produit_type_id' => ProduitType::where('organization_id', $this->org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);
    }
}
