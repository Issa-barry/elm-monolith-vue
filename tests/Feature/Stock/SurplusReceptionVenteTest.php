<?php

namespace Tests\Feature\Stock;

use App\Enums\MotifRetourCommande;
use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Models\CommandeVente;
use App\Models\CommandeVenteActivite;
use App\Models\CommandeVenteLigne;
use App\Models\CommandeVenteRetour;
use App\Models\CompteComptable;
use App\Models\CompteTresorerie;
use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\FactureVente;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\CommandeVenteService;
use App\Services\Vehicules\BlocageSurplusVehiculeService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Surplus de la réception d'une vente accepté ou refusé par le client (ADR 0081, révision du
 * 20/12/2026, D9) : un refus n'est ni livré, ni facturé, ni sorti du stock ; son retour est décidé
 * à la réception et son arrivée se confirme sur la fiche. La vente s'encaisse normalement ; c'est le
 * véhicule qui est bloqué d'ici là (BlocageSurplusVehiculeTest). Sans traitement (ancienne application), le surplus reste accepté comme avant.
 */
class SurplusReceptionVenteTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private Site $site;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser([
            'ventes.read', 'ventes.valider_chargement', 'ventes.valider_reception',
            'ventes.enregistrer_retour', 'factures.encaisser',
        ]);

        $this->site = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Agence',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $this->user->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack'], ['prix_vente' => 2000, 'prix_usine' => 1500])
            ->variantePrincipale()->first()->id;
        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->varianteId,
            'site_id' => $this->site->id,
            'qte_stock' => 1000,
        ]);

        $this->actingAs($this->user);
    }

    public function test_un_surplus_refuse_n_est_ni_livre_ni_facture_ni_sorti_du_stock(): void
    {
        $commande = $this->enLivraison(500);

        $this->receptionner($commande, 600, 'erreur_chargement', 'refuser')->assertSessionHasNoErrors();

        $ligne = $this->ligne($commande);
        $this->assertSame(StatutCommandeVente::LIVREE, $commande->fresh()->statut);
        $this->assertSame(500, $ligne->quantite_livree);
        $this->assertEquals(1000000, $commande->fresh()->total_commande);
        // 1000 − 500 au chargement ; rien pour le surplus refusé.
        $this->assertSame(500, $this->stock());
        $this->assertSame(1, MouvementStock::where('source_type', CommandeVenteLigne::class)->where('source_id', $ligne->id)->count());

        $saisie = EcartSaisie::where('etape', EtapeEcart::RECEPTION_VENTE->value)->sole();
        $this->assertSame([500, 500, 0, 100], [$saisie->quantite_reference, $saisie->quantite_saisie, $saisie->ecart, $saisie->quantite_excedent]);

        $part = EcartRepartition::sole();
        $this->assertSame(
            [MotifEcart::ERREUR_CHARGEMENT, 100, TraitementEcart::A_REGULARISER, true, TraitementSurplus::REFUSER, EcartRepartition::REGULARISATION_RETOUR_EN_COURS],
            [$part->motif, $part->quantite, $part->traitement, $part->est_excedent, $part->traitement_propose, $part->regularisation_statut],
        );
        $decision = EcartRegularisation::sole();
        $this->assertSame([DecisionRegularisation::RETOUR_SURPLUS, 100, $this->user->id, null], [$decision->decision, $decision->quantite, $decision->auteur_id, $decision->arrivee_confirmee_at]);
    }

    public function test_un_surplus_accepte_est_facture_et_sort_du_stock_comme_avant(): void
    {
        $commande = $this->enLivraison(500);

        $this->receptionner($commande, 600, 'erreur_comptage', 'accepter')->assertSessionHasNoErrors();

        $this->assertSame(600, $this->ligne($commande)->quantite_livree);
        $this->assertEquals(1200000, $commande->fresh()->total_commande);
        $this->assertSame(400, $this->stock());
        $part = EcartRepartition::sole();
        $this->assertSame([MotifEcart::ERREUR_COMPTAGE, 100, TraitementEcart::DOCUMENTE, false], [$part->motif, $part->quantite, $part->traitement, $part->est_excedent]);
        $this->assertSame(0, EcartRegularisation::count());
        $this->assertNull(BlocageSurplusVehiculeService::message($this->org->id, $commande->vehicule_id));
    }

    public function test_sans_traitement_une_ancienne_application_garde_le_surplus_accepte(): void
    {
        $commande = $this->enLivraison(500);

        $this->receptionner($commande, 600, 'erreur_chargement', null)->assertSessionHasNoErrors();

        $this->assertSame(600, $this->ligne($commande)->quantite_livree);
        $this->assertSame(400, $this->stock());
        $this->assertSame(0, EcartRegularisation::count());
    }

    public function test_un_surplus_refuse_exige_son_motif_et_un_traitement_de_la_vente(): void
    {
        $commande = $this->enLivraison(500);

        $this->receptionner($commande, 600, null, 'refuser')
            ->assertSessionHasErrors(['statut' => '« Pack » : indiquez le motif du surplus (+100).']);
        $this->receptionner($commande, 600, 'erreur_chargement', 'conserver')
            ->assertSessionHasErrors(['statut' => '« Pack » : choisissez le traitement du surplus (+100) : accepté ou refusé par le client.']);

        $this->assertSame(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->fresh()->statut);
        $this->assertSame(0, EcartSaisie::where('etape', EtapeEcart::RECEPTION_VENTE->value)->count());
        $this->assertSame(500, $this->stock());
    }

    public function test_sans_surplus_le_traitement_envoye_est_sans_effet(): void
    {
        $commande = $this->enLivraison(500);

        $this->receptionner($commande, 500, null, 'refuser')->assertSessionHasNoErrors();

        $this->assertSame(500, $this->ligne($commande)->quantite_livree);
        $this->assertSame(0, EcartRepartition::count());
    }

    public function test_la_vente_s_encaisse_meme_si_le_surplus_refuse_n_est_pas_arrive(): void
    {
        $commande = $this->enLivraison(500);
        $this->receptionner($commande, 600, 'erreur_chargement', 'refuser')->assertSessionHasNoErrors();
        $facture = $commande->fresh()->facture;

        $this->get(route('ventes.show', $commande))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('commande.can_encaisser', true)
            ->has('surplus_refuses', 1)
            ->where('surplus_refuses.0.peut_confirmer_arrivee', true)
            ->where('traitements_surplus', [
                ['value' => 'accepter', 'label' => 'Accepté par le client'],
                ['value' => 'refuser', 'label' => 'Refusé par le client'],
            ]));

        $this->post(route('encaissements.store', $facture), $this->paiementCheque($facture, 1000))->assertSessionHasNoErrors();
        $this->assertSame(1, $facture->encaissements()->count());

        // L'encaissement ne régularise rien : l'arrivée reste à confirmer, et se confirme encore.
        $this->assertSame(EcartRepartition::REGULARISATION_RETOUR_EN_COURS, EcartRepartition::sole()->regularisation_statut);
        $this->confirmerArrivee($commande, EcartRegularisation::sole())->assertSessionHasNoErrors();
        $this->assertSame(EcartRepartition::REGULARISATION_REGULARISEE, EcartRepartition::sole()->regularisation_statut);
    }

    public function test_l_arrivee_se_confirme_une_fois_sans_mouvement_de_stock(): void
    {
        $commande = $this->enLivraison(500);
        $this->receptionner($commande, 600, 'erreur_chargement', 'refuser');
        $decision = EcartRegularisation::sole();
        $mouvements = MouvementStock::count();

        $this->confirmerArrivee($commande, $decision)->assertSessionHas('success');

        $this->assertNotNull($decision->fresh()->arrivee_confirmee_at);
        $this->assertSame($this->user->id, $decision->fresh()->arrivee_confirmee_par_id);
        $this->assertSame(EcartRepartition::REGULARISATION_REGULARISEE, EcartRepartition::sole()->regularisation_statut);
        $this->assertSame($mouvements, MouvementStock::count());
        $this->assertSame(500, $this->stock());
        $this->assertTrue(CommandeVenteActivite::where('commande_vente_id', $commande->id)->where('action', 'surplus_arrivee_confirmee')->exists());

        $this->confirmerArrivee($commande, $decision)
            ->assertSessionHasErrors(['regularisation' => 'L\'arrivée de ce surplus au site est déjà confirmée.']);
    }

    /**
     * Le surplus refusé n'a jamais quitté le stock du système : le réintégrer créerait de la
     * marchandise fictive. Ni la confirmation d'arrivée, ni le retour de livraison (réservé à la
     * marchandise réellement sortie, avant réception) ne peuvent donc l'ajouter au stock.
     */
    public function test_un_surplus_refuse_n_est_jamais_reintegre_au_stock(): void
    {
        $commande = $this->enLivraison(500);
        $this->receptionner($commande, 600, 'erreur_chargement', 'refuser');

        $retour = fn () => $this->post(route('ventes.retour.store', $commande), [
            'motif' => MotifRetourCommande::cases()[0]->value,
            'commentaire' => 'Surplus refusé',
            'lignes' => [['id' => $this->ligne($commande)->id, 'quantite' => 100]],
        ]);

        $retour();
        $this->confirmerArrivee($commande, EcartRegularisation::sole())->assertSessionHasNoErrors();
        $retour();

        $this->assertSame(0, CommandeVenteRetour::count());
        $this->assertSame(500, $this->stock());
        $this->assertSame(1, MouvementStock::count());
    }

    public function test_confirmer_l_arrivee_exige_la_permission_du_retour_de_livraison(): void
    {
        $commande = $this->enLivraison(500);
        $this->receptionner($commande, 600, 'erreur_chargement', 'refuser');
        $decision = EcartRegularisation::sole();

        $this->user->revokePermissionTo('ventes.enregistrer_retour');
        $this->confirmerArrivee($commande, $decision)->assertForbidden();

        $this->assertNull($decision->fresh()->arrivee_confirmee_at);
    }

    public function test_un_retour_d_une_autre_vente_ne_se_confirme_pas_par_cette_fiche(): void
    {
        $commande = $this->enLivraison(500);
        $this->receptionner($commande, 600, 'erreur_chargement', 'refuser');
        $decision = EcartRegularisation::sole();
        $autre = $this->enLivraison(10);

        $this->confirmerArrivee($autre, $decision)
            ->assertSessionHasErrors(['regularisation' => 'Ce surplus refusé n\'appartient pas à une réception active de cette vente.']);
        $this->assertNull($decision->fresh()->arrivee_confirmee_at);
    }

    public function test_une_autre_organisation_ne_confirme_pas_l_arrivee(): void
    {
        $commande = $this->enLivraison(500);
        $this->receptionner($commande, 600, 'erreur_chargement', 'refuser');
        $decision = EcartRegularisation::sole();

        $autreOrg = Organization::factory()->create();
        $etranger = User::factory()->create(['organization_id' => $autreOrg->id]);
        $etranger->givePermissionTo('ventes.enregistrer_retour');

        $this->actingAs($etranger)->post(route('ventes.surplus.arrivee.store', [$commande, $decision->id]))
            ->assertStatus(403);
        $this->assertNull($decision->fresh()->arrivee_confirmee_at);
    }

    private function enLivraison(int $quantite): CommandeVente
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'vehicule_id' => Vehicule::factory()->create(['organization_id' => $this->org->id, 'capacite_packs' => 1000])->id,
            'nature_operation' => NatureOperation::DISTRIBUTION_CLIENT,
            'statut' => StatutCommandeVente::CHARGEMENT_EN_COURS,
            'total_commande' => $quantite * 2000,
        ]);
        $ligne = $commande->lignes()->create([
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $quantite,
            'prix_usine_snapshot' => 1500,
            'prix_vente_snapshot' => 2000,
            'total_ligne' => $quantite * 2000,
        ]);
        // Facture créée à la confirmation (CommandeVenteService::creerFactureInitiale()).
        FactureVente::create([
            'organization_id' => $commande->organization_id,
            'site_id' => $commande->site_id,
            'vehicule_id' => $commande->vehicule_id,
            'commande_vente_id' => $commande->id,
            'reference' => $commande->reference,
            'montant_brut' => $commande->total_commande,
            'montant_net' => $commande->total_commande,
        ]);
        CommandeVenteService::validerChargement($commande->fresh(), [['id' => $ligne->id, 'quantite_chargee' => $quantite, 'ecarts' => []]]);

        return $commande->fresh();
    }

    private function ligne(CommandeVente $commande): CommandeVenteLigne
    {
        return $commande->lignes()->sole();
    }

    private function stock(): int
    {
        return (int) VarianteStock::where('site_id', $this->site->id)->value('qte_stock');
    }

    private function receptionner(CommandeVente $commande, int $recue, ?string $motif, ?string $traitement): TestResponse
    {
        $ecart = $recue - (int) $this->ligne($commande)->quantite_chargee;

        return $this->post(route('ventes.statut.avancer', $commande), ['lignes' => [array_filter([
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => $recue,
            'ecarts' => $ecart !== 0 && $motif !== null ? [['motif' => $motif, 'quantite' => $ecart]] : [],
            'traitement_surplus' => $traitement,
        ], fn ($v) => $v !== null)]]);
    }

    private function confirmerArrivee(CommandeVente $commande, EcartRegularisation $decision): TestResponse
    {
        return $this->post(route('ventes.surplus.arrivee.store', [$commande, $decision->id]));
    }

    /** @return array<string, mixed> */
    private function paiementCheque(FactureVente $facture, int $montant): array
    {
        $banque = CompteTresorerie::firstOrCreate(
            ['organization_id' => $facture->organization_id, 'site_id' => $facture->site_id, 'type' => 'banque'],
            [
                'compte_comptable_id' => CompteComptable::where('organization_id', $facture->organization_id)
                    ->where('numero', '521000')->firstOrFail()->id,
                'libelle' => 'Banque test',
                'actif' => true,
            ],
        );

        return ['montant' => $montant, 'mode_paiement' => 'cheque', 'compte_tresorerie_id' => $banque->id];
    }
}
