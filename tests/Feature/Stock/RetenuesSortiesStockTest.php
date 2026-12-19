<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutFichePaiement;
use App\Enums\StatutPeriodePaiement;
use App\Enums\TypeLignePaiement;
use App\Enums\TypePeriodePaiement;
use App\Models\Organization;
use App\Models\PaiementFiche;
use App\Models\PaiementFicheLigne;
use App\Models\PaiementPeriode;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockRetour;
use App\Models\TypeVehicule;
use App\Models\Vehicule;
use App\Services\PeriodeCalculatorService;
use App\Services\PeriodeValidationService;
use App\Services\ProduitService;
use App\Services\Stock\RetenuesSortiesStockService;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Retenues des bons de sortie sur les fiches Propriétaire (ADR 0079, lot 4, STK-060 à STK-065) :
 * seules les sorties comptabilisées entrent dans la file (STK-071, comptabilisation en attente de
 * P-CPT), sur la première période ouverte qui couvre la date d'intervention (P-PER), en créant la
 * fiche si besoin (P-HF), une seule fois, diminuées des retours ; un retour postérieur à une
 * retenue figée est compensé sur la fiche suivante (STK-065).
 */
class RetenuesSortiesStockTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Site $site;

    private Proprietaire $proprietaire;

    private Vehicule $vehicule;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-20 10:00:00');

        $this->org = Organization::factory()->create();
        $this->site = Site::factory()->for($this->org)->create();
        $this->proprietaire = Proprietaire::factory()->create(['organization_id' => $this->org->id]);
        $type = TypeVehicule::create(['organization_id' => $this->org->id, 'nom' => 'Tricycle', 'is_active' => true]);
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'type_vehicule_id' => $type->id,
            'proprietaire_id' => $this->proprietaire->id,
            'site_id' => $this->site->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function sortie(float $montant, string $intervention = '2026-06-10', bool $comptabilisee = true, array $surcharges = []): SortieStock
    {
        $this->sequence++;

        return SortieStock::create(array_merge([
            'organization_id' => $this->org->id,
            'numero' => sprintf('BS-100626-%03d', $this->sequence),
            'site_id' => $this->site->id,
            'destination' => 'vehicule',
            'vehicule_id' => $this->vehicule->id,
            'motif' => 'crevaison_dommage',
            'date_intervention' => $intervention,
            'date_remise' => $intervention,
            'statut' => 'remise',
            'vehicule_immatriculation' => 'RC-1234-A',
            'proprietaire_id' => $this->proprietaire->id,
            'proprietaire_nom' => 'Propriétaire figé',
            'imputation' => SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE,
            'montant' => $montant,
            'comptabilisee_at' => $comptabilisee ? now() : null,
        ], $surcharges));
    }

    private function periode(string $debut, string $fin, string $statut = 'brouillon'): PaiementPeriode
    {
        return PaiementPeriode::create([
            'organization_id' => $this->org->id,
            'reference' => 'PAY-'.str_replace('-', '', $debut).'-PRO',
            'type' => TypePeriodePaiement::PROPRIETAIRE->value,
            'date_debut' => $debut,
            'date_fin' => $fin,
            'statut' => $statut,
        ]);
    }

    private function calculer(PaiementPeriode $periode): void
    {
        $periode->refresh()->update(['statut' => StatutPeriodePaiement::CALCULEE->value]);
        app(PeriodeCalculatorService::class)->calculer($periode->refresh());
    }

    private function fiche(PaiementPeriode $periode): ?PaiementFiche
    {
        return PaiementFiche::where('periode_id', $periode->id)
            ->where('beneficiaire_id', $this->proprietaire->id)
            ->with('lignes')
            ->first();
    }

    private function libelle(SortieStock $sortie): ?string
    {
        return app(RetenuesSortiesStockService::class)->libelle($sortie->fresh());
    }

    // ── File des retenues ─────────────────────────────────────────────────────

    public function test_une_sortie_non_comptabilisee_n_entre_sur_aucune_fiche(): void
    {
        $sortie = $this->sortie(3000, comptabilisee: false);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $this->calculer($p1);

        $this->assertNull($this->fiche($p1));
        $this->assertSame('Non comptabilisée : retenue en attente du paramétrage comptable', $this->libelle($sortie));
    }

    public function test_une_sortie_comptabilisee_cree_la_fiche_du_proprietaire_puis_reporte_a_la_validation(): void
    {
        $sortie = $this->sortie(3000);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $this->assertSame('En attente de retenue', $this->libelle($sortie));

        $this->calculer($p1);

        // P-HF : fiche créée sans commission, avec la retenue figée sur le propriétaire.
        $fiche = $this->fiche($p1);
        $this->assertNotNull($fiche);
        $ligne = $fiche->lignes->sole();
        $this->assertSame(TypeLignePaiement::SORTIE_STOCK, $ligne->type_ligne);
        $this->assertSame(SortieStock::class, $ligne->source_type);
        $this->assertSame(-3000.0, (float) $ligne->montant);
        $this->assertSame('Sortie BS-100626-001 — RC-1234-A', $ligne->libelle);
        $this->assertSame(0.0, (float) $fiche->montant_brut);
        $this->assertSame(3000.0, (float) $fiche->total_deductions);
        $this->assertSame($this->site->id, $fiche->site_rattachement_id);
        $this->assertSame('Retenue sur la fiche '.$fiche->reference, $this->libelle($sortie));

        // P-NEG : la retenue non couverte est reportée à la validation.
        $this->assertNull(app(PeriodeValidationService::class)->valider($p1->refresh(), null));
        $fiche->refresh();
        $this->assertSame(3000.0, (float) $fiche->report_a_deduire);
        $this->assertSame(StatutFichePaiement::PAYE, $fiche->statut);
    }

    public function test_la_retenue_entre_sur_la_premiere_periode_ouverte_qui_couvre_l_intervention(): void
    {
        $sortie = $this->sortie(3000, '2026-06-10');
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $p2 = $this->periode('2026-06-16', '2026-06-30');

        // P1 ouverte couvre l'intervention : P2 ne la prend pas.
        $this->calculer($p2);
        $this->assertNull($this->fiche($p2));
        $this->calculer($p1);
        $this->assertNotNull($this->fiche($p1));

        // Jamais retenue deux fois : P2 recalculée ne la reprend pas.
        $this->calculer($p2);
        $this->assertNull($this->fiche($p2));
        $this->assertSame(1, PaiementFicheLigne::where('source_id', $sortie->id)->count());
    }

    public function test_une_intervention_dans_une_periode_validee_passe_sur_la_periode_ouverte_suivante(): void
    {
        $this->periode('2026-06-01', '2026-06-15', StatutPeriodePaiement::VALIDEE->value);
        $p2 = $this->periode('2026-06-16', '2026-06-30');
        $sortie = $this->sortie(3000, '2026-06-10');

        $this->calculer($p2);

        $fiche = $this->fiche($p2);
        $this->assertNotNull($fiche, 'aucune réouverture de la période validée (P-PER)');
        $this->assertSame($sortie->id, $fiche->lignes->sole()->source_id);
    }

    public function test_les_retours_reduisent_la_retenue(): void
    {
        $sortie = $this->sortie(3000);
        $ligne = $this->ligne($sortie);
        SortieStockRetour::create([
            'organization_id' => $this->org->id,
            'sortie_stock_id' => $sortie->id,
            'sortie_stock_ligne_id' => $ligne->id,
            'quantite' => 1,
            'date' => '2026-06-12',
            'motif' => 'Pièce non montée',
            'valeur_unitaire' => 1000,
            'montant' => 1000,
        ]);
        $p1 = $this->periode('2026-06-01', '2026-06-15');

        $this->calculer($p1);

        $this->assertSame(-2000.0, (float) $this->fiche($p1)->lignes->sole()->montant);
    }

    public function test_seules_les_sorties_remises_vers_un_vehicule_imputees_au_proprietaire_sont_retenues(): void
    {
        $this->sortie(1000, surcharges: ['statut' => 'validee', 'comptabilisee_at' => null]);
        $interne = $this->sortie(1000, surcharges: [
            'destination' => 'interne', 'vehicule_id' => null, 'proprietaire_id' => null,
            'imputation' => SortieStock::IMPUTATION_CHARGE_INTERNE, 'site_beneficiaire_id' => $this->site->id,
        ]);
        $p1 = $this->periode('2026-06-01', '2026-06-15');

        $this->calculer($p1);

        $this->assertNull($this->fiche($p1));
        $this->assertNull($this->libelle($interne));
    }

    public function test_une_sortie_comptabilisee_apres_le_calcul_impose_un_recalcul(): void
    {
        $sortie = $this->sortie(3000, comptabilisee: false);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $this->calculer($p1);
        $calculateur = app(PeriodeCalculatorService::class);
        $this->assertFalse($calculateur->needsRecalcul($p1->refresh()));

        $this->travel(1)->minutes();
        $sortie->update(['comptabilisee_at' => now()]);

        $this->assertTrue($calculateur->needsRecalcul($p1->refresh()));
    }

    public function test_la_validation_est_refusee_si_un_bon_figure_deja_sur_une_autre_fiche(): void
    {
        $sortie = $this->sortie(3000);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $this->calculer($p1);

        // Doublon introduit hors du calcul (concurrence) : la validation le refuse sous verrou.
        $p2 = $this->periode('2026-06-16', '2026-06-30', StatutPeriodePaiement::CALCULEE->value);
        $autre = PaiementFiche::create([
            'organization_id' => $this->org->id, 'periode_id' => $p2->id, 'reference' => 'FICHE-X',
            'beneficiaire_type' => 'proprietaire', 'beneficiaire_id' => $this->proprietaire->id,
            'beneficiaire_nom' => 'X', 'montant_brut' => 0, 'total_deductions' => 3000, 'montant_net' => 0,
            'montant_paye' => 0, 'statut' => 'a_payer',
        ]);
        $autre->lignes()->create([
            'source_type' => SortieStock::class, 'source_id' => $sortie->id,
            'type_ligne' => TypeLignePaiement::SORTIE_STOCK->value, 'libelle' => 'Doublon', 'montant' => -3000, 'ordre' => 1,
        ]);

        $message = app(PeriodeValidationService::class)->valider($p1->refresh(), null);

        $this->assertStringContainsString('BS-100626-001', (string) $message);
        $this->assertSame(StatutPeriodePaiement::CALCULEE, $p1->fresh()->statut);
    }

    // ── Retour après une retenue figée (STK-065) ──────────────────────────────

    public function test_un_retour_apres_validation_est_compense_sur_la_fiche_suivante(): void
    {
        $sortie = $this->sortie(3000);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $p2 = $this->periode('2026-06-16', '2026-06-30');
        $this->calculer($p1);
        $this->assertNull(app(PeriodeValidationService::class)->valider($p1->refresh(), null));

        $retour = $this->retour($sortie, 1000, '2026-06-20');
        $this->assertTrue(app(PeriodeCalculatorService::class)->needsRecalcul($p2->refresh()));
        $this->calculer($p2);
        $this->calculer($p2);

        $fiche = $this->fiche($p2);
        $compensation = $fiche->lignes->where('type_ligne', TypeLignePaiement::SORTIE_STOCK_RETOUR)->sole();
        $this->assertSame(SortieStockRetour::class, $compensation->source_type);
        $this->assertSame($retour->id, $compensation->source_id);
        $this->assertSame(1000.0, (float) $compensation->montant);
        $this->assertSame('Retour sortie BS-100626-001 — RC-1234-A', $compensation->libelle);
        // Le retour réduit les déductions (report de 3 000 de P1), jamais le brut.
        $this->assertSame(0.0, (float) $fiche->montant_brut);
        $this->assertSame(2000.0, (float) $fiche->total_deductions);
        // La retenue d'origine reste sur la fiche de P1.
        $this->assertSame('Retenue sur la fiche '.$this->fiche($p1)->reference, $this->libelle($sortie));

        $this->assertNull(app(PeriodeValidationService::class)->valider($p2->refresh(), null));
        $p3 = $this->periode('2026-07-01', '2026-07-15');
        $this->calculer($p3);
        $this->assertSame(1, PaiementFicheLigne::where('source_id', $retour->id)->count(), 'compensé une seule fois');
    }

    public function test_les_retours_compenses_font_payer_le_proprietaire_quand_ils_l_emportent(): void
    {
        $sortie = $this->sortie(3000);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $p2 = $this->periode('2026-06-16', '2026-06-30');
        $this->calculer($p1);
        // Fiche de P1 figée par un paiement : la retenue n'est pas reportée.
        $this->fiche($p1)->update(['montant_paye' => 1]);
        $this->retour($sortie, 1000, '2026-06-20');

        $this->calculer($p2);

        $fiche = $this->fiche($p2);
        $this->assertSame(0.0, (float) $fiche->montant_brut);
        $this->assertSame(-1000.0, (float) $fiche->total_deductions);
        $this->assertSame(1000.0, (float) $fiche->montant_net);
    }

    public function test_le_pdf_d_une_fiche_dont_les_retours_l_emportent_affiche_un_ajout(): void
    {
        $sortie = $this->sortie(3000);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $p2 = $this->periode('2026-06-16', '2026-06-30');
        $this->calculer($p1);
        $this->fiche($p1)->update(['montant_paye' => 1]);
        $this->retour($sortie, 1000, '2026-06-20');
        $this->calculer($p2);

        $html = view('pdf.paiement_fiche', [
            'fiche' => $this->fiche($p2)->load('periode'),
            'org' => $this->org,
            'generated_at' => now(),
            'printed_by' => 'Test',
        ])->render();

        $this->assertStringContainsString('+ 1 000', $html);
        $this->assertStringNotContainsString('- -', $html);
    }

    public function test_un_retour_deja_deduit_par_la_retenue_figee_n_est_pas_compense(): void
    {
        $sortie = $this->sortie(3000);
        $this->retour($sortie, 1000, '2026-06-12');
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $p2 = $this->periode('2026-06-16', '2026-06-30');
        $this->calculer($p1);
        $this->assertSame(-2000.0, (float) $this->fiche($p1)->lignes->sole()->montant);
        $this->assertNull(app(PeriodeValidationService::class)->valider($p1->refresh(), null));

        $tardif = $this->retour($sortie, 500, '2026-06-22');
        $this->calculer($p2);

        $compensation = $this->fiche($p2)->lignes->where('type_ligne', TypeLignePaiement::SORTIE_STOCK_RETOUR)->sole();
        $this->assertSame($tardif->id, $compensation->source_id);
        $this->assertSame(500.0, (float) $compensation->montant);
    }

    public function test_un_retour_que_la_retenue_validee_n_a_pas_deduit_est_compense(): void
    {
        $sortie = $this->sortie(3000);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $p2 = $this->periode('2026-06-16', '2026-06-30');
        $this->calculer($p1);
        // Retour enregistré puis période validée sans recalcul : la retenue figée vaut 3 000.
        $retour = $this->retour($sortie, 1000, '2026-06-14');
        $this->assertNull(app(PeriodeValidationService::class)->valider($p1->refresh(), null));
        $this->assertSame(-3000.0, (float) $this->fiche($p1)->lignes->sole()->montant);

        $this->calculer($p2);

        $compensation = $this->fiche($p2)->lignes->where('type_ligne', TypeLignePaiement::SORTIE_STOCK_RETOUR)->sole();
        $this->assertSame($retour->id, $compensation->source_id);
    }

    public function test_le_retour_attend_la_premiere_periode_ouverte_qui_couvre_sa_date(): void
    {
        $sortie = $this->sortie(3000);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $p2 = $this->periode('2026-06-16', '2026-06-30');
        $p3 = $this->periode('2026-07-01', '2026-07-15');
        $this->calculer($p1);
        $this->assertNull(app(PeriodeValidationService::class)->valider($p1->refresh(), null));
        $this->retour($sortie, 1000, '2026-06-20');

        // P2, ouverte et antérieure, couvre la date du retour : P3 ne le prend pas.
        $this->calculer($p3);
        $this->assertSame(0, PaiementFicheLigne::where('type_ligne', TypeLignePaiement::SORTIE_STOCK_RETOUR->value)->count());
        $this->calculer($p2);
        $this->assertSame(1, $this->fiche($p2)->lignes->where('type_ligne', TypeLignePaiement::SORTIE_STOCK_RETOUR)->count());
    }

    public function test_la_validation_est_refusee_si_un_retour_est_deja_compense_sur_une_autre_fiche(): void
    {
        $sortie = $this->sortie(3000);
        $p1 = $this->periode('2026-06-01', '2026-06-15');
        $p2 = $this->periode('2026-06-16', '2026-06-30');
        $this->calculer($p1);
        $this->assertNull(app(PeriodeValidationService::class)->valider($p1->refresh(), null));
        $retour = $this->retour($sortie, 1000, '2026-06-20');
        $this->calculer($p2);

        $p3 = $this->periode('2026-07-01', '2026-07-15', StatutPeriodePaiement::CALCULEE->value);
        $autre = PaiementFiche::create([
            'organization_id' => $this->org->id, 'periode_id' => $p3->id, 'reference' => 'FICHE-Y',
            'beneficiaire_type' => 'proprietaire', 'beneficiaire_id' => $this->proprietaire->id,
            'beneficiaire_nom' => 'Y', 'montant_brut' => 0, 'total_deductions' => -1000, 'montant_net' => 1000,
            'montant_paye' => 0, 'statut' => 'a_payer',
        ]);
        $autre->lignes()->create([
            'source_type' => SortieStockRetour::class, 'source_id' => $retour->id,
            'type_ligne' => TypeLignePaiement::SORTIE_STOCK_RETOUR->value, 'libelle' => 'Doublon', 'montant' => 1000, 'ordre' => 1,
        ]);

        $message = app(PeriodeValidationService::class)->valider($p2->refresh(), null);

        $this->assertStringContainsString('BS-100626-001', (string) $message);
    }

    private function retour(SortieStock $sortie, float $montant, string $date): SortieStockRetour
    {
        $this->travel(1)->seconds();
        $ligne = $sortie->lignes()->first() ?? $this->ligne($sortie);

        return SortieStockRetour::create([
            'organization_id' => $this->org->id,
            'sortie_stock_id' => $sortie->id,
            'sortie_stock_ligne_id' => $ligne->id,
            'quantite' => 1,
            'date' => $date,
            'motif' => 'Pièce démontée',
            'valeur_unitaire' => $montant,
            'montant' => $montant,
        ]);
    }

    private function ligne(SortieStock $sortie): SortieStockLigne
    {
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        /** @var Produit $produit */
        $produit = app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => 'Pneu 185',
            'produit_type_id' => ProduitType::where('organization_id', $this->org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);

        return SortieStockLigne::create([
            'organization_id' => $this->org->id,
            'sortie_stock_id' => $sortie->id,
            'produit_variante_id' => $produit->variantePrincipale()->first()->id,
            'quantite' => 3,
            'libelle_snapshot' => 'Pneu 185',
            'valeur_unitaire' => 1000,
            'montant' => 3000,
        ]);
    }
}
