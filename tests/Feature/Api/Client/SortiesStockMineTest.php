<?php

namespace Tests\Feature\Api\Client;

use App\Enums\TypeLignePaiement;
use App\Enums\TypePeriodePaiement;
use App\Models\Organization;
use App\Models\PaiementFiche;
use App\Models\PaiementPeriode;
use App\Models\ProduitType;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockRetour;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\ProduitService;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\MakesClientProfiles;
use Tests\TestCase;

/**
 * GET /v1/mobile/sorties-stock/mine (ADR 0079, STK-067) : pièces remises vers les véhicules du
 * propriétaire figé à la remise, jamais celles d'un autre propriétaire ni d'une autre organisation.
 */
class SortiesStockMineTest extends TestCase
{
    use MakesClientProfiles, RefreshDatabase;

    private const ROUTE = 'client.sorties-stock.mine';

    private Organization $org;

    private Site $site;

    private User $user;

    private Vehicule $vehicule;

    private int $sequence = 0;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-20 10:00:00');

        $this->org = Organization::factory()->create();
        $this->site = Site::factory()->for($this->org)->create();
        $this->user = $this->makeProprietaireUser($this->org);
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'proprietaire_id' => $this->user->proprietaire->id,
            'nom_vehicule' => 'Tricycle 1',
        ]);

        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        $this->varianteId = app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => 'Pneu 185',
            'produit_type_id' => ProduitType::where('organization_id', $this->org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ])->variantePrincipale()->first()->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sortie(array $surcharges = []): SortieStock
    {
        $this->sequence++;

        $sortie = SortieStock::create(array_merge([
            'organization_id' => $this->org->id,
            'numero' => sprintf('BS-100626-%03d', $this->sequence),
            'site_id' => $this->site->id,
            'destination' => 'vehicule',
            'vehicule_id' => $this->vehicule->id,
            'motif' => 'crevaison_dommage',
            'date_intervention' => '2026-06-10',
            'date_remise' => '2026-06-10',
            'statut' => 'remise',
            'vehicule_immatriculation' => 'RC-1234-A',
            'proprietaire_id' => $this->user->proprietaire->id,
            'proprietaire_nom' => 'Propriétaire figé',
            'imputation' => SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE,
            'montant' => 3000,
        ], $surcharges));

        SortieStockLigne::create([
            'organization_id' => $sortie->organization_id,
            'sortie_stock_id' => $sortie->id,
            'produit_variante_id' => $this->varianteId,
            'quantite' => 3,
            'qte_retournee' => 0,
            'libelle_snapshot' => 'Pneu 185',
            'valeur_unitaire' => 1000,
            'montant' => 3000,
        ]);

        return $sortie;
    }

    /** @return array<string, mixed> */
    private function lister(array $query = [], ?User $user = null): array
    {
        Sanctum::actingAs($user ?? $this->user, ['*']);

        return $this->getJson(route(self::ROUTE, $query))->assertOk()->json();
    }

    public function test_le_proprietaire_voit_ses_pieces_remises_avec_retours_et_statut_de_retenue(): void
    {
        $sortie = $this->sortie();
        SortieStockRetour::create([
            'organization_id' => $this->org->id, 'sortie_stock_id' => $sortie->id,
            'sortie_stock_ligne_id' => $sortie->lignes()->value('id'), 'quantite' => 1, 'date' => '2026-06-12',
            'motif' => 'Pièce non montée', 'valeur_unitaire' => 1000, 'montant' => 1000,
        ]);

        $json = $this->lister();

        $this->assertCount(1, $json['data']);
        $item = $json['data'][0];
        $this->assertSame('BS-100626-001', $item['numero']);
        $this->assertSame('2026-06-10', $item['date_intervention']);
        $this->assertSame(['id' => $this->vehicule->id, 'nom_vehicule' => 'Tricycle 1', 'immatriculation' => 'RC-1234-A'], $item['vehicule']);
        $this->assertSame('Pneu 185', $item['lignes'][0]['produit']);
        $this->assertSame(3, $item['lignes'][0]['quantite']);
        $this->assertEquals(3000, $item['montant']);
        $this->assertEquals(1000, $item['montant_retours']);
        $this->assertEquals(2000, $item['montant_retenu']);
        // Paramétrage comptable en attente (P-CPT) : dit « à retenir » au propriétaire.
        $this->assertSame(['statut' => 'a_retenir', 'label' => 'À retenir sur une prochaine fiche', 'fiche_reference' => null], $item['retenue']);
    }

    public function test_la_sortie_reste_au_proprietaire_fige_apres_un_changement_de_proprietaire(): void
    {
        $this->sortie();
        $nouveau = $this->makeProprietaireUser($this->org);
        $this->vehicule->update(['proprietaire_id' => $nouveau->proprietaire->id]);

        $this->assertCount(1, $this->lister()['data']);
        $this->assertCount(0, $this->lister(user: $nouveau)['data']);
    }

    public function test_seules_les_pieces_remises_du_proprietaire_dans_son_organisation_sont_listees(): void
    {
        $autreProprietaire = Proprietaire::factory()->create(['organization_id' => $this->org->id]);
        $autreOrg = Organization::factory()->create();
        $this->sortie(['statut' => 'validee']);
        $this->sortie(['statut' => 'annulee']);
        $this->sortie(['proprietaire_id' => $autreProprietaire->id]);
        $this->sortie(['organization_id' => $autreOrg->id, 'site_id' => Site::factory()->for($autreOrg)->create()->id]);
        $this->sortie([
            'destination' => 'interne', 'vehicule_id' => null, 'proprietaire_id' => null,
            'imputation' => SortieStock::IMPUTATION_CHARGE_INTERNE, 'site_beneficiaire_id' => $this->site->id,
        ]);
        $visible = $this->sortie();

        $data = $this->lister()['data'];

        $this->assertSame([$visible->id], array_column($data, 'id'));
    }

    public function test_un_compte_sans_activite_proprietaire_recoit_une_liste_vide(): void
    {
        $this->sortie();
        $livreur = $this->makeLivreurUser($this->org);

        $this->assertSame([], $this->lister(user: $livreur)['data']);
    }

    public function test_filtres_periode_sur_la_date_d_intervention_et_vehicule(): void
    {
        $juin = $this->sortie(['date_intervention' => '2026-06-10']);
        $this->sortie(['date_intervention' => '2026-05-10']);
        $autreVehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'proprietaire_id' => $this->user->proprietaire->id]);
        $this->sortie(['vehicule_id' => $autreVehicule->id, 'date_intervention' => '2026-06-11']);

        $json = $this->lister(['periode' => 'ce_mois', 'vehicule_id' => $this->vehicule->id]);

        $this->assertSame([$juin->id], array_column($json['data'], 'id'));
        $this->assertSame('2026-06-01', $json['filters']['date_debut']);
        $this->assertSame('2026-06-30', $json['filters']['date_fin']);
        $this->assertCount(3, $this->lister()['data'], 'aucune période par défaut');
    }

    public function test_une_periode_invalide_est_refusee(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->getJson(route(self::ROUTE, ['periode' => 'ce_mois', 'date_debut' => '2026-06-01']))
            ->assertUnprocessable();
        $this->getJson(route(self::ROUTE, ['date_fin' => '2026-06-30']))
            ->assertUnprocessable();
    }

    public function test_une_sortie_retenue_indique_sa_fiche(): void
    {
        $sortie = $this->sortie(['comptabilisee_at' => now()]);
        $periode = PaiementPeriode::create([
            'organization_id' => $this->org->id, 'reference' => 'PAY-20260601-PRO',
            'type' => TypePeriodePaiement::PROPRIETAIRE->value,
            'date_debut' => '2026-06-01', 'date_fin' => '2026-06-15', 'statut' => 'calculee',
        ]);
        $fiche = PaiementFiche::create([
            'organization_id' => $this->org->id, 'periode_id' => $periode->id, 'reference' => 'FICHE-PAY-20260601-PRO-0001',
            'beneficiaire_type' => 'proprietaire', 'beneficiaire_id' => $this->user->proprietaire->id,
            'beneficiaire_nom' => 'P', 'montant_brut' => 0, 'total_deductions' => 3000, 'montant_net' => 0,
            'montant_paye' => 0, 'statut' => 'a_payer',
        ]);
        $fiche->lignes()->create([
            'source_type' => SortieStock::class, 'source_id' => $sortie->id,
            'type_ligne' => TypeLignePaiement::SORTIE_STOCK->value, 'libelle' => 'Sortie', 'montant' => -3000, 'ordre' => 1,
        ]);

        $retenue = $this->lister()['data'][0]['retenue'];

        $this->assertSame('retenue', $retenue['statut']);
        $this->assertSame('Retenue sur la fiche FICHE-PAY-20260601-PRO-0001', $retenue['label']);
    }

    public function test_un_visiteur_non_authentifie_est_refuse(): void
    {
        $this->getJson(route(self::ROUTE))->assertUnauthorized();
    }
}
