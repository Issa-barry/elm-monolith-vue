<?php

use App\Models\Organization;
use App\Models\RegleValidationRole;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Migration de DONNÉES — sorties de stock (ADR 0079, lot 3).
 *
 * - Crée les permissions `sorties-stock.*` et les accorde au seul rôle système `super_admin`
 *   (RolesAndPermissionsSeeder les lui synchronise aussi) : aucun autre rôle ne les reçoit, elles
 *   s'attribuent depuis l'écran « Rôles et permissions ».
 * - Crée pour chaque organisation la règle de départ du domaine `sorties_stock` (P-DEF, validé le
 *   18/12/2026) : super administrateur, toutes les agences, sans limite, sans auto-validation.
 *   Aucune règle pour les autres rôles.
 *
 * N'active le circuit des sorties pour aucune organisation : l'activation reste un acte explicite,
 * daté et journalisé (ActivationSortiesStockService).
 *
 * Non destructive et idempotente : une permission ou une règle existante n'est jamais modifiée.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'sorties-stock.read',
        'sorties-stock.create',
        'sorties-stock.update',
        'sorties-stock.valider',
        'sorties-stock.remettre',
        'sorties-stock.annuler',
        'sorties-stock.retour',
        'sorties-stock.activer',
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

        Organization::query()->select('id')->chunkById(200, function ($organizations) {
            foreach ($organizations as $org) {
                RegleValidationRole::provisionnerSortiesStockParDefaut($org->id);
            }
        });
    }

    /** Pas de rollback de données : permissions et règles ont pu être utilisées depuis. */
    public function down(): void
    {
        //
    }
};
