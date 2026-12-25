<?php

namespace Database\Seeders;

use App\Models\Categorie;
use App\Models\Organization;
use App\Models\Personne;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\Site;
use App\Models\User;
use App\Models\UserAuthIdentity;
use App\Models\VarianteStock;
use App\Services\MatriculeService;
use App\Services\ProduitService;
use App\Services\RoleNamingService;
use App\Services\Stock\ActivationSortiesStockService;
use App\Services\Stock\ValorisationStockService;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * E2E uniquement : appelé par DatabaseSeeder seulement quand APP_ENV=e2e, jamais en local ni en
 * production. Prépare le parcours des plafonds de validation des sorties de stock
 * (tests/e2e/sorties-stock-plafond.spec.ts, ADR 0079, SOR-006) :
 *
 * - un rôle propre à l'organisation « Responsable sorties E2E » (consulter, demander, valider les
 *   sorties), SANS règle de validation : le parcours la règle lui-même dans Paramètres ;
 * - un compte de ce rôle rattaché à Matoto seulement (numéro fictif) ;
 * - un pneu valorisé (coût moyen 100 000 GNF) d'une catégorie qui autorise la sortie vers un
 *   véhicule, en stock à Matoto ;
 * - le circuit des sorties activé (DST-009), par le service de production.
 *
 * Idempotent : ne recrée rien de ce qui existe déjà.
 */
class SortiesStockE2eSeeder extends Seeder
{
    public const ROLE_LABEL = 'Responsable sorties E2E';

    public const TELEPHONE = '+224600000301';

    public const PRODUIT = 'Pneu E2E sorties';

    private const SITE = 'Matoto';

    private const TELEPHONE_ADMIN = '+33758855039';

    private const PASSWORD = 'Staff@2025';

    private const STOCK = 1000;

    private const COUT_MOYEN = '100000';

    private const PERMISSIONS = ['sorties-stock.read', 'sorties-stock.create', 'sorties-stock.valider'];

    public function run(RoleNamingService $nommage, ProduitService $produits, ActivationSortiesStockService $activation): void
    {
        $org = Organization::where('slug', 'elm')->first();
        $admin = UserAuthIdentity::resoudre(UserAuthIdentity::TYPE_TELEPHONE, Personne::normaliserTelephone(self::TELEPHONE_ADMIN));
        if (! $org || ! $admin) {
            return;
        }
        $site = Site::where('organization_id', $org->id)->where('nom', self::SITE)->firstOrFail();

        $role = Role::query()->where('organization_id', $org->id)->where('label', self::ROLE_LABEL)->first()
            ?? Role::query()->create([
                'organization_id' => $org->id,
                'name' => $nommage->technicalName(self::ROLE_LABEL),
                'label' => self::ROLE_LABEL,
                'code' => $nommage->uniqueTrinome(self::ROLE_LABEL, $org->id),
                'guard_name' => 'web',
            ]);
        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role->givePermissionTo(self::PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $personne = Personne::resoudreOuCreer($org->id, [
            'prenom' => 'Responsable',
            'nom' => 'SORTIES E2E',
            'telephone' => self::TELEPHONE,
            'code_pays' => 'GN',
            'pays' => 'Guinée',
            'code_phone_pays' => '+224',
        ]);
        $user = User::updateOrCreate(['personne_id' => $personne->id], ['password' => self::PASSWORD, 'organization_id' => $org->id]);
        $user->authIdentities()->updateOrCreate(['type' => UserAuthIdentity::TYPE_TELEPHONE], [
            'value' => self::TELEPHONE,
            'normalized_value' => Personne::normaliserTelephone(self::TELEPHONE),
            'verified_at' => now(),
            'is_primary' => true,
        ]);
        $user->syncRoles([$role]);
        $user->sites()->syncWithoutDetaching([$site->id => ['role' => 'employe', 'is_default' => true]]);
        app(MatriculeService::class)->assignForUser($user);

        if (! Produit::where('organization_id', $org->id)->where('nom', self::PRODUIT)->exists()) {
            $categorie = Categorie::firstOrCreate(
                ['organization_id' => $org->id, 'nom' => 'Pièces véhicule E2E'],
                ['sorties_autorisees' => 'vehicule'],
            );
            $produit = $produits->creer([
                'organization_id' => $org->id,
                'nom' => self::PRODUIT,
                'produit_type_id' => ProduitType::where('organization_id', $org->id)->where('code', 'materiel')->value('id'),
                'statut' => 'actif',
                'prix_achat' => (int) self::COUT_MOYEN,
            ]);
            $produit->updateQuietly(['categorie_id' => $categorie->id]);
            $variante = $produit->variantePrincipale()->firstOrFail();
            VarianteStock::create([
                'organization_id' => $org->id,
                'produit_variante_id' => $variante->id,
                'site_id' => $site->id,
                'qte_stock' => self::STOCK,
            ]);
            ValorisationStockService::ouvrir($variante, self::COUT_MOYEN, 'Inventaire initial', 'Jeu de données E2E', self::STOCK, $admin);
        }

        $activation->activer($org, $admin);
    }
}
