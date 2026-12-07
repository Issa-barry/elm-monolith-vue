<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES (pas de schéma) — crée la permission `logistique.changer_destination`
 * (changement de destination d'un transfert parti, ADR 0077, cf.
 * TransfertLogistiquePolicy::changerDestination()) et l'accorde aux rôles système
 * `admin_entreprise` et `manager`, ses préréglages (décision du 07/12/2026). Les autres rôles la
 * reçoivent depuis l'écran « Rôles et permissions » : elle n'est déduite d'aucune autre permission.
 *
 * Non destructive et idempotente : on ne fait qu'AJOUTER la permission, jamais en retirer.
 */
return new class extends Migration
{
    private const PERMISSION = 'logistique.changer_destination';

    public function up(): void
    {
        Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::query()
            ->whereNull('organization_id')
            ->whereIn('name', ['admin_entreprise', 'manager'])
            ->with('permissions')
            ->get()
            ->each(function (Role $role) {
                if (! $role->permissions->contains('name', self::PERMISSION)) {
                    $role->givePermissionTo(self::PERMISSION);
                }
            });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * Pas de rollback de données : retirer la permission romprait des rôles qui l'auraient depuis
     * configurée volontairement.
     */
    public function down(): void
    {
        //
    }
};
