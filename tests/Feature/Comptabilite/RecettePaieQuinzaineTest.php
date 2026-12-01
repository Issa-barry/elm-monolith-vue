<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\RythmePaie;
use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutDepense;
use App\Enums\StatutPeriodePaie;
use App\Enums\StatutTypeRemuneration;
use App\Enums\TypeVariablePaie;
use App\Models\AffectationRemuneration;
use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Employe;
use App\Models\PaieLigne;
use App\Models\PaiePaiement;
use App\Models\PaiePeriode;
use App\Models\PaieRythme;
use App\Models\Site;
use App\Models\TypeRemuneration;
use App\Services\Comptabilite\ReprisePaieService;
use App\Services\Comptabilite\ValidationPeriodePaieService;
use App\Services\PaieCalculService;
use App\Services\Rh\Paie\TransmissionPaieService;
use App\Services\Tresorerie\TresorerieDisponibiliteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasCaissesDediees;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\Feature\Concerns\HasPaieSalaries;
use Tests\TestCase;

/**
 * Recette de bout en bout de la paie deux fois par mois (ADR 0073, lots 1 à 3), décembre 2026 :
 * salaire 3 000 000 GNF, prime mensuelle « Logement » 200 000 GNF (puis 250 000), prime « Tous les 2
 * semaines » « Transport » 100 000 GNF, avance de 300 000 GNF le 5 décembre, retenue manuelle de
 * 50 000 GNF en 2e quinzaine, paiement partiel rejoué, validations indépendantes, nouvelle version
 * RH de la 2e quinzaine, paiement global. Le total versé doit être exactement celui du mois.
 */
class RecettePaieQuinzaineTest extends TestCase
{
    use HasAdminSetup, HasCaissesDediees, HasOrgAndUser, HasPaieSalaries, RefreshDatabase;

    private Site $agence;

    private CompteTresorerie $caisse;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-05 09:00:00');
        config(['paie.quinzaines_disponibles' => true]);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->initOrgAndUser(['comptabilite.read', 'comptabilite.payer', 'rh-paie.read', 'rh-paie.update', 'rh-paie.validate']);
        $this->agence = $this->user->sites()->wherePivot('is_default', true)->firstOrFail();
        $this->caisse = $this->creerSupportAgence($this->agence->id, 'mobile_money', '561100', 'orange_money');
        $this->alimenterCaisse($this->caisse, 20_000_000);
        PaieRythme::create(['organization_id' => $this->org->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => '2026-12-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prime(Employe $e, string $libelle, string $periodicite, float $montant): AffectationRemuneration
    {
        $type = TypeRemuneration::create([
            'organization_id' => $this->org->id, 'code' => Str::upper(Str::slug($libelle, '_')), 'libelle' => $libelle,
            'categorie' => 'prime', 'mode_calcul' => 'montant_fixe', 'periodicite' => $periodicite,
            'nature_montant' => 'fixe', 'proratisable' => true, 'statut' => StatutTypeRemuneration::ACTIF->value,
        ]);

        return AffectationRemuneration::create([
            'organization_id' => $this->org->id, 'employe_id' => $e->id, 'type_remuneration_id' => $type->id,
            'date_debut' => '2026-01-01', 'montant' => $montant, 'statut' => StatutAffectationRemuneration::VALIDEE->value,
        ]);
    }

    /** RH prépare et valide une version de la quinzaine, la Comptabilité la reprend. */
    private function transmettreEtReprendre(int $quinzaine, ?string $motif = null): PaiePeriode
    {
        $acteur = $this->acteurPaie($this->org);
        $rh = app(TransmissionPaieService::class);
        $version = $rh->valider($rh->preparer($acteur, 2026, 12, $motif, $quinzaine), $acteur);
        $periode = app(PaieCalculService::class)->getOrCreerPeriode($this->org->id, 12, 2026, $quinzaine);

        return app(ReprisePaieService::class)->reprendre($periode, $version->id, $acteur)->fresh();
    }

    private function payer(PaieLigne $ligne, float $montant, string $cle)
    {
        return $this->actingAs($this->user)->withHeader('Idempotency-Key', $cle)
            ->from('/backoffice/comptabilite/salaires')
            ->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => $montant, 'mode_paiement' => 'mobile_money', 'compte_tresorerie_id' => $this->caisse->id,
                'reference_paiement' => 'OM-'.$cle, 'date_paiement' => now()->toDateString(),
            ]);
    }

    private function solde(): float
    {
        return app(TresorerieDisponibiliteService::class)->soldePourSupport($this->caisse->fresh(), now());
    }

    public function test_recette_complete_d_un_mois_paye_en_deux_quinzaines(): void
    {
        $e = $this->creerSalarie($this->agence, 3_000_000);
        $logement = $this->prime($e, 'Logement', 'mensuelle', 200_000);
        $this->prime($e, 'Transport', 'quinzaine', 100_000);
        $avanceType = DepenseType::factory()->employe()->create([
            'organization_id' => $this->org->id, 'libelle' => 'Avance sur salaire', 'type_paie' => TypeVariablePaie::AVANCE->value,
        ]);
        Depense::factory()->valide()->create([
            'organization_id' => $this->org->id, 'user_id' => $this->user->id, 'depense_type_id' => $avanceType->id,
            'beneficiaire_type' => 'employe', 'beneficiaire_id' => $e->id, 'montant' => 300_000, 'date_depense' => '2026-12-05',
            'statut' => StatutDepense::VALIDE->value,
        ]);

        // ── 1re quinzaine : moitié du salaire + Transport − avance du 5 décembre. ──
        $p1 = $this->transmettreEtReprendre(1);
        $l1 = $this->ligneDe($p1, $e);
        $this->assertSame([1_500_000.0, 100_000.0, 300_000.0, 1_300_000.0],
            [(float) $l1->salaire_base, (float) $l1->total_primes, (float) $l1->total_avances, (float) $l1->net]);

        // Validée seule : la 2e quinzaine n'existe pas encore.
        app(ValidationPeriodePaieService::class)->valider($p1, $this->acteurPaie($this->org));
        $this->assertSame(StatutPeriodePaie::VALIDE_RH, $p1->fresh()->statut);

        // Paiement partiel, rejoué (double clic / coupure réseau), puis le solde.
        $this->payer($l1, 800_000, 'p1-partiel')->assertSessionHasNoErrors();
        $this->payer($l1, 800_000, 'p1-partiel')->assertSessionHasNoErrors();
        $this->assertSame([1, 500_000.0, 'partiellement_paye'],
            [PaiePaiement::count(), (float) $l1->fresh()->reste_a_payer, $l1->fresh()->statut->value]);
        $this->payer($l1, 500_000, 'p1-solde')->assertSessionHasNoErrors();
        $this->assertSame('paye', $l1->fresh()->statut->value);

        // ── 2e quinzaine : moitié du salaire + Transport + Logement (mensuelle), retenue manuelle. ──
        $p2 = $this->transmettreEtReprendre(2);
        $l2 = $this->ligneDe($p2, $e);
        $this->assertSame([1_500_000.0, 300_000.0, 0.0, 1_800_000.0],
            [(float) $l2->salaire_base, (float) $l2->total_primes, (float) $l2->total_avances, (float) $l2->net]);
        $this->actingAs($this->user)->from('/backoffice/paie')
            ->post(route('paie-variables.store', $l2), ['type' => TypeVariablePaie::RETENUE->value, 'libelle' => 'Casse matériel', 'montant' => 50_000])
            ->assertSessionHasNoErrors();
        $this->assertSame(1_750_000.0, (float) $l2->fresh()->net);

        // Nouvelle version RH (Logement passe à 250 000) : la retenue manuelle est conservée, la 1re quinzaine ne bouge pas.
        $logement->update(['montant' => 250_000]);
        $p2 = $this->transmettreEtReprendre(2, 'Hausse du logement');
        $l2 = $this->ligneDe($p2, $e);
        $this->assertSame([350_000.0, 1_800_000.0], [(float) $l2->total_primes, (float) $l2->net]);
        $this->assertSame(1, $l2->variables()->where('libelle', 'Casse matériel')->count());
        $this->assertSame([1_300_000.0, 0.0], [(float) $l1->fresh()->net, (float) $l1->fresh()->reste_a_payer]);

        // Validée à son tour, payée par le paiement global (la période la plus ancienne d'abord : P1 est soldée).
        app(ValidationPeriodePaieService::class)->valider($p2, $this->acteurPaie($this->org));
        $this->actingAs($this->user)->withHeader('Idempotency-Key', 'global-p2')
            ->post("/backoffice/comptabilite/salaires/employes/{$e->id}/paiements", [
                'montant' => 1_800_000, 'mode_paiement' => 'mobile_money',
                'compte_tresorerie_id' => $this->caisse->id, 'reference_paiement' => 'OM-GLOBAL',
            ])->assertSessionHasNoErrors();

        // ── Résultat financier du mois ──
        // 3 000 000 + 250 000 (Logement) + 2 × 100 000 (Transport) − 300 000 (avance) − 50 000 (retenue) = 3 100 000.
        $this->assertSame('paye', $l2->fresh()->statut->value);
        $this->assertSame(3_100_000.0, (float) PaiePaiement::sum('montant'));
        $this->assertSame(3_100_000.0, (float) $l1->fresh()->net + (float) $l2->fresh()->net);
        $this->assertSame(16_900_000.0, $this->solde());
        $this->assertSame(3, PaiePaiement::count());
    }
}
