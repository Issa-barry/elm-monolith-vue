<?php

use App\Models\Organization;
use App\Models\RegleValidationRole;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES — règle fixe du super administrateur pour les sorties de stock (décision du
 * 25/12/2026, ADR 0079).
 *
 * Depuis le 20/12/2026, Paramètres → Sorties de stock permettait de décocher ou de restreindre la
 * règle du super administrateur. Elle est désormais fixe : pour chaque organisation, elle est
 * rétablie à « toutes les agences, sans limite » si elle a été supprimée ou modifiée, et le rôle
 * système `super_admin` garde la permission `sorties-stock.valider`.
 *
 * Ne touche aucune règle d'un autre rôle ni aucune sortie déjà validée (la règle appliquée y est
 * figée). Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'sorties-stock.valider', 'guard_name' => 'web']);

        Role::query()
            ->whereNull('organization_id')
            ->where('name', 'super_admin')
            ->get()
            ->each(function (Role $role) use ($permission) {
                if (! $role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            });
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Organization::query()->select('id')->chunkById(200, function ($organizations) {
            foreach ($organizations as $org) {
                RegleValidationRole::garantirRegleProtegeeSortiesStock($org->id);
            }
        });
    }

    /** Pas de rollback : la règle fixe ne retire aucun droit. */
    public function down(): void
    {
        //
    }
};
