<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES — transferts de stock (ADR 0079, lot 5).
 *
 * Crée les permissions `transferts-stock.*` et les accorde au seul rôle système `super_admin`
 * (RolesAndPermissionsSeeder les lui synchronise aussi) : aucun autre rôle ne les reçoit, elles
 * s'attribuent depuis l'écran « Rôles et permissions ». Les transferts ne dépendent pas de
 * l'activation du circuit des sorties (décision du 19/12/2026).
 *
 * Non destructive et idempotente : une permission existante n'est jamais modifiée, et
 * givePermissionTo() n'attache que les permissions que le rôle n'a pas encore.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permissions = collect(['read', 'create', 'update', 'valider', 'expedier', 'receptionner', 'annuler', 'cloturer'])
            ->map(fn (string $action) => Permission::firstOrCreate(['name' => "transferts-stock.{$action}", 'guard_name' => 'web']));

        Role::query()->whereNull('organization_id')->where('name', 'super_admin')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permissions));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /** Pas de rollback de données : les permissions ont pu être attribuées depuis. */
    public function down(): void
    {
        //
    }
};
