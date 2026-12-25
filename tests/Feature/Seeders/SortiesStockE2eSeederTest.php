<?php

namespace Tests\Feature\Seeders;

use App\Models\Organization;
use App\Models\Personne;
use App\Models\Produit;
use App\Models\RegleValidationRole;
use App\Models\Site;
use App\Models\User;
use App\Models\UserAuthIdentity;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Services\Stock\ActivationSortiesStockService;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Database\Seeders\SortiesStockE2eSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Jeu de données du parcours E2E des plafonds de validation des sorties (SOR-006) : compte rattaché
 * à Matoto seulement, rôle avec les trois permissions mais sans règle de validation, pneu valorisé
 * autorisé vers un véhicule, circuit activé. Rejouable sans doublon.
 */
class SortiesStockE2eSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_prepare_le_parcours_sans_regle_de_validation_et_sans_doublon(): void
    {
        $org = Organization::factory()->create(['slug' => 'elm']);
        ProduitTypeDefaultSeeder::seedPourOrganisation($org->id);
        $matoto = Site::factory()->for($org)->create(['nom' => 'Matoto']);
        Site::factory()->for($org)->create(['nom' => 'Lambanyi']);
        $admin = User::factory()->create(['organization_id' => $org->id]);
        $admin->authIdentities()->create([
            'type' => UserAuthIdentity::TYPE_TELEPHONE,
            'value' => '+33758855039',
            'normalized_value' => Personne::normaliserTelephone('+33758855039'),
            'verified_at' => now(),
            'is_primary' => true,
        ]);

        $this->seed(SortiesStockE2eSeeder::class);
        $this->seed(SortiesStockE2eSeeder::class);

        $role = Role::query()->where('organization_id', $org->id)->where('label', SortiesStockE2eSeeder::ROLE_LABEL)->sole();
        $this->assertEqualsCanonicalizing(
            ['sorties-stock.read', 'sorties-stock.create', 'sorties-stock.valider'],
            $role->permissions->pluck('name')->all(),
        );
        $this->assertFalse(RegleValidationRole::where('role_name', $role->name)->exists());

        $user = UserAuthIdentity::resoudre(UserAuthIdentity::TYPE_TELEPHONE, Personne::normaliserTelephone(SortiesStockE2eSeeder::TELEPHONE));
        $this->assertNotNull($user);
        $this->assertTrue($user->hasRole($role));
        $this->assertSame([$matoto->id], $user->sites()->pluck('sites.id')->all());

        $produit = Produit::where('nom', SortiesStockE2eSeeder::PRODUIT)->sole();
        $this->assertSame('vehicule', $produit->categorie->sorties_autorisees);
        $variante = $produit->variantePrincipale()->sole();
        $this->assertSame(1000, (int) VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $matoto->id)->sole()->qte_stock);
        $this->assertSame(100000.0, (float) VarianteValorisation::where('produit_variante_id', $variante->id)->sole()->cump);

        $this->assertTrue(ActivationSortiesStockService::estActive($org->id));
    }
}
