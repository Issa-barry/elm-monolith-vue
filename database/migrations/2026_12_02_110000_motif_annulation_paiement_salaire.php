<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Annulation d'un paiement de salaire (décision D9, docs/paie.md PAIE-011) : motif obligatoire
 * archivé avec le paiement, et permission dédiée. Valeur de départ : la permission est accordée aux
 * rôles qui payent déjà les salaires (`comptabilite.payer`), qui pouvaient jusqu'ici supprimer un
 * paiement ; ensuite seule la case de /backoffice/roles compte. Non destructive : les annulations
 * déjà archivées gardent un motif vide.
 */
return new class extends Migration
{
    private const PERMISSION = 'comptabilite.annuler_paiement_salaire';

    public function up(): void
    {
        Schema::table('paie_paiements_annules', function (Blueprint $table) {
            $table->string('motif', 500)->nullable()->after('annule_le');
        });

        Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);
        Role::query()
            ->whereHas('permissions', fn ($p) => $p->where('name', 'comptabilite.payer'))
            ->with('permissions')
            ->get()
            ->each(function (Role $role) {
                if (! $role->permissions->contains('name', self::PERMISSION)) {
                    $role->givePermissionTo(self::PERMISSION);
                }
            });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /** La permission reste : elle a pu être configurée volontairement depuis. */
    public function down(): void
    {
        Schema::table('paie_paiements_annules', function (Blueprint $table) {
            $table->dropColumn('motif');
        });
    }
};
