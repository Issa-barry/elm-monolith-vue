<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES — permission de l'écran RH → Soldes de retenues (ADR 0075).
 * Valeur de départ accordée une fois aux administrateurs et aux rôles qui lisent déjà la
 * transmission de paie ou la Comptabilité (ceux qui suivent les retenues aujourd'hui). Ensuite seule
 * la case de /backoffice/roles → RH & Paie → Soldes de retenues compte. Non destructive et idempotente.
 */
return new class extends Migration
{
    private const PERMISSION = 'rh-soldes-paie.read';

    public function up(): void
    {
        Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::query()
            ->where(fn ($q) => $q->whereIn('name', ['super_admin', 'admin_entreprise'])
                ->orWhereHas('permissions', fn ($p) => $p->whereIn('name', ['rh-transmissions-paie.read', 'comptabilite.read'])))
            ->with('permissions')
            ->get()
            ->each(function (Role $role) {
                if (! $role->permissions->contains('name', self::PERMISSION)) {
                    $role->givePermissionTo(self::PERMISSION);
                }
            });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /** Pas de rollback de données : la permission a pu être configurée volontairement depuis. */
    public function down(): void
    {
        //
    }
};
