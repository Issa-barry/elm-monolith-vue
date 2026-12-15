<?php

namespace Tests\Feature;

use App\Enums\CategorieDepense;
use App\Enums\StatutCommandeVente;
use App\Enums\StatutDepense;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Features\TableauDeBordFeature;
use App\Models\CommandeVente;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Organization;
use App\Models\Site;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\Depenses\FrequenceRavitaillementService;
use App\Support\Periodes\Periode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Fréquence de ravitaillement d'un véhicule, Stat-Carburant & Pneus (règles FREQ-001 à FREQ-008,
 * docs/tableau-de-bord-carburant-pneus.md) : voyages (rotations de Stat-Véhicules) entre deux jours
 * de plein validés, pleins du même jour regroupés, convention du jour, signalements, intervalle en
 * cours, droits D3 et masquage complet hors périmètre.
 */
class FrequenceRavitaillementTest extends TestCase
{
    use RefreshDatabase;

    private const DROITS = ['depenses.read', 'ventes.read', 'logistique.read'];

    private Organization $org;

    private Site $matoto;

    private Site $cba;

    private DepenseType $carburant;

    /** @var list<string> requêtes de la dernière mesure */
    private array $requetes = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Vendredi 27 novembre 2026 : « Ce mois » = novembre, en cours.
        Carbon::setTestNow('2026-11-27 10:00:00');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(TableauDeBordFeature::CARBURANT_PNEUS);
        $this->matoto = Site::create(['organization_id' => $this->org->id, 'nom' => 'Matoto', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->cba = Site::create(['organization_id' => $this->org->id, 'nom' => 'CBA', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->carburant = $this->type('carburant');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Fabriques ─────────────────────────────────────────────────────────────────────────

    private function type(string $code, CategorieDepense $categorie = CategorieDepense::VEHICULE): DepenseType
    {
        return DepenseType::factory()->create([
            'organization_id' => $this->org->id,
            'code' => $code,
            'libelle' => strtoupper($code),
            'categorie' => $categorie->value,
        ]);
    }

    private function utilisateur(array $permissions = self::DROITS, string $role = 'admin_entreprise', ?Site $site = null): User
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        foreach ($permissions as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole($role);
        $user->givePermissionTo($permissions);
        $user->sites()->attach(($site ?? $this->matoto)->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    /** Agent limité à ses agences de rattachement (sans vision de toutes les agences). */
    private function agent(?Site $site = null): User
    {
        return $this->utilisateur(self::DROITS, 'agent_frequence_test', $site ?? $this->matoto);
    }

    private function vehicule(string $nom = 'MACKA'): Vehicule
    {
        return Vehicule::factory()->create(['organization_id' => $this->org->id, 'nom_vehicule' => $nom]);
    }

    private function plein(Vehicule $v, string $date, int $montant = 200_000, StatutDepense $statut = StatutDepense::VALIDE, ?Site $site = null, ?DepenseType $type = null): Depense
    {
        return Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => User::factory()->create(['organization_id' => $this->org->id])->id,
            'depense_type_id' => ($type ?? $this->carburant)->id,
            'site_id' => ($site ?? $this->matoto)->id,
            'beneficiaire_type' => CategorieDepense::VEHICULE->value,
            'beneficiaire_id' => $v->id,
            'montant' => $montant,
            'date_depense' => $date,
            'statut' => $statut->value,
        ]);
    }

    /** Vente partie (chargement validé à `$depart`). */
    private function vente(Vehicule $v, string $depart, ?Site $site = null, array $attributs = []): CommandeVente
    {
        return CommandeVente::create([
            'organization_id' => $this->org->id,
            'site_id' => ($site ?? $this->matoto)->id,
            'vehicule_id' => $v->id,
            'reference' => 'FRQ-'.uniqid(),
            'total_commande' => 10000,
            'statut' => StatutCommandeVente::LIVREE,
            'chargement_valide_at' => $depart,
            ...$attributs,
        ]);
    }

    private function transfert(Vehicule $v, string $depart, ?Site $source = null, array $attributs = []): TransfertLogistique
    {
        return TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'reference' => 'TRF-'.uniqid(),
            'site_source_id' => ($source ?? $this->matoto)->id,
            'site_destination_id' => $this->cba->id,
            'vehicule_id' => $v->id,
            'statut' => StatutTransfert::CLOTURE->value,
            'date_depart_reelle' => $depart,
            'created_by' => User::factory()->create(['organization_id' => $this->org->id])->id,
            ...$attributs,
        ]);
    }

    private function page(User $user, array $parametres = []): array
    {
        $reponse = $this->actingAs($user)->get(route('dashboard.carburant-pneus', $parametres));
        $reponse->assertOk()->assertSessionHasNoErrors();

        return $reponse->viewData('page')['props'];
    }

    /**
     * Novembre : pleins les 02 (deux pleins regroupés), 05, 06, 10 et 20 ; intervalle en cours depuis
     * le 20. Voyages : [02,05[ = 3 (2 ventes + 1 transfert), [05,06[ = 1, [06,10[ = 3, [10,20[ = 1
     * (10 jours : signalé), en cours depuis le 20 = 3.
     */
    private function scenario(Vehicule $v): void
    {
        $this->plein($v, '2026-11-02', 100_000);
        $this->plein($v, '2026-11-02', 50_000);
        $this->plein($v, '2026-11-05');
        $this->plein($v, '2026-11-06');
        $this->plein($v, '2026-11-10');
        $this->plein($v, '2026-11-20');

        $this->vente($v, '2026-11-02 08:00:00');
        $this->vente($v, '2026-11-02 14:00:00');
        $this->transfert($v, '2026-11-03');
        $this->vente($v, '2026-11-05 09:00:00');
        $this->vente($v, '2026-11-08 07:00:00');
        $this->vente($v, '2026-11-08 07:02:00');
        $this->vente($v, '2026-11-08 15:00:00');
        $this->vente($v, '2026-11-12 10:00:00');
        $this->vente($v, '2026-11-21 08:00:00');
        $this->transfert($v, '2026-11-21');
        $this->vente($v, '2026-11-27 08:00:00');
    }

    // ── Calcul ────────────────────────────────────────────────────────────────────────────

    public function test_repartition_mediane_moyenne_signalements_et_intervalle_en_cours(): void
    {
        $v = $this->vehicule();
        $this->scenario($v);

        $frequence = $this->page($this->utilisateur(), ['vehicule_id' => $v->id])['frequence'];

        $this->assertSame('ok', $frequence['etat']);
        $this->assertSame(4, $frequence['intervalles']);
        // Valeurs 1, 1, 3, 3 : médiane et moyenne à 2 ; toutes les valeurs constatées listées.
        $this->assertEquals(2.0, $frequence['mediane']);
        $this->assertEquals(2.0, $frequence['moyenne']);
        $this->assertSame([['voyages' => 1, 'nombre' => 2], ['voyages' => 3, 'nombre' => 2]], $frequence['repartition']);
        $this->assertSame(1, $frequence['longs']);
        $this->assertSame(0, $frequence['sans_voyage']);
        $this->assertSame(7, $frequence['seuil_jours']);
        // En cours depuis le 20 : 3 voyages (le 21 et le 27), jamais compté comme intervalle.
        $this->assertSame(['depuis' => '2026-11-20', 'jours' => 7, 'voyages' => 3], $frequence['en_cours']);
    }

    public function test_historique_des_intervalles_du_plus_recent_au_plus_ancien_avec_pleins_regroupes(): void
    {
        $v = $this->vehicule();
        $this->scenario($v);

        $historique = $this->page($this->utilisateur(), ['vehicule_id' => $v->id])['frequence_intervalles'];

        $this->assertSame(4, $historique['total']);
        $this->assertSame(1, $historique['page']);
        $recent = $historique['lignes'][0];
        $this->assertSame('2026-11-10', $recent['precedent']['date']);
        $this->assertSame('2026-11-20', $recent['suivant']['date']);
        $this->assertSame(10, $recent['jours']);
        $this->assertSame(1, $recent['voyages']);
        $this->assertTrue($recent['long']);
        $this->assertFalse($recent['sans_voyage']);

        // D4 : les deux pleins du 02 forment un seul ravitaillement journalier, montants additionnés.
        $ancien = $historique['lignes'][3];
        $this->assertSame('2026-11-02', $ancien['precedent']['date']);
        $this->assertSame(2, $ancien['precedent']['nombre']);
        $this->assertEquals(150_000, $ancien['precedent']['montant']);
        $this->assertSame(3, $ancien['voyages']);
        $this->assertFalse($ancien['long']);
    }

    public function test_seuls_les_pleins_valides_du_type_carburant_et_les_rotations_parties_comptent(): void
    {
        $v = $this->vehicule();
        $this->plein($v, '2026-11-02');
        $this->plein($v, '2026-11-09');
        // Pas des pleins : soumis, rejeté, annulé, supprimé, carburant_2, autre véhicule.
        $this->plein($v, '2026-11-04', statut: StatutDepense::SOUMIS);
        $this->plein($v, '2026-11-05', statut: StatutDepense::REJETE);
        $this->plein($v, '2026-11-06', statut: StatutDepense::ANNULE);
        $this->plein($v, '2026-11-07')->delete();
        $this->plein($v, '2026-11-08', type: $this->type('carburant_2', CategorieDepense::INTERNE));
        $this->plein($this->vehicule('AUTRE'), '2026-11-05');

        // Voyages : vente livrée, vente au comptoir (validation), transfert parti.
        $this->vente($v, '2026-11-03 08:00:00');
        $this->vente($v, '2026-11-04 08:00:00', attributs: ['chargement_valide_at' => null, 'validated_at' => '2026-11-04 08:00:00', 'statut' => StatutCommandeVente::LIVRAISON_EN_COURS]);
        $this->transfert($v, '2026-11-05');
        // Pas des voyages : vente non partie, annulée, annulée pour erreur, supprimée ; transfert annulé.
        $this->vente($v, '2026-11-05 09:00:00', attributs: ['statut' => StatutCommandeVente::A_CHARGER]);
        $this->vente($v, '2026-11-05 10:00:00', attributs: ['statut' => StatutCommandeVente::ANNULEE]);
        $this->vente($v, '2026-11-05 11:00:00', attributs: ['statut' => StatutCommandeVente::ANNULEE_ERREUR_SAISIE]);
        $this->vente($v, '2026-11-06 08:00:00')->delete();
        $this->transfert($v, '2026-11-06', attributs: ['statut' => StatutTransfert::ANNULE->value]);

        $frequence = $this->page($this->utilisateur(), ['vehicule_id' => $v->id])['frequence'];

        $this->assertSame(1, $frequence['intervalles']);
        $this->assertSame([['voyages' => 3, 'nombre' => 1]], $frequence['repartition']);
    }

    public function test_convention_du_jour_le_plein_couvre_les_voyages_de_son_jour(): void
    {
        $v = $this->vehicule();
        $this->plein($v, '2026-11-02');
        $this->plein($v, '2026-11-04');
        $this->plein($v, '2026-11-06');
        // Voyage du 04, même avant le plein dans la journée : compté dans l'intervalle [04, 06[.
        $this->vente($v, '2026-11-04 06:00:00');
        $this->vente($v, '2026-11-02 18:00:00');

        $lignes = $this->page($this->utilisateur(), ['vehicule_id' => $v->id])['frequence_intervalles']['lignes'];

        $this->assertSame([1, 1], array_column($lignes, 'voyages'));
    }

    public function test_intervalle_rattache_a_la_periode_par_son_plein_de_fin(): void
    {
        $v = $this->vehicule();
        $this->plein($v, '2026-10-20');
        $this->plein($v, '2026-10-28');
        $this->plein($v, '2026-11-03');
        $this->vente($v, '2026-10-21 08:00:00');
        $this->vente($v, '2026-10-29 08:00:00');
        $this->vente($v, '2026-10-30 08:00:00');

        $props = $this->page($this->utilisateur(), ['vehicule_id' => $v->id]);

        // [28/10, 03/11[ appartient à novembre (plein de fin) ; [20/10, 28/10[ non.
        $this->assertSame(1, $props['frequence']['intervalles']);
        $this->assertSame('2026-10-28', $props['frequence_intervalles']['lignes'][0]['precedent']['date']);
        $this->assertSame(2, $props['frequence_intervalles']['lignes'][0]['voyages']);
    }

    public function test_intervalle_sans_voyage_signale_et_pas_d_intervalle_en_cours_sur_une_periode_passee(): void
    {
        $v = $this->vehicule();
        $this->plein($v, '2026-10-05');
        $this->plein($v, '2026-10-08');
        $this->plein($v, '2026-10-20');
        $this->vente($v, '2026-10-09 08:00:00');

        $frequence = $this->page($this->utilisateur(), ['vehicule_id' => $v->id, 'periode' => 'mois_precedent'])['frequence'];

        $this->assertSame(2, $frequence['intervalles']);
        $this->assertSame(1, $frequence['sans_voyage']);
        // [08, 20[ : 12 jours, signalé ; toujours compté (0 et 1 voyage dans la répartition).
        $this->assertSame(1, $frequence['longs']);
        $this->assertEquals(0.5, $frequence['mediane']);
        $this->assertSame([['voyages' => 0, 'nombre' => 1], ['voyages' => 1, 'nombre' => 1]], $frequence['repartition']);
        $this->assertNull($frequence['en_cours']);
    }

    public function test_mediane_avec_un_nombre_impair_d_intervalles_et_moyenne_arrondie(): void
    {
        $v = $this->vehicule();
        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'] as $jour) {
            $this->plein($v, $jour);
        }
        // Voyages 1, 2, 4 : médiane 2, moyenne 2,3.
        $this->vente($v, '2026-11-02 08:00:00');
        $this->vente($v, '2026-11-03 08:00:00');
        $this->vente($v, '2026-11-03 09:00:00');
        foreach (range(8, 11) as $h) {
            $this->vente($v, sprintf('2026-11-04 %02d:00:00', $h));
        }

        $frequence = $this->page($this->utilisateur(), ['vehicule_id' => $v->id])['frequence'];

        $this->assertEquals(2.0, $frequence['mediane']);
        $this->assertEquals(2.3, $frequence['moyenne']);
    }

    public function test_le_filtre_agence_ne_s_applique_pas_a_la_frequence(): void
    {
        $v = $this->vehicule();
        $this->plein($v, '2026-11-02');
        $this->plein($v, '2026-11-09', site: $this->cba);
        $this->vente($v, '2026-11-03 08:00:00', $this->cba);

        $frequence = $this->page($this->utilisateur(), ['vehicule_id' => $v->id, 'site_id' => $this->matoto->id])['frequence'];

        $this->assertSame([['voyages' => 1, 'nombre' => 1]], $frequence['repartition']);
    }

    public function test_sans_vehicule_selectionne_aucune_frequence(): void
    {
        $props = $this->page($this->utilisateur());

        $this->assertNull($props['frequence']);
        $this->assertNull($props['frequence_intervalles']);
    }

    // ── Pagination ────────────────────────────────────────────────────────────────────────

    public function test_historique_pagine_par_le_serveur_sans_renvoyer_les_statistiques(): void
    {
        $v = $this->vehicule();
        // 26 jours de plein : 25 intervalles, du 1er au 26 novembre.
        foreach (range(1, 26) as $jour) {
            $this->plein($v, sprintf('2026-11-%02d', $jour));
        }

        $this->assertCount(20, $this->page($this->utilisateur(), ['vehicule_id' => $v->id])['frequence_intervalles']['lignes']);

        $this->actingAs($this->utilisateur())
            ->get(route('dashboard.carburant-pneus', ['vehicule_id' => $v->id, 'page_intervalles' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('DashboardCarburantPneus')
                ->reloadOnly('frequence_intervalles', fn (Assert $reload) => $reload
                    ->where('frequence_intervalles.page', 2)
                    ->where('frequence_intervalles.total', 25)
                    ->count('frequence_intervalles.lignes', 5)
                    ->missing('frequence')
                    ->missing('carburant')));
    }

    // ── Droits et périmètre (D3) ──────────────────────────────────────────────────────────

    public function test_sans_lecture_des_ventes_ou_des_transferts_aucun_chiffre(): void
    {
        $v = $this->vehicule();
        $this->scenario($v);

        foreach ([['depenses.read', 'logistique.read'], ['depenses.read', 'ventes.read']] as $permissions) {
            $props = $this->page($this->utilisateur($permissions), ['vehicule_id' => $v->id]);

            $this->assertSame(['etat' => 'droits'], $props['frequence'], implode(',', $permissions));
            $this->assertNull($props['frequence_intervalles']);
        }
    }

    public function test_module_ventes_ou_logistique_desactive_aucun_chiffre(): void
    {
        $v = $this->vehicule();
        $this->scenario($v);

        foreach ([ModuleFeature::VENTES, ModuleFeature::LOGISTIQUE] as $module) {
            Feature::for($this->org)->deactivate($module);
            Feature::flushCache();

            $this->assertSame(['etat' => 'droits'], $this->page($this->utilisateur(), ['vehicule_id' => $v->id])['frequence'], $module);

            Feature::for($this->org)->activate($module);
            Feature::flushCache();
        }
    }

    public function test_perimetre_limite_resultat_si_tout_est_dans_ses_agences(): void
    {
        $v = $this->vehicule();
        $this->scenario($v);

        $frequence = $this->page($this->agent(), ['vehicule_id' => $v->id])['frequence'];

        $this->assertSame('ok', $frequence['etat']);
        $this->assertSame(4, $frequence['intervalles']);
    }

    public function test_perimetre_limite_une_vente_d_une_autre_agence_masque_tout(): void
    {
        $v = $this->vehicule();
        $this->scenario($v);
        $this->vente($v, '2026-11-12 16:00:00', $this->cba);

        $props = $this->page($this->agent(), ['vehicule_id' => $v->id]);

        // Aucune date, aucun montant, aucun nombre, aucun identifiant : l'état seul.
        $this->assertSame(['etat' => 'hors_perimetre'], $props['frequence']);
        $this->assertNull($props['frequence_intervalles']);
    }

    public function test_perimetre_limite_un_transfert_parti_d_une_autre_agence_masque_tout(): void
    {
        $v = $this->vehicule();
        $this->scenario($v);
        $this->transfert($v, '2026-11-22', $this->cba);

        $this->assertSame(['etat' => 'hors_perimetre'], $this->page($this->agent(), ['vehicule_id' => $v->id])['frequence']);
    }

    public function test_perimetre_limite_un_plein_hors_de_son_perimetre_masque_tout(): void
    {
        $v = $this->vehicule();
        $this->scenario($v);
        $this->plein($v, '2026-11-15', site: $this->cba);

        $this->assertSame(['etat' => 'hors_perimetre'], $this->page($this->agent(), ['vehicule_id' => $v->id])['frequence']);
    }

    public function test_perimetre_limite_les_voyages_du_jour_du_dernier_plein_d_une_periode_passee_ne_comptent_pas(): void
    {
        $v = $this->vehicule();
        $this->plein($v, '2026-10-05');
        $this->plein($v, '2026-10-10');
        $this->vente($v, '2026-10-06 08:00:00');
        // Le jour du dernier plein appartient à l'intervalle suivant, hors de la période : non lu.
        $this->vente($v, '2026-10-10 08:00:00', $this->cba);

        $frequence = $this->page($this->agent(), ['vehicule_id' => $v->id, 'periode' => 'mois_precedent'])['frequence'];

        $this->assertSame('ok', $frequence['etat']);
        $this->assertSame([['voyages' => 1, 'nombre' => 1]], $frequence['repartition']);
    }

    // ── Performances ──────────────────────────────────────────────────────────────────────

    public function test_nombre_de_requetes_independant_du_volume(): void
    {
        $periode = Periode::rapide('ce_mois', CarbonImmutable::now());
        // Agent limité : le contrôle du périmètre est compris dans la mesure.
        $agent = $this->agent();
        $remplir = function (int $jours): Vehicule {
            $v = $this->vehicule('V'.$jours);
            foreach (range(1, $jours) as $j) {
                $this->plein($v, sprintf('2026-11-%02d', $j));
                $this->vente($v, sprintf('2026-11-%02d 08:00:00', $j));
                $this->transfert($v, sprintf('2026-11-%02d', $j));
            }

            return $v;
        };
        $mesurer = function (Vehicule $v) use ($agent, $periode): int {
            // Instance neuve : aucun résultat mémorisé d'une mesure à l'autre.
            $service = app()->make(FrequenceRavitaillementService::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $statistiques = $service->statistiques($agent, $v->id, [$this->carburant->id], $periode, CarbonImmutable::now());
            $service->intervalles($agent, $v->id, [$this->carburant->id], $periode, 1, CarbonImmutable::now());
            $this->requetes = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            $this->assertSame('ok', $statistiques['etat']);

            return count($this->requetes);
        };
        // Permissions et modules chargés une fois avant les mesures.
        $mesurer($remplir(2));

        $petit = $remplir(3);
        $grand = $remplir(25);
        $this->assertSame($mesurer($petit), $mesurer($grand));
        // Statistiques et historique partagent un seul calcul : 2 lectures de pleins (période et plein
        // précédent), 2 de rotations (ventes, transferts), 2 des agences de l'utilisateur (rotations,
        // puis DepensePerimetre) et 1 comptage des pleins visibles dans son périmètre.
        $this->assertSame(7, $mesurer($grand), implode("\n", $this->requetes));
    }
}
