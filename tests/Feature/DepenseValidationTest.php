<?php

namespace Tests\Feature;

use App\Enums\StatutDepense;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\DroitCreationDepense;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Tests du workflow de validation des dépenses :
 * - DepensePolicy::valider / rejeter : permissions `depenses.valider` / `depenses.rejeter`,
 *   jamais remplacées par `depenses.update` ni par un rôle (Super Admin : Gate::before)
 * - Plafond de montant, contrôlé séparément dans ValiderDepenseController
 *   (Super Admin seul reste sans plafond — Admin Entreprise y est soumis
 *   comme tout autre rôle, cf. section dédiée plus bas)
 * - can_valider par ligne dans l'index
 * - Rejet du validateur d'une autre org
 */
class DepenseValidationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Site $siteA;

    private Site $siteB;

    private DepenseType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();

        $this->siteA = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Agence A',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);

        $this->siteB = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Agence B',
            'type' => 'depot',
            'localisation' => 'Kindia',
        ]);

        $this->type = DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
        ]);

        foreach (['super_admin', 'admin_entreprise', 'manager'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        foreach (['depenses.read', 'depenses.create', 'depenses.update', 'depenses.valider', 'depenses.rejeter'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
    }

    /**
     * Admin Entreprise : accès automatique pour le RBAC/périmètre d'agences,
     * mais soumis au plafond de montant comme un rôle normal depuis le
     * 04/09/2026 (cf. docs/depenses-validation.md, DEPVAL-001) — contrairement
     * à Super Admin, cf. superAdminUser().
     */
    private function adminUser(?Site $site = null): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole('admin_entreprise');
        $user->givePermissionTo(['depenses.read', 'depenses.create', 'depenses.valider', 'depenses.rejeter']);
        $user->sites()->attach(($site ?? $this->siteA)->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    /**
     * Seul rôle réellement sans plafond de montant (bypass total, aucune
     * ligne DroitCreationDepense requise) — cf. DroitCreationDepenseService.
     */
    private function superAdminUser(?Site $site = null): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole('super_admin');
        $user->givePermissionTo(['depenses.read', 'depenses.create', 'depenses.valider', 'depenses.rejeter']);
        $user->sites()->attach(($site ?? $this->siteA)->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    /**
     * plafond_validation par défaut volontairement très haut : ces tests
     * couvrent le périmètre d'agences (bypass automatique inchangé pour ce
     * rôle), pas le plafond de montant (cf. section « Plafond de validation »
     * plus bas pour les tests dédiés au plafond d'Admin Entreprise).
     */
    private function droitValiderAdminEntreprise(?float $plafond = 999_999_999): DroitCreationDepense
    {
        return DroitCreationDepense::create([
            'organization_id' => $this->org->id,
            'role_name' => 'admin_entreprise',
            'perimetre' => 'toutes_agences',
            'sites' => null,
            'peut_valider' => true,
            'plafond_validation' => $plafond,
        ]);
    }

    private function managerUser(?Site $site = null): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole('manager');
        $user->givePermissionTo(['depenses.read', 'depenses.create', 'depenses.valider', 'depenses.rejeter']);
        $user->sites()->attach(($site ?? $this->siteA)->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function depenseSoumise(?Site $site = null): Depense
    {
        return Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'depense_type_id' => $this->type->id,
            'site_id' => ($site ?? $this->siteA)->id,
        ]);
    }

    /**
     * plafond_validation par défaut volontairement très haut : ces tests
     * couvrent le périmètre d'agences, pas le plafond de montant (cf. section
     * dédiée « Plafond de validation » plus bas).
     */
    private function droitValider(string $perimetre, array $sites = [], ?float $plafond = 999_999_999): DroitCreationDepense
    {
        return DroitCreationDepense::create([
            'organization_id' => $this->org->id,
            'role_name' => 'manager',
            'perimetre' => $perimetre,
            'sites' => $perimetre === 'agences_selectionnees' ? $sites : null,
            'peut_valider' => true,
            'plafond_validation' => $plafond,
        ]);
    }

    // ── Admin bypass ──────────────────────────────────────────────────────────

    public function test_admin_peut_valider_depense_sur_son_site(): void
    {
        $admin = $this->adminUser($this->siteA);
        $this->droitValiderAdminEntreprise();
        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($admin)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    public function test_admin_peut_valider_depense_autre_agence(): void
    {
        // Admin attaché à siteA, dépense sur siteB → doit quand même valider
        $admin = $this->adminUser($this->siteA);
        $this->droitValiderAdminEntreprise();
        $depense = $this->depenseSoumise($this->siteB);

        $this->actingAs($admin)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    // ── Manager — toutes_agences ──────────────────────────────────────────────

    public function test_manager_toutes_agences_peut_valider_nimporte_quel_site(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('toutes_agences');
        $depense = $this->depenseSoumise($this->siteB);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    // ── Manager — son_agence ──────────────────────────────────────────────────

    public function test_manager_son_agence_peut_valider_son_site(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('son_agence');
        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    public function test_manager_son_agence_ne_peut_pas_valider_autre_site(): void
    {
        $manager = $this->managerUser($this->siteA); // attaché à siteA
        $this->droitValider('son_agence');
        $depense = $this->depenseSoumise($this->siteB); // dépense sur siteB

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertForbidden();
    }

    // ── Manager — agences_selectionnees ───────────────────────────────────────

    public function test_manager_agences_selectionnees_peut_valider_site_autorise(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('agences_selectionnees', [$this->siteA->id]);
        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    public function test_manager_agences_selectionnees_ne_peut_pas_valider_site_non_autorise(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('agences_selectionnees', [$this->siteA->id]); // siteA autorisé, pas siteB
        $depense = $this->depenseSoumise($this->siteB);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertForbidden();
    }

    // ── Manager — sans droit ──────────────────────────────────────────────────

    public function test_manager_sans_droit_valider_recoit_403(): void
    {
        $manager = $this->managerUser($this->siteA);
        // Aucune ligne DroitCreationDepense → ne peut pas valider
        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertForbidden();
    }

    public function test_manager_avec_peut_valider_false_recoit_403(): void
    {
        $manager = $this->managerUser($this->siteA);
        DroitCreationDepense::create([
            'organization_id' => $this->org->id,
            'role_name' => 'manager',
            'perimetre' => 'toutes_agences',
            'sites' => null,
            'peut_valider' => false,
        ]);
        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertForbidden();
    }

    // ── Org isolation ─────────────────────────────────────────────────────────

    public function test_admin_autre_org_ne_peut_pas_valider(): void
    {
        $autreOrg = Organization::factory()->create();
        $autreSite = Site::create([
            'organization_id' => $autreOrg->id,
            'nom' => 'Site Autre Org',
            'type' => 'depot',
            'localisation' => 'Dakar',
        ]);
        $autreAdmin = User::factory()->create(['organization_id' => $autreOrg->id]);
        $autreAdmin->assignRole('admin_entreprise');
        $autreAdmin->givePermissionTo(['depenses.read', 'depenses.update']);
        $autreAdmin->sites()->attach($autreSite->id, ['role' => 'employe', 'is_default' => true]);

        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($autreAdmin)
            ->patch(route('depenses.valider', $depense))
            ->assertForbidden();
    }

    // ── Statut non-soumis ─────────────────────────────────────────────────────

    public function test_ne_peut_pas_valider_depense_brouillon(): void
    {
        $admin = $this->adminUser();
        $this->droitValiderAdminEntreprise();
        $depense = Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'depense_type_id' => $this->type->id,
            'site_id' => $this->siteA->id,
        ]);

        // La policy bloque (statut pas SOUMIS n'est pas dans les conditions can_valider)
        // mais le contrôleur retourne une erreur (pas 403), donc assertRedirectContains ou assertSessionHasErrors
        $this->actingAs($admin)
            ->patch(route('depenses.valider', $depense))
            ->assertSessionHasErrors(['statut']);

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::BROUILLON->value,
        ]);
    }

    // ── can_valider dans l'index ──────────────────────────────────────────────

    public function test_index_can_valider_true_pour_admin_sur_depense_soumise(): void
    {
        $admin = $this->adminUser($this->siteA);
        $this->droitValiderAdminEntreprise();
        $this->depenseSoumise($this->siteB); // site différent

        $this->actingAs($admin)
            ->get(route('depenses.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Depenses/Index')
                ->has('depenses.data', 1)
                ->where('depenses.data.0.can_valider', true)
            );
    }

    public function test_index_can_valider_false_pour_manager_sans_droit(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->depenseSoumise($this->siteA);

        $this->actingAs($manager)
            ->get(route('depenses.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.can_valider', false)
            );
    }

    public function test_index_can_valider_false_pour_depense_non_soumise(): void
    {
        $admin = $this->adminUser();
        Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'depense_type_id' => $this->type->id,
            'site_id' => $this->siteA->id,
        ]);

        $this->actingAs($admin)
            ->get(route('depenses.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.can_valider', false)
            );
    }

    // ── Plafond de validation ─────────────────────────────────────────────────

    private function depenseSoumiseMontant(float $montant, ?Site $site = null): Depense
    {
        return Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'depense_type_id' => $this->type->id,
            'site_id' => ($site ?? $this->siteA)->id,
            'montant' => $montant,
        ]);
    }

    public function test_manager_peut_valider_montant_egal_au_plafond(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('toutes_agences', plafond: 500000);
        $depense = $this->depenseSoumiseMontant(500000);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    public function test_manager_peut_valider_montant_sous_le_plafond(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('toutes_agences', plafond: 500000);
        $depense = $this->depenseSoumiseMontant(499999);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    public function test_manager_ne_peut_pas_valider_montant_au_dessus_du_plafond(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('toutes_agences', plafond: 500000);
        $depense = $this->depenseSoumiseMontant(500001);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect()
            ->assertSessionHasErrors(['montant']);

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::SOUMIS->value,
        ]);
    }

    public function test_manager_avec_plafond_non_configure_ne_peut_rien_valider(): void
    {
        // peut_valider=true mais plafond_validation NULL → deny-by-default,
        // jamais interprété comme illimité.
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('toutes_agences', plafond: null);
        $depense = $this->depenseSoumiseMontant(1);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertSessionHasErrors(['montant']);

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::SOUMIS->value,
        ]);
    }

    public function test_manager_peut_toujours_rejeter_une_depense_au_dessus_de_son_plafond(): void
    {
        // Le plafond bloque l'approbation, pas le rejet : un validateur doit
        // pouvoir renvoyer une dépense trop élevée pour lui sans escalade.
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('toutes_agences', plafond: 500000);
        $depense = $this->depenseSoumiseMontant(500001);

        $this->actingAs($manager)
            ->patch(route('depenses.rejeter', $depense), [
                'motif_rejet' => 'Non conforme',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::REJETE->value,
        ]);
    }

    public function test_super_admin_peut_valider_montant_depassant_tous_les_plafonds(): void
    {
        // Aucune ligne DroitCreationDepense pour super_admin : bypass total,
        // pas seulement "plafond élevé".
        $superAdmin = $this->superAdminUser($this->siteA);
        $depense = $this->depenseSoumiseMontant(50_000_000);

        $this->actingAs($superAdmin)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    public function test_index_can_valider_false_quand_montant_depasse_le_plafond(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('toutes_agences', plafond: 500000);
        $this->depenseSoumiseMontant(500001);

        $this->actingAs($manager)
            ->get(route('depenses.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.can_valider', false)
            );
    }

    // ── Plafond de validation — Admin Entreprise ────────────────────────────────
    // Correction 04/09/2026 : seul Super Admin reste sans plafond. Admin
    // Entreprise garde son accès automatique (RBAC + agences) mais doit
    // désormais respecter un plafond de montant comme n'importe quel rôle.

    public function test_admin_entreprise_peut_valider_montant_egal_a_son_plafond(): void
    {
        $admin = $this->adminUser($this->siteA);
        $this->droitValiderAdminEntreprise(500000);
        $depense = $this->depenseSoumiseMontant(500000);

        $this->actingAs($admin)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    public function test_admin_entreprise_ne_peut_pas_valider_montant_au_dessus_de_son_plafond(): void
    {
        $admin = $this->adminUser($this->siteA);
        $this->droitValiderAdminEntreprise(500000);
        $depense = $this->depenseSoumiseMontant(500001);

        $this->actingAs($admin)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect()
            ->assertSessionHasErrors(['montant']);

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::SOUMIS->value,
        ]);
    }

    public function test_admin_entreprise_sans_droit_configure_ne_peut_rien_valider(): void
    {
        // Aucune ligne DroitCreationDepense pour admin_entreprise : depuis le 29/11/2026 la policy
        // ne le dispense plus du périmètre (DEPVAL-001), le refus arrive donc dès l'autorisation.
        $admin = $this->adminUser($this->siteA);
        $depense = $this->depenseSoumiseMontant(1);

        $this->actingAs($admin)
            ->patch(route('depenses.valider', $depense))
            ->assertForbidden();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::SOUMIS->value,
        ]);
    }
    // ── Permissions « Dépenses — valider » / « Dépenses — rejeter » (DEPVAL-002) ──

    private function managerAvecPermissions(array $permissions): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole('manager');
        $user->givePermissionTo(['depenses.read', ...$permissions]);
        $user->sites()->attach($this->siteA->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    /** Incident prod 29/11/2026 : « Dépenses — valider » coché sans « Modifier » → 403. */
    public function test_permission_valider_sans_modifier_suffit_pour_valider(): void
    {
        $manager = $this->managerAvecPermissions(['depenses.valider']);
        $this->droitValider('toutes_agences');
        $depense = $this->depenseSoumise($this->siteB);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
    }

    public function test_modifier_sans_permission_valider_ne_permet_plus_de_valider_ni_rejeter(): void
    {
        $manager = $this->managerAvecPermissions(['depenses.update']);
        $this->droitValider('toutes_agences');
        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $depense))
            ->assertForbidden();
        $this->actingAs($manager)
            ->patch(route('depenses.rejeter', $depense), ['motif_rejet' => 'Non conforme'])
            ->assertForbidden();

        $this->actingAs($manager)
            ->get(route('depenses.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.can_valider', false)
                ->where('depenses.data.0.can_rejeter', false)
            );
    }

    public function test_valider_sans_rejeter_ne_permet_pas_de_rejeter(): void
    {
        $manager = $this->managerAvecPermissions(['depenses.valider']);
        $this->droitValider('toutes_agences');
        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($manager)
            ->get(route('depenses.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.can_valider', true)
                ->where('depenses.data.0.can_rejeter', false)
            );
        $this->actingAs($manager)
            ->get(route('depenses.show', $depense))
            ->assertInertia(fn (Assert $page) => $page
                ->where('depense.can_validate', true)
                ->where('depense.can_reject', false)
            );
        $this->actingAs($manager)
            ->patch(route('depenses.rejeter', $depense), ['motif_rejet' => 'Non conforme'])
            ->assertForbidden();
    }

    public function test_index_can_rejeter_ignore_le_plafond(): void
    {
        $manager = $this->managerUser($this->siteA);
        $this->droitValider('toutes_agences', plafond: 500000);
        $this->depenseSoumiseMontant(500001);

        $this->actingAs($manager)
            ->get(route('depenses.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.can_valider', false)
                ->where('depenses.data.0.can_rejeter', true)
            );
    }

    public function test_la_migration_accorde_valider_et_rejeter_aux_roles_qui_validaient_deja(): void
    {
        $validateur = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $validateur->givePermissionTo('depenses.update');
        $this->droitValider('toutes_agences');

        $sansDroit = Role::create(['name' => 'comptable', 'guard_name' => 'web']);
        $sansDroit->givePermissionTo('depenses.update');

        $migration = require database_path('migrations/2026_11_29_100000_backfill_permissions_valider_rejeter_depenses.php');
        $migration->up();
        $migration->up();

        $this->assertTrue($validateur->fresh()->hasPermissionTo('depenses.valider'));
        $this->assertTrue($validateur->fresh()->hasPermissionTo('depenses.rejeter'));
        $this->assertFalse($sansDroit->fresh()->hasPermissionTo('depenses.valider'));
        $this->assertFalse($sansDroit->fresh()->hasPermissionTo('depenses.rejeter'));
    }

    public function test_permission_rejeter_seule_suffit_pour_rejeter_sans_donner_valider(): void
    {
        $manager = $this->managerAvecPermissions(['depenses.rejeter']);
        $this->droitValider('toutes_agences');
        $aValider = $this->depenseSoumise($this->siteA);
        $aRejeter = $this->depenseSoumise($this->siteA);

        $this->actingAs($manager)
            ->patch(route('depenses.valider', $aValider))
            ->assertForbidden();
        $this->actingAs($manager)
            ->patch(route('depenses.rejeter', $aRejeter), ['motif_rejet' => 'Non conforme'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('depenses', ['id' => $aValider->id, 'statut' => StatutDepense::SOUMIS->value]);
        $this->assertDatabaseHas('depenses', ['id' => $aRejeter->id, 'statut' => StatutDepense::REJETE->value]);
    }

    public function test_valider_et_rejeter_ne_donnent_pas_le_droit_de_modifier(): void
    {
        $manager = $this->managerAvecPermissions(['depenses.valider', 'depenses.rejeter']);
        $this->droitValider('toutes_agences');
        $depense = Depense::factory()->rejete()->create([
            'organization_id' => $this->org->id,
            'depense_type_id' => $this->type->id,
            'site_id' => $this->siteA->id,
        ]);

        $this->actingAs($manager)->get(route('depenses.edit', $depense))->assertForbidden();
        $this->actingAs($manager)
            ->put(route('depenses.update', $depense), ['montant' => 1000])
            ->assertForbidden();
        $this->actingAs($manager)
            ->get(route('depenses.show', $depense))
            ->assertInertia(fn (Assert $page) => $page->where('depense.can_edit', false));
    }

    public function test_admin_entreprise_sans_permission_valider_ni_rejeter_recoit_403(): void
    {
        $admin = User::factory()->create(['organization_id' => $this->org->id]);
        $admin->assignRole('admin_entreprise');
        $admin->givePermissionTo(['depenses.read', 'depenses.create', 'depenses.update']);
        $admin->sites()->attach($this->siteA->id, ['role' => 'employe', 'is_default' => true]);
        $this->droitValiderAdminEntreprise();
        $depense = $this->depenseSoumise($this->siteA);

        $this->actingAs($admin)
            ->patch(route('depenses.valider', $depense))
            ->assertForbidden();
        $this->actingAs($admin)
            ->patch(route('depenses.rejeter', $depense), ['motif_rejet' => 'Non conforme'])
            ->assertForbidden();
    }

    public function test_la_migration_couvre_l_ancienne_dispense_admin_sans_jamais_accorder_modifier(): void
    {
        $admin = Role::firstOrCreate(['name' => 'admin_entreprise', 'guard_name' => 'web']);
        $this->droitValiderAdminEntreprise();

        $sansDroit = Role::create(['name' => 'comptable', 'guard_name' => 'web']);

        $migration = require database_path('migrations/2026_11_29_100000_backfill_permissions_valider_rejeter_depenses.php');
        $migration->up();

        $this->assertTrue($admin->fresh()->hasPermissionTo('depenses.valider'));
        $this->assertTrue($admin->fresh()->hasPermissionTo('depenses.rejeter'));
        $this->assertFalse($admin->fresh()->hasPermissionTo('depenses.update'));
        $this->assertFalse($sansDroit->fresh()->hasPermissionTo('depenses.valider'));
    }
}
