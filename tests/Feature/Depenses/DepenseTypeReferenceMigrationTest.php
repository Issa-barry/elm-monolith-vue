<?php

namespace Tests\Feature\Depenses;

use App\Models\Organization;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Reprise des types existants par la migration du libellé unique et de la référence (ADR 0076).
 */
class DepenseTypeReferenceMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Migration $migration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migration = require database_path('migrations/2026_12_03_120000_add_reference_and_libelle_normalise_to_depense_types_table.php');
        $this->migration->down();
    }

    private function typeHistorique(string $orgId, string $libelle, string $creeLe, ?string $supprimeLe = null): string
    {
        $id = strtolower((string) Str::ulid());
        DB::table('depense_types')->insert([
            'id' => $id,
            'organization_id' => $orgId,
            'code' => Str::slug($libelle, '_').'_'.substr($id, -6),
            'libelle' => $libelle,
            'categorie' => 'interne',
            'created_at' => $creeLe,
            'updated_at' => $creeLe,
            'deleted_at' => $supprimeLe,
        ]);

        return $id;
    }

    public function test_numerote_chaque_organisation_du_plus_ancien_au_plus_recent_types_supprimes_compris(): void
    {
        $orgA = Organization::factory()->create()->id;
        $orgB = Organization::factory()->create()->id;
        $recent = $this->typeHistorique($orgA, 'Loyer', '2026-10-01 10:00:00');
        $ancien = $this->typeHistorique($orgA, 'Électricité  Bureau', '2026-05-01 10:00:00');
        $supprime = $this->typeHistorique($orgA, 'Carburant', '2026-07-01 10:00:00', '2026-08-01 10:00:00');
        $autre = $this->typeHistorique($orgB, 'Loyer', '2026-11-01 10:00:00');

        $this->migration->up();

        $types = DB::table('depense_types')->get()->keyBy('id');
        $this->assertSame([1, 2, 3, 1], [
            (int) $types[$ancien]->reference,
            (int) $types[$supprime]->reference,
            (int) $types[$recent]->reference,
            (int) $types[$autre]->reference,
        ]);
        $this->assertSame('electricite bureau', $types[$ancien]->libelle_normalise);
        $this->assertNull($types[$supprime]->libelle_normalise);
    }

    public function test_un_type_supprime_ne_bloque_pas_la_migration(): void
    {
        $org = Organization::factory()->create()->id;
        $this->typeHistorique($org, 'Carburant', '2026-07-01 10:00:00', '2026-08-01 10:00:00');
        $this->typeHistorique($org, 'Carburant', '2026-09-01 10:00:00');

        $this->migration->up();

        $this->assertTrue(Schema::hasColumn('depense_types', 'reference'));
    }

    public function test_s_arrete_avant_toute_modification_s_il_reste_des_doublons(): void
    {
        $org = Organization::factory()->create()->id;
        $this->typeHistorique($org, 'CARBURANT', '2026-08-30 16:57:59');
        $this->typeHistorique($org, 'Carburant ', '2026-10-04 14:51:20');

        try {
            $this->migration->up();
            $this->fail('La migration aurait dû refuser les doublons.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('« CARBURANT »', $e->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('depense_types', 'reference'));
        $this->assertFalse(Schema::hasColumn('depense_types', 'libelle_normalise'));
    }
}
