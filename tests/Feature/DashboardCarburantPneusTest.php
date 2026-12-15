<?php

namespace Tests\Feature;

use App\Enums\CategorieDepense;
use App\Enums\StatutDepense;
use App\Features\TableauDeBordFeature;
use App\Models\CommandeVente;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\Depenses\TableauDeBordCarburantPneusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Tableau de bord Stat-Carburant & Pneus (docs/tableau-de-bord-carburant-pneus.md) : types suivis
 * par code exact, validées seules dans les montants (soumises à part), rubriques jamais mélangées,
 * période sur `date_depense`, filtres agence et véhicule, périmètre DepensePerimetre, classement par
 * véhicule et historique paginé.
 */
class DashboardCarburantPneusTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Site $matoto;

    private Site $cba;

    private User $auteur;

    /** @var array<string, DepenseType> */
    private array $types = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Dimanche 22 novembre 2026 : « Ce mois » = du 1er au 22 novembre.
        Carbon::setTestNow('2026-11-22 10:00:00');

        $this->org = Organization::factory()->create();
        // Désactivé par défaut (ADR 0071) : refus couvert par TableauxDeBordActivationTest.
        Feature::for($this->org)->activate(TableauDeBordFeature::CARBURANT_PNEUS);
        $this->matoto = $this->site('Matoto');
        $this->cba = $this->site('Cba');
        $this->auteur = User::factory()->create(['organization_id' => $this->org->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function site(string $nom, ?Organization $org = null): Site
    {
        return Site::create([
            'organization_id' => ($org ?? $this->org)->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    private function type(string $code, ?string $libelle = null, CategorieDepense $categorie = CategorieDepense::VEHICULE, ?Organization $org = null): DepenseType
    {
        $org ??= $this->org;

        return $this->types[$org->id.'|'.$code] ??= DepenseType::factory()->create([
            'organization_id' => $org->id,
            'code' => $code,
            'libelle' => $libelle ?? strtoupper($code),
            'categorie' => $categorie->value,
        ]);
    }

    private function vehicule(string $nom, ?Organization $org = null): Vehicule
    {
        return Vehicule::factory()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'nom_vehicule' => $nom,
        ]);
    }

    private function depense(
        string $code,
        int $montant,
        StatutDepense $statut = StatutDepense::VALIDE,
        string $date = '2026-11-10',
        ?Vehicule $vehicule = null,
        ?Site $site = null,
        ?User $auteur = null,
        array $attributs = [],
    ): Depense {
        $type = $this->type($code, categorie: $code === 'carburant_groupe' || $code === 'carburant_2' ? CategorieDepense::INTERNE : CategorieDepense::VEHICULE);

        return Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => ($auteur ?? $this->auteur)->id,
            'depense_type_id' => $type->id,
            'site_id' => ($site ?? $this->matoto)->id,
            'beneficiaire_type' => $vehicule ? CategorieDepense::VEHICULE->value : null,
            'beneficiaire_id' => $vehicule?->id,
            'montant' => $montant,
            'date_depense' => $date,
            'statut' => $statut->value,
            ...$attributs,
        ]);
    }

    private function staff(array $permissions, ?Site $site = null, string $role = 'manager'): User
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole($role);

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            $user->givePermissionTo($permission);
        }

        $user->sites()->attach(($site ?? $this->matoto)->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function admin(): User
    {
        return $this->staff(['depenses.read'], $this->matoto, 'admin_entreprise');
    }

    private function page(User $user, array $parametres = []): array
    {
        $reponse = $this->actingAs($user)->get(route('dashboard.carburant-pneus', $parametres));
        $reponse->assertOk()->assertSessionHasNoErrors();

        return $reponse->viewData('page')['props'];
    }

    // ── Montants, statuts et types ────────────────────────────────────────────────────────

    public function test_seules_les_depenses_validees_comptent_les_soumises_sont_a_part(): void
    {
        $v = $this->vehicule('MACKA');
        $this->depense('carburant', 240_000, vehicule: $v);
        $this->depense('carburant', 100_000, vehicule: $v);
        $this->depense('carburant', 50_000, StatutDepense::SOUMIS, vehicule: $v);
        $this->depense('carburant', 70_000, StatutDepense::REJETE, vehicule: $v);
        $this->depense('carburant', 80_000, StatutDepense::ANNULE, vehicule: $v);
        $this->depense('carburant', 90_000, StatutDepense::BROUILLON, vehicule: $v);
        $this->depense('carburant', 30_000, vehicule: $v)->delete();

        $carburant = $this->page($this->admin())['carburant'];

        $this->assertTrue($carburant['types_trouves']);
        $this->assertEquals(['montant' => 340_000, 'nombre' => 2], $carburant['validees']);
        $this->assertEquals(['montant' => 50_000, 'nombre' => 1], $carburant['en_attente']);
    }

    public function test_les_types_hors_v1_et_les_autres_types_ne_sont_jamais_comptes(): void
    {
        $v = $this->vehicule('MACKA');
        $this->depense('carburant', 240_000, vehicule: $v);
        // `carburant_2`, renommé « CARBURANT INTERNE » en production le 03/12/2026 (ADR 0076) : sens à
        // confirmer, exclu de la V1 malgré son libellé.
        $this->type('carburant_2', 'CARBURANT INTERNE', CategorieDepense::INTERNE);
        $this->depense('carburant_2', 4_000_000);
        foreach (['vulganisateur', 'geante', 'touplex', 'mecanique'] as $code) {
            $this->depense($code, 1_000_000, vehicule: $v);
        }

        $props = $this->page($this->admin());

        $this->assertEquals(240_000, $props['carburant']['validees']['montant']);
        $this->assertEquals(0, $props['groupe']['validees']['montant']);
        $this->assertEquals(0, $props['pneus']['validees']['montant']);
        $this->assertSame(['CARBURANT'], $props['carburant']['rubriques'][0]['types']);
    }

    public function test_achats_de_pneus_et_pneumatique_restent_deux_rubriques_distinctes(): void
    {
        $v = $this->vehicule('PETTY');
        $this->depense('pneus', 400_000, vehicule: $v);
        $this->depense('pneus', 420_000, vehicule: $v);
        $this->depense('pneumatique', 60_000, vehicule: $v);

        $pneus = $this->page($this->admin())['pneus'];

        $this->assertSame(['pneus', 'pneumatique'], array_column($pneus['rubriques'], 'cle'));
        $this->assertEquals(820_000, $pneus['rubriques'][0]['montant']);
        $this->assertSame(2, $pneus['rubriques'][0]['nombre']);
        $this->assertEquals(60_000, $pneus['rubriques'][1]['montant']);
        $this->assertSame(1, $pneus['rubriques'][1]['nombre']);
        $this->assertEquals(['montant' => 880_000, 'nombre' => 3], $pneus['validees']);
        $this->assertEquals(['pneus' => 820_000, 'pneumatique' => 60_000], $pneus['evolution']['tranches'][9]['montants']);
    }

    public function test_les_codes_du_jeu_de_types_par_defaut_sont_reconnus(): void
    {
        $v = $this->vehicule('LA MAMAN');
        $this->depense('carburant_vehicule', 200_000, vehicule: $v);
        $this->depense('achat_pneu', 500_000, vehicule: $v);
        $this->depense('carburant_groupe', 9_000_000);

        $props = $this->page($this->admin());

        $this->assertEquals(200_000, $props['carburant']['validees']['montant']);
        $this->assertEquals(500_000, $props['pneus']['rubriques'][0]['montant']);
        $this->assertEquals(9_000_000, $props['groupe']['validees']['montant']);
        $this->assertNull($props['groupe']['vehicules']);
    }

    public function test_sans_type_suivi_les_sections_sont_vides_sans_erreur(): void
    {
        $props = $this->page($this->admin());

        foreach (['carburant', 'groupe', 'pneus'] as $section) {
            $this->assertFalse($props[$section]['types_trouves']);
            $this->assertEquals(['montant' => 0, 'nombre' => 0], $props[$section]['validees']);
            $this->assertSame(0, $props["historique_{$section}"]['total']);
        }
    }

    public function test_un_type_supprime_ou_desactive_garde_ses_depenses(): void
    {
        $v = $this->vehicule('MACKA');
        $this->depense('pneus', 400_000, vehicule: $v);
        $this->type('pneus')->update(['is_active' => false]);
        $this->type('pneus')->delete();

        $this->assertEquals(400_000, $this->page($this->admin())['pneus']['validees']['montant']);
    }

    public function test_les_types_d_une_autre_organisation_ne_sont_jamais_lus(): void
    {
        $autreOrg = Organization::factory()->create();
        $autreType = $this->type('carburant', org: $autreOrg);
        Depense::factory()->create([
            'organization_id' => $autreOrg->id,
            'depense_type_id' => $autreType->id,
            'montant' => 999_000,
            'date_depense' => '2026-11-10',
            'statut' => StatutDepense::VALIDE->value,
        ]);

        $props = $this->page($this->admin());

        $this->assertFalse($props['carburant']['types_trouves']);
        $this->assertEquals(0, $props['carburant']['validees']['montant']);
    }

    // ── Période ───────────────────────────────────────────────────────────────────────────

    public function test_la_periode_porte_sur_la_date_de_la_depense_bornes_incluses(): void
    {
        $v = $this->vehicule('MACKA');
        $this->depense('carburant', 1_000, date: '2026-11-01', vehicule: $v);
        $this->depense('carburant', 2_000, date: '2026-11-22', vehicule: $v);
        $this->depense('carburant', 4_000, date: '2026-10-31', vehicule: $v);

        $this->assertEquals(3_000, $this->page($this->admin())['carburant']['validees']['montant']);
        $this->assertEquals(4_000, $this->page($this->admin(), ['periode' => 'mois_dernier'])['carburant']['validees']['montant']);
        $this->assertEquals(7_000, $this->page($this->admin(), ['periode' => 'tout'])['carburant']['validees']['montant']);
    }

    public function test_l_evolution_est_par_jour_jusqu_a_31_jours_puis_par_mois(): void
    {
        $v = $this->vehicule('MACKA');
        $this->depense('carburant', 1_000, date: '2026-10-05', vehicule: $v);
        $this->depense('carburant', 2_000, date: '2026-11-03', vehicule: $v);

        $ceMois = $this->page($this->admin())['carburant']['evolution'];
        $this->assertSame('jour', $ceMois['granularite']);
        $this->assertCount(22, $ceMois['tranches']);
        $this->assertEquals(['carburant' => 2_000], $ceMois['tranches'][2]['montants']);

        $annee = $this->page($this->admin(), ['periode' => 'cette_annee'])['carburant']['evolution'];
        $this->assertSame('mois', $annee['granularite']);
        $parMois = array_column($annee['tranches'], 'montants', 'cle');
        $this->assertEquals(['carburant' => 1_000], $parMois['2026-10']);
        $this->assertEquals(['carburant' => 2_000], $parMois['2026-11']);
    }

    // ── Agence, véhicule et périmètre ─────────────────────────────────────────────────────

    public function test_repartition_par_agence_du_plus_gros_au_plus_petit_et_filtre_agence(): void
    {
        $v = $this->vehicule('MACKA');
        $this->depense('carburant', 100_000, vehicule: $v, site: $this->matoto);
        $this->depense('carburant', 300_000, vehicule: $v, site: $this->cba);

        $props = $this->page($this->admin());
        $this->assertSame([
            ['id' => (string) $this->cba->id, 'label' => 'Cba', 'montant' => 300000.0],
            ['id' => (string) $this->matoto->id, 'label' => 'Matoto', 'montant' => 100000.0],
        ], $props['carburant']['agences']);

        $filtre = $this->page($this->admin(), ['site_id' => $this->cba->id]);
        $this->assertSame((string) $this->cba->id, $filtre['agence']);
        $this->assertEquals(300_000, $filtre['carburant']['validees']['montant']);
    }

    public function test_le_perimetre_est_celui_de_la_liste_des_depenses(): void
    {
        $v = $this->vehicule('MACKA');
        $manager = $this->staff(['depenses.read'], $this->matoto);
        $this->depense('carburant', 100_000, vehicule: $v, site: $this->matoto);
        $this->depense('carburant', 300_000, vehicule: $v, site: $this->cba);
        // Saisie par le manager dans une autre agence : visible, comme dans la liste.
        $this->depense('carburant', 7_000, vehicule: $v, site: $this->cba, auteur: $manager);

        $props = $this->page($manager);

        $this->assertTrue($props['perimetre_limite']);
        $this->assertEquals(107_000, $props['carburant']['validees']['montant']);
        $this->assertSame(2, $props['historique_carburant']['total']);
    }

    public function test_une_agence_hors_perimetre_est_refusee_avec_un_message(): void
    {
        $manager = $this->staff(['depenses.read'], $this->matoto);

        $this->actingAs($manager)
            ->get(route('dashboard.carburant-pneus', ['site_id' => $this->cba->id]))
            ->assertSessionHasErrors(['site_id' => 'Agence inconnue ou hors de votre périmètre.']);
    }

    public function test_le_filtre_vehicule_restreint_carburant_et_pneus_mais_pas_le_groupe(): void
    {
        $macka = $this->vehicule('MACKA');
        $petty = $this->vehicule('PETTY');
        $this->depense('carburant', 100_000, vehicule: $macka);
        $this->depense('carburant', 200_000, vehicule: $petty);
        $this->depense('pneus', 400_000, vehicule: $petty);
        $this->depense('carburant_groupe', 9_000_000);

        $props = $this->page($this->admin(), ['vehicule_id' => $macka->id]);

        $this->assertSame((string) $macka->id, $props['vehicule']);
        $this->assertEquals(100_000, $props['carburant']['validees']['montant']);
        $this->assertEquals(0, $props['pneus']['validees']['montant']);
        $this->assertEquals(9_000_000, $props['groupe']['validees']['montant']);
        $this->assertSame(1, $props['historique_carburant']['total']);
    }

    public function test_un_vehicule_d_une_autre_organisation_est_refuse(): void
    {
        $etranger = $this->vehicule('ETRANGER', Organization::factory()->create());

        $this->actingAs($this->admin())
            ->get(route('dashboard.carburant-pneus', ['vehicule_id' => $etranger->id]))
            ->assertSessionHasErrors(['vehicule_id' => 'Véhicule inconnu.']);
    }

    public function test_classement_par_vehicule_avec_derniere_depense_et_vehicule_supprime(): void
    {
        $macka = $this->vehicule('MACKA');
        $petty = $this->vehicule('PETTY');
        $this->depense('pneus', 400_000, date: '2026-11-03', vehicule: $macka);
        $this->depense('pneumatique', 60_000, date: '2026-11-15', vehicule: $macka);
        $this->depense('pneus', 900_000, date: '2026-11-08', vehicule: $petty);
        $petty->delete();

        $vehicules = $this->page($this->admin())['pneus']['vehicules'];

        $this->assertSame(['PETTY', 'MACKA'], array_column($vehicules, 'nom'));
        $this->assertTrue($vehicules[0]['supprime']);
        $this->assertFalse($vehicules[1]['supprime']);
        $this->assertEquals(460_000, $vehicules[1]['montant']);
        $this->assertSame(2, $vehicules[1]['nombre']);
        $this->assertSame('2026-11-15', $vehicules[1]['dernier']);
        $this->assertSame('2026-11-03', $vehicules[1]['rubriques']['pneus']['dernier']);
        $this->assertEquals(60_000, $vehicules[1]['rubriques']['pneumatique']['montant']);
    }

    // ── Historique ────────────────────────────────────────────────────────────────────────

    public function test_l_historique_liste_validees_et_soumises_les_plus_recentes_d_abord(): void
    {
        $v = $this->vehicule('MACKA');
        $vente = CommandeVente::factory()->create(['organization_id' => $this->org->id]);
        $this->depense('carburant', 240_000, date: '2026-11-05', vehicule: $v, attributs: ['commande_vente_id' => $vente->id, 'commentaire' => '20l']);
        $recente = $this->depense('carburant', 50_000, StatutDepense::SOUMIS, date: '2026-11-20', vehicule: $v);
        $this->depense('carburant', 70_000, StatutDepense::REJETE, date: '2026-11-21', vehicule: $v);

        $historique = $this->page($this->admin())['historique_carburant'];

        $this->assertSame(2, $historique['total']);
        $this->assertSame((string) $recente->id, $historique['lignes'][0]['id']);
        $this->assertSame('soumis', $historique['lignes'][0]['statut']);
        $this->assertSame('Soumis', $historique['lignes'][0]['statut_label']);
        $ancienne = $historique['lignes'][1];
        $this->assertSame('2026-11-05', $ancienne['date']);
        $this->assertSame($vente->reference, $ancienne['commande']);
        $this->assertSame('20l', $ancienne['commentaire']);
        $this->assertSame('Matoto', $ancienne['agence']);
        $this->assertSame('MACKA', $ancienne['vehicule']['nom']);
        $this->assertSame('carburant', $ancienne['rubrique']);
    }

    public function test_l_historique_est_pagine_par_le_serveur_et_seul_rechargement_partiel(): void
    {
        $v = $this->vehicule('MACKA');
        for ($jour = 1; $jour <= TableauDeBordCarburantPneusService::PAR_PAGE + 2; $jour++) {
            $this->depense('carburant', 1_000, date: sprintf('2026-11-%02d', min($jour, 22)), vehicule: $v);
        }

        $page2 = $this->page($this->admin(), ['page_carburant' => 2])['historique_carburant'];
        $this->assertSame(2, $page2['page']);
        $this->assertSame(TableauDeBordCarburantPneusService::PAR_PAGE + 2, $page2['total']);
        $this->assertCount(2, $page2['lignes']);

        // Changer de page ne recharge que l'historique de la section.
        $this->actingAs($this->admin())
            ->get(route('dashboard.carburant-pneus', ['page_carburant' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('DashboardCarburantPneus')
                ->reloadOnly('historique_carburant', fn (Assert $reload) => $reload
                    ->where('historique_carburant.page', 2)
                    ->missing('carburant')
                    ->missing('historique_pneus')));
    }

    // ── Accès ─────────────────────────────────────────────────────────────────────────────

    public function test_sans_depenses_read_la_page_est_refusee(): void
    {
        $this->actingAs($this->staff([]))
            ->get(route('dashboard.carburant-pneus'))
            ->assertForbidden();
    }

    public function test_nombre_de_requetes_independant_du_volume(): void
    {
        $vehicules = collect(range(1, 5))->map(fn ($i) => $this->vehicule("V{$i}"));
        foreach ($vehicules as $v) {
            $this->depense('carburant', 1_000, vehicule: $v);
            $this->depense('pneus', 1_000, vehicule: $v);
        }
        $admin = $this->admin();
        $this->page($admin);

        DB::enableQueryLog();
        $this->page($admin);
        $avec5 = count(DB::getQueryLog());
        DB::flushQueryLog();

        foreach (range(6, 15) as $i) {
            $v = $this->vehicule("V{$i}");
            $this->depense('carburant', 1_000, vehicule: $v);
            $this->depense('pneus', 1_000, vehicule: $v);
        }
        DB::flushQueryLog();
        $this->page($admin);
        $avec15 = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($avec5, $avec15, 'Aucune requête par véhicule ni par dépense (N+1).');
    }
}
