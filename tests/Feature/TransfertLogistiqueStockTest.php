<?php

namespace Tests\Feature;

use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Services\MouvementStockService;
use App\Services\TransfertLogistiqueService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Un transfert inter-agences doit décrémenter le site source et incrémenter le
 * site destination — sans jamais toucher une troisième agence. Avant cette
 * refonte, TransfertLogistiqueService::avancerStatut() ne créait qu'une trace
 * MouvementStock (audit) sans jamais mettre à jour VarianteStock : le stock des
 * deux agences ne bougeait pas du tout lors d'un transfert.
 */
class TransfertLogistiqueStockTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $siteSource;

    private Site $siteDestination;

    private Site $siteTiers;

    private User $admin;

    private Produit $produit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->siteSource = $this->makeSite('Site Source');
        $this->siteDestination = $this->makeSite('Site Destination');
        $this->siteTiers = $this->makeSite('Site Tiers');

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->actingAs($this->admin);

        $this->produit = $this->makeProduitAvecVariante($this->org, ['nom' => 'Eau 19L']);
    }

    private function makeSite(string $nom): Site
    {
        return Site::create([
            'organization_id' => $this->org->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    private function seedStock(Site $site, int $qte): VarianteStock
    {
        return VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->produit->variantePrincipale()->first()->id,
            'site_id' => $site->id,
            'qte_stock' => $qte,
        ]);
    }

    private function makeTransfertEnChargement(int $qteChargee): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->siteSource->id,
            'site_destination_id' => $this->siteDestination->id,
            'statut' => StatutTransfert::CHARGEMENT,
            'created_by' => $this->admin->id,
        ]);

        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->produit->variantePrincipale()->first()->id,
            'quantite_demandee' => $qteChargee,
            'quantite_chargee' => $qteChargee,
        ]);

        return $transfert;
    }

    public function test_avancer_en_transit_decremente_uniquement_le_site_source(): void
    {
        $this->seedStock($this->siteSource, 100);
        $this->seedStock($this->siteDestination, 20);
        $this->seedStock($this->siteTiers, 40);

        $transfert = $this->makeTransfertEnChargement(30);

        TransfertLogistiqueService::avancerStatut($transfert);

        $this->assertEquals(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $variante = $this->produit->variantePrincipale()->first();
        $this->assertEquals(70, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteSource->id)->value('qte_stock'));
        $this->assertEquals(20, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteDestination->id)->value('qte_stock'));
        $this->assertEquals(40, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteTiers->id)->value('qte_stock'));
    }

    public function test_reception_incremente_uniquement_le_site_destination(): void
    {
        $this->seedStock($this->siteSource, 100);
        $this->seedStock($this->siteDestination, 20);
        $this->seedStock($this->siteTiers, 40);

        $transfert = $this->makeTransfertEnChargement(30);
        TransfertLogistiqueService::avancerStatut($transfert); // CHARGEMENT → TRANSIT

        $transfert->fresh()->lignes()->first()->update([
            'quantite_recue' => 30,
            'ecart_type' => TypeEcartLogistique::CONFORME->value,
        ]);

        TransfertLogistiqueService::avancerStatut($transfert->fresh()); // TRANSIT → RECEPTION

        $variante = $this->produit->variantePrincipale()->first();
        $this->assertEquals(70, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteSource->id)->value('qte_stock'));
        $this->assertEquals(50, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteDestination->id)->value('qte_stock'));
        $this->assertEquals(40, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteTiers->id)->value('qte_stock'));

        // Le global reste conservé : 100 + 20 + 40 = 160, inchangé par le transfert.
        $this->assertEquals(160, $this->produit->fresh()->qte_stock);
    }

    public function test_transfert_sur_site_jamais_touche_ne_recupere_pas_le_stock_legacy(): void
    {
        // Legacy : le produit a un total historique de 500, jamais ventilé par site.
        $this->produit->update(['qte_stock' => 500]);

        $transfert = $this->makeTransfertEnChargement(10);

        // Le site source n'a aucune ligne variante_stocks (0 disponible) : le transfert est
        // refusé — jamais un repli implicite sur les 500 du legacy, jamais un clamp silencieux
        // à 0 (cf. correctif du 23/08/2026, remplace l'ancien comportement clampé).
        try {
            TransfertLogistiqueService::avancerStatut($transfert);
            $this->fail('Le transfert aurait dû être refusé pour stock insuffisant.');
        } catch (ValidationException $e) {
            // attendu
        }

        $variante = $this->produit->variantePrincipale()->first();
        $this->assertDatabaseMissing('variante_stocks', [
            'produit_variante_id' => $variante->id,
            'site_id' => $this->siteSource->id,
        ]);
        $this->assertEquals(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
    }

    public function test_invalider_une_reception_annule_lentree_stock_destination(): void
    {
        $this->seedStock($this->siteSource, 100);
        $this->seedStock($this->siteDestination, 20);

        $transfert = $this->makeTransfertEnChargement(30);
        TransfertLogistiqueService::avancerStatut($transfert); // → TRANSIT

        $transfert->fresh()->lignes()->first()->update([
            'quantite_recue' => 30,
            'ecart_type' => TypeEcartLogistique::CONFORME->value,
        ]);
        TransfertLogistiqueService::avancerStatut($transfert->fresh()); // → RECEPTION

        $variante = $this->produit->variantePrincipale()->first();
        $this->assertEquals(50, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteDestination->id)->value('qte_stock'));
        $this->assertEquals(1, MouvementStock::where('type', 'entree')->where('site_id', $this->siteDestination->id)->count());

        MouvementStockService::supprimerEntreeDestination($transfert->fresh());

        // L'entrée de 30 est réversée : destination revient à son état d'avant réception.
        $this->assertEquals(20, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteDestination->id)->value('qte_stock'));
        // Depuis le correctif du 25/08/2026 (contre-mouvement, jamais de suppression) : le
        // mouvement d'entrée original reste en base, marqué annulé, ET un contre-mouvement de
        // sortie trace l'annulation — jamais un delete() qui effacerait la preuve.
        $entree = MouvementStock::where('type', 'entree')->where('site_id', $this->siteDestination->id)->first();
        $this->assertNotNull($entree);
        $this->assertTrue($entree->isAnnule());
        $this->assertDatabaseHas('mouvements_stock', [
            'site_id' => $this->siteDestination->id,
            'type' => 'sortie',
            'quantite' => 30,
            'annule_par_id' => null,
        ]);
        // Le site source, lui, n'est jamais touché par une invalidation de réception.
        $this->assertEquals(70, VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $this->siteSource->id)->value('qte_stock'));
    }

    public function test_une_reception_ressaisie_apres_invalidation_entre_en_stock(): void
    {
        $this->seedStock($this->siteSource, 2000);
        $this->seedStock($this->siteDestination, 0);
        $variante = $this->produit->variantePrincipale()->first();

        $transfert = $this->makeTransfertEnChargement(1700);
        TransfertLogistiqueService::avancerStatut($transfert);
        $this->receptionner($transfert, 1700);

        MouvementStockService::supprimerEntreeDestination($transfert->fresh());
        $transfert->fresh()->update(['statut' => StatutTransfert::TRANSIT->value, 'date_arrivee_reelle' => null]);
        $this->assertEquals(0, $this->stockDe($this->siteDestination));

        $this->receptionner($transfert, 1719);

        // TRF-141126-009 : la nouvelle réception était ignorée, Lambanyi n'avait jamais reçu les 1 719.
        $this->assertEquals(1719, $this->stockDe($this->siteDestination));
        $actives = MouvementStock::where('produit_variante_id', $variante->id)
            ->where('site_id', $this->siteDestination->id)
            ->where('type', 'entree')
            ->whereNull('annule_par_id')
            ->get();
        $this->assertCount(1, $actives);
        $this->assertEquals(1719, $actives->first()->quantite);
        $this->assertEquals(1, $actives->first()->occurrence);
        $this->assertEquals(300, $this->stockDe($this->siteSource));
    }

    public function test_deux_invalidations_successives_puis_reception(): void
    {
        $this->seedStock($this->siteSource, 100);
        $this->seedStock($this->siteDestination, 10);

        $transfert = $this->makeTransfertEnChargement(30);
        TransfertLogistiqueService::avancerStatut($transfert);

        foreach ([30, 28] as $recue) {
            $this->receptionner($transfert, $recue);
            MouvementStockService::supprimerEntreeDestination($transfert->fresh());
            $transfert->fresh()->update(['statut' => StatutTransfert::TRANSIT->value, 'date_arrivee_reelle' => null]);
            $this->assertEquals(10, $this->stockDe($this->siteDestination));
        }

        $this->receptionner($transfert, 29);

        $this->assertEquals(39, $this->stockDe($this->siteDestination));

        // Tout l'historique reste au journal : trois entrées (deux annulées, une active) et un
        // contre-mouvement par invalidation, chacun à son rang.
        $entrees = MouvementStock::where('site_id', $this->siteDestination->id)->where('type', 'entree')->orderBy('occurrence')->get();
        $this->assertSame([0, 1, 2], $entrees->pluck('occurrence')->all());
        $this->assertSame([30, 28, 29], $entrees->pluck('quantite')->all());
        $this->assertNotNull($entrees[0]->annule_par_id);
        $this->assertNotNull($entrees[1]->annule_par_id);
        $this->assertNull($entrees[2]->annule_par_id);

        $contreMouvements = MouvementStock::where('site_id', $this->siteDestination->id)->where('type', 'sortie')->orderBy('occurrence')->get();
        $this->assertSame([0, 1], $contreMouvements->pluck('occurrence')->all());
        $this->assertSame([$entrees[0]->annule_par_id, $entrees[1]->annule_par_id], $contreMouvements->pluck('id')->all());
        $this->assertTrue($contreMouvements->every(fn (MouvementStock $m) => $m->annule_par_id === null));

        // Le site source n'a qu'une sortie, celle du départ.
        $this->assertEquals(1, MouvementStock::where('site_id', $this->siteSource->id)->count());
        $this->assertEquals(70, $this->stockDe($this->siteSource));
    }

    /**
     * Une partie de la marchandise reçue est vendue avant l'invalidation : annuler l'entrée rend
     * le stock négatif jusqu'à la nouvelle réception. Ramené à 0 (avant le 30/11/2026), le stock
     * comptait les 20 unités manquantes une seconde fois à la nouvelle réception.
     */
    public function test_invalider_apres_vente_puis_receptionner_ne_cree_pas_de_stock_fictif(): void
    {
        $this->seedStock($this->siteSource, 100);
        $this->seedStock($this->siteDestination, 5);

        $transfert = $this->makeTransfertEnChargement(30);
        TransfertLogistiqueService::avancerStatut($transfert);
        $this->receptionner($transfert, 30);

        MouvementStockService::appliquer(
            varianteId: $this->produit->variantePrincipale()->first()->id,
            siteId: $this->siteDestination->id,
            orgId: $this->org->id,
            type: 'sortie',
            quantite: 25,
            userId: $this->admin->id,
        );
        $this->assertEquals(10, $this->stockDe($this->siteDestination));

        MouvementStockService::supprimerEntreeDestination($transfert->fresh());
        $transfert->fresh()->update(['statut' => StatutTransfert::TRANSIT->value, 'date_arrivee_reelle' => null]);
        $this->assertEquals(-20, $this->stockDe($this->siteDestination));

        $this->receptionner($transfert, 28);

        // 5 au départ + 28 reçus − 25 vendus.
        $this->assertEquals(8, $this->stockDe($this->siteDestination));
        $this->assertEquals(78, $this->produit->fresh()->qte_stock);
    }

    public function test_lindex_refuse_deux_mouvements_au_meme_rang(): void
    {
        $this->seedStock($this->siteSource, 100);
        $this->seedStock($this->siteDestination, 0);

        $transfert = $this->makeTransfertEnChargement(30);
        TransfertLogistiqueService::avancerStatut($transfert);
        $this->receptionner($transfert, 30);
        $entree = MouvementStock::where('site_id', $this->siteDestination->id)->where('type', 'entree')->firstOrFail();

        // Deux réceptions concurrentes calculeraient le même rang : la seconde écriture est refusée,
        // et la transaction de réception qui la porte est annulée en entier.
        $this->expectException(UniqueConstraintViolationException::class);
        MouvementStock::create($entree->only([
            'organization_id', 'site_id', 'produit_variante_id', 'type', 'quantite', 'date',
            'source_type', 'source_id', 'occurrence', 'created_by',
        ]));
    }

    public function test_une_reception_rejouee_sans_invalidation_nentre_quune_fois(): void
    {
        $this->seedStock($this->siteSource, 100);
        $this->seedStock($this->siteDestination, 0);

        $transfert = $this->makeTransfertEnChargement(30);
        TransfertLogistiqueService::avancerStatut($transfert);
        $this->receptionner($transfert, 30);

        MouvementStockService::enregistrerEntreeDestination($transfert->fresh());

        $this->assertEquals(30, $this->stockDe($this->siteDestination));
        $this->assertEquals(1, MouvementStock::where('site_id', $this->siteDestination->id)->where('type', 'entree')->count());
    }

    private function receptionner(TransfertLogistique $transfert, int $recue): void
    {
        $ligne = $transfert->fresh()->lignes()->first();
        $ligne->update([
            'quantite_recue' => $recue,
            'ecart_type' => match ($recue <=> $ligne->quantite_chargee) {
                0 => TypeEcartLogistique::CONFORME->value,
                1 => TypeEcartLogistique::SURPLUS->value,
                -1 => TypeEcartLogistique::MANQUANT->value,
            },
            'ecart_motif' => $recue === $ligne->quantite_chargee ? null : 'Écart de réception',
        ]);
        TransfertLogistiqueService::avancerStatut($transfert->fresh());
    }

    private function stockDe(Site $site): int
    {
        $variante = $this->produit->variantePrincipale()->first();

        return (int) VarianteStock::where('produit_variante_id', $variante->id)->where('site_id', $site->id)->value('qte_stock');
    }
}
