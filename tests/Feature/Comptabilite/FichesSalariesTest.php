<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\RythmePaie;
use App\Enums\StatutDepense;
use App\Enums\TypePeriodePaiement;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Employe;
use App\Models\Livreur;
use App\Models\PaiementFiche;
use App\Models\PaiementPeriode;
use App\Models\PaieRythme;
use App\Models\Site;
use App\Services\Comptabilite\ReprisePaieService;
use App\Services\PaieCalculService;
use App\Services\PeriodeCalculatorService;
use App\Services\PeriodePaiementService;
use App\Services\Rh\Paie\TransmissionPaieService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\Feature\Concerns\HasPaieSalaries;
use Tests\TestCase;

/**
 * Anciennes fiches « salariés » (Comptabilité > Périodes, non payables) : une seule fiche par salarié,
 * même si plusieurs paies ont été créées le même mois. Ces périodes sont recalculées avec celles des
 * commissions et des dépenses : une erreur ici bloquerait ces opérations.
 */
class FichesSalariesTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasPaieSalaries, RefreshDatabase;

    private Employe $salarie;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 09:00:00');
        config(['paie.quinzaines_disponibles' => true]);
        $this->initOrgAndUser([]);
        $this->salarie = $this->creerSalarie(Site::where('organization_id', $this->org->id)->firstOrFail(), 3_000_000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function reprendre(int $mois, int $quinzaine): void
    {
        $acteur = $this->acteurPaie($this->org);
        $rh = app(TransmissionPaieService::class);
        $version = $rh->valider($rh->preparer($acteur, 2026, $mois, null, $quinzaine), $acteur);
        $periode = app(PaieCalculService::class)->getOrCreerPeriode($this->org->id, $mois, 2026, $quinzaine);
        app(ReprisePaieService::class)->reprendre($periode, $version->id, $acteur);
    }

    /** Période créée à l'avance par la tâche planifiée `periodes:generer-manquantes`. */
    private function periodeSalaries(): PaiementPeriode
    {
        return app(PeriodePaiementService::class)->getOrCreatePeriod($this->org->id, TypePeriodePaiement::SALARIE, now());
    }

    private function assertUneSeuleFiche(PaiementPeriode $periode, float $net): void
    {
        $fiche = PaiementFiche::where('periode_id', $periode->id)->where('beneficiaire_id', $this->salarie->id)->sole();
        $this->assertSame($net, (float) $fiche->montant_net);
        $this->assertSame($net, (float) $fiche->lignes()->sum('montant'));
    }

    public function test_deux_quinzaines_creees_le_meme_mois_donnent_une_seule_fiche(): void
    {
        PaieRythme::create(['organization_id' => $this->org->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => '2026-12-01']);
        $this->reprendre(12, 1);
        $this->reprendre(12, 2);
        $periode = $this->periodeSalaries();

        app(PeriodeCalculatorService::class)->recalculerFiches($periode);
        $this->assertUneSeuleFiche($periode, 3_000_000.0);

        // Un nouveau calcul garde la même fiche.
        $fiche = $periode->fiches()->sole()->id;
        app(PeriodeCalculatorService::class)->recalculerFiches($periode->fresh());
        $this->assertSame($fiche, $periode->fiches()->sole()->id);
    }

    public function test_deux_mois_crees_le_meme_mois_donnent_aussi_une_seule_fiche(): void
    {
        $this->reprendre(11, 0);
        $this->reprendre(12, 0);
        $periode = $this->periodeSalaries();

        app(PeriodeCalculatorService::class)->recalculerPeriodesConcernees($this->org->id, now());

        $this->assertUneSeuleFiche($periode, 6_000_000.0);
    }

    public function test_une_depense_de_livreur_reste_validable_apres_la_paie_des_deux_quinzaines(): void
    {
        PaieRythme::create(['organization_id' => $this->org->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => '2026-12-01']);
        $this->reprendre(12, 1);
        $this->reprendre(12, 2);
        $periode = $this->periodeSalaries();
        $type = DepenseType::factory()->create(['organization_id' => $this->org->id]);
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id, 'user_id' => $this->user->id, 'depense_type_id' => $type->id,
            'beneficiaire_type' => 'livreur', 'montant' => 50_000, 'date_depense' => now()->toDateString(),
            'beneficiaire_id' => Livreur::factory()->create(['organization_id' => $this->org->id])->id,
        ]);

        $depense->update(['statut' => StatutDepense::VALIDE]);

        $this->assertSame(StatutDepense::VALIDE, $depense->fresh()->statut);
        $this->assertUneSeuleFiche($periode, 3_000_000.0);
    }
}
