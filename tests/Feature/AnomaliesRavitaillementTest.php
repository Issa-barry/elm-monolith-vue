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
use App\Models\Parametre;
use App\Models\Site;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\Depenses\AnomaliesRavitaillementService;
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
 * Carte « Anomalies de ravitaillement » de Stat-Carburant & Pneus (docs/anomalies-ravitaillement.md) :
 * compte du compteur partagé (rang de la commande rattachée, DEPCARB-009), classes conforme /
 * avérée / potentielle / indéterminée, indicateurs et dénominateurs, filtres, droits D3, périmètre,
 * pagination et nombre de requêtes.
 */
class AnomaliesRavitaillementTest extends TestCase
{
    use RefreshDatabase;

    private const DROITS = ['depenses.read', 'ventes.read', 'logistique.read'];

    private Organization $org;

    private Site $matoto;

    private Site $cba;

    private DepenseType $carburant;

    /** Rang de création des commandes : une minute de plus à chaque commande. */
    private int $minute = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Vendredi 27 novembre 2026 : « Ce mois » = novembre.
        Carbon::setTestNow('2026-11-27 10:00:00');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(TableauDeBordFeature::CARBURANT_PNEUS);
        $this->matoto = Site::create(['organization_id' => $this->org->id, 'nom' => 'Matoto', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->cba = Site::create(['organization_id' => $this->org->id, 'nom' => 'CBA', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->carburant = DepenseType::factory()->create([
            'organization_id' => $this->org->id, 'code' => 'carburant', 'libelle' => 'CARBURANT',
            'categorie' => CategorieDepense::VEHICULE->value, 'commande_obligatoire' => true,
        ]);
        // Contrôle actif à 3, en vigueur seulement à partir du 20/12 : l'historique est « potentiel ».
        $this->regle(3, '2026-12-20 00:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Fabriques ─────────────────────────────────────────────────────────────────────────

    private function regle(int $seuil, ?string $depuis): void
    {
        Parametre::setDepensesFrequenceCarburant($this->org->id, true, $seuil);
        Parametre::set($this->org->id, Parametre::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_DEPUIS, $depuis);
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

    private function agent(): User
    {
        return $this->utilisateur(self::DROITS, 'agent_anomalies_test', $this->matoto);
    }

    private function vehicule(string $nom = 'MACKA'): Vehicule
    {
        return Vehicule::factory()->create(['organization_id' => $this->org->id, 'nom_vehicule' => $nom]);
    }

    /** Vente créée à la minute suivante (rang de création croissant). */
    private function vente(Vehicule $v, ?Site $site = null, array $attributs = []): CommandeVente
    {
        $vente = CommandeVente::create([
            'organization_id' => $this->org->id, 'site_id' => ($site ?? $this->matoto)->id, 'vehicule_id' => $v->id,
            'reference' => 'VTE-'.uniqid(), 'total_commande' => 10000, 'statut' => StatutCommandeVente::LIVREE,
            'chargement_valide_at' => '2026-11-01 08:00:00', ...$attributs,
        ]);
        DB::table('commandes_ventes')->where('id', $vente->id)->update(['created_at' => $this->prochaineMinute()]);

        return $vente;
    }

    private function transfert(Vehicule $v, ?Site $source = null): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id, 'reference' => 'TRF-'.uniqid(), 'site_source_id' => ($source ?? $this->matoto)->id,
            'site_destination_id' => $this->cba->id, 'vehicule_id' => $v->id, 'statut' => StatutTransfert::CLOTURE->value,
            'date_depart_reelle' => '2026-11-01', 'created_by' => User::factory()->create(['organization_id' => $this->org->id])->id,
        ]);
        DB::table('transferts_logistiques')->where('id', $transfert->id)->update(['created_at' => $this->prochaineMinute()]);

        return $transfert;
    }

    private function prochaineMinute(): string
    {
        return CarbonImmutable::parse('2026-10-01 06:00:00')->addMinutes(++$this->minute)->toDateTimeString();
    }

    /** Plein rattaché à `$commande` (null : plein sans commande, historique d'avant l'ADR 0031). */
    private function plein(Vehicule $v, string $date, CommandeVente|TransfertLogistique|null $commande, StatutDepense $statut = StatutDepense::VALIDE, ?Site $site = null, ?string $saisiLe = null): Depense
    {
        $depense = Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => User::factory()->create(['organization_id' => $this->org->id])->id,
            'depense_type_id' => $this->carburant->id,
            'site_id' => ($site ?? $this->matoto)->id,
            'beneficiaire_type' => CategorieDepense::VEHICULE->value,
            'beneficiaire_id' => $v->id,
            'montant' => 200_000,
            'date_depense' => $date,
            'statut' => $statut->value,
            'commande_vente_id' => $commande instanceof CommandeVente ? $commande->id : null,
            'transfert_logistique_id' => $commande instanceof TransfertLogistique ? $commande->id : null,
        ]);
        DB::table('depenses')->where('id', $depense->id)->update(['created_at' => $saisiLe ?? $date.' 12:00:00']);

        return $depense;
    }

    private function page(User $user, array $parametres = []): array
    {
        $reponse = $this->actingAs($user)->get(route('dashboard.carburant-pneus', $parametres));
        $reponse->assertOk()->assertSessionHasNoErrors();

        return $reponse->viewData('page')['props'];
    }

    // ── Classes ───────────────────────────────────────────────────────────────────────────

    public function test_seuil_de_trois_premier_plein_conforme_puis_anomalies_potentielles_et_conformes(): void
    {
        $v = $this->vehicule();
        $c = [];
        foreach (range(1, 7) as $i) {
            $c[$i] = $this->vente($v);
        }
        $this->plein($v, '2026-11-02', $c[1]); // premier plein : conforme
        $p2 = $this->plein($v, '2026-11-03', $c[2]); // 1 commande : sous le seuil
        $this->plein($v, '2026-11-05', $c[5]); // 3 commandes : conforme
        $p4 = $this->plein($v, '2026-11-06', $c[6]); // 1 commande : sous le seuil

        $props = $this->page($this->utilisateur());
        $stats = $props['anomalies'];

        $this->assertSame('ok', $stats['etat']);
        $this->assertSame(1, $stats['vehicules']);
        $this->assertSame(2, $stats['pleins_sous_seuil']);
        $this->assertSame(2, $stats['potentielles']);
        $this->assertSame(0, $stats['averees']);
        $this->assertSame(0, $stats['indeterminees']);
        // Dénominateur : pleins dont le compte est établi (le premier plein n'en a pas).
        $this->assertSame(3, $stats['evaluables']);
        $this->assertSame(4, $stats['pleins']);
        $this->assertSame(3, $stats['seuil']);
        $this->assertFalse($stats['seuil_historise']);
        $this->assertSame([['label' => 'Matoto', 'nombre' => 2]], $stats['agences']);

        $lignes = $props['anomalies_detail']['lignes'];
        $this->assertSame([$p4->id, $p2->id], array_column($lignes, 'depense_id'));
        $this->assertSame('potentielle', $lignes[0]['classe']);
        $this->assertSame(1, $lignes[0]['compte']);
        $this->assertSame(3, $lignes[0]['seuil']);
        $this->assertSame(2, $lignes[0]['ecart']);
        $this->assertSame($c[6]->reference, $lignes[0]['reference']);
        $this->assertSame('MACKA', $lignes[0]['vehicule']['nom']);
        $this->assertSame('Matoto', $lignes[0]['agence']);
    }

    public function test_deux_pleins_le_meme_jour_sont_evalues_un_par_un(): void
    {
        $v = $this->vehicule();
        $c1 = $this->vente($v);
        $c2 = $this->vente($v);
        $this->plein($v, '2026-11-10', $c1);
        $this->plein($v, '2026-11-10', $c2);

        $stats = $this->page($this->utilisateur())['anomalies'];

        $this->assertSame(1, $stats['pleins_sous_seuil']);
    }

    public function test_averee_seulement_pour_un_plein_saisi_apres_l_activation_du_controle(): void
    {
        $this->regle(3, '2026-11-15 00:00:00');
        $v = $this->vehicule();
        [$c1, $c2, $c3] = [$this->vente($v), $this->vente($v), $this->vente($v)];
        $this->plein($v, '2026-11-10', $c1);
        $avant = $this->plein($v, '2026-11-12', $c2, saisiLe: '2026-11-14 18:00:00');
        $apres = $this->plein($v, '2026-11-13', $c3, saisiLe: '2026-11-16 09:00:00');

        $props = $this->page($this->utilisateur());

        $this->assertSame(1, $props['anomalies']['averees']);
        $this->assertSame(1, $props['anomalies']['potentielles']);
        $this->assertSame('2026-11-15', $props['anomalies']['controle_depuis']);
        $classes = array_column($props['anomalies_detail']['lignes'], 'classe', 'depense_id');
        $this->assertSame('averee', $classes[$apres->id]);
        $this->assertSame('potentielle', $classes[$avant->id]);
    }

    public function test_aucune_anomalie_averee_quand_le_controle_est_desactive(): void
    {
        Parametre::setDepensesFrequenceCarburant($this->org->id, false, 3);
        $v = $this->vehicule();
        [$c1, $c2] = [$this->vente($v), $this->vente($v)];
        $this->plein($v, '2026-11-10', $c1);
        $this->plein($v, '2026-11-11', $c2);

        $stats = $this->page($this->utilisateur())['anomalies'];

        $this->assertSame(0, $stats['averees']);
        $this->assertSame(1, $stats['potentielles']);
        $this->assertFalse($stats['controle_actif']);
        $this->assertNull($stats['controle_depuis']);
    }

    public function test_indetermines_sans_commande_et_plein_precedent_sans_commande(): void
    {
        $v = $this->vehicule();
        $sans = $this->plein($v, '2026-11-02', null);
        $c1 = $this->vente($v);
        // Rattaché, mais un plein sans commande le précède : premier plein impossible à établir.
        $apresSans = $this->plein($v, '2026-11-03', $c1);
        $c2 = $this->vente($v);
        $this->vente($v);
        $c4 = $this->vente($v);
        $this->plein($v, '2026-11-05', $c2); // 1 commande, mais précédent = 03/11, rien entre : anomalie
        $intermediaire = $this->plein($v, '2026-11-06', null);
        $apresIntermediaire = $this->plein($v, '2026-11-07', $c4); // plein sans commande entre les deux

        $props = $this->page($this->utilisateur());
        $motifs = array_column($props['anomalies_detail']['lignes'], 'motif', 'depense_id');

        $this->assertSame('sans_commande', $motifs[$sans->id]);
        $this->assertSame('sans_commande', $motifs[$intermediaire->id]);
        $this->assertSame('precedent_sans_commande', $motifs[$apresSans->id]);
        $this->assertSame('precedent_sans_commande', $motifs[$apresIntermediaire->id]);
        $this->assertSame(4, $props['anomalies']['indeterminees']);
        // Jamais ajoutés aux anomalies ni au dénominateur.
        $this->assertSame(1, $props['anomalies']['pleins_sous_seuil']);
        $this->assertSame(1, $props['anomalies']['evaluables']);
    }

    public function test_vente_annulee_apres_le_plein_dans_l_intervalle_rend_le_plein_indetermine(): void
    {
        $v = $this->vehicule();
        $c1 = $this->vente($v);
        $annulee = $this->vente($v);
        $c3 = $this->vente($v);
        $this->plein($v, '2026-11-02', $c1);
        $plein = $this->plein($v, '2026-11-04', $c3);
        // Annulée le 10/11, après le plein du 04/11 : à la saisie, le compte était de 2.
        DB::table('commandes_ventes')->where('id', $annulee->id)->update(['statut' => StatutCommandeVente::ANNULEE->value, 'annulee_at' => '2026-11-10 09:00:00']);

        $props = $this->page($this->utilisateur());
        $ligne = collect($props['anomalies_detail']['lignes'])->firstWhere('depense_id', $plein->id);

        $this->assertSame('indeterminee', $ligne['classe']);
        $this->assertSame('annulation_apres', $ligne['motif']);
        $this->assertSame(0, $props['anomalies']['pleins_sous_seuil']);
    }

    public function test_vente_annulee_avant_le_plein_compte_normalement_et_annulation_sans_effet_si_seuil_atteint(): void
    {
        $v = $this->vehicule();
        $c1 = $this->vente($v);
        $annuleeAvant = $this->vente($v);
        $c3 = $this->vente($v);
        $this->plein($v, '2026-11-02', $c1);
        $plein = $this->plein($v, '2026-11-04', $c3);
        DB::table('commandes_ventes')->where('id', $annuleeAvant->id)->update(['statut' => StatutCommandeVente::ANNULEE->value, 'annulee_at' => '2026-11-03 09:00:00']);

        $ligne = collect($this->page($this->utilisateur())['anomalies_detail']['lignes'])->firstWhere('depense_id', $plein->id);

        $this->assertSame('potentielle', $ligne['classe']);
        $this->assertSame(1, $ligne['compte']);
    }

    public function test_le_seuil_vient_du_parametre_de_l_organisation(): void
    {
        $v = $this->vehicule();
        [$c1, $c2, $c3] = [$this->vente($v), $this->vente($v), $this->vente($v)];
        $this->plein($v, '2026-11-02', $c1);
        $this->plein($v, '2026-11-04', $c3); // 2 commandes

        $this->assertSame(1, $this->page($this->utilisateur())['anomalies']['pleins_sous_seuil']);

        $this->regle(2, '2026-12-20 00:00:00');
        $stats = $this->page($this->utilisateur())['anomalies'];
        $this->assertSame(0, $stats['pleins_sous_seuil']);
        $this->assertSame(2, $stats['seuil']);
    }

    public function test_statuts_du_compteur_partage_brouillon_compris_et_rejete_exclu(): void
    {
        $v = $this->vehicule();
        [$c1, $c2, $c3] = [$this->vente($v), $this->vente($v), $this->vente($v)];
        $this->plein($v, '2026-11-02', $c1);
        // Un plein rejeté ne compte pas : le suivant est mesuré depuis le 02/11.
        $this->plein($v, '2026-11-03', $c2, StatutDepense::REJETE);
        $brouillon = $this->plein($v, '2026-11-04', $c3, StatutDepense::BROUILLON);

        $ligne = collect($this->page($this->utilisateur())['anomalies_detail']['lignes'])->firstWhere('depense_id', $brouillon->id);

        $this->assertSame(2, $ligne['compte']);
        $this->assertSame('brouillon', $ligne['statut']);
    }

    public function test_commandes_de_toutes_les_agences_et_transferts_comptes(): void
    {
        $v = $this->vehicule();
        $c1 = $this->vente($v);
        $this->vente($v, $this->cba);
        $this->transfert($v, $this->cba);
        $c4 = $this->vente($v);
        $this->plein($v, '2026-11-02', $c1);
        $this->plein($v, '2026-11-05', $c4);

        $this->assertSame(0, $this->page($this->utilisateur())['anomalies']['pleins_sous_seuil']);
    }

    // ── Filtres ───────────────────────────────────────────────────────────────────────────

    public function test_plein_precedent_avant_la_periode_et_filtres_agence_et_vehicule(): void
    {
        $v = $this->vehicule('MACKA');
        $w = $this->vehicule('KALOUM');
        [$c1, $c2] = [$this->vente($v), $this->vente($v)];
        [$d1, $d2] = [$this->vente($w), $this->vente($w)];
        $this->plein($v, '2026-10-30', $c1); // octobre : plein précédent hors période
        $this->plein($v, '2026-11-02', $c2);
        $this->plein($w, '2026-11-03', $d1);
        $this->plein($w, '2026-11-04', $d2, site: $this->cba);

        $admin = $this->utilisateur();
        $this->assertSame(2, $this->page($admin)['anomalies']['pleins_sous_seuil']);
        $this->assertSame(2, $this->page($admin)['anomalies']['vehicules']);

        $parAgence = $this->page($admin, ['site_id' => $this->cba->id])['anomalies'];
        $this->assertSame(1, $parAgence['pleins_sous_seuil']);
        $this->assertSame([['label' => 'CBA', 'nombre' => 1]], $parAgence['agences']);

        $parVehicule = $this->page($admin, ['vehicule_id' => $v->id])['anomalies'];
        $this->assertSame(1, $parVehicule['pleins_sous_seuil']);
        $this->assertSame(1, $parVehicule['vehicules']);
    }

    public function test_dernier_plein_avant_la_periode_sans_commande_rend_le_premier_plein_de_la_periode_indetermine(): void
    {
        $v = $this->vehicule();
        $c1 = $this->vente($v);
        $this->plein($v, '2026-10-20', $c1);
        $this->plein($v, '2026-10-28', null); // dernier plein avant novembre : sans commande
        $c2 = $this->vente($v);
        $plein = $this->plein($v, '2026-11-02', $c2);

        $ligne = collect($this->page($this->utilisateur())['anomalies_detail']['lignes'])->firstWhere('depense_id', $plein->id);

        $this->assertSame('indeterminee', $ligne['classe']);
        $this->assertSame('precedent_sans_commande', $ligne['motif']);
    }

    public function test_pagination_par_le_serveur_sans_renvoyer_les_statistiques(): void
    {
        $v = $this->vehicule();
        foreach (range(1, 26) as $jour) {
            $this->plein($v, sprintf('2026-11-%02d', $jour), $this->vente($v));
        }

        $this->actingAs($this->utilisateur())
            ->get(route('dashboard.carburant-pneus', ['page_anomalies' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('DashboardCarburantPneus')
                ->reloadOnly('anomalies_detail', fn (Assert $reload) => $reload
                    ->where('anomalies_detail.page', 2)
                    ->where('anomalies_detail.total', 25)
                    ->count('anomalies_detail.lignes', 5)
                    ->missing('anomalies')
                    ->missing('carburant')));
    }

    // ── Droits, périmètre, isolation ──────────────────────────────────────────────────────

    public function test_sans_lecture_des_ventes_ou_module_logistique_desactive_aucun_chiffre(): void
    {
        $v = $this->vehicule();
        [$c1, $c2] = [$this->vente($v), $this->vente($v)];
        $this->plein($v, '2026-11-02', $c1);
        $this->plein($v, '2026-11-03', $c2);

        $props = $this->page($this->utilisateur(['depenses.read', 'logistique.read']));
        $this->assertSame(['etat' => 'droits'], $props['anomalies']);
        $this->assertNull($props['anomalies_detail']);

        Feature::for($this->org)->deactivate(ModuleFeature::LOGISTIQUE);
        Feature::flushCache();
        $this->assertSame(['etat' => 'droits'], $this->page($this->utilisateur())['anomalies']);
    }

    public function test_perimetre_limite_exclut_le_vehicule_dont_une_commande_sort_du_perimetre(): void
    {
        $dedans = $this->vehicule('DEDANS');
        $dehors = $this->vehicule('DEHORS');
        [$a1, $a2] = [$this->vente($dedans), $this->vente($dedans)];
        $this->plein($dedans, '2026-11-02', $a1);
        $this->plein($dedans, '2026-11-03', $a2);
        $b1 = $this->vente($dehors);
        $this->vente($dehors, $this->cba);
        $b3 = $this->vente($dehors);
        $this->plein($dehors, '2026-11-02', $b1);
        $this->plein($dehors, '2026-11-04', $b3);

        $props = $this->page($this->agent());

        $this->assertSame(1, $props['anomalies']['vehicules']);
        $this->assertTrue($props['anomalies']['vehicules_exclus']);
        $this->assertSame(['DEDANS'], array_unique(array_column(array_column($props['anomalies_detail']['lignes'], 'vehicule'), 'nom')));
        $this->assertFalse($this->page($this->utilisateur())['anomalies']['vehicules_exclus']);
    }

    public function test_perimetre_limite_exclut_le_vehicule_dont_un_plein_utilise_sort_du_perimetre(): void
    {
        $v = $this->vehicule();
        [$c1, $c2] = [$this->vente($v), $this->vente($v)];
        $this->plein($v, '2026-11-02', $c1, site: $this->cba);
        $this->plein($v, '2026-11-03', $c2);

        $stats = $this->page($this->agent())['anomalies'];

        $this->assertSame(0, $stats['pleins_sous_seuil']);
        $this->assertTrue($stats['vehicules_exclus']);
    }

    public function test_isolation_entre_organisations(): void
    {
        $autre = Organization::factory()->create();
        $type = DepenseType::factory()->create(['organization_id' => $autre->id, 'code' => 'carburant', 'categorie' => CategorieDepense::VEHICULE->value, 'commande_obligatoire' => true]);
        $vAutre = Vehicule::factory()->create(['organization_id' => $autre->id]);
        foreach (['2026-11-02', '2026-11-03'] as $date) {
            $vente = CommandeVente::create(['organization_id' => $autre->id, 'vehicule_id' => $vAutre->id, 'reference' => 'X-'.uniqid(), 'total_commande' => 1, 'statut' => StatutCommandeVente::LIVREE]);
            Depense::factory()->create([
                'organization_id' => $autre->id, 'user_id' => User::factory()->create(['organization_id' => $autre->id])->id,
                'depense_type_id' => $type->id, 'beneficiaire_type' => CategorieDepense::VEHICULE->value, 'beneficiaire_id' => $vAutre->id,
                'date_depense' => $date, 'statut' => StatutDepense::VALIDE->value, 'commande_vente_id' => $vente->id,
            ]);
        }

        $stats = $this->page($this->utilisateur())['anomalies'];

        $this->assertSame(0, $stats['pleins']);
        $this->assertSame(0, $stats['pleins_sous_seuil']);
    }

    // ── Performances ──────────────────────────────────────────────────────────────────────

    public function test_nombre_de_requetes_independant_du_volume(): void
    {
        $periode = Periode::rapide('ce_mois', CarbonImmutable::now());
        $agent = $this->agent();
        $remplir = function (int $vehicules) {
            foreach (range(1, $vehicules) as $n) {
                $v = $this->vehicule('V'.$n);
                foreach (range(1, 6) as $jour) {
                    $this->vente($v, $jour % 2 ? $this->matoto : $this->cba);
                    $this->plein($v, sprintf('2026-11-%02d', $jour), $this->vente($v));
                }
            }
        };
        $mesurer = function () use ($agent, $periode): int {
            $service = app()->make(AnomaliesRavitaillementService::class);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $service->statistiques($agent, $periode, null, null);
            $service->detail($agent, $periode, null, null);
            $nombre = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $nombre;
        };

        $remplir(2);
        $mesurer(); // permissions et paramètres chargés
        $petit = $mesurer();
        $remplir(10);

        $this->assertSame($petit, $mesurer());
    }
}
