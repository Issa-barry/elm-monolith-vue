<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES (pas de schéma) — crée les trois permissions de la régularisation des écarts
 * de transfert (ADR 0081, section 9 ; cf. TransfertLogistiquePolicy::deciderRegularisation() et
 * compenserRegularisation()) et les accorde au seul rôle système `admin_entreprise`, son préréglage.
 * Indépendantes : aucune n'est déduite d'une autre permission ; les autres rôles les reçoivent
 * depuis l'écran « Rôles et permissions ».
 *
 * Non destructive et idempotente : on ne fait qu'AJOUTER, jamais retirer.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'logistique.regulariser_ecarts',
        'logistique.regulariser_ecarts_sans_provenance',
        'logistique.annuler_regularisation',
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        Role::query()
            ->whereNull('organization_id')
            ->where('name', 'admin_entreprise')
            ->with('permissions')
            ->get()
            ->each(function (Role $role) {
                foreach (self::PERMISSIONS as $permission) {
                    if (! $role->permissions->contains('name', $permission)) {
                        $role->givePermissionTo($permission);
                    }
                }
            });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * Pas de rollback de données : retirer les permissions romprait des rôles qui les auraient
     * depuis configurées volontairement.
     */
    public function down(): void
    {
        //
    }
};
