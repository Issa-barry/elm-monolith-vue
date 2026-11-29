<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES — valider et rejeter une dépense dépendent désormais des cases « Dépenses —
 * valider » et « Dépenses — rejeter » (docs/depenses-validation.md, DEPVAL-002), et non plus de
 * « Modifier » (`depenses.update`), et l'administrateur entreprise n'en est plus dispensé. Pour ne
 * retirer ce droit à personne, les deux permissions sont accordées une fois aux rôles qui validaient
 * déjà : une ligne `droit_creation_depenses` avec `peut_valider` (dans l'organisation du rôle, ou
 * dans n'importe quelle organisation pour un rôle système) ET `depenses.update` ou le rôle
 * `admin_entreprise` (ancienne dispense de DepensePolicy). `depenses.update` n'est jamais accordé.
 * Non destructive et idempotente.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['depenses.valider', 'depenses.rejeter'];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        Role::query()
            ->where(fn ($q) => $q
                ->where('name', 'admin_entreprise')
                ->orWhereHas('permissions', fn ($p) => $p->where('name', 'depenses.update')))
            ->with('permissions')
            ->get()
            ->filter(fn (Role $role) => DB::table('droit_creation_depenses')
                ->where('role_name', $role->name)
                ->where('peut_valider', true)
                ->when($role->organization_id, fn ($q, $orgId) => $q->where('organization_id', $orgId))
                ->exists())
            ->each(function (Role $role) {
                foreach (self::PERMISSIONS as $permission) {
                    if (! $role->permissions->contains('name', $permission)) {
                        $role->givePermissionTo($permission);
                    }
                }
            });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /** Pas de rollback de données : les permissions ont pu être configurées volontairement depuis. */
    public function down(): void
    {
        //
    }
};
