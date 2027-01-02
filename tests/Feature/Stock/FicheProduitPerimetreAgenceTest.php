<?php

namespace Tests\Feature\Stock;

use App\Models\DroitAjustementStock;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\User;
use App\Models\VarianteStock;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * AG-05 (ADR 0079, recette du 31/12/2026) : la fiche produit ne montre à un utilisateur sans
 * « sites.lecture_toutes_agences » que le stock et les mouvements de ses agences de rattachement,
 * comme la page Stock et l'historique du produit.
 */
class FicheProduitPerimetreAgenceTest extends TestCase
{
    use HasProduitVariante;
    use RefreshDatabase;

    private Organization $organization;

    private Site $matoto;

    private Site $lambanyi;

    private Produit $produit;

    private ProduitVariante $variante;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->organization->id);
        $this->matoto = Site::factory()->create(['organization_id' => $this->organization->id, 'nom' => 'Matoto']);
        $this->lambanyi = Site::factory()->create(['organization_id' => $this->organization->id, 'nom' => 'Lambanyi']);

        Permission::firstOrCreate(['name' => 'produits.read', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => User::PERMISSION_LECTURE_TOUTES_AGENCES, 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);

        $this->produit = $this->makeProduitAvecVariante($this->organization, ['nom' => 'Pneu'], ['sku' => 'PNEU-AG05']);
        $this->variante = $this->produit->variantePrincipale()->first();
        $this->stockEtMouvement($this->matoto, 7);
        $this->stockEtMouvement($this->lambanyi, 99);
    }

    public function test_un_manager_de_matoto_ne_voit_que_le_stock_et_les_mouvements_de_matoto(): void
    {
        $this->actingAs($this->manager())
            ->get(route('produits.show', $this->produit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('produit.qte_stock', 7)
                ->has('produit.stocks_par_site', 1)
                ->where('produit.stocks_par_site.0.site_id', $this->matoto->id)
                ->has('produit.variante_stocks_detail', 1)
                ->where('produit.variante_stocks_detail.0.site_id', $this->matoto->id)
                ->has('variante_stocks', 1)
                ->where('variante_stocks.0.site_id', $this->matoto->id)
                ->has('mouvements', 1)
                ->where('mouvements.0.site_nom', 'Matoto')
                ->where('mouvements.0.quantite', 7)
            );
    }

    public function test_un_manager_de_matoto_sans_stock_dans_son_agence_voit_zero_jamais_le_total(): void
    {
        VarianteStock::where('site_id', $this->matoto->id)->delete();
        MouvementStock::where('site_id', $this->matoto->id)->delete();

        $this->actingAs($this->manager())
            ->get(route('produits.show', $this->produit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('produit.qte_stock', 0)
                ->has('produit.stocks_par_site', 0)
                ->has('mouvements', 0)
                ->where('motifs_disponibles', [])
            );
    }

    public function test_avec_la_lecture_de_toutes_les_agences_le_manager_voit_toutes_les_agences(): void
    {
        $manager = $this->manager();
        $manager->givePermissionTo(User::PERMISSION_LECTURE_TOUTES_AGENCES);

        $this->actingAs($manager)
            ->get(route('produits.show', $this->produit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('produit.qte_stock', 106)
                ->has('produit.stocks_par_site', 2)
                ->has('mouvements', 2)
            );
    }

    public function test_la_fenetre_ajuster_le_stock_garde_le_stock_des_agences_ou_le_role_peut_ajuster(): void
    {
        DroitAjustementStock::create([
            'organization_id' => $this->organization->id,
            'role_name' => 'manager',
            'perimetre' => 'toutes_agences',
            'sites' => [],
            'peut_augmenter' => true,
            'peut_diminuer' => true,
        ]);

        $this->actingAs($this->manager())
            ->get(route('produits.show', $this->produit))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                // Fiche : Matoto seulement.
                ->where('produit.qte_stock', 7)
                ->has('produit.stocks_par_site', 1)
                ->has('mouvements', 1)
                // Fenêtre d'ajustement : stock réel de chaque agence où l'ajustement est permis.
                ->has('variante_stocks', 2)
                ->where('variante_stocks.1.site_id', $this->lambanyi->id)
                ->where('variante_stocks.1.qte_stock', 99)
            );
    }

    private function manager(): User
    {
        $manager = User::factory()->create(['organization_id' => $this->organization->id]);
        $manager->assignRole('manager');
        $manager->givePermissionTo('produits.read');
        $manager->sites()->attach($this->matoto->id, ['role' => 'employe', 'is_default' => true]);

        return $manager;
    }

    private function stockEtMouvement(Site $site, int $quantite): void
    {
        VarianteStock::create([
            'organization_id' => $this->organization->id,
            'produit_variante_id' => $this->variante->id,
            'site_id' => $site->id,
            'qte_stock' => $quantite,
        ]);
        MouvementStock::create([
            'organization_id' => $this->organization->id,
            'produit_variante_id' => $this->variante->id,
            'site_id' => $site->id,
            'type' => 'entree',
            'quantite' => $quantite,
            'stock_avant' => 0,
            'stock_apres' => $quantite,
        ]);
    }
}
