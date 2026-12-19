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
 * Non destructive et idempotente : une permission existante n'est jamais modifiée.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'transferts-stock.read',
        'transferts-stock.create',
        'transferts-stock.update',
        'transferts-stock.valider',
        'transferts-stock.expedier',
        'transferts-stock.receptionner',
        'transferts-stock.annuler',
        'transferts-stock.cloturer',
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        Role::query()
            ->whereNull('organization_id')
            ->where('name', 'super_admin')
            ->with('permissions')
            ->get()
            ->each(function (Role $role) {
                $manquantes = array_values(array_diff(self::PERMISSIONS, $role->permissions->pluck('name')->all()));
                if ($manquantes !== []) {
                    $role->givePermissionTo($manquantes);
                }
            });
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /** Pas de rollback de données : les permissions ont pu être attribuées depuis. */
    public function down(): void
    {
        //
    }
};
