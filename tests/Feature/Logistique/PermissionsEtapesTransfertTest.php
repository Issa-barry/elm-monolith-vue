<?php

namespace Tests\Feature\Logistique;

use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\Organization;
use App\Models\Site;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Support\Permissions\PermissionCatalog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Pennant\Feature;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Chaque étape d'un transfert a sa permission et son site (ADR 0084, section 7, critères 6 et 7) :
 * aucune permission n'en implique une autre, aucun rôle n'en dispense.
 */
class PermissionsEtapesTransfertTest extends TestCase
{
    use RefreshDatabase;

    private const TOUTES = [
        'logistique.update', 'logistique.valider_chargement', 'logistique.valider_reception',
        'logistique.approuver_reception', 'logistique.annuler',
    ];

    private Organization $org;

    private Site $source;

    private Site $destination;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(ModuleFeature::LOGISTIQUE);
        $this->source = $this->site('Source');
        $this->destination = $this->site('Destination');
    }

    /** @return array<string, array{0: string, 1: StatutTransfert, 2: string, 3: string}> */
    public static function etapesProvider(): array
    {
        return [
            'modifier' => ['update', StatutTransfert::BROUILLON, 'logistique.update', 'source'],
            'démarrer le chargement' => ['avancerStatut', StatutTransfert::BROUILLON, 'logistique.valider_chargement', 'source'],
            'valider le chargement' => ['avancerStatut', StatutTransfert::CHARGEMENT, 'logistique.valider_chargement', 'source'],
            'réceptionner' => ['avancerStatut', StatutTransfert::TRANSIT, 'logistique.valider_reception', 'destination'],
            'approuver la réception' => ['validerReceptionAdmin', StatutTransfert::RECEPTION, 'logistique.approuver_reception', 'destination'],
            'annuler' => ['annuler', StatutTransfert::CHARGEMENT, 'logistique.annuler', 'source'],
        ];
    }

    #[DataProvider('etapesProvider')]
    public function test_l_etape_exige_sa_permission_et_aucune_autre_ne_la_remplace(string $action, StatutTransfert $statut, string $permission, string $cote): void
    {
        $transfert = $this->transfert($statut);
        $site = $cote === 'source' ? $this->source : $this->destination;

        $this->assertTrue($this->compte([$permission], $site)->can($action, $transfert));

        $autres = array_values(array_diff(self::TOUTES, [$permission]));
        $this->assertFalse($this->compte($autres, $site)->can($action, $transfert));
        $this->assertFalse($this->compte([], $site, User::ROLE_SUPERVISEUR)->can($action, $transfert), 'Le rôle superviseur ne dispense pas de la permission.');
    }

    #[DataProvider('etapesProvider')]
    public function test_l_etape_se_fait_sur_son_site_sauf_pour_qui_agit_partout(string $action, StatutTransfert $statut, string $permission, string $cote): void
    {
        $transfert = $this->transfert($statut);
        $autreSite = $cote === 'source' ? $this->destination : $this->source;

        $this->assertFalse($this->compte([$permission], $autreSite)->can($action, $transfert));
        $this->assertTrue($this->compte([$permission], $autreSite, User::ROLE_SUPERVISEUR)->can($action, $transfert));
    }

    #[DataProvider('etapesProvider')]
    public function test_l_etape_est_refusee_dans_une_autre_organisation(string $action, StatutTransfert $statut, string $permission, string $cote): void
    {
        $transfert = $this->transfert($statut);
        $autre = Organization::factory()->create();
        $intrus = User::factory()->create(['organization_id' => $autre->id]);
        $intrus->assignRole('admin_entreprise');

        $this->assertFalse($intrus->can($action, $transfert));
    }

    public function test_un_transfert_receptionne_ou_cloture_n_avance_jamais_a_la_main(): void
    {
        $admin = $this->compte(self::TOUTES, $this->source, 'admin_entreprise');

        foreach ([StatutTransfert::RECEPTION, StatutTransfert::CLOTURE] as $statut) {
            $this->assertFalse($admin->can('avancerStatut', $this->transfert($statut)));
        }
    }

    public function test_l_annulation_s_arrete_au_depart(): void
    {
        $admin = $this->compte(self::TOUTES, $this->source, 'admin_entreprise');

        foreach ([StatutTransfert::TRANSIT, StatutTransfert::RECEPTION, StatutTransfert::CLOTURE] as $statut) {
            $this->assertFalse($admin->can('annuler', $this->transfert($statut)));
        }
    }

    /** Le retrait de l'approbation à l'administrateur est respecté : la permission, jamais le rôle. */
    public function test_le_serveur_refuse_l_approbation_sans_la_permission_meme_a_un_administrateur(): void
    {
        Role::findByName('admin_entreprise', 'web')->revokePermissionTo('logistique.approuver_reception');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $transfert = $this->transfert(StatutTransfert::RECEPTION);

        $this->actingAs($this->compte([], $this->destination, 'admin_entreprise'))
            ->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'accord'])
            ->assertForbidden();

        $this->assertNull($transfert->fresh()->validation_reception);
    }

    public function test_le_catalogue_propose_les_etapes_et_plus_la_cloture_manuelle(): void
    {
        $catalogue = PermissionCatalog::allPermissionNames();

        foreach (self::TOUTES as $permission) {
            $this->assertContains($permission, $catalogue);
        }
        $this->assertNotContains('logistique.cloturer', $catalogue);
    }

    // ── Migration des rôles ───────────────────────────────────────────────────

    public function test_la_migration_garde_a_chacun_les_actions_qu_il_faisait(): void
    {
        $etapes = ['logistique.valider_chargement', 'logistique.valider_reception', 'logistique.annuler'];
        $nouvelles = [...$etapes, 'logistique.approuver_reception'];
        $cloturer = Permission::firstOrCreate(['name' => 'logistique.cloturer', 'guard_name' => 'web']);
        Role::query()->get()->each(fn (Role $role) => $role->revokePermissionTo($nouvelles));
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $modifie = Role::create(['name' => 'chef_depot_test', 'guard_name' => 'web']);
        $modifie->givePermissionTo(['logistique.read', 'logistique.update', $cloturer]);
        $lecteur = Role::create(['name' => 'lecteur_test', 'guard_name' => 'web']);
        $lecteur->givePermissionTo('logistique.read');

        $migration = require database_path('migrations/2027_01_02_100100_repartir_permissions_logistique_par_etape.php');
        $migration->up();
        $migration->up();

        $this->assertEqualsCanonicalizing(
            ['logistique.read', 'logistique.update', 'logistique.cloturer', ...$etapes],
            $modifie->fresh()->permissions->pluck('name')->all(),
        );
        $this->assertSame(['logistique.read'], $lecteur->fresh()->permissions->pluck('name')->all());
        $this->assertTrue(Role::findByName('admin_entreprise', 'web')->hasPermissionTo('logistique.approuver_reception'));
        $this->assertSame(1, Permission::where('name', 'logistique.approuver_reception')->count());
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    private function transfert(StatutTransfert $statut): TransfertLogistique
    {
        return TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'statut' => $statut,
            'created_by' => User::factory()->create(['organization_id' => $this->org->id])->id,
        ]);
    }

    /** @param  list<string>  $permissions */
    private function compte(array $permissions, Site $site, ?string $role = null): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        if ($role !== null) {
            $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));
        }
        $user->givePermissionTo($permissions);
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user->fresh();
    }
}
