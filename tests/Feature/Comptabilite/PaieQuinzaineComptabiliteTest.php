<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\AuditEvent;
use App\Enums\RythmePaie;
use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutDepense;
use App\Enums\StatutPeriodePaie;
use App\Enums\StatutTypeRemuneration;
use App\Enums\TypeVariablePaie;
use App\Models\AffectationRemuneration;
use App\Models\AuditLog;
use App\Models\CompteTresorerie;
use App\Models\Contrat;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Employe;
use App\Models\PaieLigne;
use App\Models\PaiePaiement;
use App\Models\PaiePaiementAnnule;
use App\Models\PaiePeriode;
use App\Models\PaieRythme;
use App\Models\Site;
use App\Models\TypeRemuneration;
use App\Services\Comptabilite\PaiementSalaireService;
use App\Services\Comptabilite\ReprisePaieService;
use App\Services\Comptabilite\ValidationPeriodePaieService;
use App\Services\PaieCalculService;
use App\Services\Rh\Paie\TableauDeBordPaieService;
use App\Services\Rh\Paie\TransmissionPaieService;
use App\Services\Tresorerie\ObligationsAgenceService;
use App\Services\Tresorerie\TresorerieDisponibiliteService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasCaissesDediees;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\Feature\Concerns\HasPaieSalaries;
use Tests\TestCase;

/**
 * Paie deux fois par mois, lot 2 (ADR 0073) : la Comptabilité reprend, valide et paie chaque
 * quinzaine indépendamment ; avances et retenues rattachées à la quinzaine de la dépense ;
 * idempotence des paiements de salaire ; prévision de trésorerie à deux échéances ; écran, exports
 * et tableau de bord RH.
 *
 * Décembre 2026 payé deux fois (1er–15, 16–31) ; novembre 2026 mensuel.
 */
class PaieQuinzaineComptabiliteTest extends TestCase
{
    use HasAdminSetup, HasCaissesDediees, HasOrgAndUser, HasPaieSalaries, RefreshDatabase;

    private Site $agence;

    private CompteTresorerie $orange;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 09:00:00');
        config(['paie.quinzaines_disponibles' => true]);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->initOrgAndUser(['comptabilite.read', 'comptabilite.payer', 'rh-paie.read', 'rh-paie.update', 'rh-paie.validate']);
        $this->agence = $this->user->sites()->wherePivot('is_default', true)->firstOrFail();
        $this->orange = $this->creerSupportAgence($this->agence->id, 'mobile_money', '561100', 'orange_money');
        $this->alimenterCaisse($this->orange, 20_000_000);
        PaieRythme::create(['organization_id' => $this->org->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => '2026-12-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Aides ─────────────────────────────────────────────────────────────────

    private function salarieAvecPrime(float $salaire = 3_000_000, float $prime = 500_000): Employe
    {
        $employe = $this->creerSalarie($this->agence, $salaire);
        if ($prime > 0) {
            $type = TypeRemuneration::create([
                'organization_id' => $this->org->id,
                'code' => 'TR'.Str::upper(Str::random(4)),
                'libelle' => 'Transport '.Str::random(4),
                'categorie' => 'prime',
                'mode_calcul' => 'montant_fixe',
                'periodicite' => 'mensuelle',
                'nature_montant' => 'fixe',
                'proratisable' => true,
                'statut' => StatutTypeRemuneration::ACTIF->value,
            ]);
            AffectationRemuneration::create([
                'organization_id' => $this->org->id,
                'employe_id' => $employe->id,
                'type_remuneration_id' => $type->id,
                'date_debut' => '2026-01-01',
                'montant' => $prime,
                'statut' => StatutAffectationRemuneration::VALIDEE->value,
            ]);
        }

        return $employe;
    }

    /** RH transmet la quinzaine, la Comptabilité la reprend (comme en production). */
    private function quinzaine(int $quinzaine, ?StatutPeriodePaie $statut = null, int $mois = 12): PaiePeriode
    {
        $rh = app(TransmissionPaieService::class);
        $transmission = $rh->valider($rh->preparer($this->acteurPaie($this->org), 2026, $mois, null, $quinzaine), $this->acteurPaie($this->org));
        $periode = app(PaieCalculService::class)->getOrCreerPeriode($this->org->id, $mois, 2026, $quinzaine);
        $periode = app(ReprisePaieService::class)->reprendre($periode, $transmission->id, $this->acteurPaie($this->org));
        if ($statut === StatutPeriodePaie::VALIDE_RH) {
            $periode = app(ValidationPeriodePaieService::class)->valider($periode, $this->acteurPaie($this->org));
        }

        return $periode->fresh();
    }

    private function payer(PaieLigne $ligne, float $montant, ?string $cle = null)
    {
        return $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', $cle ?? (string) Str::uuid())
            ->from('/backoffice/comptabilite/salaires')
            ->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => $montant,
                'mode_paiement' => 'mobile_money',
                'compte_tresorerie_id' => $this->orange->id,
                'reference_paiement' => 'OM-'.Str::random(6),
                'date_paiement' => now()->toDateString(),
            ]);
    }

    private function avance(Employe $e, float $montant, string $date, StatutDepense $statut = StatutDepense::VALIDE): Depense
    {
        $type = DepenseType::where('organization_id', $this->org->id)->where('type_paie', TypeVariablePaie::AVANCE->value)->first()
            ?? DepenseType::factory()->employe()->create([
                'organization_id' => $this->org->id,
                'libelle' => 'Avance sur salaire',
                'type_paie' => TypeVariablePaie::AVANCE->value,
            ]);
        $factory = $statut === StatutDepense::VALIDE ? Depense::factory()->valide() : Depense::factory()->soumis();

        return $factory->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $type->id,
            'beneficiaire_type' => 'employe',
            'beneficiaire_id' => $e->id,
            'montant' => $montant,
            'date_depense' => $date,
        ]);
    }

    private function solde(): float
    {
        return app(TresorerieDisponibiliteService::class)->soldePourSupport($this->orange->fresh(), now());
    }

    // ── Reprise, validation, paiement ─────────────────────────────────────────

    public function test_chaque_quinzaine_est_reprise_validee_et_payee_independamment(): void
    {
        $e = $this->salarieAvecPrime();

        $p1 = $this->quinzaine(1);
        $p2 = $this->quinzaine(2);
        $this->assertSame('Décembre 2026, 1re quinzaine (1er au 15)', $p1->labelPeriode());

        $l1 = $this->ligneDe($p1, $e);
        $l2 = $this->ligneDe($p2, $e);
        $this->assertSame([1_500_000.0, 0.0, 1_500_000.0], [(float) $l1->salaire_base, (float) $l1->total_primes, (float) $l1->net]);
        $this->assertSame([1_500_000.0, 500_000.0, 2_000_000.0], [(float) $l2->salaire_base, (float) $l2->total_primes, (float) $l2->net]);

        // Valider la 1re quinzaine ne touche pas la 2e.
        app(ValidationPeriodePaieService::class)->valider($p1, $this->acteurPaie($this->org));
        $this->assertSame(StatutPeriodePaie::VALIDE_RH, $p1->fresh()->statut);
        $this->assertSame(StatutPeriodePaie::CALCULE, $p2->fresh()->statut);

        // Paiement partiel de la 1re quinzaine : la 2e reste entière et non payable.
        $this->payer($l1, 500_000)->assertSessionHasNoErrors();
        $this->assertSame([1_000_000.0, 'partiellement_paye'], [(float) $l1->fresh()->reste_a_payer, $l1->fresh()->statut->value]);
        $this->assertSame(2_000_000.0, (float) $l2->fresh()->reste_a_payer);
        $this->payer($l2, 100_000)->assertForbidden();
        $this->assertSame(0, PaiePaiement::where('paie_ligne_id', $l2->id)->count());

        // La 2e quinzaine se valide et se paie à son tour.
        app(ValidationPeriodePaieService::class)->valider($p2, $this->acteurPaie($this->org));
        $this->payer($l2, 2_000_000)->assertSessionHasNoErrors();
        $this->assertSame('paye', $l2->fresh()->statut->value);
        $this->assertSame(1_000_000.0, (float) $l1->fresh()->reste_a_payer);
        $this->assertSame(17_500_000.0, $this->solde());
    }

    public function test_une_prime_tous_les_2_semaines_est_reprise_et_payee_dans_chaque_quinzaine(): void
    {
        $e = $this->salarieAvecPrime();
        $type = TypeRemuneration::create([
            'organization_id' => $this->org->id, 'code' => 'TRANSPORT_QZ', 'libelle' => 'Transport quinzaine',
            'categorie' => 'prime', 'mode_calcul' => 'montant_fixe', 'periodicite' => 'quinzaine',
            'nature_montant' => 'fixe', 'proratisable' => true, 'statut' => StatutTypeRemuneration::ACTIF->value,
        ]);
        AffectationRemuneration::create([
            'organization_id' => $this->org->id, 'employe_id' => $e->id, 'type_remuneration_id' => $type->id,
            'date_debut' => '2026-12-01', 'montant' => 250_000, 'statut' => StatutAffectationRemuneration::VALIDEE->value,
        ]);

        $l1 = $this->ligneDe($this->quinzaine(1, StatutPeriodePaie::VALIDE_RH), $e);
        $l2 = $this->ligneDe($this->quinzaine(2, StatutPeriodePaie::VALIDE_RH), $e);

        // 1re quinzaine : moitié du salaire + prime de quinzaine ; 2e : moitié + prime de quinzaine + prime mensuelle.
        $this->assertSame([250_000.0, 1_750_000.0], [(float) $l1->total_primes, (float) $l1->net]);
        $this->assertSame([750_000.0, 2_250_000.0], [(float) $l2->total_primes, (float) $l2->net]);
        $this->payer($l1, 1_750_000)->assertSessionHasNoErrors();
        $this->assertSame('paye', $l1->fresh()->statut->value);
    }

    public function test_une_transmission_ne_se_reprend_que_dans_sa_quinzaine(): void
    {
        $this->salarieAvecPrime();
        $rh = app(TransmissionPaieService::class);
        $p1 = $rh->valider($rh->preparer($this->acteurPaie($this->org), 2026, 12, null, 1), $this->acteurPaie($this->org));
        $periodeP2 = app(PaieCalculService::class)->getOrCreerPeriode($this->org->id, 12, 2026, 2);

        $this->expectException(InvalidArgumentException::class);
        app(ReprisePaieService::class)->reprendre($periodeP2, $p1->id, $this->acteurPaie($this->org));
    }

    public function test_reprises_successives_d_une_quinzaine_et_paie_mensuelle_inchangee(): void
    {
        $e = $this->salarieAvecPrime();
        // Novembre reste mensuel : 3 000 000 + 500 000.
        $novembre = $this->creerPeriodeCalculee(11, 2026, StatutPeriodePaie::CALCULE);
        $this->assertSame([0, 3_500_000.0], [(int) $novembre->quinzaine, (float) $this->ligneDe($novembre, $e)->net]);

        // Nouvelle version de la 1re quinzaine reprise avant validation : les lignes sont remplacées.
        $p1 = $this->quinzaine(1);
        Contrat::where('employe_id', $e->id)->update(['salaire_base' => 4_000_000]);
        $rh = app(TransmissionPaieService::class);
        $v2 = $rh->valider($rh->preparer($this->acteurPaie($this->org), 2026, 12, 'Hausse de salaire', 1), $this->acteurPaie($this->org));
        app(ReprisePaieService::class)->reprendre($p1, $v2->id, $this->acteurPaie($this->org));

        $this->assertSame(2_000_000.0, (float) $this->ligneDe($p1->fresh(), $e)->net);
        $this->assertSame(1, PaieLigne::where('paie_periode_id', $p1->id)->count());
        $this->assertSame(3_500_000.0, (float) $this->ligneDe($novembre, $e)->fresh()->net);
    }

    public function test_le_paiement_global_suit_l_ordre_des_periodes(): void
    {
        $e = $this->salarieAvecPrime();
        $l1 = $this->ligneDe($this->quinzaine(1, StatutPeriodePaie::VALIDE_RH), $e);
        $l2 = $this->ligneDe($this->quinzaine(2, StatutPeriodePaie::VALIDE_RH), $e);

        $this->actingAs($this->user)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post("/backoffice/comptabilite/salaires/employes/{$e->id}/paiements", [
                'montant' => 2_000_000, 'mode_paiement' => 'mobile_money',
                'compte_tresorerie_id' => $this->orange->id, 'reference_paiement' => 'OM-GLOBAL',
            ])->assertSessionHasNoErrors();

        $this->assertSame(0.0, (float) $l1->fresh()->reste_a_payer, '1re quinzaine soldée d\'abord');
        $this->assertSame(1_500_000.0, (float) $l2->fresh()->reste_a_payer);
    }

    // ── Avances et retenues ───────────────────────────────────────────────────

    public function test_une_avance_est_retenue_dans_la_quinzaine_de_sa_date(): void
    {
        $e = $this->salarieAvecPrime();
        $this->avance($e, 100_000, '2026-12-10');
        $this->avance($e, 40_000, '2026-12-20');

        $l1 = $this->ligneDe($this->quinzaine(1), $e);
        $l2 = $this->ligneDe($this->quinzaine(2), $e);

        $this->assertSame([100_000.0, 1_400_000.0], [(float) $l1->total_avances, (float) $l1->net]);
        $this->assertSame([40_000.0, 1_960_000.0], [(float) $l2->total_avances, (float) $l2->net]);
    }

    public function test_une_avance_validee_apres_la_premiere_quinzaine_est_regularisee_dans_la_deuxieme(): void
    {
        $e = $this->salarieAvecPrime();
        $p1 = $this->quinzaine(1);
        $tardive = $this->avance($e, 50_000, '2026-12-10', StatutDepense::SOUMIS);
        app(ValidationPeriodePaieService::class)->valider($p1, $this->acteurPaie($this->org));

        $tardive->update(['statut' => StatutDepense::VALIDE->value]);
        $this->assertSame(1_500_000.0, (float) $this->ligneDe($p1, $e)->fresh()->net, 'une quinzaine validée ne change plus');

        $l2 = $this->ligneDe($this->quinzaine(2), $e);
        $this->assertSame(50_000.0, (float) $l2->total_avances);
        $this->assertSame('Avance sur salaire (régularisation 10/12/2026)', $l2->variables()->sole()->libelle);
        app(PaieCalculService::class)->calculerPeriode($l2->periode->fresh());
        $this->assertSame(1, DB::table('paie_variables')->where('depense_id', $tardive->id)->count(), 'retenue une seule fois');
    }

    // ── Idempotence des paiements ─────────────────────────────────────────────

    public function test_un_double_envoi_de_la_meme_operation_ne_paie_qu_une_fois(): void
    {
        $e = $this->salarieAvecPrime();
        $ligne = $this->ligneDe($this->quinzaine(1, StatutPeriodePaie::VALIDE_RH), $e);
        $cle = (string) Str::uuid();

        // Double clic, puis nouvelle tentative après une coupure réseau : même clé, mêmes paramètres.
        $this->payer($ligne, 300_000, $cle)->assertSessionHasNoErrors();
        $paiement = PaiePaiement::where('paie_ligne_id', $ligne->id)->sole();
        $this->actingAs($this->user)->withHeader('Idempotency-Key', $cle)->from('/backoffice/comptabilite/salaires')
            ->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => 300_000, 'mode_paiement' => 'mobile_money', 'compte_tresorerie_id' => $this->orange->id,
                'reference_paiement' => $paiement->reference_paiement, 'date_paiement' => now()->toDateString(),
            ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(1, PaiePaiement::where('paie_ligne_id', $ligne->id)->count());
        $this->assertSame([$cle, $paiement->id], [$paiement->operation_id, PaiePaiement::sole()->id]);
        $this->assertSame(1, AuditLog::where('auditable_id', $ligne->id)->where('event_code', AuditEvent::PAID->value)->count());
        $this->assertSame(19_700_000.0, $this->solde());
        $this->assertSame(1_200_000.0, (float) $ligne->fresh()->reste_a_payer);

        // Deux opérations différentes = deux paiements partiels voulus.
        $this->payer($ligne, 300_000)->assertSessionHasNoErrors();
        $this->assertSame(2, PaiePaiement::where('paie_ligne_id', $ligne->id)->count());
    }

    public function test_une_cle_rejouee_avec_d_autres_parametres_ou_absente_est_refusee(): void
    {
        $e = $this->salarieAvecPrime();
        $ligne = $this->ligneDe($this->quinzaine(1, StatutPeriodePaie::VALIDE_RH), $e);
        $cle = (string) Str::uuid();
        $this->payer($ligne, 300_000, $cle)->assertSessionHasNoErrors();

        $this->payer($ligne, 400_000, $cle)->assertSessionHasErrors('operation');
        $this->assertSame(1, PaiePaiement::count());

        $this->actingAs($this->user)->from('/backoffice/comptabilite/salaires')
            ->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => 100_000, 'mode_paiement' => 'mobile_money', 'compte_tresorerie_id' => $this->orange->id,
                'reference_paiement' => 'OM-1', 'date_paiement' => now()->toDateString(),
            ])->assertSessionHasErrors('operation');
        $this->assertSame(1, PaiePaiement::count());
    }

    public function test_une_operation_dont_le_paiement_a_ete_annule_ne_repaie_jamais(): void
    {
        $e = $this->salarieAvecPrime();
        $ligne = $this->ligneDe($this->quinzaine(1, StatutPeriodePaie::VALIDE_RH), $e);
        $cle = (string) Str::uuid();
        $this->payer($ligne, 300_000, $cle)->assertSessionHasNoErrors();
        $paiement = PaiePaiement::sole();
        $reference = $paiement->reference_paiement;

        app(PaiementSalaireService::class)->annulerPaiement($paiement, $this->user, 'Saisie en double');
        $archive = PaiePaiementAnnule::sole();
        $this->assertSame([$paiement->id, $cle, $this->user->id], [$archive->id, $archive->operation_id, $archive->annule_par]);

        $this->actingAs($this->user)->withHeader('Idempotency-Key', $cle)->from('/backoffice/comptabilite/salaires')
            ->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => 300_000, 'mode_paiement' => 'mobile_money', 'compte_tresorerie_id' => $this->orange->id,
                'reference_paiement' => $reference, 'date_paiement' => now()->toDateString(),
            ])->assertSessionHasErrors('operation');
        $this->assertSame(0, PaiePaiement::count());
        $this->assertSame(20_000_000.0, $this->solde());
    }

    public function test_le_paiement_global_rejoue_rend_les_paiements_d_origine(): void
    {
        $e = $this->salarieAvecPrime();
        $this->quinzaine(1, StatutPeriodePaie::VALIDE_RH);
        $this->quinzaine(2, StatutPeriodePaie::VALIDE_RH);
        $cle = (string) Str::uuid();
        $envoyer = fn () => $this->actingAs($this->user)->withHeader('Idempotency-Key', $cle)
            ->from('/backoffice/comptabilite/salaires')
            ->post("/backoffice/comptabilite/salaires/employes/{$e->id}/paiements", [
                'montant' => 2_000_000, 'mode_paiement' => 'mobile_money',
                'compte_tresorerie_id' => $this->orange->id, 'reference_paiement' => 'OM-GLOBAL',
            ]);

        $envoyer()->assertSessionHasNoErrors();
        $envoyer()->assertSessionHasNoErrors();

        $this->assertSame(2, PaiePaiement::count(), 'une seule répartition sur les deux quinzaines');
        $this->assertSame(18_000_000.0, $this->solde());
        $this->assertSame(1, AuditLog::where('auditable_id', $e->id)->where('event_code', AuditEvent::PAID->value)->count());
    }

    public function test_dernier_filet_la_base_refuse_deux_paiements_de_la_meme_operation(): void
    {
        $e = $this->salarieAvecPrime();
        $ligne = $this->ligneDe($this->quinzaine(1, StatutPeriodePaie::VALIDE_RH), $e);
        $this->payer($ligne, 300_000, 'operation-unique-1')->assertSessionHasNoErrors();

        $this->expectException(UniqueConstraintViolationException::class);
        PaiePaiement::withoutEvents(fn () => PaiePaiement::create([
            'paie_ligne_id' => $ligne->id, 'montant' => 1, 'date_paiement' => now()->toDateString(),
            'mode_paiement' => 'especes', 'operation_id' => 'operation-unique-1',
        ]));
    }

    public function test_un_paiement_mensuel_historique_sans_cle_reste_compatible(): void
    {
        $e = $this->salarieAvecPrime();
        $novembre = $this->creerPeriodeCalculee(11, 2026, StatutPeriodePaie::VALIDE_RH);
        $mensuelle = $this->ligneDe($novembre, $e);

        // Paiement enregistré avant la clé d'opération : aucune clé, aucune empreinte.
        $historique = app(PaiementSalaireService::class)->payerLigne($mensuelle, $this->user, [
            'montant' => 1_000_000, 'mode_paiement' => 'mobile_money', 'compte_tresorerie_id' => $this->orange->id,
            'reference_paiement' => 'OM-HIST', 'date_paiement' => '2026-11-30',
        ]);
        $this->assertSame([null, null], [$historique->operation_id, $historique->operation_empreinte]);
        $this->assertSame(2_500_000.0, (float) $mensuelle->fresh()->reste_a_payer);

        // Une avance de novembre validée après la paie de novembre est régularisée en 1re quinzaine.
        $tardive = $this->avance($e, 50_000, '2026-11-20', StatutDepense::SOUMIS);
        $tardive->update(['statut' => StatutDepense::VALIDE->value]);
        $p1 = $this->ligneDe($this->quinzaine(1, StatutPeriodePaie::VALIDE_RH), $e);
        $this->assertSame([50_000.0, 1_450_000.0], [(float) $p1->total_avances, (float) $p1->net]);
        $this->assertSame(3_500_000.0, (float) $mensuelle->fresh()->net, 'le mois historique n\'est pas recalculé');

        // Un nouveau paiement avec clé complète la ligne historique.
        $this->payer($mensuelle, 500_000)->assertSessionHasNoErrors();
        $this->assertSame([2, 2_000_000.0], [PaiePaiement::where('paie_ligne_id', $mensuelle->id)->count(), (float) $mensuelle->fresh()->reste_a_payer]);

        // Le paiement global solde d'abord le mois historique, puis la 1re quinzaine.
        $this->actingAs($this->user)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post("/backoffice/comptabilite/salaires/employes/{$e->id}/paiements", [
                'montant' => 2_500_000, 'mode_paiement' => 'mobile_money',
                'compte_tresorerie_id' => $this->orange->id, 'reference_paiement' => 'OM-GLOBAL-HIST',
            ])->assertSessionHasNoErrors();
        $this->assertSame([0.0, 950_000.0], [(float) $mensuelle->fresh()->reste_a_payer, (float) $p1->fresh()->reste_a_payer]);

        // Le paiement historique s'annule et s'archive sans clé, sans toucher aux autres paiements.
        app(PaiementSalaireService::class)->annulerPaiement($historique, $this->user, 'Saisie en double');
        $this->assertNull(PaiePaiementAnnule::sole()->operation_id);
        $this->assertSame([1_000_000.0, 3], [(float) $mensuelle->fresh()->reste_a_payer, PaiePaiement::count()]);
    }

    // ── Trésorerie, écran, exports, tableau de bord ───────────────────────────

    public function test_la_prevision_de_tresorerie_a_deux_echeances(): void
    {
        $e = $this->salarieAvecPrime();
        $this->quinzaine(1);
        $obligations = app(ObligationsAgenceService::class);

        $this->assertSame('quinzaine_1', $obligations->echeancesParColonne()['salaires_p1']);
        $this->assertSame('fin_de_mois', $obligations->echeancesParColonne()['salaires']);

        $ligne = collect($obligations->calculerPourMois($this->org->id, 2026, 12))->firstWhere('site_id', $this->agence->id);
        // 1re quinzaine reprise (1 500 000) ; 2e estimée par les RH (1 500 000 + 500 000).
        $this->assertSame(1_500_000.0, (float) $ligne['salaires_p1']);
        $this->assertSame(2_000_000.0, (float) $ligne['salaires']);

        // Novembre, mensuel : tout en fin de mois.
        $novembre = collect($obligations->calculerPourMois($this->org->id, 2026, 11))->firstWhere('site_id', $this->agence->id);
        $this->assertSame(0.0, (float) ($novembre['salaires_p1'] ?? 0));
        $this->assertSame(3_500_000.0, (float) $novembre['salaires']);
        $this->assertNotNull($e);
    }

    public function test_l_ecran_choisit_la_quinzaine_et_les_exports_la_suivent(): void
    {
        $e = $this->salarieAvecPrime();
        $this->quinzaine(1);
        $this->quinzaine(2);

        // Le 20 décembre, sans choix : la 1re quinzaine (précédente) tant qu'il y reste à payer.
        $this->actingAs($this->user)->get('/backoffice/comptabilite/salaires')
            ->assertInertia(fn (Assert $page) => $page
                ->where('filtre_quinzaine', 1)
                ->where('periode.label', 'Décembre 2026, 1re quinzaine (1er au 15)')
                ->where('quinzaines.1.value', '2')
                ->where('lignes.0.net', 1_500_000));

        $this->actingAs($this->user)->get('/backoffice/comptabilite/salaires?mois=12&annee=2026&quinzaine=2')
            ->assertInertia(fn (Assert $page) => $page
                ->where('filtre_quinzaine', 2)
                ->where('lignes.0.net', 2_000_000));

        // Novembre, mensuel : aucune quinzaine proposée.
        $this->actingAs($this->user)->get('/backoffice/comptabilite/salaires?mois=11&annee=2026&quinzaine=2')
            ->assertInertia(fn (Assert $page) => $page->where('filtre_quinzaine', 0)->where('quinzaines', []));

        $csv = $this->actingAs($this->user)->get('/backoffice/comptabilite/salaires/export/excel?mois=12&annee=2026&quinzaine=2')->streamedContent();
        $this->assertStringContainsString('Décembre 2026, 2e quinzaine (16 au 31)', $csv);
        $this->assertStringContainsString('2 000 000', $csv);
        $this->assertNotNull($e);
    }

    public function test_le_tableau_de_bord_rh_somme_les_deux_quinzaines_du_mois(): void
    {
        $this->salarieAvecPrime();
        $this->quinzaine(1);

        $primes = app(TableauDeBordPaieService::class)->primes(
            $this->org->id, [['annee' => 2026, 'mois' => 12]], fn () => true, CarbonImmutable::parse('2026-12-20'),
        );

        // 1re quinzaine transmise (1 500 000) + 2e provisoire (1 500 000 + 500 000 de prime).
        $this->assertSame(3_500_000.0, $primes['total_verse']);
        $this->assertSame(500_000.0, $primes['primes']);
        $this->assertSame('provisoire', $primes['mois'][0]['statut']);
    }
}
