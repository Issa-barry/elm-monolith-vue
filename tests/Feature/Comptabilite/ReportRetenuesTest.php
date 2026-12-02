<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\RythmePaie;
use App\Enums\StatutDepense;
use App\Enums\StatutEmploye;
use App\Enums\StatutPeriodePaie;
use App\Enums\TypePeriodePaiement;
use App\Enums\TypeVariablePaie;
use App\Models\AuditLog;
use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaiePaiement;
use App\Models\PaiePeriode;
use App\Models\PaieRythme;
use App\Models\PaieVariable;
use App\Models\PieceComptable;
use App\Models\Site;
use App\Services\Comptabilite\ReportRetenuesService;
use App\Services\Comptabilite\ReprisePaieService;
use App\Services\Comptabilite\RetenueManuelleService;
use App\Services\Comptabilite\ValidationPeriodePaieService;
use App\Services\PaieCalculService;
use App\Services\PeriodeCalculatorService;
use App\Services\PeriodePaiementService;
use App\Services\Rh\DepartEmployeService;
use App\Services\Rh\Paie\TableauDeBordPaieService;
use App\Services\Rh\Paie\TransmissionPaieService;
use App\Services\Tresorerie\ObligationsAgenceService;
use App\Services\Tresorerie\TresorerieDisponibiliteService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasCaissesDediees;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\Feature\Concerns\HasPaieSalaries;
use Tests\TestCase;

/**
 * Report des retenues supérieures au salaire (ADR 0075, PAIE-008) et verrou des retenues saisies à la
 * main (PAIE-009). Salaire de 3 000 000 GNF par mois, soit 1 500 000 par quinzaine.
 */
class ReportRetenuesTest extends TestCase
{
    use HasAdminSetup, HasCaissesDediees, HasOrgAndUser, HasPaieSalaries, RefreshDatabase;

    private Site $agence;

    private CompteTresorerie $support;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-05 09:00:00');
        config(['paie.quinzaines_disponibles' => true, 'paie.report_retenues_actif' => true]);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->initOrgAndUser(['comptabilite.read', 'comptabilite.payer', 'rh-paie.read', 'rh-paie.update', 'rh-paie.validate']);
        $this->agence = $this->user->sites()->wherePivot('is_default', true)->firstOrFail();
        $this->support = $this->creerSupportAgence($this->agence->id, 'mobile_money', '561100', 'orange_money');
        $this->alimenterCaisse($this->support, 20_000_000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Aides ─────────────────────────────────────────────────────────────────

    private function parQuinzaine(): void
    {
        PaieRythme::create(['organization_id' => $this->org->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => '2026-12-01']);
    }

    private function depense(Employe $e, float $montant, string $date, TypeVariablePaie $type = TypeVariablePaie::AVANCE): Depense
    {
        $depenseType = DepenseType::factory()->employe()->create([
            'organization_id' => $this->org->id, 'libelle' => $type->label(), 'type_paie' => $type->value,
        ]);
        $depense = Depense::factory()->create([
            'organization_id' => $this->org->id, 'user_id' => $this->user->id, 'depense_type_id' => $depenseType->id,
            'beneficiaire_type' => 'employe', 'beneficiaire_id' => $e->id, 'montant' => $montant,
            'date_depense' => $date, 'statut' => StatutDepense::SOUMIS->value,
        ]);
        $depense->update(['statut' => StatutDepense::VALIDE]);

        return $depense;
    }

    private function reprendre(int $annee, int $mois, int $quinzaine, ?string $motif = null): PaiePeriode
    {
        $acteur = $this->acteurPaie($this->org);
        $rh = app(TransmissionPaieService::class);
        $version = $rh->valider($rh->preparer($acteur, $annee, $mois, $motif, $quinzaine), $acteur);
        $periode = app(PaieCalculService::class)->getOrCreerPeriode($this->org->id, $mois, $annee, $quinzaine);

        return app(ReprisePaieService::class)->reprendre($periode, $version->id, $acteur)->fresh();
    }

    private function valider(PaiePeriode $periode): PaiePeriode
    {
        return app(ValidationPeriodePaieService::class)->valider($periode, $this->acteurPaie($this->org));
    }

    private function net(PaiePeriode $periode, Employe $e): float
    {
        return (float) $this->ligneDe($periode, $e)->net;
    }

    /** @return array{montant: float, retenu: float, reste: float} */
    private function etat(PaieVariable $variable): array
    {
        $variable->refresh();

        return [
            'montant' => (float) $variable->montant,
            'retenu' => (float) $variable->montant_retenu,
            'reste' => (float) $variable->reste_reportable,
        ];
    }

    private function report(PaiePeriode $periode, Employe $e): ?PaieVariable
    {
        return $this->ligneDe($periode, $e)->variables()->whereNotNull('reportee_de_id')->first();
    }

    // ── Report ────────────────────────────────────────────────────────────────

    public function test_le_reglage_est_desactive_par_defaut(): void
    {
        $this->assertStringContainsString("env('PAIE_REPORT_RETENUES_ACTIF', false)", (string) file_get_contents(config_path('paie.php')));
    }

    public function test_sans_le_reglage_les_montants_restent_ceux_d_avant(): void
    {
        config(['paie.report_retenues_actif' => false]);
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');

        $p1 = $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->reprendre(2026, 12, 2);

        $ligne = $this->ligneDe($p1, $e);
        $this->assertSame([2_000_000.0, 0.0], [(float) $ligne->deductions, (float) $ligne->net]);
        $this->assertSame(0.0, (float) $ligne->variables()->sole()->reste_reportable);
        $this->assertSame(1_500_000.0, $this->net($p2, $e));
        $this->assertNull($this->report($p2, $e));
    }

    public function test_le_solde_d_une_avance_est_retenu_sur_la_quinzaine_suivante(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');

        $p1 = $this->valider($this->reprendre(2026, 12, 1));
        $l1 = $this->ligneDe($p1, $e);
        $avance = $l1->variables()->sole();
        $this->assertSame([1_500_000.0, 0.0], [(float) $l1->deductions, (float) $l1->net]);
        $this->assertSame(['montant' => 2_000_000.0, 'retenu' => 1_500_000.0, 'reste' => 500_000.0], $this->etat($avance));

        $p2 = $this->reprendre(2026, 12, 2);
        $report = $this->report($p2, $e);
        $this->assertSame(1_000_000.0, $this->net($p2, $e));
        $this->assertSame([500_000.0, $avance->id, $avance->id], [(float) $report->montant, $report->reportee_de_id, $report->origine_id]);
        $this->assertStringContainsString('report de décembre 2026, 1re quinzaine', $report->libelle);

        $this->valider($p2);
        $this->assertSame(['montant' => 500_000.0, 'retenu' => 500_000.0, 'reste' => 0.0], $this->etat($report));
        $this->assertNull($this->report($this->reprendre(2027, 1, 1), $e), 'Le solde est récupéré : plus aucun report.');

        $journal = AuditLog::where('event_code', 'validated')->where('auditable_id', $p1->id)->sole();
        $this->assertSame(1, $journal->new_values['retenues_a_reporter']);
        $this->assertEquals(500_000, $journal->new_values['total_a_reporter']);
    }

    public function test_le_rythme_mensuel_reporte_aussi_le_solde(): void
    {
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 4_000_000, '2026-12-05');

        $decembre = $this->valider($this->reprendre(2026, 12, 0));
        $janvier = $this->reprendre(2027, 1, 0);

        $this->assertSame([0.0, 2_000_000.0], [$this->net($decembre, $e), $this->net($janvier, $e)]);
    }

    public function test_plusieurs_reports_successifs_recuperent_exactement_le_montant_initial(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 4_000_000, '2026-12-05');

        $nets = [];
        foreach ([[2026, 12, 1], [2026, 12, 2], [2027, 1, 1], [2027, 1, 2]] as [$annee, $mois, $quinzaine]) {
            $periode = $this->valider($this->reprendre($annee, $mois, $quinzaine));
            $nets[] = $this->net($periode, $e);
        }

        $this->assertSame([0.0, 0.0, 500_000.0, 1_500_000.0], $nets);
        $retenues = PaieVariable::orderBy('id')->get();
        $this->assertCount(3, $retenues);
        $this->assertSame(4_000_000.0, (float) $retenues->sum('montant_retenu'));
        $this->assertSame(0.0, (float) $retenues->last()->reste_reportable);
        $this->assertSame([$retenues[0]->id], $retenues->pluck('origine_id')->filter()->unique()->values()->all());
    }

    public function test_une_quinzaine_deja_preparee_est_recalculee_a_la_validation_de_la_premiere(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $p1 = $this->reprendre(2026, 12, 1);
        $p2 = $this->reprendre(2026, 12, 2);
        $this->assertSame(1_500_000.0, $this->net($p2, $e));

        $this->valider($p1);

        $this->assertSame(1_000_000.0, $this->net($p2, $e));
        $this->assertSame(1, PaieVariable::whereNotNull('reportee_de_id')->count());
    }

    public function test_une_deuxieme_quinzaine_validee_avant_la_premiere_n_est_jamais_modifiee(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $p1 = $this->reprendre(2026, 12, 1);
        $p2 = $this->valider($this->reprendre(2026, 12, 2));

        $this->valider($p1);
        $janvier = $this->reprendre(2027, 1, 1);

        $this->assertSame([1_500_000.0, 1_000_000.0], [$this->net($p2, $e), $this->net($janvier, $e)]);
    }

    public function test_le_solde_revient_dans_la_premiere_periode_ouverte_et_n_est_jamais_en_double(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));

        // Janvier est préparé avant la 2e quinzaine de décembre : le report s'y place, puis avance.
        $janvier = $this->reprendre(2027, 1, 1);
        $this->assertSame(1_000_000.0, $this->net($janvier, $e));

        $p2 = $this->reprendre(2026, 12, 2);

        $this->assertSame([1_000_000.0, 1_500_000.0], [$this->net($p2, $e), $this->net($janvier, $e)]);
        $this->assertSame(1, PaieVariable::whereNotNull('reportee_de_id')->count());
    }

    public function test_les_absences_passent_avant_les_retenues_les_plus_anciennes_et_ne_sont_pas_reportees(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $recente = $this->depense($e, 400_000, '2026-12-10');
        $ancienne = $this->depense($e, 900_000, '2026-12-02', TypeVariablePaie::RETENUE);
        $absence = $this->depense($e, 500_000, '2026-12-12', TypeVariablePaie::ABSENCE);

        $p1 = $this->valider($this->reprendre(2026, 12, 1));

        $retenu = fn (Depense $d) => (float) PaieVariable::where('depense_id', $d->id)->sole()->montant_retenu;
        $this->assertSame([500_000.0, 900_000.0, 100_000.0], [$retenu($absence), $retenu($ancienne), $retenu($recente)]);
        $this->assertSame(0.0, $this->net($p1, $e));
        $this->assertSame(300_000.0, (float) $this->report($this->reprendre(2026, 12, 2), $e)->montant);
    }

    public function test_une_absence_superieure_au_salaire_n_est_pas_reportee(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 1_800_000, '2026-12-05', TypeVariablePaie::ABSENCE);

        $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->reprendre(2026, 12, 2);

        $this->assertNull($this->report($p2, $e));
        $this->assertSame(1_500_000.0, $this->net($p2, $e));
    }

    public function test_une_nouvelle_version_rh_replace_le_solde_une_seule_fois(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->reprendre(2026, 12, 2);
        app(RetenueManuelleService::class)->ajouter(
            $this->ligneDe($p2, $e),
            ['type' => 'retenue', 'libelle' => 'Matériel', 'montant' => 100_000],
            $this->acteurPaie($this->org),
        );
        $this->assertSame(900_000.0, $this->net($p2, $e));

        $p2 = $this->reprendre(2026, 12, 2, 'Correction');

        $this->assertSame(900_000.0, $this->net($p2, $e));
        $this->assertSame(1, PaieVariable::whereNotNull('reportee_de_id')->count());
        $this->assertSame(1, PaieVariable::where('libelle', 'Matériel')->count());
    }

    public function test_les_paiements_partiels_ne_changent_pas_le_suivi(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->valider($this->reprendre(2026, 12, 2));
        $report = $this->report($p2, $e);
        $avant = $this->etat($report);
        $payer = fn (float $montant) => $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->from('/backoffice/comptabilite/salaires')
            ->post(route('comptabilite.salaires.payer', $this->ligneDe($p2, $e)), [
                'montant' => $montant, 'mode_paiement' => 'mobile_money', 'compte_tresorerie_id' => $this->support->id,
                'reference_paiement' => 'OM-'.$montant, 'date_paiement' => now()->toDateString(),
            ]);

        $payer(400_000)->assertSessionHasNoErrors();
        $payer(600_001)->assertSessionHasErrors('montant');
        $payer(600_000)->assertSessionHasNoErrors();

        $this->assertSame(0.0, (float) $this->ligneDe($p2, $e)->reste_a_payer);
        $this->assertSame($avant, $this->etat($report));
    }

    public function test_un_ancien_excedent_n_est_jamais_preleve_automatiquement(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        config(['paie.report_retenues_actif' => false]);
        $p1 = $this->valider($this->reprendre(2026, 12, 1));
        // Donnée d'avant la migration : aucune part retenue connue.
        PaieVariable::query()->update(['montant_retenu' => null]);

        config(['paie.report_retenues_actif' => true]);
        $p2 = $this->reprendre(2026, 12, 2);

        $this->assertNull($this->report($p2, $e));
        $this->assertSame(1_500_000.0, $this->net($p2, $e));
        $this->assertSame(0.0, $this->net($p1, $e));
    }

    public function test_un_solde_deja_suivi_est_garde_si_le_reglage_est_desactive_puis_reactive(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 4_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->reprendre(2026, 12, 2);

        config(['paie.report_retenues_actif' => false]);
        $this->valider($p2);
        $this->assertSame(1_000_000.0, (float) $this->report($p2, $e)->reste_reportable);
        $janvier = $this->reprendre(2027, 1, 1);
        $this->assertSame(1_500_000.0, $this->net($janvier, $e));

        config(['paie.report_retenues_actif' => true]);
        $this->assertSame(1, app(ReportRetenuesService::class)->replacer($this->org->id, [$e->id])->count());
        $this->assertSame(500_000.0, $this->net($janvier, $e));
    }

    public function test_un_salarie_sorti_garde_son_solde_sans_prelevement(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $p1 = $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->reprendre(2026, 12, 2);
        $this->assertSame(1_000_000.0, $this->net($p2, $e));

        $e->update(['statut' => StatutEmploye::SORTI->value, 'date_sortie' => '2026-12-31']);

        // Le report affiché n'a plus lieu d'être : il est retiré et les montants doivent être revus.
        try {
            $this->valider($p2);
            $this->fail('La validation aurait dû être refusée.');
        } catch (InvalidArgumentException $erreur) {
            $this->assertStringContainsString('vérifiez les nouveaux montants', $erreur->getMessage());
        }
        $this->assertSame(StatutPeriodePaie::CALCULE, $p2->fresh()->statut);
        $this->assertSame(1_500_000.0, $this->net($p2, $e));

        $this->valider($p2);
        $this->assertNull($this->report($p2, $e));
        $this->assertSame(500_000.0, (float) $this->ligneDe($p1, $e)->variables()->sole()->reste_reportable, 'Le solde reste connu.');
    }

    public function test_une_depense_devalidee_suspend_le_report_et_sa_revalidation_le_retablit(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $avance = $this->depense($e, 2_000_000, '2026-12-05');
        $p1 = $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->reprendre(2026, 12, 2);

        $avance->update(['statut' => StatutDepense::ANNULE]);
        $this->assertSame([0.0, 1_500_000.0], [$this->net($p1, $e), $this->net($p2, $e)]);

        $avance->update(['statut' => StatutDepense::VALIDE]);
        $this->assertSame([0.0, 1_000_000.0], [$this->net($p1, $e), $this->net($p2, $e)]);
        $this->assertSame(1, PaieVariable::where('depense_id', $avance->id)->count(), 'La dépense elle-même n’est pas retenue deux fois.');
    }

    public function test_une_retenue_manuelle_est_reportee_comme_une_avance(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $p1 = $this->reprendre(2026, 12, 1);
        app(RetenueManuelleService::class)->ajouter(
            $this->ligneDe($p1, $e),
            ['type' => 'autre_deduction', 'libelle' => 'Achat', 'montant' => 1_700_000],
            $this->acteurPaie($this->org),
        );

        $this->valider($p1);

        $this->assertSame(1_300_000.0, $this->net($this->reprendre(2026, 12, 2), $e));
    }

    public function test_les_soldes_d_un_autre_salarie_ou_d_une_autre_organisation_ne_sont_pas_touches(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $collegue = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->reprendre(2026, 12, 2);

        $this->assertNull($this->report($p2, $collegue));
        $autre = Organization::factory()->create();
        $this->assertCount(0, app(ReportRetenuesService::class)->replacer($autre->id, [$e->id]));
        $this->assertSame(1_000_000.0, $this->net($p2, $e));
    }

    public function test_la_base_refuse_deux_reports_du_meme_solde(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));
        $report = $this->report($this->reprendre(2026, 12, 2), $e);

        $this->expectException(UniqueConstraintViolationException::class);
        PaieVariable::create($report->only(['paie_ligne_id', 'type', 'libelle', 'montant', 'reportee_de_id', 'origine_id']));
    }

    public function test_l_ancien_ecran_paie_signale_les_reports_et_les_soldes(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 4_000_000, '2026-12-05');
        $p1 = $this->reprendre(2026, 12, 1);
        $variable = fn (PaiePeriode $p) => $this->actingAs($this->user)->get(route('paie.show', $p))->assertOk()
            ->viewData('page')['props']['lignes'][0]['variables'][0];

        // Même solde, prévu avant la validation puis figé ensuite.
        foreach ([false, true] as $validee) {
            if ($validee) {
                $this->valider($p1);
            }
            $this->assertFalse($variable($p1)['est_un_report']);
            $this->assertEquals(2_500_000, $variable($p1)['reste_a_reporter']);
        }

        $report = $variable($this->reprendre(2026, 12, 2));
        $this->assertTrue($report['est_un_report']);
        $this->assertEquals(1_000_000, $report['reste_a_reporter']);
    }

    // ── Cohérence des montants, tableaux de bord et écritures ─────────────────

    public function test_plusieurs_reprises_rh_conservent_le_meme_solde(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 4_000_000, '2026-12-05');
        $this->reprendre(2026, 12, 1);
        $this->reprendre(2026, 12, 1, 'Correction 1');
        $p1 = $this->valider($this->reprendre(2026, 12, 1, 'Correction 2'));
        $source = $this->ligneDe($p1, $e)->variables()->sole();
        $fige = $this->etat($source);
        $this->assertSame(['montant' => 4_000_000.0, 'retenu' => 1_500_000.0, 'reste' => 2_500_000.0], $fige);

        foreach ([null, 'Correction 1', 'Correction 2', 'Correction 3'] as $motif) {
            $p2 = $this->reprendre(2026, 12, 2, $motif);

            $report = PaieVariable::where('reportee_de_id', $source->id)->sole();
            $this->assertSame($this->ligneDe($p2, $e)->id, $report->paie_ligne_id);
            $this->assertSame(2_500_000.0, (float) $report->montant);
            $this->assertSame($fige, $this->etat($source), 'La période validée ne change pas.');
        }

        $this->valider($p2);
        $this->assertSame(['montant' => 2_500_000.0, 'retenu' => 1_500_000.0, 'reste' => 1_000_000.0], $this->etat($report));
    }

    /** Montants calculés = montants validés = montants récupérés, à chaque période. */
    public function test_les_montants_calcules_valides_et_recuperes_concordent(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 1_200_000, '2026-12-03');
        $this->depense($e, 900_000.50, '2026-12-08', TypeVariablePaie::RETENUE);
        $this->depense($e, 700_000, '2026-12-20', TypeVariablePaie::AUTRE_DEDUCTION);
        $recupere = 0.0;

        foreach ([[2026, 12, 1], [2026, 12, 2], [2027, 1, 1]] as [$annee, $mois, $quinzaine]) {
            $periode = $this->reprendre($annee, $mois, $quinzaine);
            $calculee = $this->ligneDe($periode, $e)->only(['brut', 'total_avances', 'total_retenues', 'total_absences', 'total_autres_deductions', 'deductions', 'net']);
            $prevus = ReportRetenuesService::restesAReporter($this->ligneDe($periode, $e)->load('variables'), $periode);
            $this->assertSame(0, $this->ligneDe($periode, $e)->variables()->whereNotNull('montant_retenu')->count(), 'Calculer ne fige rien.');

            $this->valider($periode);

            $ligne = $this->ligneDe($periode, $e);
            $this->assertSame($calculee, $ligne->only(array_keys($calculee)), 'Valider ne change aucun montant affiché.');
            $this->assertEquals($prevus, $ligne->variables->mapWithKeys(fn ($v) => [$v->id => (float) $v->reste_reportable])->all());
            $this->assertEqualsWithDelta((float) $ligne->deductions, (float) $ligne->variables->sum('montant_retenu'), 0.001);
            $this->assertEqualsWithDelta((float) $ligne->brut - (float) $ligne->deductions, (float) $ligne->net, 0.001);
            foreach ($ligne->variables as $v) {
                $this->assertEqualsWithDelta((float) $v->montant, (float) $v->montant_retenu + (float) $v->reste_reportable, 0.001);
            }
            $recupere += (float) $ligne->variables->sum('montant_retenu');
        }

        $this->assertEqualsWithDelta(2_800_000.50, $recupere, 0.001);
        $this->assertSame(0.0, (float) PaieVariable::whereNotIn('id', PaieVariable::whereNotNull('reportee_de_id')->pluck('reportee_de_id'))->sum('reste_reportable'));
    }

    public function test_un_depart_enregistre_par_les_rh_suspend_le_report_et_son_annulation_le_retablit(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $p1 = $this->valider($this->reprendre(2026, 12, 1));
        $solde = fn () => (float) $this->ligneDe($p1, $e)->variables()->sole()->reste_reportable;
        $departs = app(DepartEmployeService::class);

        $departs->enregistrer($e->fresh(), Carbon::parse('2026-12-20'), 'Démission');
        $this->assertCount(0, app(ReportRetenuesService::class)->replacer($this->org->id, [$e->id]));
        $this->assertSame(500_000.0, $solde());
        $departs->annuler($e->fresh());
        $this->assertSame(1_000_000.0, $this->net($this->reprendre(2026, 12, 2), $e));

        $autre = $this->creerSalarie($this->agence, 3_000_000);
        $this->assertSame(500_000.0, $solde());
        $this->assertNotNull($autre);
    }

    public function test_le_dernier_salaire_d_un_salarie_sorti_ne_subit_aucun_report(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $p1 = $this->valider($this->reprendre(2026, 12, 1));
        app(DepartEmployeService::class)->enregistrer($e->fresh(), Carbon::parse('2026-12-20'), 'Démission');

        $p2 = $this->valider($this->reprendre(2026, 12, 2));

        // Du 16 au 20 : 1 500 000 × 5/16.
        $this->assertSame(468_750.0, $this->net($p2, $e));
        $this->assertNull($this->report($p2, $e));
        $this->assertSame(500_000.0, (float) $this->ligneDe($p1, $e)->variables()->sole()->reste_reportable);
    }

    public function test_tableau_de_bord_prevision_et_ecritures_suivent_le_net_reellement_du(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $pieces = PieceComptable::count();
        $this->depense($e, 2_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->valider($this->reprendre(2026, 12, 2));
        $this->assertSame($pieces, PieceComptable::count(), 'Ni l’avance (C1) ni le report ne créent d’écriture.');
        $tableau = fn () => app(TableauDeBordPaieService::class)->paie($this->org->id, [['annee' => 2026, 'mois' => 12]], fn () => true);

        $this->assertEquals(
            ['masse_salariale' => 3_000_000, 'net' => 1_000_000, 'paye' => 0, 'reste' => 1_000_000, 'salaries_a_payer' => 1],
            Arr::only($tableau(), ['masse_salariale', 'net', 'paye', 'reste', 'salaries_a_payer']),
        );
        $prevision = collect(app(ObligationsAgenceService::class)->calculerPourMois($this->org->id, 2026, 12))->firstWhere('site_id', $this->agence->id);
        $this->assertSame([0.0, 1_000_000.0], [(float) ($prevision['salaires_p1'] ?? 0), (float) $prevision['salaires']]);

        $this->actingAs($this->user)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post(route('comptabilite.salaires.payer', $this->ligneDe($p2, $e)), [
                'montant' => 1_000_000, 'mode_paiement' => 'mobile_money', 'compte_tresorerie_id' => $this->support->id,
                'reference_paiement' => 'OM-SOLDE', 'date_paiement' => now()->toDateString(),
            ])->assertSessionHasNoErrors();

        $this->assertEquals(['net' => 1_000_000, 'paye' => 1_000_000, 'reste' => 0], Arr::only($tableau(), ['net', 'paye', 'reste']));
        $this->assertSame($pieces + 1, PieceComptable::count());
        $piece = PieceComptable::where('source_id', PaiePaiement::sole()->id)->with('lignes')->sole();
        $this->assertEquals([1_000_000, 1_000_000], [$piece->lignes->sum('debit'), $piece->lignes->sum('credit')]);
        $this->assertSame(19_000_000.0, app(TresorerieDisponibiliteService::class)->soldePourSupport($this->support->fresh(), now()));
    }

    public function test_l_ancienne_fiche_salarie_ne_deduit_pas_deux_fois_le_solde_reporte(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $p1 = $this->valider($this->reprendre(2026, 12, 1));
        // Fiche choisie selon le mois de création de la période : une quinzaine par mois ici.
        DB::table('paie_periodes')->where('id', $p1->id)->update(['created_at' => '2027-01-05 09:00:00']);
        $p2 = $this->valider($this->reprendre(2026, 12, 2));

        $net = function (string $jour): float {
            $periode = app(PeriodePaiementService::class)->getOrCreatePeriod($this->org->id, TypePeriodePaiement::SALARIE, Carbon::parse($jour));
            app(PeriodeCalculatorService::class)->recalculerFiches($periode);

            return (float) $periode->fiches()->get()->sum(fn ($f) => (float) $f->montant_brut - (float) $f->total_deductions);
        };

        $this->assertSame([0.0, 1_000_000.0], [$net('2027-01-10'), $net('2027-02-10')]);
        $this->assertSame([0.0, 1_000_000.0], [$this->net($p1, $e), $this->net($p2, $e)]);
    }

    public function test_la_fiche_commune_aux_deux_quinzaines_deduit_le_montant_initial_une_seule_fois(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));
        $this->valider($this->reprendre(2026, 12, 2));
        $periode = app(PeriodePaiementService::class)->getOrCreatePeriod($this->org->id, TypePeriodePaiement::SALARIE, Carbon::parse('2027-02-10'));

        app(PeriodeCalculatorService::class)->recalculerFiches($periode);

        $fiche = $periode->fiches()->sole();
        $this->assertSame([2_000_000.0, 1_000_000.0], [(float) $fiche->total_deductions, (float) $fiche->montant_net]);
    }

    // ── PAIE-009 : retenues saisies à la main ─────────────────────────────────

    public function test_un_report_ne_se_modifie_ni_ne_se_supprime_a_la_main(): void
    {
        $this->parQuinzaine();
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $this->depense($e, 2_000_000, '2026-12-05');
        $this->valider($this->reprendre(2026, 12, 1));
        $p2 = $this->reprendre(2026, 12, 2);
        $report = $this->report($p2, $e);

        $this->actingAs($this->user)->from('/backoffice/paie')
            ->put(route('paie-variables.update', $report), ['type' => 'retenue', 'libelle' => 'x', 'montant' => 1])
            ->assertSessionHasErrors(['variable' => RetenueManuelleService::REPORT]);
        $this->actingAs($this->user)->from('/backoffice/paie')
            ->delete(route('paie-variables.destroy', $report))
            ->assertSessionHasErrors(['variable' => RetenueManuelleService::REPORT]);

        $this->assertSame(1_000_000.0, $this->net($p2, $e));
    }

    public function test_l_etat_est_relu_sous_verrou_et_non_depuis_la_page_ouverte(): void
    {
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $periode = $this->reprendre(2026, 12, 0);
        $acteur = $this->acteurPaie($this->org);
        $service = app(RetenueManuelleService::class);
        $donnees = ['type' => 'retenue', 'libelle' => 'Matériel', 'montant' => 100_000];
        $ancienne = $this->ligneDe($periode, $e)->load('periode');
        $service->ajouter($ancienne, $donnees, $acteur);
        $variable = PaieVariable::sole()->load('ligne.periode');

        // Une reprise remplace la ligne pendant que l'ancienne page est encore ouverte.
        $periode = $this->reprendre(2026, 12, 0, 'Correction');
        $this->assertErreur('variable', RetenueManuelleService::LIGNE_REMPLACEE, fn () => $service->ajouter($ancienne, $donnees, $acteur));

        // La retenue conservée par la reprise est corrigée sur la nouvelle ligne.
        $service->modifier($variable, ['montant' => 200_000], $acteur);
        $this->assertSame(2_800_000.0, $this->net($periode, $e));

        // La période est validée pendant que la page est encore ouverte.
        $ouverte = $this->ligneDe($periode, $e)->load('periode');
        $this->valider($periode);
        $this->assertErreur('statut', RetenueManuelleService::PERIODE_VERROUILLEE, fn () => $service->ajouter($ouverte, $donnees, $acteur));
        $this->assertErreur('statut', RetenueManuelleService::PERIODE_VERROUILLEE, fn () => $service->modifier($variable, ['montant' => 1], $acteur));
        $this->assertErreur('statut', RetenueManuelleService::PERIODE_VERROUILLEE, fn () => $service->supprimer($variable, $acteur));
        $this->assertSame(2_800_000.0, $this->net($periode, $e));
        $this->assertSame(1, PaieVariable::count());
    }

    public function test_un_super_administrateur_d_une_autre_organisation_est_refuse(): void
    {
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $ligne = $this->ligneDe($this->reprendre(2026, 12, 0), $e);
        $etranger = $this->creerSuperAdmin(Organization::factory()->create());

        $this->actingAs($etranger)
            ->post(route('paie-variables.store', $ligne), ['type' => 'retenue', 'libelle' => 'x', 'montant' => 1])
            ->assertForbidden();

        $this->assertSame(0, PaieVariable::count());
    }

    private function assertErreur(string $champ, string $message, callable $action): void
    {
        try {
            $action();
            $this->fail("Refus attendu : {$message}");
        } catch (ValidationException $erreur) {
            $this->assertSame([$message], $erreur->errors()[$champ] ?? null);
        }
    }
}
