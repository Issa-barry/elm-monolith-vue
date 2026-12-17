<?php

namespace Tests\Feature\Stock;

use App\Enums\MotifRetourTransfert;
use App\Enums\NatureValorisation;
use App\Enums\StatutCommandeAchat;
use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Models\CommandeAchat;
use App\Models\CommandeVenteLigne;
use App\Models\EntrepriseTierce;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\ReceptionAchatLigne;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\TransfertRetourLigne;
use App\Models\User;
use App\Models\ValorisationOuverture;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Services\Achats\ReceptionAchatService;
use App\Services\MouvementStockService;
use App\Services\Stock\RapprochementValorisationService;
use App\Services\Stock\ValorisationStockService;
use App\Services\TransfertLogistiqueService;
use App\Services\TransfertRetourService;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Valorisation du stock au CUMP à l'échelle de l'organisation (ADR 0079, lot 1) : ouverture,
 * réceptions d'achat, transferts logistiques (transit, perte, invalidation, retours), retours de
 * vente, annulations, non-régression des variantes non ouvertes, rapprochement.
 */
class ValorisationStockTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $depot;

    private Site $agence;

    private User $admin;

    private Produit $produit;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->depot = $this->site('Dépôt central');
        $this->agence = $this->site('Agence Matoto');
        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->actingAs($this->admin);

        $this->produit = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pneu R15', 'type' => 'materiel']);
        $this->varianteId = $this->produit->variantePrincipale()->first()->id;
    }

    private function site(string $nom): Site
    {
        return Site::create([
            'organization_id' => $this->org->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    private function stock(Site $site, int $qte): void
    {
        VarianteStock::updateOrCreate(
            ['produit_variante_id' => $this->varianteId, 'site_id' => $site->id],
            ['organization_id' => $this->org->id, 'qte_stock' => $qte],
        );
    }

    private function valorisation(): ?VarianteValorisation
    {
        return VarianteValorisation::where('produit_variante_id', $this->varianteId)->first();
    }

    private function assertValorisation(int $quantite, float $valeur, float $cump): void
    {
        $v = $this->valorisation();
        $this->assertNotNull($v, 'La variante devrait être valorisée.');
        $this->assertSame($quantite, $v->quantite, 'quantité valorisée');
        $this->assertEqualsWithDelta($valeur, (float) $v->valeur, 0.001, 'valeur valorisée');
        $this->assertEqualsWithDelta($cump, (float) $v->cump, 0.0001, 'CUMP');
    }

    private function assertRapprochementSansEcart(): void
    {
        $lignes = app(RapprochementValorisationService::class)->rapprocher($this->org->id);
        $this->assertNotEmpty($lignes);
        foreach ($lignes as $ligne) {
            $this->assertSame([], $ligne['ecarts'], implode(' ; ', $ligne['ecarts']));
        }
    }

    private function commandeAchat(int $qte, float $prix, ?Site $site = null): CommandeAchat
    {
        $entreprise = EntrepriseTierce::create(['organization_id' => $this->org->id, 'raison_sociale' => 'FOURNISSEUR '.Str::random(4)]);
        $fournisseur = Fournisseur::create(['organization_id' => $this->org->id, 'entreprise_tierce_id' => $entreprise->id, 'is_active' => true]);

        $commande = CommandeAchat::create([
            'organization_id' => $this->org->id,
            'site_id' => ($site ?? $this->depot)->id,
            'fournisseur_id' => $fournisseur->id,
            'total_commande' => $qte * $prix,
            'statut' => StatutCommandeAchat::VALIDEE,
            'validee_at' => now(),
        ]);
        $commande->lignes()->create([
            'variante_id' => $this->varianteId,
            'qte' => $qte,
            'prix_achat_snapshot' => $prix,
            'total_ligne' => $qte * $prix,
            'libelle_snapshot' => 'Pneu R15',
        ]);

        return $commande;
    }

    private function receptionner(CommandeAchat $commande, int $qte): void
    {
        app(ReceptionAchatService::class)->receptionner($commande->fresh(), $this->admin, [
            'date_reception' => now()->toDateString(),
            'lignes' => [['id' => $commande->lignes()->first()->id, 'qte_recue' => $qte]],
        ]);
    }

    private function ouvrir(float $cump, int $quantite): VarianteValorisation
    {
        return ValorisationStockService::ouvrir(
            $this->produit->variantePrincipale()->first(),
            (string) $cump,
            'Inventaire initial',
            'Facture FRS-001',
            $quantite,
            $this->admin,
        );
    }

    private function sortie(Site $site, int $qte, ?string $sourceType = null, ?string $sourceId = null): MouvementStock
    {
        return DB::transaction(fn () => MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $site->id,
            orgId: $this->org->id,
            type: 'sortie',
            quantite: $qte,
            sourceType: $sourceType,
            sourceId: $sourceId,
            userId: $this->admin->id,
        ));
    }

    private function transfert(int $qte): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->depot->id,
            'site_destination_id' => $this->agence->id,
            'statut' => StatutTransfert::CHARGEMENT,
            'created_by' => $this->admin->id,
        ]);
        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $qte,
            'quantite_chargee' => $qte,
        ]);

        TransfertLogistiqueService::avancerStatut($transfert); // → TRANSIT

        return $transfert->fresh();
    }

    /**
     * Effet de stock de la réception (TransfertLogistiqueService::avancerStatut() → RECEPTION),
     * sans la saisie des motifs d'écart, qui relève de l'ADR 0081 et non de la valorisation.
     */
    private function receptionnerTransfert(TransfertLogistique $transfert, int $recu): void
    {
        DB::transaction(function () use ($transfert, $recu) {
            $ligne = $transfert->fresh()->lignes()->first();
            $ligne->update([
                'quantite_recue' => $recu,
                'ecart_type' => $recu === $ligne->quantite_chargee - (int) $ligne->quantite_retournee
                    ? TypeEcartLogistique::CONFORME->value
                    : TypeEcartLogistique::MANQUANT->value,
            ]);
            $transfert->update(['statut' => StatutTransfert::RECEPTION]);

            MouvementStockService::enregistrerEntreeDestination($transfert->fresh());
        });
    }

    /**
     * Retour au site source après la réception : même entrée que TransfertRetourService, dont les
     * conditions d'ouverture après réception relèvent de l'ADR 0081 (D18).
     */
    private function retourApresReception(TransfertLogistique $transfert, int $quantite): void
    {
        DB::transaction(function () use ($transfert, $quantite) {
            $ligne = $transfert->fresh()->lignes()->first();
            $ligne->update(['quantite_retournee' => (int) $ligne->quantite_retournee + $quantite]);

            MouvementStockService::reintegrerRetour(
                varianteId: $this->varianteId,
                siteId: $this->depot->id,
                orgId: $this->org->id,
                quantite: $quantite,
                sourceType: TransfertRetourLigne::class,
                sourceId: (string) Str::ulid(),
                userId: $this->admin->id,
                valorisation: ContexteValorisation::retour(TransfertLigne::class, $ligne->id, $this->depot->id),
            );
        });
    }

    private function invaliderReception(TransfertLogistique $transfert): void
    {
        DB::transaction(function () use ($transfert) {
            MouvementStockService::supprimerEntreeDestination($transfert->fresh());
            $transfert->update(['statut' => StatutTransfert::TRANSIT]);
            $transfert->lignes()->update(['quantite_recue' => null, 'ecart_type' => null]);
        });
    }

    // ── Non-régression (précision D) ─────────────────────────────────────────

    public function test_une_variante_non_ouverte_ne_recoit_aucune_valeur(): void
    {
        $this->stock($this->depot, 50);

        $mouvement = $this->sortie($this->depot, 5);
        $transfert = $this->transfert(10);
        $this->receptionnerTransfert($transfert, 8);

        $this->assertNull($this->valorisation());
        $this->assertSame(0, MouvementStock::where('produit_variante_id', $this->varianteId)->whereNotNull('nature_valorisation')->count());
        $this->assertNull($mouvement->fresh()->valeur_totale);
        $this->assertSame(35, (int) VarianteStock::where('site_id', $this->depot->id)->value('qte_stock'));
        $this->assertSame(8, (int) VarianteStock::where('site_id', $this->agence->id)->value('qte_stock'));
    }

    public function test_une_reception_d_achat_sur_un_stock_existant_n_ouvre_pas_la_valorisation(): void
    {
        $this->stock($this->agence, 4);
        $commande = $this->commandeAchat(10, 500_000);

        $this->receptionner($commande, 10);

        $this->assertNull($this->valorisation());
        $this->assertSame(0, ValorisationOuverture::count());
        $mouvement = MouvementStock::where('source_type', ReceptionAchatLigne::class)->first();
        $this->assertSame(10, $mouvement->quantite);
        $this->assertNull($mouvement->nature_valorisation);
    }

    public function test_une_reception_d_achat_refusee_n_ouvre_pas_la_valorisation(): void
    {
        $commande = $this->commandeAchat(10, 500_000);

        try {
            $this->receptionner($commande, 11);
            $this->fail('La réception au-delà du reliquat aurait dû être refusée.');
        } catch (ValidationException) {
        }

        $this->assertNull($this->valorisation());
    }

    // ── Réceptions d'achat et CUMP (STK-021) ─────────────────────────────────

    public function test_la_premiere_reception_ouvre_et_les_suivantes_recalculent_le_cump(): void
    {
        $this->receptionner($this->commandeAchat(10, 500_000), 10);

        $this->assertValorisation(10, 5_000_000, 500_000);
        $ouverture = ValorisationOuverture::firstOrFail();
        $this->assertSame(ValorisationOuverture::ORIGINE_RECEPTION_ACHAT, $ouverture->origine);
        $this->assertSame(0, $ouverture->quantite);

        // Deuxième achat, reçu dans une autre agence : le CUMP reste commun à l'organisation.
        $this->receptionner($this->commandeAchat(10, 600_000, $this->agence), 10);
        $this->assertValorisation(20, 11_000_000, 550_000);

        $entree = MouvementStock::where('site_id', $this->agence->id)->where('type', 'entree')->firstOrFail();
        $this->assertSame(NatureValorisation::ACHAT, $entree->nature_valorisation);
        $this->assertEqualsWithDelta(600_000, (float) $entree->valeur_unitaire, 0.001);
        $this->assertEqualsWithDelta(6_000_000, (float) $entree->valeur_totale, 0.001);

        // Sortie au CUMP du moment (exemple de l'ADR : 2 × 550 000).
        $sortie = $this->sortie($this->depot, 2);
        $this->assertEqualsWithDelta(1_100_000, (float) $sortie->valeur_totale, 0.001);
        $this->assertSame(-2, $sortie->valorisation_quantite);
        $this->assertValorisation(18, 9_900_000, 550_000);

        $this->assertRapprochementSansEcart();
    }

    public function test_la_derniere_sortie_emporte_toute_la_valeur_sans_reliquat_d_arrondi(): void
    {
        $this->receptionner($this->commandeAchat(3, 100), 3);
        $this->receptionner($this->commandeAchat(3, 101), 3); // CUMP 100,5
        $this->sortie($this->depot, 6);

        $this->assertValorisation(0, 0, 100.5);
        $this->assertRapprochementSansEcart();
    }

    public function test_apres_un_stock_negatif_le_cump_repart_du_cout_recu(): void
    {
        $this->receptionner($this->commandeAchat(2, 500), 2);
        DB::transaction(fn () => MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->depot->id,
            orgId: $this->org->id,
            type: 'sortie',
            quantite: 5,
            allowNegative: true,
        ));
        $this->assertValorisation(-3, -1_500, 500);

        $this->receptionner($this->commandeAchat(10, 800), 10);

        $this->assertValorisation(7, 5_600, 800);
        $this->assertRapprochementSansEcart();
    }

    // ── Ouverture déclarée (précision C) ─────────────────────────────────────

    public function test_l_ouverture_valorise_les_sites_et_le_transit_sans_toucher_au_stock(): void
    {
        $this->stock($this->depot, 30);
        $this->stock($this->agence, 5);
        $this->transfert(10); // 10 en transit, dépôt à 20
        $mouvementsAvant = MouvementStock::count();

        $this->ouvrir(400_000, 35);

        $this->assertValorisation(35, 14_000_000, 400_000);
        $this->assertSame($mouvementsAvant, MouvementStock::count(), 'Une ouverture ne crée aucun mouvement.');
        $this->assertSame(20, (int) VarianteStock::where('site_id', $this->depot->id)->value('qte_stock'));
        $this->assertSame(5, (int) VarianteStock::where('site_id', $this->agence->id)->value('qte_stock'));

        $ouverture = ValorisationOuverture::firstOrFail();
        $this->assertSame(ValorisationOuverture::ORIGINE_DECLAREE, $ouverture->origine);
        $this->assertSame(25, $ouverture->quantite_sites);
        $this->assertSame(10, $ouverture->quantite_transit);
        $this->assertSame('Facture FRS-001', $ouverture->justificatif);
        $this->assertSame($this->admin->id, $ouverture->created_by);
        $this->assertCount(2, $ouverture->detail_sites);

        $this->assertRapprochementSansEcart();
    }

    public function test_l_ouverture_est_refusee_si_les_quantites_ont_change_ou_si_deja_ouverte(): void
    {
        $this->stock($this->depot, 30);

        try {
            $this->ouvrir(400_000, 29);
            $this->fail('Une quantité différente de celle constatée aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantite_attendue', $e->errors());
        }
        $this->assertNull($this->valorisation());

        $this->ouvrir(400_000, 30);

        $this->expectException(ValidationException::class);
        $this->ouvrir(500_000, 30);
    }

    public function test_l_ouverture_d_un_stock_negatif_est_refusee(): void
    {
        $this->stock($this->depot, 0);
        $this->sortieNegative(3);

        $this->expectException(ValidationException::class);
        $this->ouvrir(400_000, -3);
    }

    private function sortieNegative(int $qte): void
    {
        DB::transaction(fn () => MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->depot->id,
            orgId: $this->org->id,
            type: 'sortie',
            quantite: $qte,
            allowNegative: true,
        ));
    }

    // ── Transferts logistiques (précision B) ─────────────────────────────────

    public function test_le_depart_garde_la_valeur_en_transit_et_la_reception_conforme_n_en_cree_pas(): void
    {
        $this->stock($this->depot, 100);
        $this->ouvrir(1_000, 100);

        $transfert = $this->transfert(30);
        $depart = MouvementStock::where('type', 'sortie')->where('site_id', $this->depot->id)->firstOrFail();
        $this->assertSame(NatureValorisation::TRANSFERT, $depart->nature_valorisation);
        $this->assertSame(0, $depart->valorisation_quantite);
        $this->assertEqualsWithDelta(30_000, (float) $depart->valeur_totale, 0.001);
        $this->assertValorisation(100, 100_000, 1_000);
        $this->assertSame(30, ValorisationStockService::quantiteEnTransit($this->varianteId, $this->org->id));
        $this->assertRapprochementSansEcart();

        $this->receptionnerTransfert($transfert, 30);

        $this->assertValorisation(100, 100_000, 1_000);
        $this->assertSame(0, ValorisationStockService::quantiteEnTransit($this->varianteId, $this->org->id));
        $this->assertRapprochementSansEcart();
    }

    public function test_l_ecart_de_reception_est_une_perte_comptee_une_seule_fois_et_l_invalidation_l_annule(): void
    {
        $this->stock($this->depot, 100);
        $this->ouvrir(1_000, 100);
        $transfert = $this->transfert(30);

        $this->receptionnerTransfert($transfert, 27);
        $this->assertValorisation(97, 97_000, 1_000);
        $entree = MouvementStock::where('type', 'entree')->where('site_id', $this->agence->id)->firstOrFail();
        $this->assertSame(-3, $entree->valorisation_quantite);
        $this->assertEqualsWithDelta(-3_000, (float) $entree->valorisation_valeur, 0.001);
        $this->assertRapprochementSansEcart();

        // Invalidation : la ligne revient en transit, la perte est reprise.
        $this->invaliderReception($transfert);
        $this->assertValorisation(100, 100_000, 1_000);
        $this->assertSame(30, ValorisationStockService::quantiteEnTransit($this->varianteId, $this->org->id));
        $this->assertRapprochementSansEcart();

        // Nouvelle réception : la perte est constatée une seule fois.
        $this->receptionnerTransfert($transfert, 29);
        $this->assertValorisation(99, 99_000, 1_000);
        $this->assertSame(29, (int) VarianteStock::where('site_id', $this->agence->id)->value('qte_stock'));
        $this->assertRapprochementSansEcart();
    }

    public function test_une_reception_a_zero_constate_toute_la_ligne_en_perte(): void
    {
        $this->stock($this->depot, 100);
        $this->ouvrir(1_000, 100);
        $transfert = $this->transfert(30);

        $this->receptionnerTransfert($transfert, 0);

        $this->assertValorisation(70, 70_000, 1_000);
        $constat = MouvementStock::where('type', 'entree')->where('site_id', $this->agence->id)->firstOrFail();
        $this->assertSame(0, $constat->quantite);
        $this->assertSame(-30, $constat->valorisation_quantite);
        $this->assertRapprochementSansEcart();

        $this->invaliderReception($transfert);
        $this->assertValorisation(100, 100_000, 1_000);
        $this->assertRapprochementSansEcart();
    }

    public function test_les_retours_de_transfert_avant_et_apres_reception(): void
    {
        $this->stock($this->depot, 100);
        $this->ouvrir(1_000, 100);
        $transfert = $this->transfert(30);

        // Pendant la livraison : du transit vers le site source, sans effet.
        TransfertRetourService::enregistrer($transfert, [['id' => $transfert->lignes()->first()->id, 'quantite' => 5]], MotifRetourTransfert::cases()[0], 'Retour test');
        $this->assertValorisation(100, 100_000, 1_000);
        $this->assertSame(25, ValorisationStockService::quantiteEnTransit($this->varianteId, $this->org->id));
        $this->assertRapprochementSansEcart();

        // Réception de 20 sur 25 : 5 constatés en perte.
        $this->receptionnerTransfert($transfert, 20);
        $this->assertValorisation(95, 95_000, 1_000);

        // Après la réception : 2 reviennent, à la valeur du départ.
        $this->retourApresReception($transfert, 2);
        $this->assertValorisation(97, 97_000, 1_000);
        $this->assertRapprochementSansEcart();

        // Invalidation : la ligne revient en transit pour 30 − 7 = 23, sans double comptage.
        $this->invaliderReception($transfert);
        $this->assertSame(23, ValorisationStockService::quantiteEnTransit($this->varianteId, $this->org->id));
        $this->assertValorisation(100, 100_000, 1_000);
        $this->assertRapprochementSansEcart();
    }

    // ── Retours et annulations (STK-022 b) ──────────────────────────────────

    public function test_un_retour_de_vente_reprend_la_valeur_de_la_sortie_d_origine(): void
    {
        $this->receptionner($this->commandeAchat(10, 1_000), 10);
        $ligneVente = (string) Str::ulid();
        $this->sortie($this->depot, 4, CommandeVenteLigne::class, $ligneVente); // 4 000
        $this->receptionner($this->commandeAchat(6, 2_000), 6); // 6 × 1 000 + 6 × 2 000 → CUMP 1 500

        DB::transaction(fn () => MouvementStockService::reintegrerRetour(
            varianteId: $this->varianteId,
            siteId: $this->depot->id,
            orgId: $this->org->id,
            quantite: 2,
            sourceType: 'retour-test',
            sourceId: (string) Str::ulid(),
            userId: $this->admin->id,
            valorisation: ContexteValorisation::retour(CommandeVenteLigne::class, $ligneVente, $this->depot->id),
        ));

        $retour = MouvementStock::where('source_type', 'retour-test')->firstOrFail();
        $this->assertSame(NatureValorisation::RETOUR, $retour->nature_valorisation);
        $this->assertEqualsWithDelta(1_000, (float) $retour->valeur_unitaire, 0.001);
        $this->assertValorisation(14, 20_000, 1_428.5714);
        $this->assertRapprochementSansEcart();
    }

    public function test_l_annulation_d_une_sortie_inverse_exactement_sa_valeur(): void
    {
        $this->receptionner($this->commandeAchat(10, 1_000), 10);
        $ligneVente = (string) Str::ulid();
        DB::transaction(fn () => MouvementStockService::sortirStock(
            $this->varianteId, $this->depot->id, $this->org->id, 4, CommandeVenteLigne::class, $ligneVente, $this->admin->id,
        ));
        $this->receptionner($this->commandeAchat(10, 2_000), 10);

        DB::transaction(fn () => MouvementStockService::annulerSortieStock(CommandeVenteLigne::class, $ligneVente, $this->depot->id));

        $contre = MouvementStock::where('type', 'entree')->where('source_type', CommandeVenteLigne::class)->firstOrFail();
        $this->assertSame(NatureValorisation::ANNULATION, $contre->nature_valorisation);
        $this->assertEqualsWithDelta(4_000, (float) $contre->valorisation_valeur, 0.001);
        $this->assertValorisation(20, 30_000, 1_500);
        $this->assertRapprochementSansEcart();
    }

    // ── Rapprochement (STK-027) ──────────────────────────────────────────────

    public function test_le_rapprochement_liste_un_ecart_sans_le_corriger(): void
    {
        $this->receptionner($this->commandeAchat(10, 1_000), 10);
        VarianteStock::where('site_id', $this->depot->id)->update(['qte_stock' => 12]);

        $this->artisan('stock:rapprocher-valorisation', ['--organization' => $this->org->id])
            ->assertExitCode(1);

        $this->assertValorisation(10, 10_000, 1_000);
        $this->assertSame(12, (int) VarianteStock::where('site_id', $this->depot->id)->value('qte_stock'));
    }

    public function test_le_rapprochement_sans_ecart_reussit(): void
    {
        $this->receptionner($this->commandeAchat(10, 1_000), 10);

        $this->artisan('stock:rapprocher-valorisation')->assertExitCode(0);
    }
}
