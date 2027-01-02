<?php

namespace Tests\Unit;

use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Support\Permissions\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserTest extends TestCase
{
    use RefreshDatabase;

    // ── Attribut name ─────────────────────────────────────────────────────────

    public function test_name_combines_prenom_and_nom(): void
    {
        $user = User::factory()->create(['prenom' => 'Mamadou', 'nom' => 'BARRY']);

        $this->assertSame('Mamadou BARRY', $user->name);
    }

    public function test_name_trims_whitespace_when_prenom_empty(): void
    {
        $user = User::factory()->create(['prenom' => '', 'nom' => 'DIALLO']);

        $this->assertSame('DIALLO', $user->name);
    }

    public function test_name_trims_whitespace_when_nom_empty(): void
    {
        $user = User::factory()->create(['prenom' => 'Alpha', 'nom' => '']);

        $this->assertSame('Alpha', $user->name);
    }

    // ── isSuperAdmin ──────────────────────────────────────────────────────────

    public function test_is_super_admin_returns_true_for_super_admin_role(): void
    {
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole('super_admin');

        $this->assertTrue($user->isSuperAdmin());
    }

    public function test_is_super_admin_returns_false_for_other_roles(): void
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole('manager');

        $this->assertFalse($user->isSuperAdmin());
    }

    public function test_is_super_admin_returns_false_for_user_without_role(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);

        $this->assertFalse($user->isSuperAdmin());
    }

    // ── permissionsMap ────────────────────────────────────────────────────────

    /**
     * 179 était le compte de l'ANCIENNE liste locale de permissionsMap() (37 ressources — sans
     * `tresorerie`, oublié — × 4 actions + 31 standalone sur les 40 réellement seedées). Depuis
     * la refonte du 2026-09-06, permissionsMap() consomme PermissionCatalog — la même source de
     * vérité que les contrôleurs Role\* et le seeder — et couvre donc les 38 ressources × 4 actions + 42
     * permissions standalone réellement définies (192 + `communications.read` puis
     * `communications.manage`, ajoutées le 07/09/2026 pour le monitoring et le paramétrage
     * Communications) = 194, puis `ventes.valider_reception` (13/09/2026, séparation des
     * permissions de workflow vente — cf. CommandeVentePolicy) = 195, puis `ventes.exporter`
     * (15/09/2026, bouton "Exporter" de Ventes/Index.vue — cf. ExportCommandeVenteController) = 196,
     * puis `tresorerie.verser` (19/09/2026, versement d'une caisse dédiée à un agent vers la caisse
     * de l'agence — cf. CompteTresoreriePolicy) = 197, puis `tresorerie.valider_supports`
     * (19/09/2026, validation d'un support de trésorerie avant usage — cf. CompteTresoreriePolicy) = 198,
     * puis `ventes.enregistrer_retour` (23/09/2026, retour de livraison avant encaissement — cf.
     * CommandeVentePolicy::enregistrerRetour()) = 199, puis `ventes.annuler_exceptionnel` (24/09/2026,
     * annulation exceptionnelle d'une commande saisie par erreur — cf. AnnulationExceptionnelleService) = 200,
     * puis `rapports.read_own` et `rapports.read` (26/09/2026, rapport d'activité et « Ma situation » —
     * cf. RapportPerimetreResolver) = 202, puis `factures.encaisser_autre_agence` (29/09/2026, encaisser
     * dans son agence une commande d'une autre agence — cf. AgenceEncaissementResolver, ADR 0012) = 203,
     * puis `tresorerie.designer_principale` (02/10/2026, transfert de la trésorerie principale depuis le
     * formulaire Site — cf. SiteFormSupport::resoudreTresoreriePrincipale(), ADR 0017) = 204, puis
     * `ventes.precommander` (04/10/2026, création d'une précommande — cf. ADR 0019) = 205, puis les cinq
     * permissions du cycle de vie des précommandes (préparer, valider le retrait, rembourser, annuler
     * avant et après préparation — ADR 0019 lot 2) = 210, puis `ventes.changer_mode_remise`
     * (05/10/2026, retrait ↔ livraison avant le chargement — ADR 0019, D16) = 211. Achats et factures
     * fournisseurs (ADR 0021, 0022, 0024) portent ensuite le total à 220, puis
     * `sites.lecture_toutes_agences` (10/10/2026, consultation des données de toutes les agences —
     * cf. User::voitToutesLesAgences(), ADR 0025) = 221, puis `tresorerie.supprimer_supports` (15/10/2026,
     * suppression d'un support resté en brouillon — cf. CompteTresoreriePolicy::supprimer(), ADR 0028) = 222,
     * puis `logistique.enregistrer_retour` (16/10/2026, retour au site source d'une marchandise
     * transférée — cf. TransfertLogistiquePolicy::enregistrerRetour(), ADR 0029) = 223, puis
     * `encaissements.surveiller` et `encaissements.traiter_anomalies` (24/10/2026, contrôle des
     * encaissements — cf. ControleEncaissementsController, ADR 0036) = 225, puis
     * `rh-employes.donnees_sensibles`, `rh-remunerations.read` et `rh-referentiels.gerer`
     * (27/10/2026, dossier salarié — cf. EmployeController, ContratController, docs/rh-employes-identite.md) = 228,
     * puis `imports-rh.create` et `imports-rh.read` (27/10/2026, import des dossiers et contrats RH —
     * cf. ImportRhPolicy, docs/import-dossiers-rh.md) = 230, puis la ressource `rh-types-remuneration`
     * (4 actions) et `rh-types-remuneration.valider` (28/10/2026, primes et avantages — cf.
     * TypeRemunerationService, ADR 0038) = 235, puis la ressource `rh-affectations-remuneration`
     * (4 actions), `rh-affectations-remuneration.valider` et les 4 droits `rh-transmissions-paie.*`
     * (29/10/2026, primes des salariés et transmission de paie — ADR 0039, ADR 0040) = 244, puis
     * `ventes.regulariser_apres_encaissement` (30/10/2026, régularisation d'une vente déjà
     * encaissée — cf. CommandeVentePolicy::regulariserApresEncaissement(), ADR 0043) + 2 (parrains.read,
     * rattachements-comptes.gerer — ADR 0050) = 247, puis les 5 droits `contacts.*` du référentiel
     * Contacts (06/11/2026, ADR 0060 — pas de `contacts.delete`) = 252, puis
     * `commissions.configurer_agences_payeuses` (07/11/2026, Paramètres → Agences payeuses, ADR 0061) = 253,
     * puis `contacts.fusionner` (11/11/2026, fusion manuelle des fiches, ADR 0060 lot 9b) = 254,
     * puis `depenses.lecture_toutes_agences` (15/11/2026, dépenses visibles par agence, ADR 0065) = 255,
     * puis `clients.qualifier` (16/11/2026, qualification commerciale d'un client créé à l'inscription, ADR 0066) = 256,
     * puis les 4 droits `rh-absences.*` (23/11/2026, absences des salariés — pas de suppression, une
     * absence s'annule ; docs/rh-absences.md, ADR 0070) = 260,
     * puis `rh-soldes-paie.read` (02/12/2026, écran RH → Soldes de retenues, ADR 0075 PAIE-010) et
     * `comptabilite.annuler_paiement_salaire` (02/12/2026, annulation motivée d'un paiement de salaire,
     * décision D9, PAIE-011) = 262,
     * puis `logistique.changer_destination` (07/12/2026, changement de destination d'un transfert parti,
     * ADR 0077) = 263,
     * puis `produits.ouvrir_valorisation` (15/12/2026, ouverture de la valorisation au CUMP,
     * ADR 0079) = 264,
     * puis `logistique.regulariser_ecarts`, `logistique.regulariser_ecarts_sans_provenance` et
     * `logistique.annuler_regularisation` (18/12/2026, régularisation des écarts, ADR 0081) = 267,
     * puis les 8 droits `sorties-stock.*` (18/12/2026, circuit des bons de sortie, ADR 0079 lot 3) = 275,
     * puis les 8 droits `transferts-stock.*` (19/12/2026, transferts de stock, ADR 0079 lot 5) = 283,
     * puis `ventes.receptionner_retour` (26/12/2026, réception d'un retour de livraison, ADR 0082) = 284,
     * puis `logistique.annuler` et `logistique.approuver_reception`, moins `logistique.cloturer`
     * (02/01/2027, une permission par étape d'un transfert, ADR 0084) = 285.
     */
    public function test_permissions_map_returns_211_keys(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);

        $map = $user->permissionsMap();

        $this->assertCount(PermissionCatalog::totalCount(), $map);
        $this->assertCount(285, $map);

        // Les derniers ajouts, nommément : une permission perdue à une fusion est désignée par son nom.
        foreach ([
            'logistique.regulariser_ecarts',
            'logistique.regulariser_ecarts_sans_provenance',
            'logistique.annuler_regularisation',
            'sorties-stock.read',
            'sorties-stock.create',
            'sorties-stock.update',
            'sorties-stock.valider',
            'sorties-stock.remettre',
            'sorties-stock.annuler',
            'sorties-stock.retour',
            'sorties-stock.activer',
            'transferts-stock.read',
            'transferts-stock.create',
            'transferts-stock.update',
            'transferts-stock.valider',
            'transferts-stock.expedier',
            'transferts-stock.receptionner',
            'transferts-stock.annuler',
            'transferts-stock.cloturer',
            'ventes.receptionner_retour',
        ] as $permission) {
            $this->assertArrayHasKey($permission, $map);
        }
    }

    public function test_permissions_map_keys_follow_resource_dot_action_format(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);

        $map = $user->permissionsMap();

        $this->assertArrayHasKey('users.read', $map);
        $this->assertArrayHasKey('users.create', $map);
        $this->assertArrayHasKey('users.update', $map);
        $this->assertArrayHasKey('users.delete', $map);
        $this->assertArrayHasKey('clients.read', $map);
        $this->assertArrayHasKey('ventes.create', $map);
        $this->assertArrayHasKey('ventes.prix.update', $map);
        $this->assertArrayHasKey('categories.read', $map);
        $this->assertArrayHasKey('options.read', $map);
    }

    public function test_permissions_map_all_true_for_super_admin(): void
    {
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole('super_admin');

        $map = $user->permissionsMap();

        foreach ($map as $key => $value) {
            $this->assertTrue($value, "Expected {$key} to be true for super_admin");
        }
    }

    public function test_permissions_map_respects_individual_permissions(): void
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'users.read', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'clients.read', 'guard_name' => 'web']);

        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole('manager');
        $user->givePermissionTo(['users.read', 'clients.read']);

        $map = $user->permissionsMap();

        $this->assertTrue($map['users.read']);
        $this->assertTrue($map['clients.read']);
        $this->assertFalse($map['users.create']);
        $this->assertFalse($map['users.delete']);
    }

    public function test_permissions_map_all_false_for_user_without_permissions(): void
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole('manager');

        $map = $user->permissionsMap();

        foreach ($map as $key => $value) {
            $this->assertFalse($value, "Expected {$key} to be false for user without permissions");
        }
    }

    // ── Relation organization ─────────────────────────────────────────────────

    public function test_organization_relation_returns_correct_organization(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);

        $this->assertInstanceOf(Organization::class, $user->organization);
        $this->assertEquals($org->id, $user->organization->id);
    }

    public function test_user_belongs_to_organization(): void
    {
        $org1 = Organization::factory()->create();
        $org2 = Organization::factory()->create();

        $user1 = User::factory()->create(['organization_id' => $org1->id]);
        $user2 = User::factory()->create(['organization_id' => $org2->id]);

        $this->assertNotEquals($user1->organization->id, $user2->organization->id);
    }

    // ── Relation sites ────────────────────────────────────────────────────────

    public function test_sites_relation_returns_attached_sites(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $site = Site::create([
            'organization_id' => $org->id,
            'nom' => 'Dépôt Central',
            'type' => 'depot',
        ]);

        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        $this->assertCount(1, $user->sites);
        $this->assertEquals($site->id, $user->sites->first()->id);
    }

    public function test_sites_pivot_includes_is_default_and_role(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $site = Site::create([
            'organization_id' => $org->id,
            'nom' => 'Agence Nord',
            'type' => 'agence',
        ]);

        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        $pivot = $user->sites()->withPivot('role', 'is_default')->first()->pivot;
        $this->assertEquals('employe', $pivot->role instanceof \BackedEnum ? $pivot->role->value : $pivot->role);
        $this->assertTrue((bool) $pivot->is_default);
    }

    public function test_default_site_query_returns_only_default(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $site1 = Site::create(['organization_id' => $org->id, 'nom' => 'Site A', 'type' => 'depot']);
        $site2 = Site::create(['organization_id' => $org->id, 'nom' => 'Site B', 'type' => 'agence']);

        $user->sites()->attach($site1->id, ['role' => 'employe', 'is_default' => true]);
        $user->sites()->attach($site2->id, ['role' => 'employe', 'is_default' => false]);

        $default = $user->sites()->wherePivot('is_default', true)->first();

        $this->assertNotNull($default);
        $this->assertEquals($site1->id, $default->id);
    }

    // ── Casts ─────────────────────────────────────────────────────────────────

    public function test_is_active_is_cast_to_boolean(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create([
            'organization_id' => $org->id,
            'is_active' => true,
        ]);

        $this->assertIsBool($user->is_active);
        $this->assertTrue($user->is_active);
    }

    public function test_is_active_defaults_behavior_on_factory(): void
    {
        $org = Organization::factory()->create();
        $active = User::factory()->create(['organization_id' => $org->id, 'is_active' => true]);
        $inactive = User::factory()->create(['organization_id' => $org->id, 'is_active' => false]);

        $this->assertTrue($active->is_active);
        $this->assertFalse($inactive->is_active);
    }
}
