<?php

namespace Tests\Feature\Depenses;

use App\Enums\StatutDepense;
use App\Models\CommandeVente;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\DroitCreationDepense;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Site;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\Depenses\FrequenceCarburantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * DEPCARB-009 — nombre de commandes qu'un véhicule doit faire entre deux dépenses de carburant,
 * réglé dans Paramètres → Dépenses (cf. docs/depenses-carburant-commande.md).
 */
class FrequenceCarburantTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Site $site;

    private User $user;

    private DepenseType $carburant;

    private Vehicule $vehicule;

    private int $minute = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-13 18:00:00'));

        $this->org = Organization::factory()->create();
        $this->site = $this->site('Matoto');

        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $permissions = ['depenses.read', 'depenses.create', 'depenses.update'];
        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $this->user = User::factory()->create(['organization_id' => $this->org->id]);
        $this->user->assignRole('manager');
        $this->user->givePermissionTo($permissions);
        $this->user->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        DroitCreationDepense::create([
            'organization_id' => $this->org->id,
            'role_name' => 'manager',
            'perimetre' => 'agences_selectionnees',
            'sites' => [$this->site->id],
            'is_actif' => true,
        ]);

        $this->carburant = DepenseType::factory()->vehicule()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'Carburant véhicule',
            'code' => 'carburant_vehicule',
            'commande_obligatoire' => true,
        ]);

        $this->vehicule = Vehicule::factory()->create(['organization_id' => $this->org->id]);

        $this->actingAs($this->user);
    }

    private function site(string $nom): Site
    {
        return Site::create([
            'organization_id' => $this->org->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    /** Vente du véhicule créée le 13/12/2026, une minute après la précédente commande du test. */
    private function vente(array $attrs = []): CommandeVente
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => 'livree',
            ...$attrs,
        ]);
        $commande->forceFill(['created_at' => $this->heureSuivante()])->saveQuietly();

        return $commande;
    }

    private function transfert(array $attrs = []): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'reference' => 'TRF-131226-'.str_pad((string) ($this->minute + 1), 3, '0', STR_PAD_LEFT),
            'site_source_id' => $this->site->id,
            'site_destination_id' => $this->site->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => 'transit',
            'created_by' => $this->user->id,
            ...$attrs,
        ]);
        $transfert->forceFill(['created_at' => $this->heureSuivante()])->saveQuietly();

        return $transfert;
    }

    private function heureSuivante(): Carbon
    {
        return Carbon::parse('2026-12-13 08:00:00')->addMinutes($this->minute++);
    }

    private function plein(CommandeVente|TransfertLogistique $commande, StatutDepense $statut = StatutDepense::VALIDE): Depense
    {
        return Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'site_id' => $this->site->id,
            'depense_type_id' => $this->carburant->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $this->vehicule->id,
            'date_depense' => '2026-12-13',
            'statut' => $statut,
            $commande instanceof CommandeVente ? 'commande_vente_id' : 'transfert_logistique_id' => $commande->id,
        ]);
    }

    private function saisir(CommandeVente|TransfertLogistique $commande, array $override = [])
    {
        return $this->post(route('depenses.store'), [
            'depense_type_id' => $this->carburant->id,
            'beneficiaire_id' => $this->vehicule->id,
            'site_id' => $this->site->id,
            'montant' => 150000,
            'date_depense' => '2026-12-13',
            'commentaire' => null,
            'statut' => 'soumis',
            $commande instanceof CommandeVente ? 'commande_vente_id' : 'transfert_logistique_id' => $commande->id,
            ...$override,
        ]);
    }

    /** @return array<string, ?string> blocage_frequence par référence */
    private function blocagesListe(?string $depenseId = null): array
    {
        $candidats = $this->getJson(route('depenses.commandes-carburant', array_filter([
            'vehicule_id' => $this->vehicule->id,
            'date_depense' => '2026-12-13',
            'site_id' => $this->site->id,
            'depense_id' => $depenseId,
        ])))->assertOk()->json('candidats');

        return array_column($candidats, 'blocage_frequence', 'reference');
    }

    // ── Règle (seuil par défaut : 3, actif) ───────────────────────────────────

    public function test_le_controle_est_actif_a_trois_commandes_par_defaut(): void
    {
        $this->assertTrue(Parametre::isDepensesControleFrequenceCarburantActif($this->org->id));
        $this->assertSame(3, Parametre::getDepensesCommandesEntrePleins($this->org->id));
    }

    public function test_le_premier_plein_est_permis_des_la_premiere_commande(): void
    {
        $this->saisir($this->vente())->assertSessionHasNoErrors();

        $this->assertSame(1, Depense::count());
    }

    public function test_avec_trois_le_plein_suivant_est_permis_a_la_quatrieme_commande(): void
    {
        $c1 = $this->vente(['reference' => 'VTE-131226-001']);
        $this->plein($c1);
        $c2 = $this->vente();
        $c3 = $this->vente();
        $c4 = $this->vente();

        $this->saisir($c2)->assertSessionHasErrors(['commande' => 'Le véhicule doit faire encore 2 commandes avant son prochain plein (dernier plein le 13/12/2026 sur VTE-131226-001 ; 3 commandes entre deux pleins).']);
        $this->saisir($c3)->assertSessionHasErrors(['commande' => 'Le véhicule doit faire encore 1 commande avant son prochain plein (dernier plein le 13/12/2026 sur VTE-131226-001 ; 3 commandes entre deux pleins).']);
        $this->saisir($c4)->assertSessionHasNoErrors();

        // Le compteur repart du plein de la commande 4 : la 5e est refusée.
        $this->saisir($this->vente())->assertSessionHasErrors('commande');
        $this->assertSame(2, Depense::count());
    }

    public function test_le_seuil_est_celui_des_parametres(): void
    {
        Parametre::setDepensesFrequenceCarburant($this->org->id, true, 1);
        $this->plein($this->vente());

        $this->saisir($this->vente())->assertSessionHasNoErrors();

        Parametre::setDepensesFrequenceCarburant($this->org->id, true, 5);
        $c = $this->vente();
        $this->saisir($c)->assertSessionHasErrors('commande');
    }

    public function test_controle_desactive_aucun_blocage(): void
    {
        Parametre::setDepensesFrequenceCarburant($this->org->id, false, 3);
        $this->plein($this->vente());

        $this->saisir($this->vente())->assertSessionHasNoErrors();
    }

    public function test_les_annulees_ne_comptent_pas_les_brouillons_comptent(): void
    {
        $this->plein($this->vente());
        $this->vente(['statut' => 'annulee']);
        $this->vente(['statut' => 'annulee_erreur_saisie']);
        $this->transfert(['statut' => 'annule']);
        $supprimee = $this->vente();
        $supprimee->delete();
        $this->vente(['statut' => 'brouillon']);
        $this->transfert(['statut' => 'brouillon']);

        // Seules les deux commandes en brouillon comptent : celle-ci est la 3e.
        $this->saisir($this->vente())->assertSessionHasNoErrors();
    }

    public function test_un_plein_peut_etre_pris_sur_une_commande_en_brouillon_qui_atteint_le_seuil(): void
    {
        $this->plein($this->vente());
        $this->vente();
        $this->vente();

        $this->saisir($this->vente(['statut' => 'brouillon']))->assertSessionHasNoErrors();
    }

    public function test_un_plein_dont_la_commande_a_ete_annulee_depuis_reste_le_plein_precedent(): void
    {
        $c1 = $this->vente();
        $this->plein($c1);
        $c1->update(['statut' => 'annulee']);
        $this->vente();

        $this->saisir($this->vente())->assertSessionHasErrors('commande');
    }

    public function test_transferts_et_commandes_des_autres_agences_comptent(): void
    {
        $kipe = $this->site('Kipé');
        $this->plein($this->vente());
        $this->transfert(['site_source_id' => $kipe->id, 'site_destination_id' => $kipe->id]);
        $this->vente(['site_id' => $kipe->id]);

        $this->saisir($this->vente())->assertSessionHasNoErrors();
    }

    public function test_les_commandes_d_un_autre_vehicule_ne_comptent_pas(): void
    {
        $autre = Vehicule::factory()->create(['organization_id' => $this->org->id]);
        $this->plein($this->vente());
        $this->vente(['vehicule_id' => $autre->id]);
        $this->vente(['vehicule_id' => $autre->id]);

        $this->saisir($this->vente())->assertSessionHasErrors('commande');
    }

    public function test_un_plein_d_un_autre_vehicule_ne_bloque_pas(): void
    {
        $autre = Vehicule::factory()->create(['organization_id' => $this->org->id]);
        $this->plein($this->vente(['vehicule_id' => $autre->id]))->update(['beneficiaire_id' => $autre->id]);

        $this->saisir($this->vente())->assertSessionHasNoErrors();
    }

    public function test_plein_rejete_ou_annule_ne_compte_pas_mais_brouillon_oui(): void
    {
        $this->plein($this->vente(), StatutDepense::REJETE);
        $this->plein($this->vente(), StatutDepense::ANNULE);
        $this->saisir($this->vente())->assertSessionHasNoErrors();

        $this->plein($this->vente(), StatutDepense::BROUILLON);
        $this->saisir($this->vente())->assertSessionHasErrors('commande');
    }

    public function test_un_plein_saisi_en_retard_ne_s_intercale_pas_avant_un_plein_existant(): void
    {
        $c1 = $this->vente();
        $c2 = $this->vente();
        $c3 = $this->vente(['reference' => 'VTE-131226-003']);
        $this->plein($c3);

        // Aucun plein avant c1, mais c3 n'est qu'à 2 commandes : refusé.
        $this->saisir($c1)->assertSessionHasErrors(['commande' => 'Un plein est déjà enregistré le 13/12/2026 sur VTE-131226-003, moins de 3 commandes après celle-ci.']);
        $this->saisir($c2)->assertSessionHasErrors('commande');
    }

    public function test_modifier_son_propre_plein_ne_se_bloque_pas(): void
    {
        $this->plein($this->vente());
        $this->vente();
        $this->vente();
        $c4 = $this->vente();
        $brouillon = $this->plein($c4, StatutDepense::BROUILLON);

        $this->put(route('depenses.update', $brouillon), [
            'depense_type_id' => $this->carburant->id,
            'beneficiaire_id' => $this->vehicule->id,
            'site_id' => $this->site->id,
            'montant' => 90000,
            'date_depense' => '2026-12-13',
            'commande_vente_id' => $c4->id,
            'statut' => 'brouillon',
        ])->assertSessionHasNoErrors();

        $this->assertEquals(90000, $brouillon->fresh()->montant);
    }

    private function modifier(Depense $depense, CommandeVente $commande, string $statut)
    {
        return $this->put(route('depenses.update', $depense), [
            'depense_type_id' => $this->carburant->id,
            'beneficiaire_id' => $this->vehicule->id,
            'site_id' => $this->site->id,
            'montant' => 90000,
            'date_depense' => '2026-12-13',
            'commande_vente_id' => $commande->id,
            'statut' => $statut,
        ]);
    }

    public function test_un_brouillon_ne_peut_pas_passer_sur_une_commande_trop_proche(): void
    {
        $this->plein($this->vente());
        $c2 = $this->vente();
        $this->vente();
        $c4 = $this->vente();
        $brouillon = $this->plein($c4, StatutDepense::BROUILLON);

        $this->modifier($brouillon, $c2, 'brouillon')->assertSessionHasErrors('commande');

        $this->assertSame($c4->id, $brouillon->fresh()->commande_vente_id);
    }

    public function test_modifier_et_renvoyer_une_depense_rejetee_reverifie_la_frequence_sous_verrou(): void
    {
        $c1 = $this->vente();
        $rejetee = $this->plein($c1, StatutDepense::REJETE);
        $this->plein($this->vente());

        $montant = $rejetee->montant;

        $this->modifier($rejetee, $c1, 'soumis')->assertSessionHasErrors('commande');
        $this->assertSame(StatutDepense::REJETE, $rejetee->fresh()->statut);
        $this->assertEquals($montant, $rejetee->fresh()->montant);
    }

    public function test_modifier_et_renvoyer_une_depense_rejetee_permise_la_soumet(): void
    {
        $this->plein($this->vente());
        $this->vente();
        $this->vente();
        $c4 = $this->vente();
        $rejetee = $this->plein($c4, StatutDepense::REJETE);

        $this->modifier($rejetee, $c4, 'soumis')->assertSessionHasNoErrors();

        $this->assertSame(StatutDepense::SOUMIS, $rejetee->fresh()->statut);
        $this->assertEquals(90000, $rejetee->fresh()->montant);
    }

    public function test_une_depense_soumise_avant_la_regle_reste_validable(): void
    {
        // Historique : deux pleins sur deux commandes consécutives, enregistrés avant la règle.
        $this->plein($this->vente());
        $soumise = $this->plein($this->vente(), StatutDepense::SOUMIS);
        Permission::firstOrCreate(['name' => 'depenses.valider', 'guard_name' => 'web']);
        $this->user->givePermissionTo('depenses.valider');
        DroitCreationDepense::where('role_name', 'manager')->update(['peut_valider' => true, 'plafond_validation' => 10_000_000]);

        $this->patch(route('depenses.valider', $soumise))->assertSessionHasNoErrors();

        $this->assertSame(StatutDepense::VALIDE, $soumise->fresh()->statut);
    }

    public function test_resoumettre_une_depense_rejetee_reverifie_la_frequence(): void
    {
        $c1 = $this->vente();
        $rejetee = $this->plein($c1, StatutDepense::REJETE);
        // Pendant le rejet, un plein a été pris sur la commande suivante.
        $this->plein($this->vente());

        $this->patch(route('depenses.soumettre', $rejetee))->assertSessionHasErrors('commande');

        $this->assertSame(StatutDepense::REJETE, $rejetee->fresh()->statut);
    }

    public function test_le_controle_est_repose_sous_verrou(): void
    {
        $this->plein($this->vente());
        $c2 = $this->vente();
        $service = app(FrequenceCarburantService::class);

        $this->assertNotNull(DB::transaction(fn () => $service->verrouillerEtVerifier($this->org->id, $this->vehicule->id, $c2->id, null)));
        $this->assertNull($service->verrouillerEtVerifier($this->org->id, $this->vehicule->id, null, null));
        $this->assertNull($service->verrouillerEtVerifier($this->org->id, null, $c2->id, null));
    }

    // ── Liste des commandes ───────────────────────────────────────────────────

    public function test_la_liste_signale_les_commandes_trop_proches_du_dernier_plein(): void
    {
        $c1 = $this->vente(['reference' => 'VTE-131226-001']);
        $this->plein($c1);
        $this->vente(['reference' => 'VTE-131226-002']);
        $this->vente(['reference' => 'VTE-131226-003']);
        $this->vente(['reference' => 'VTE-131226-004']);

        $blocages = $this->blocagesListe();

        $this->assertNull($blocages['VTE-131226-001']);
        $this->assertStringContainsString('encore 2 commandes', $blocages['VTE-131226-002']);
        $this->assertStringContainsString('encore 1 commande', $blocages['VTE-131226-003']);
        $this->assertNull($blocages['VTE-131226-004']);
    }

    private function resumeBlocage(): ?array
    {
        return $this->getJson(route('depenses.commandes-carburant', [
            'vehicule_id' => $this->vehicule->id,
            'date_depense' => '2026-12-13',
            'site_id' => $this->site->id,
        ]))->assertOk()->json('blocage_frequence');
    }

    public function test_la_liste_resume_le_blocage_quand_aucune_commande_n_est_selectionnable(): void
    {
        $c1 = $this->vente(['reference' => 'VTE-131226-001']);
        $this->plein($c1);
        $this->vente(['reference' => 'VTE-131226-002']);
        $this->vente(['reference' => 'VTE-131226-003']);

        $this->assertSame([
            'cas' => 'precedent',
            'message' => $this->blocagesListe()['VTE-131226-003'],
            'plein' => ['date' => '13/12/2026', 'reference' => 'VTE-131226-001'],
            'commandes' => 2,
            'seuil' => 3,
            'restantes' => 1,
        ], $this->resumeBlocage());
    }

    public function test_la_liste_ne_resume_rien_si_une_commande_reste_selectionnable(): void
    {
        $c1 = $this->vente(['reference' => 'VTE-131226-001']);
        $this->plein($c1);
        $this->vente(['reference' => 'VTE-131226-002']);
        $this->vente(['reference' => 'VTE-131226-003']);
        $this->vente(['reference' => 'VTE-131226-004']);

        $this->assertNull($this->resumeBlocage());
    }

    public function test_la_liste_ne_bloque_rien_sans_plein(): void
    {
        $this->vente(['reference' => 'VTE-131226-001']);
        $this->vente(['reference' => 'VTE-131226-002']);

        $this->assertEqualsCanonicalizing(['VTE-131226-001' => null, 'VTE-131226-002' => null], $this->blocagesListe());
    }

    public function test_en_modification_la_liste_ignore_le_plein_de_la_depense(): void
    {
        $c1 = $this->vente(['reference' => 'VTE-131226-001']);
        $depense = $this->plein($c1, StatutDepense::BROUILLON);
        $this->vente(['reference' => 'VTE-131226-002']);

        $this->assertNotNull($this->blocagesListe()['VTE-131226-002']);
        $this->assertNull($this->blocagesListe($depense->id)['VTE-131226-002']);
    }

    // ── Paramètres → Dépenses ─────────────────────────────────────────────────

    private function administrateur(): User
    {
        Permission::findOrCreate('parametres.update', 'web');
        $admin = User::factory()->create(['organization_id' => $this->org->id]);
        $admin->givePermissionTo('parametres.update');

        return $admin;
    }

    public function test_la_page_des_parametres_affiche_le_reglage(): void
    {
        $this->actingAs($this->administrateur())
            ->get(route('settings.depenses'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/DepenseParametrage')
                ->where('frequence_carburant.actif', true)
                ->where('frequence_carburant.commandes_entre_pleins', 3)
                ->where('frequence_carburant.max', Parametre::COMMANDES_ENTRE_PLEINS_MAX));
    }

    public function test_enregistrer_le_reglage(): void
    {
        $this->actingAs($this->administrateur())
            ->put(route('settings.depenses.frequence-carburant'), ['actif' => false, 'commandes_entre_pleins' => 5])
            ->assertSessionHasNoErrors();

        $this->assertFalse(Parametre::isDepensesControleFrequenceCarburantActif($this->org->id));
        $this->assertSame(5, Parametre::getDepensesCommandesEntrePleins($this->org->id));
    }

    public function test_le_reglage_est_borne(): void
    {
        $admin = $this->administrateur();

        foreach ([0, Parametre::COMMANDES_ENTRE_PLEINS_MAX + 1, 'abc'] as $valeur) {
            $this->actingAs($admin)
                ->put(route('settings.depenses.frequence-carburant'), ['actif' => true, 'commandes_entre_pleins' => $valeur])
                ->assertSessionHasErrors('commandes_entre_pleins');
        }

        $this->assertSame(3, Parametre::getDepensesCommandesEntrePleins($this->org->id));
    }

    public function test_le_reglage_exige_la_permission_parametres(): void
    {
        $this->put(route('settings.depenses.frequence-carburant'), ['actif' => false, 'commandes_entre_pleins' => 5])
            ->assertForbidden();

        $this->assertTrue(Parametre::isDepensesControleFrequenceCarburantActif($this->org->id));
    }

    public function test_le_reglage_est_propre_a_l_organisation(): void
    {
        $autreOrg = Organization::factory()->create();

        $this->actingAs($this->administrateur())
            ->put(route('settings.depenses.frequence-carburant'), ['actif' => false, 'commandes_entre_pleins' => 7])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Parametre::isDepensesControleFrequenceCarburantActif($autreOrg->id));
        $this->assertSame(3, Parametre::getDepensesCommandesEntrePleins($autreOrg->id));
    }

    public function test_la_migration_active_le_controle_des_organisations_existantes_sans_toucher_un_reglage(): void
    {
        $dejaReglee = Organization::factory()->create();
        Parametre::setDepensesFrequenceCarburant($dejaReglee->id, false, 5);
        $migration = require database_path('migrations/2026_12_13_150000_initialise_controle_frequence_carburant.php');

        $migration->up();
        $migration->up();

        $this->assertSame(3, Parametre::where('organization_id', $this->org->id)->where('groupe', Parametre::GROUPE_DEPENSES)->count());
        $this->assertTrue(Parametre::isDepensesControleFrequenceCarburantActif($this->org->id));
        $this->assertSame(3, Parametre::getDepensesCommandesEntrePleins($this->org->id));
        $this->assertSame('2026-12-13 18:00:00', Parametre::getDepensesControleFrequenceCarburantDepuis($this->org->id)?->toDateTimeString());
        $this->assertFalse(Parametre::isDepensesControleFrequenceCarburantActif($dejaReglee->id));
        $this->assertSame(5, Parametre::getDepensesCommandesEntrePleins($dejaReglee->id));
    }

    public function test_l_ecran_generique_des_parametres_ne_modifie_pas_ce_reglage(): void
    {
        Parametre::setDepensesFrequenceCarburant($this->org->id, true, 3);
        $ligne = Parametre::where('organization_id', $this->org->id)
            ->where('cle', Parametre::CLE_DEPENSES_COMMANDES_ENTRE_PLEINS)
            ->firstOrFail();

        $this->actingAs($this->administrateur())
            ->put(route('parametres.update', $ligne), ['valeur' => 0])
            ->assertNotFound();

        $this->assertSame(3, Parametre::getDepensesCommandesEntrePleins($this->org->id));
    }
}
