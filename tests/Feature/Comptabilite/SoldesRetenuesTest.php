<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\RythmePaie;
use App\Enums\StatutDepense;
use App\Enums\TypeVariablePaie;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaiePeriode;
use App\Models\PaieRythme;
use App\Models\PaieVariable;
use App\Models\Site;
use App\Models\User;
use App\Services\Comptabilite\ReprisePaieService;
use App\Services\Comptabilite\SoldesRetenuesService;
use App\Services\Comptabilite\ValidationPeriodePaieService;
use App\Services\PaieCalculService;
use App\Services\Rh\DepartEmployeService;
use App\Services\Rh\Paie\TransmissionPaieService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\Feature\Concerns\HasPaieSalaries;
use Tests\TestCase;

/**
 * Écran RH → Soldes de retenues (ADR 0075, PAIE-010) : soldes à reporter avec leur situation et leur
 * historique, excédents non récupérés listés sans prélèvement. Salaire de 3 000 000 GNF par mois,
 * soit 1 500 000 par quinzaine ; avance de 2 000 000 le 5/12.
 */
class SoldesRetenuesTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasPaieSalaries, RefreshDatabase;

    private Site $agence;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-05 09:00:00');
        config(['paie.quinzaines_disponibles' => true, 'paie.report_retenues_actif' => true]);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->initOrgAndUser(['rh-soldes-paie.read']);
        $this->agence = $this->user->sites()->wherePivot('is_default', true)->firstOrFail();
        PaieRythme::create(['organization_id' => $this->org->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => '2026-12-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function avance(Employe $e, float $montant = 2_000_000, TypeVariablePaie $type = TypeVariablePaie::AVANCE, ?Organization $org = null): Depense
    {
        $org ??= $this->org;
        // Un seul type par libellé dans l'organisation (ADR 0076) : réutilisé d'une avance à l'autre.
        $type = DepenseType::query()->where('organization_id', $org->id)->where('type_paie', $type->value)->first()
            ?? DepenseType::factory()->employe()->create(['organization_id' => $org->id, 'libelle' => $type->label(), 'type_paie' => $type->value]);
        $depense = Depense::factory()->create([
            'organization_id' => $org->id, 'user_id' => $this->user->id, 'depense_type_id' => $type->id,
            'beneficiaire_type' => 'employe', 'beneficiaire_id' => $e->id, 'montant' => $montant,
            'date_depense' => '2026-12-05', 'statut' => StatutDepense::SOUMIS->value,
        ]);
        $depense->update(['statut' => StatutDepense::VALIDE]);

        return $depense;
    }

    private function reprendre(int $quinzaine, ?Organization $org = null): PaiePeriode
    {
        $org ??= $this->org;
        $acteur = $this->acteurPaie($org);
        $rh = app(TransmissionPaieService::class);
        $version = $rh->valider($rh->preparer($acteur, 2026, 12, null, $quinzaine), $acteur);
        $periode = app(PaieCalculService::class)->getOrCreerPeriode($org->id, 12, 2026, $quinzaine);

        return app(ReprisePaieService::class)->reprendre($periode, $version->id, $acteur)->fresh();
    }

    private function valider(PaiePeriode $periode, ?Organization $org = null): PaiePeriode
    {
        return app(ValidationPeriodePaieService::class)->valider($periode, $this->acteurPaie($org ?? $this->org));
    }

    private function soldes(array $filtres = [], array $siteIds = [], ?User $user = null): array
    {
        return app(SoldesRetenuesService::class)->soldes($user ?? $this->user, $filtres, $siteIds);
    }

    private function excedents(?User $user = null): array
    {
        return app(SoldesRetenuesService::class)->excedents($user ?? $this->user, [], []);
    }

    public function test_un_solde_reporte_sur_la_paie_ouverte_est_suivi_avec_son_historique(): void
    {
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->avance($e);
        $this->valider($this->reprendre(1));
        $this->reprendre(2);

        $soldes = $this->soldes();

        $this->assertCount(1, $soldes);
        $this->assertSame(
            ['report_en_cours', 2_000_000.0, 1_500_000.0, 500_000.0],
            [$soldes[0]['situation'], $soldes[0]['montant_initial'], $soldes[0]['recupere'], $soldes[0]['solde']],
        );
        $this->assertSame(
            [[true, 2_000_000.0, 1_500_000.0, 500_000.0], [false, 500_000.0, null, null]],
            array_map(fn (array $h) => [$h['validee'], $h['demande'], $h['retenu'], $h['reste']], $soldes[0]['historique']),
        );
        $this->assertSame([], $this->excedents(), 'Un solde reporté n’est pas un excédent perdu.');
    }

    public function test_un_solde_entierement_recupere_disparait_de_la_liste(): void
    {
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->avance($e);
        $this->valider($this->reprendre(1));
        $this->valider($this->reprendre(2));

        $this->assertSame([], $this->soldes());
        $this->assertSame([], $this->excedents());
    }

    public function test_le_solde_d_un_salarie_sorti_est_garde_et_signale(): void
    {
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->avance($e);
        $this->valider($this->reprendre(1));
        app(DepartEmployeService::class)->enregistrer($e->fresh(), Carbon::parse('2026-12-20'), 'Démission');
        $this->valider($this->reprendre(2));

        $soldes = $this->soldes();

        $this->assertCount(1, $soldes);
        $this->assertSame(['suspendu_salarie_sorti', 500_000.0, true], [$soldes[0]['situation'], $soldes[0]['solde'], $soldes[0]['salarie_sorti']]);
        $this->assertSame([], $this->soldes(['situation' => 'en_attente']));
    }

    public function test_sans_report_l_excedent_est_liste_sans_etre_preleve(): void
    {
        config(['paie.report_retenues_actif' => false]);
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->avance($e);
        $p1 = $this->valider($this->reprendre(1));
        $p2 = $this->reprendre(2);

        $this->assertSame([], $this->soldes());
        $excedents = $this->excedents();
        $this->assertCount(1, $excedents);
        $this->assertSame([2_000_000.0, 1_500_000.0, 500_000.0], [$excedents[0]['demande'], $excedents[0]['retenu'], $excedents[0]['excedent']]);
        $this->assertSame(1_500_000.0, (float) $this->ligneDe($p2, $e)->net, 'Rien n’est prélevé sur la paie suivante.');
        $this->assertNotNull($p1);
    }

    public function test_un_excedent_valide_avant_le_report_est_retrouve(): void
    {
        config(['paie.report_retenues_actif' => false]);
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->avance($e);
        $p1 = $this->valider($this->reprendre(1));
        // Période validée avant le report : la part retenue n'était pas enregistrée.
        PaieVariable::whereHas('ligne', fn ($l) => $l->where('paie_periode_id', $p1->id))
            ->update(['montant_retenu' => null, 'reste_reportable' => 0]);

        $this->assertSame([500_000.0], array_column($this->excedents(), 'excedent'));
    }

    public function test_une_absence_ne_laisse_jamais_ni_solde_ni_excedent(): void
    {
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->avance($e, 2_000_000, TypeVariablePaie::ABSENCE);
        $this->valider($this->reprendre(1));
        $this->reprendre(2);

        $this->assertSame([], $this->soldes());
        $this->assertSame([], $this->excedents());
    }

    public function test_les_filtres_salarie_agence_et_situation_sont_appliques_par_le_serveur(): void
    {
        $autreAgence = Site::create(['organization_id' => $this->org->id, 'nom' => 'Kaloum', 'type' => 'depot']);
        $a = $this->creerSalarie($this->agence, 3_000_000);
        $b = $this->creerSalarie($autreAgence, 3_000_000);
        $this->avance($a);
        $this->avance($b);
        $this->valider($this->reprendre(1));
        $this->reprendre(2);

        $this->assertCount(2, $this->soldes());
        $this->assertSame([$b->id], array_column($this->soldes([], [$autreAgence->id]), 'employe_id'));
        $this->assertSame([$a->id], array_column($this->soldes(['recherche' => $a->matricule]), 'employe_id'));
        $this->assertSame([], $this->soldes(['situation' => 'suspendu_salarie_sorti']));
    }

    public function test_un_utilisateur_limite_a_son_agence_ne_voit_que_ses_salaries(): void
    {
        $autreAgence = Site::create(['organization_id' => $this->org->id, 'nom' => 'Kaloum', 'type' => 'depot']);
        $a = $this->creerSalarie($this->agence, 3_000_000);
        $b = $this->creerSalarie($autreAgence, 3_000_000);
        $this->avance($a);
        $this->avance($b);
        $this->valider($this->reprendre(1));
        $this->reprendre(2);
        $limite = $this->creerComptable([$this->agence], ['rh-soldes-paie.read']);

        $this->assertSame([$a->id], array_column($this->soldes([], [], $limite), 'employe_id'));
    }

    public function test_les_soldes_d_une_autre_organisation_ne_sont_jamais_visibles(): void
    {
        $autreOrg = Organization::factory()->create();
        $site = Site::create(['organization_id' => $autreOrg->id, 'nom' => 'Ailleurs', 'type' => 'depot']);
        PaieRythme::create(['organization_id' => $autreOrg->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => '2026-12-01']);
        $e = $this->creerSalarie($site, 3_000_000, $autreOrg);
        $this->avance($e, org: $autreOrg);
        $this->valider($this->reprendre(1, $autreOrg), $autreOrg);
        $this->reprendre(2, $autreOrg);

        $this->assertSame([], $this->soldes());
        $this->assertSame([], $this->excedents());
    }

    public function test_l_ecran_exige_sa_permission(): void
    {
        $this->actingAs($this->user)->get('/backoffice/soldes-retenues-paie')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Paie/SoldesRetenues')
                ->has('soldes')->has('excedents')->where('report_actif', true));

        $sansDroit = $this->creerComptable([$this->agence], ['comptabilite.read']);
        $this->actingAs($sansDroit)->get('/backoffice/soldes-retenues-paie')->assertForbidden();
    }
}
