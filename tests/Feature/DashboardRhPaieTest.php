<?php

namespace Tests\Feature;

use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutTypeRemuneration;
use App\Features\TableauDeBordFeature;
use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaieLigne;
use App\Models\PaiePaiement;
use App\Models\PaiePeriode;
use App\Models\Site;
use App\Models\TransmissionPaie;
use App\Models\TransmissionPaieLigne;
use App\Models\TypeRemuneration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Stat-RH lot R2 (docs/tableau-de-bord-rh.md, décisions du 29/11/2026) : bloc Primes (version
 * validée par les RH, sinon calcul provisoire du mois ouvert) et bloc Paie (périodes validées par la
 * Comptabilité), mois de paie qui recoupent la période, agence enregistrée dans la paie, une
 * permission par liste.
 */
class DashboardRhPaieTest extends TestCase
{
    use RefreshDatabase;

    private const PRIMES = 'rh-transmissions-paie.read';

    private const PAIE = 'rh-paie.read';

    private Organization $org;

    private Site $matoto;

    private Site $cba;

    protected function setUp(): void
    {
        parent::setUp();
        // Jeudi 26 novembre 2026 : « Ce mois » = paie de novembre.
        Carbon::setTestNow('2026-11-26 10:00:00');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(TableauDeBordFeature::RH);
        $this->matoto = Site::create(['organization_id' => $this->org->id, 'nom' => 'Matoto', 'type' => 'depot']);
        $this->cba = Site::create(['organization_id' => $this->org->id, 'nom' => 'CBA', 'type' => 'depot']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Fabriques ─────────────────────────────────────────────────────────────────────────

    private function utilisateur(?Site $site, array $permissions = [self::PRIMES, self::PAIE], string $role = 'admin_entreprise', ?Organization $org = null): User
    {
        $org ??= $this->org;
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        foreach ([self::PRIMES, self::PAIE, 'rh-employes.read', ...$permissions] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole($role);
        $user->givePermissionTo($permissions);
        if ($site !== null) {
            $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);
        }

        return $user;
    }

    private function salarie(?Site $site, float $salaire = 1_500_000, ?Organization $org = null): Employe
    {
        $org ??= $this->org;
        $e = Employe::factory()->create(['organization_id' => $org->id, 'site_id' => $site?->id, 'date_embauche' => '2025-01-01']);
        Contrat::create(['organization_id' => $org->id, 'employe_id' => $e->id, 'type_contrat' => 'cdi',
            'date_debut' => '2025-01-01', 'salaire_base' => $salaire, 'statut_contrat' => 'actif']);

        return $e;
    }

    private function type(string $code, string $categorie = 'prime', ?Organization $org = null): TypeRemuneration
    {
        return TypeRemuneration::create([
            'organization_id' => ($org ?? $this->org)->id, 'code' => $code, 'libelle' => ucfirst(strtolower($code)),
            'categorie' => $categorie, 'mode_calcul' => 'montant_fixe', 'periodicite' => 'mensuelle',
            'nature_montant' => 'fixe', 'proratisable' => true, 'statut' => StatutTypeRemuneration::ACTIF->value,
        ]);
    }

    private function prime(Employe $e, TypeRemuneration $t, float $montant, string $statut = 'validee'): AffectationRemuneration
    {
        return AffectationRemuneration::create([
            'organization_id' => $e->organization_id, 'employe_id' => $e->id, 'type_remuneration_id' => $t->id,
            'date_debut' => '2026-01-01', 'montant' => $montant,
            'statut' => StatutAffectationRemuneration::from($statut)->value,
        ]);
    }

    /**
     * Version validée par les RH (statut `transmise`), lignes figées données telles quelles.
     *
     * @param  list<array{employe: Employe, site: ?Site, origine: string, montant: float, type?: TypeRemuneration, versement?: string}>  $lignes
     */
    private function version(int $mois, array $lignes, string $statut = 'transmise'): TransmissionPaie
    {
        $t = TransmissionPaie::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => $mois,
            'version' => 1, 'statut' => $statut]);
        foreach ($lignes as $i => $l) {
            TransmissionPaieLigne::create([
                'transmission_paie_id' => $t->id, 'organization_id' => $this->org->id,
                'employe_id' => $l['employe']->id, 'nom_salarie' => 'Salarié', 'site_id' => $l['site']?->id,
                'origine' => $l['origine'], 'type_remuneration_id' => ($l['type'] ?? null)?->id,
                'code' => ($l['type'] ?? null)?->code, 'libelle' => ($l['type'] ?? null)?->libelle ?? 'Salaire de base',
                'versement' => $l['versement'] ?? 'verse', 'du' => "2026-{$mois}-01", 'au' => "2026-{$mois}-28",
                'jours' => 28, 'jours_mois' => 30, 'montant' => $l['montant'], 'detail_calcul' => '—', 'ordre' => $i,
            ]);
        }

        return $t;
    }

    private function periodePaie(int $mois, string $statut = 'valide_rh', ?TransmissionPaie $transmission = null): PaiePeriode
    {
        return PaiePeriode::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => $mois,
            'statut' => $statut, 'transmission_paie_id' => $transmission?->id]);
    }

    private function lignePaie(PaiePeriode $p, Employe $e, float $brut, float $primes, float $net, float $paye = 0): PaieLigne
    {
        $ligne = PaieLigne::create(['paie_periode_id' => $p->id, 'employe_id' => $e->id, 'salaire_base' => $brut - $primes,
            'total_primes' => $primes, 'brut' => $brut, 'net' => $net, 'statut' => 'calcule']);
        if ($paye > 0) {
            // Sans l'écriture comptable de PaiePaiement::booted() : seul le montant enregistré compte ici.
            PaiePaiement::withoutEvents(fn () => PaiePaiement::create(['paie_ligne_id' => $ligne->id,
                'montant' => $paye, 'date_paiement' => '2026-11-05', 'mode_paiement' => 'especes']));
        }

        return $ligne;
    }

    private function page(User $user, array $parametres = []): array
    {
        $donnees = [];
        $this->actingAs($user)
            ->get(route('dashboard.rh', $parametres))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$donnees) {
                $page->component('DashboardRh');
                $donnees = $page->toArray()['props'];
            });

        return $donnees;
    }

    // ── Accès ─────────────────────────────────────────────────────────────────────────────

    public function test_chaque_permission_de_paie_ouvre_la_page_avec_son_seul_bloc(): void
    {
        $primesSeules = $this->page($this->utilisateur($this->matoto, [self::PRIMES]));
        $this->assertSame(['effectifs' => false, 'contrats' => false, 'absences' => false, 'primes' => true, 'paie' => false], $primesSeules['blocs']);
        $this->assertNotNull($primesSeules['primes']);
        $this->assertNull($primesSeules['paie']);
        $this->assertNull($primesSeules['effectifs']);

        $paieSeule = $this->page($this->utilisateur($this->matoto, [self::PAIE]));
        $this->assertSame(['effectifs' => false, 'contrats' => false, 'absences' => false, 'primes' => false, 'paie' => true], $paieSeule['blocs']);
        $this->assertNull($paieSeule['primes']);
        $this->assertNotNull($paieSeule['paie']);
    }

    public function test_les_permissions_rh_sans_paie_ne_recoivent_aucun_montant(): void
    {
        $this->prime($this->salarie($this->matoto), $this->type('TRANSPORT'), 200_000);

        $props = $this->page($this->utilisateur($this->matoto, ['rh-employes.read']));

        $this->assertNull($props['primes']);
        $this->assertNull($props['paie']);
    }

    // ── Primes ────────────────────────────────────────────────────────────────────────────

    public function test_primes_du_mois_ouvert_calculees_des_la_saisie_et_marquees_provisoires(): void
    {
        $a = $this->salarie($this->matoto);
        $b = $this->salarie($this->cba, 1_000_000);
        $this->salarie($this->matoto);
        $transport = $this->type('TRANSPORT');
        $this->prime($a, $transport, 200_000);
        $this->prime($b, $transport, 200_000);
        $this->prime($a, $this->type('LOGEMENT'), 300_000);
        $this->prime($a, $this->type('VOITURE', 'avantage_nature'), 150_000);
        $this->prime($b, $this->type('RENDEMENT'), 999_000, 'a_valider');

        $primes = $this->page($this->utilisateur($this->matoto))['primes'];

        $this->assertSame([['annee' => 2026, 'mois' => 11, 'libelle' => 'Novembre 2026', 'statut' => 'provisoire']], $primes['mois']);
        $this->assertEquals(700_000, $primes['primes']);
        $this->assertEquals(150_000, $primes['avantages']);
        // Salaires de base (1,5 M × 2 + 1 M) + primes versées ; l'avantage en nature n'est pas versé.
        $this->assertEquals(4_700_000, $primes['total_verse']);
        $this->assertSame(2, $primes['beneficiaires']);
        $this->assertSame(3, $primes['salaries']);
        $this->assertSame(['TRANSPORT', 'LOGEMENT', 'VOITURE'], array_column($primes['par_type'], 'code'));
        $this->assertSame([2, 1, 1], array_column($primes['par_type'], 'beneficiaires'));
        $this->assertEquals([400_000, 300_000, 150_000], array_column($primes['par_type'], 'montant'));
        $this->assertSame('valorise', $primes['par_type'][2]['versement']);
    }

    public function test_version_validee_par_les_rh_remplace_le_calcul_et_garde_son_agence(): void
    {
        $a = $this->salarie($this->matoto);
        $transport = $this->type('TRANSPORT');
        $this->prime($a, $transport, 999_000);
        $this->version(11, [
            ['employe' => $a, 'site' => $this->cba, 'origine' => 'contrat', 'montant' => 1_500_000],
            ['employe' => $a, 'site' => $this->cba, 'origine' => 'affectation', 'type' => $transport, 'montant' => 200_000],
        ]);

        $user = $this->utilisateur($this->matoto);
        $toutes = $this->page($user)['primes'];
        $this->assertSame('valide', $toutes['mois'][0]['statut']);
        $this->assertEquals(200_000, $toutes['primes']);
        $this->assertEquals(1_700_000, $toutes['total_verse']);

        // Muté à Matoto après la validation : ses montants restent à CBA, l'agence de la paie.
        $this->assertEquals(200_000, $this->page($user, ['site_id' => $this->cba->id])['primes']['primes']);
        $this->assertEquals(0, $this->page($user, ['site_id' => $this->matoto->id])['primes']['primes']);
    }

    public function test_mois_fige_sans_version_validee_ne_donne_rien_et_le_mois_ouvert_est_estime(): void
    {
        $a = $this->salarie($this->matoto);
        $this->prime($a, $this->type('TRANSPORT'), 200_000);
        // Octobre figé par la Comptabilité (paie antérieure aux transmissions) : novembre est ouvert.
        $this->periodePaie(10);

        $primes = $this->page($this->utilisateur($this->matoto), ['date_debut' => '2026-09-15', 'date_fin' => '2026-11-26'])['primes'];

        $this->assertSame(['aucune', 'aucune', 'provisoire'], array_column($primes['mois'], 'statut'));
        $this->assertSame(['Septembre 2026', 'Octobre 2026', 'Novembre 2026'], array_column($primes['mois'], 'libelle'));
        $this->assertEquals(200_000, $primes['primes']);
    }

    public function test_sans_mois_fige_seul_le_mois_en_cours_est_estime(): void
    {
        $this->prime($this->salarie($this->matoto), $this->type('TRANSPORT'), 200_000);

        $primes = $this->page($this->utilisateur($this->matoto), ['periode' => 'cette_annee'])['primes'];

        $this->assertCount(11, $primes['mois']);
        $this->assertSame('aucune', $primes['mois'][9]['statut']);
        $this->assertSame('provisoire', $primes['mois'][10]['statut']);
        $this->assertEquals(200_000, $primes['primes']);
    }

    public function test_jamais_de_mois_a_venir_et_toutes_les_periodes_part_du_premier_mois_connu(): void
    {
        $user = $this->utilisateur($this->matoto);

        $avenir = $this->page($user, ['date_debut' => '2027-01-01', 'date_fin' => '2027-03-31'])['primes'];
        $this->assertSame([], $avenir['mois']);
        $this->assertEquals(0, $avenir['primes']);

        $this->assertSame(['Novembre 2026'], array_column($this->page($user, ['periode' => 'tout'])['primes']['mois'], 'libelle'));

        $this->periodePaie(9, 'brouillon');
        $this->assertSame(['Septembre 2026', 'Octobre 2026', 'Novembre 2026'],
            array_column($this->page($user, ['periode' => 'tout'])['primes']['mois'], 'libelle'));
    }

    public function test_primes_limitees_aux_agences_de_l_utilisateur(): void
    {
        $transport = $this->type('TRANSPORT');
        $this->prime($this->salarie($this->matoto), $transport, 200_000);
        $this->prime($this->salarie($this->cba), $transport, 300_000);
        $this->prime($this->salarie(null), $transport, 400_000);

        $this->assertEquals(900_000, $this->page($this->utilisateur($this->matoto))['primes']['primes']);
        // Hors vision de toutes les agences : sa seule agence, jamais les salariés sans agence.
        $manager = $this->utilisateur($this->matoto, [self::PRIMES], 'manager');
        $this->assertEquals(200_000, $this->page($manager)['primes']['primes']);
        $this->get(route('dashboard.rh', ['site_id' => $this->cba->id]))->assertSessionHasErrors('site_id');
    }

    public function test_primes_isolees_par_organisation(): void
    {
        $autre = Organization::factory()->create();
        Site::create(['organization_id' => $autre->id, 'nom' => 'Ailleurs', 'type' => 'depot']);
        $this->prime($this->salarie(null, 1_000_000, $autre), $this->type('TRANSPORT', 'prime', $autre), 500_000);
        $this->prime($this->salarie($this->matoto), $this->type('TRANSPORT'), 200_000);

        $this->assertEquals(200_000, $this->page($this->utilisateur($this->matoto))['primes']['primes']);
    }

    // ── Paie ──────────────────────────────────────────────────────────────────────────────

    public function test_paie_validee_masse_primes_paye_et_reste_a_payer(): void
    {
        $a = $this->salarie($this->matoto);
        $b = $this->salarie($this->cba);
        $octobre = $this->periodePaie(10, 'valide_rh', $this->version(10, [
            ['employe' => $a, 'site' => $this->matoto, 'origine' => 'contrat', 'montant' => 1_500_000],
            ['employe' => $b, 'site' => $this->cba, 'origine' => 'contrat', 'montant' => 1_500_000],
        ]));
        $this->lignePaie($octobre, $a, 1_700_000, 200_000, 1_600_000, 1_000_000);
        $this->lignePaie($octobre, $b, 1_500_000, 0, 1_500_000, 1_500_000);
        // Novembre seulement calculé : pas encore validé par la Comptabilité, jamais compté.
        $this->lignePaie($this->periodePaie(11, 'calcule'), $a, 9_000_000, 0, 9_000_000);

        $paie = $this->page($this->utilisateur($this->matoto), ['date_debut' => '2026-10-01', 'date_fin' => '2026-11-26'])['paie'];

        $this->assertSame(['Octobre 2026'], $paie['mois']);
        $this->assertEquals(3_200_000, $paie['masse_salariale']);
        $this->assertEquals(200_000, $paie['primes']);
        $this->assertEquals(3_100_000, $paie['net']);
        $this->assertEquals(2_500_000, $paie['paye']);
        $this->assertEquals(600_000, $paie['reste']);
        $this->assertSame(2, $paie['salaries']);
        $this->assertSame(1, $paie['salaries_a_payer']);
    }

    public function test_paie_rattachee_a_l_agence_de_la_version_reprise(): void
    {
        $a = $this->salarie($this->matoto);
        $ancien = $this->salarie($this->matoto);
        $octobre = $this->periodePaie(10, 'paye', $this->version(10, [
            ['employe' => $a, 'site' => $this->cba, 'origine' => 'contrat', 'montant' => 1_500_000],
        ]));
        $this->lignePaie($octobre, $a, 1_500_000, 0, 1_500_000);
        // Période d'avant les transmissions (sans version) : agence actuelle du salarié.
        $septembre = $this->periodePaie(9, 'cloture');
        $this->lignePaie($septembre, $ancien, 1_000_000, 0, 1_000_000);

        $user = $this->utilisateur($this->matoto);
        $parametres = ['date_debut' => '2026-09-01', 'date_fin' => '2026-10-31'];
        $this->assertEquals(1_500_000, $this->page($user, [...$parametres, 'site_id' => $this->cba->id])['paie']['masse_salariale']);
        $this->assertEquals(1_000_000, $this->page($user, [...$parametres, 'site_id' => $this->matoto->id])['paie']['masse_salariale']);
    }

    public function test_rien_n_est_saisi_les_blocs_valent_zero(): void
    {
        $props = $this->page($this->utilisateur($this->matoto));

        $this->assertEquals(0, $props['primes']['primes']);
        $this->assertSame([], $props['primes']['par_type']);
        $this->assertSame([], $props['paie']['mois']);
        $this->assertEquals(0, $props['paie']['reste']);
    }
}
