<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES (ADR 0084, section 7) : chaque étape d'un transfert a sa permission, et
 * `logistique.update` n'ouvre plus que la modification. Pour que personne ne perde une action :
 *  - les rôles qui ont `logistique.update` (rôles système et rôles des organisations) reçoivent le
 *    chargement, la réception et l'annulation, qu'ils faisaient déjà ;
 *  - `admin_entreprise`, seul rôle qui approuvait une réception, reçoit son approbation.
 *
 * Non destructive et idempotente : ajouts seulement. `logistique.cloturer` n'est plus proposée à
 * l'écran des rôles mais reste en base.
 */
return new class extends Migration
{
    private const ETAPES = ['logistique.valider_chargement', 'logistique.valider_reception', 'logistique.annuler'];

    private const APPROBATION = 'logistique.approuver_reception';

    public function up(): void
    {
        foreach ([...self::ETAPES, self::APPROBATION] as $nom) {
            Permission::firstOrCreate(['name' => $nom, 'guard_name' => 'web']);
        }
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Role::query()
            ->whereHas('permissions', fn ($q) => $q->where('name', 'logistique.update'))
            ->with('permissions')
            ->get()
            ->each(fn (Role $role) => $this->ajouter($role, self::ETAPES));

        Role::query()
            ->where('name', 'admin_entreprise')
            ->with('permissions')
            ->get()
            ->each(fn (Role $role) => $this->ajouter($role, [self::APPROBATION]));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /** Pas de retour arrière : retirer ces permissions romprait des rôles configurés depuis. */
    public function down(): void
    {
        //
    }

    /** @param  list<string>  $permissions */
    private function ajouter(Role $role, array $permissions): void
    {
        $manquantes = array_values(array_diff($permissions, $role->permissions->pluck('name')->all()));

        if ($manquantes !== []) {
            $role->givePermissionTo($manquantes);
        }
    }
};
