<?php

namespace Tests\Feature\Stock;

use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Enums\StatutTransfert;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\MouvementStock;
use App\Models\Parametre;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\AnnulationExceptionnelleService;
use App\Services\CommandeVenteService;
use App\Services\MouvementStockMotifService;
use App\Services\Stock\PertesChargementService;
use App\Services\TransfertLogistiqueService;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Pertes déclarées au chargement d'une vente (ADR 0081, lot 3, ECLOG-008, ECLOG-009, D11) : sorties
 * du stock du site avec le chargé, réintégrées par l'annulation exceptionnelle, jamais à la
 * réception ; effacées par la purge de formation avec les ventes.
 */
class PertesChargementVenteTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private Site $site;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser(['ventes.read', 'ventes.valider_chargement', 'ventes.valider_reception']);

        $this->site = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Agence',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $this->user->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack'], ['prix_vente' => 2000, 'prix_usine' => 1500])
            ->variantePrincipale()->first()->id;
        $this->stock(1000);

        $this->actingAs($this->user);
    }

    // ── Sortie au chargement (ECLOG-008) ──────────────────────────────────────

    public function test_les_pertes_du_chargement_sortent_du_stock_avec_le_charge(): void
    {
        $commande = $this->enChargement(540);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 500,
            'ecarts' => [['motif' => 'casse', 'quantite' => 40]],
        ]])->assertSessionHasNoErrors();

        // 500 chargés + 40 cassés sortent du stock du site.
        $this->assertSame(460, $this->qteStock());
        $this->assertEquals(500 * 2000, $commande->fresh()->total_commande);

        $perte = MouvementStock::where('source_type', EcartRepartition::class)->sole();
        $part = EcartRepartition::findOrFail($perte->source_id);
        $this->assertSame('casse', $part->motif->value);
        $this->assertSame(['sortie', 40, 'Casse', $this->site->id, $this->user->id], [$perte->type, $perte->quantite, $perte->notes, $perte->site_id, $perte->created_by]);
        $this->assertSame(500, (int) MouvementStock::where('source_type', CommandeVenteLigne::class)->sole()->quantite);
    }

    public function test_chaque_perte_a_son_mouvement_et_son_motif_de_stock(): void
    {
        // Un seul motif par ligne (D8 révisée) : une perte et une détérioration, sur deux ventes.
        $perdue = $this->enChargement(100);
        CommandeVenteService::validerChargement($perdue, [[
            'id' => $this->ligne($perdue)->id,
            'quantite_chargee' => 96,
            'ecarts' => [['motif' => 'perte', 'quantite' => 4]],
        ]]);
        $commande = $this->enChargement(100);
        CommandeVenteService::validerChargement($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 94,
            'ecarts' => [['motif' => 'deterioration', 'quantite' => 6]],
        ]]);

        $this->assertSame(
            ['Perte' => 4, 'Casse' => 6],
            MouvementStock::where('source_type', EcartRepartition::class)->pluck('quantite', 'notes')->map(fn ($q) => (int) $q)->all(),
        );
        $this->assertSame(1000 - 100 - 100, $this->qteStock());

        // Historique du stock : motif Casse / Perte, filtrable, avec la référence de la vente.
        $annotes = MouvementStockMotifService::annoter(MouvementStock::where('source_type', EcartRepartition::class)->orderBy('notes')->get());
        $this->assertSame(['casse', 'perte'], $annotes->pluck('motif_type')->all());
        $this->assertSame("Casse au chargement — {$commande->reference}", $annotes->first()->motif_label);

        // Stat-Stock (carte « Pertes et casses ») classe le mouvement par la même expression SQL.
        [$expression, $liaisons] = MouvementStockMotifService::expressionSql('m');
        $this->assertSame(
            ['casse', 'perte'],
            DB::table('mouvements_stock as m')
                ->where('m.source_type', EcartRepartition::class)
                ->selectRaw("{$expression} as motif", $liaisons)
                ->pluck('motif')->sort()->values()->all(),
        );
    }

    /** Double soumission : la seconde est refusée sous le verrou, une seule sortie de perte. */
    public function test_deux_chargements_simultanes_ne_sortent_les_pertes_qu_une_fois(): void
    {
        $premiere = $this->enChargement(100);
        $seconde = $premiere->fresh();
        $lignes = [[
            'id' => $this->ligne($premiere)->id,
            'quantite_chargee' => 90,
            'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
        ]];

        CommandeVenteService::validerChargement($premiere, $lignes);

        try {
            CommandeVenteService::validerChargement($seconde, $lignes);
            $this->fail('La seconde validation du chargement aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertContains(SaisieQuantites::MESSAGE_ETAPE_CHANGEE, collect($e->errors())->flatten()->all());
        }

        $this->assertSame(1, MouvementStock::where('source_type', EcartRepartition::class)->count());
        $this->assertSame(1, EcartSaisie::count());
        $this->assertSame(900, $this->qteStock());
    }

    public function test_un_chargement_conforme_ou_sans_perte_ne_cree_aucune_sortie_a_part(): void
    {
        $commande = $this->enChargement(100);

        CommandeVenteService::validerChargement($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 95,
            'ecarts' => [['motif' => 'non_prepare', 'quantite' => 5]],
        ]]);

        $this->assertSame(0, MouvementStock::where('source_type', EcartRepartition::class)->count());
        $this->assertSame(905, $this->qteStock());
    }

    /** Le contrôle porte sur chargé + pertes ; un refus n'écrit rien. */
    public function test_un_chargement_dont_les_pertes_depassent_le_stock_est_refuse_sans_rien_ecrire(): void
    {
        $this->stock(95);
        $commande = $this->enChargement(100);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 90,
            'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
        ]])->assertSessionHasErrors('statut');

        $this->assertContains(PertesChargementService::MESSAGE_DISPONIBILITE, session('errors')->get('statut'));
        $this->assertSame(StatutCommandeVente::CHARGEMENT_EN_COURS, $commande->fresh()->statut);
        $this->assertSame(0, MouvementStock::count());
        $this->assertSame(0, EcartSaisie::count());
        $this->assertSame(95, $this->qteStock());
    }

    /** La politique de vente sans stock s'applique aux pertes d'une vente comme au chargé. */
    public function test_avec_la_vente_sans_stock_les_pertes_sortent_en_negatif(): void
    {
        Parametre::setVentesAutoriserStockNegatif($this->org->id, true);
        $this->stock(95);
        $commande = $this->enChargement(100);

        CommandeVenteService::validerChargement($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 90,
            'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
        ]]);

        $this->assertSame(-5, $this->qteStock());
    }

    // ── Réception (ECLOG-009) ─────────────────────────────────────────────────

    public function test_une_casse_constatee_a_la_reception_ne_cree_aucun_mouvement(): void
    {
        $commande = $this->enLivraison(100);

        CommandeVenteService::validerReception($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => 90,
            'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
        ]]);

        $this->assertSame(0, MouvementStock::where('source_type', EcartRepartition::class)->count());
        $this->assertSame(900, $this->qteStock());
    }

    // ── Annulation exceptionnelle (D11) ───────────────────────────────────────

    public function test_l_annulation_exceptionnelle_remet_les_pertes_en_stock_une_seule_fois(): void
    {
        $commande = $this->enChargement(540);
        CommandeVenteService::validerChargement($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 500,
            'ecarts' => [['motif' => 'casse', 'quantite' => 40]],
        ]]);
        $this->assertSame(460, $this->qteStock());

        $recap = app(AnnulationExceptionnelleService::class)->recapitulatif($commande->fresh());
        $ligne = $recap['stock']->sole();
        $this->assertSame([540, 40], [$ligne['quantite_a_reintegrer'], $ligne['quantite_pertes_chargement']]);

        DB::transaction(fn () => CommandeVenteService::annulerPourErreurSaisie($commande->fresh(), 'Commande saisie deux fois'));
        $this->assertSame(1000, $this->qteStock());

        // Rejouée : aucune double réintégration.
        DB::transaction(fn () => PertesChargementService::annuler($commande->fresh()));
        $this->assertSame(1000, $this->qteStock());

        $perte = MouvementStock::where('source_type', EcartRepartition::class)->where('type', 'sortie')->sole();
        $this->assertNotNull($perte->annule_par_id);
        $this->assertSame(EcartSaisie::STATUT_ANNULE, EcartSaisie::sole()->statut);
        $this->assertSame(0, app(AnnulationExceptionnelleService::class)->recapitulatif($commande->fresh())['stock']->sole()['quantite_pertes_chargement']);
    }

    // ── Purge de formation ────────────────────────────────────────────────────

    public function test_la_purge_efface_les_pertes_et_le_journal_des_ventes_mais_pas_ceux_des_transferts(): void
    {
        $commande = $this->enChargement(100);
        CommandeVenteService::validerChargement($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 90,
            'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
        ]]);
        $transfert = $this->transfertCharge(50, 45, 5);

        $this->artisan('transactions:purge', ['--organization' => $this->org->id, '--force' => true])->assertSuccessful();

        $this->assertSame(0, EcartSaisie::where('operation_type', $commande->getMorphClass())->count());
        $saisieTransfert = EcartSaisie::where('operation_id', $transfert->id)->sole();
        $partTransfert = $saisieTransfert->repartitions->sole();
        $this->assertSame(
            [$partTransfert->id],
            MouvementStock::where('source_type', EcartRepartition::class)->pluck('source_id')->all(),
        );
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function stock(int $quantite): void
    {
        VarianteStock::updateOrCreate(
            ['produit_variante_id' => $this->varianteId, 'site_id' => $this->site->id],
            ['organization_id' => $this->org->id, 'qte_stock' => $quantite],
        );
    }

    private function qteStock(): int
    {
        return (int) VarianteStock::where('site_id', $this->site->id)->value('qte_stock');
    }

    private function enChargement(int $demandee): CommandeVente
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'vehicule_id' => Vehicule::factory()->create(['organization_id' => $this->org->id, 'capacite_packs' => 1000])->id,
            'nature_operation' => NatureOperation::DISTRIBUTION_CLIENT,
            'statut' => StatutCommandeVente::CHARGEMENT_EN_COURS,
            'total_commande' => $demandee * 2000,
        ]);
        $commande->lignes()->create([
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $demandee,
            'prix_usine_snapshot' => 1500,
            'prix_vente_snapshot' => 2000,
            'total_ligne' => $demandee * 2000,
        ]);

        return $commande->fresh();
    }

    private function enLivraison(int $quantite): CommandeVente
    {
        $commande = $this->enChargement($quantite);
        CommandeVenteService::validerChargement($commande, [['id' => $this->ligne($commande)->id, 'quantite_chargee' => $quantite, 'ecarts' => []]]);

        return $commande->fresh();
    }

    private function transfertCharge(int $demandee, int $chargee, int $casse): TransfertLogistique
    {
        $destination = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Destination',
            'type' => 'depot',
            'localisation' => 'Kindia',
        ]);
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->site->id,
            'site_destination_id' => $destination->id,
            'vehicule_id' => Vehicule::factory()->create(['organization_id' => $this->org->id, 'livraison_vente' => false, 'livraison_logistique' => true, 'is_active' => true])->id,
            'statut' => StatutTransfert::CHARGEMENT,
            'created_by' => $this->user->id,
        ]);
        $ligne = TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $demandee,
        ]);
        TransfertLogistiqueService::avancerStatut($transfert, StatutTransfert::CHARGEMENT, [[
            'id' => $ligne->id,
            'quantite_chargee' => $chargee,
            'ecarts' => [['motif' => 'casse', 'quantite' => $casse]],
        ]]);

        return $transfert->fresh();
    }

    private function ligne(CommandeVente $commande): CommandeVenteLigne
    {
        return $commande->lignes()->sole();
    }

    private function poster(CommandeVente $commande, array $lignes): TestResponse
    {
        return $this->post(route('ventes.statut.avancer', $commande), ['lignes' => $lignes]);
    }
}
