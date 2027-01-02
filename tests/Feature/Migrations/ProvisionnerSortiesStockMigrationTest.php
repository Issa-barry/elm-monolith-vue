<?php

namespace Tests\Feature\Migrations;

use App\Models\Organization;
use App\Models\RegleValidationRole;
use App\Services\Stock\ActivationSortiesStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * ADR 0079, lot 3 — rejoue la migration de provisionnement sur des organisations existantes :
 * permissions accordées au seul super administrateur, règle de départ du domaine `sorties_stock`
 * (super administrateur, toutes agences, sans limite, sans auto-validation), aucune activation.
 */
class ProvisionnerSortiesStockMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_18_130200_provisionner_permissions_et_regles_sorties_stock.php');
    }

    public function test_provisionne_permissions_et_regle_sans_activer_le_circuit(): void
    {
        $superAdmin = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $manager = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $org = Organization::factory()->create();
        RegleValidationRole::where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->delete();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertTrue($superAdmin->fresh()->hasPermissionTo('sorties-stock.valider'));
        $this->assertTrue($superAdmin->fresh()->hasPermissionTo('sorties-stock.activer'));
        $this->assertFalse($manager->fresh()->permissions->contains('name', 'sorties-stock.read'));

        $regles = RegleValidationRole::where('organization_id', $org->id)->where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)->get();
        $this->assertCount(1, $regles, 'Idempotente : une seule règle par organisation.');
        $regle = $regles->first();
        $this->assertSame('super_admin', $regle->role_name);
        $this->assertTrue($regle->plafond_illimite);
        $this->assertNull($regle->plafond);
        $this->assertSame('toutes_agences', $regle->perimetre);
        $this->assertFalse($regle->peut_valider_ses_propres_sorties);

        $this->assertFalse(ActivationSortiesStockService::estActive($org->id));
    }
}
