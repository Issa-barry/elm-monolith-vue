<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES — réception d'un retour de livraison (ADR 0082, RETREC-012).
 *
 * Crée `ventes.receptionner_retour` et l'accorde au seul rôle système `admin_entreprise`, son
 * préréglage : sans lui, le premier retour déclaré bloquerait un véhicule que personne ne pourrait
 * débloquer. Indépendante de `ventes.enregistrer_retour` ; les autres rôles la reçoivent depuis
 * l'écran « Rôles et permissions ».
 *
 * Non destructive et idempotente : on ne fait qu'AJOUTER, jamais retirer.
 */
return new class extends Migration
{
    private const PERMISSION = 'ventes.receptionner_retour';

    public function up(): void
    {
        Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::query()
            ->whereNull('organization_id')
            ->where('name', 'admin_entreprise')
            ->with('permissions')
            ->get()
            ->each(function (Role $role) {
                if (! $role->permissions->contains('name', self::PERMISSION)) {
                    $role->givePermissionTo(self::PERMISSION);
                }
            });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /** Pas de rollback de données : la permission a pu être attribuée depuis. */
    public function down(): void
    {
        //
    }
};
