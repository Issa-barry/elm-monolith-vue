<?php

namespace Tests\Concerns;

use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Préparation commune aux tests des transferts de stock (ADR 0079, lot 5) : horloge figée, rôles
 * « gestionnaire_stock » (toutes les permissions des transferts) et « lecteur » (consultation),
 * organisation avec ses types de produit, sites Kaloum et Matoto. La création, fermée en service
 * (ADR 0084, lot 0), est ouverte ici pour contrôler les étapes des transferts déjà créés.
 */
trait PrepareTransfertsStock
{
    private const TOUTES = [
        'transferts-stock.read', 'transferts-stock.create', 'transferts-stock.update', 'transferts-stock.valider',
        'transferts-stock.expedier', 'transferts-stock.receptionner', 'transferts-stock.annuler', 'transferts-stock.cloturer',
    ];

    private Organization $org;

    private Site $kaloum;

    private Site $matoto;

    private function preparerTransferts(): void
    {
        Carbon::setTestNow('2026-12-19 10:00:00');
        config(['stock.creation_transferts_stock' => true]);

        foreach (self::TOUTES as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'gestionnaire_stock', 'guard_name' => 'web'])->givePermissionTo(self::TOUTES);
        Role::firstOrCreate(['name' => 'lecteur', 'guard_name' => 'web'])->givePermissionTo('transferts-stock.read');

        $this->org = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        $this->kaloum = Site::factory()->for($this->org)->create(['nom' => 'Kaloum']);
        $this->matoto = Site::factory()->for($this->org)->create(['nom' => 'Matoto']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utilisateur(string $role, ?Site $site, ?Organization $org = null): User
    {
        $user = User::factory()->create(['organization_id' => ($org ?? $this->org)->id]);
        $user->assignRole($role);
        if ($site) {
            $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);
        }

        return $user;
    }
}
