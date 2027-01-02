<?php

namespace Tests\Feature\Ventes;

use App\Enums\AuditEvent;
use App\Enums\StatutCommandeVente;
use App\Models\AuditLog;
use App\Models\Categorie;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\CommandeVenteRetour;
use App\Models\CommandeVenteRetourLigne;
use App\Models\CompteComptable;
use App\Models\CompteTresorerie;
use App\Models\DroitAjustementStock;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivreur;
use App\Models\FactureVente;
use App\Models\Livreur;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Site;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\CommandeVenteService;
use App\Services\Ventes\ReceptionRetourVenteService;
use App\Support\Ventes\MisesDeCoteRetours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Retour de livraison déclaré puis réceptionné à l'agence (ADR 0082) : la déclaration ajuste la
 * facture sans toucher au stock ; la réception répartit toute la quantité déclarée et seule la part
 * saine entre en stock. Route : POST /ventes/{id}/retours/{retour}/reception.
 */
class ReceptionRetourVenteTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private const PRIX_VENTE = 2000;

    private Site $site;

    private Categorie $categorie;

    private User $receptionnaire;

    private Livreur $chauffeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser([
            'ventes.read', 'ventes.create', 'ventes.update',
            'ventes.demarrer_chargement', 'ventes.valider_chargement',
            'ventes.enregistrer_retour', 'factures.encaisser',
        ]);

        $this->site = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Agence Test',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $this->user->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->receptionnaire = $this->makeUserWithPermissions($this->org, ['ventes.read', 'ventes.receptionner_retour']);
        $this->receptionnaire->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->categorie = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Eau', 'statut' => 'actif']);
    }

    // ── Déclaration ───────────────────────────────────────────────────────────

    public function test_la_declaration_ajuste_la_facture_sans_mouvement_et_attend_la_reception(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);

        $this->declarer($commande, [['id' => $ligne->id, 'quantite' => 3]])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Retour déclaré : la facture a été recalculée. La marchandise est à réceptionner à l\'agence.');

        $retour = $commande->retours()->sole();
        $this->assertSame(CommandeVenteRetour::RECEPTION_EN_ATTENTE, $retour->statut_reception);
        $this->assertSame($this->chauffeur->id, $retour->livreur_id);
        $this->assertNull($retour->receptionne_at);
        $this->assertEquals(7 * self::PRIX_VENTE, (float) $commande->fresh()->facture->montant_net);
        $this->assertSame(90, $this->stock($ligne));
        $this->assertSame(0, MouvementStock::where('source_type', CommandeVenteRetourLigne::class)->count());
    }

    // ── Réception ─────────────────────────────────────────────────────────────

    public function test_reception_toute_saine_entre_en_stock_a_la_valeur_de_la_sortie(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);

        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3]])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Retour réceptionné : 3 entré(s) en stock.');

        $this->assertSame(93, $this->stock($ligne));
        $sortie = MouvementStock::where('source_type', CommandeVenteLigne::class)->where('source_id', $ligne->id)->sole();
        $entree = MouvementStock::where('source_type', CommandeVenteRetourLigne::class)->sole();
        $this->assertSame('entree', $entree->type);
        $this->assertSame($this->ligneRetour($retour)->id, $entree->source_id);
        $this->assertSame($this->receptionnaire->id, $entree->created_by);
        $this->assertEquals((float) $sortie->valeur_unitaire, (float) $entree->valeur_unitaire);

        $retour->refresh();
        $this->assertSame(CommandeVenteRetour::RECEPTION_FAITE, $retour->statut_reception);
        $this->assertSame($this->receptionnaire->id, $retour->receptionne_par_id);
        $this->assertNotNull($retour->receptionne_at);
        $this->assertFalse($retour->derogation_meme_auteur);
        $this->assertNull($retour->suivi_commercial);

        $activite = $commande->activites()->where('action', 'retour_receptionne')->sole();
        $this->assertSame($this->receptionnaire->id, $activite->user_id);
        $this->assertSame(3, $activite->details['quantite_entree_stock']);
        $this->assertSame(1, AuditLog::where('event_code', AuditEvent::RETOUR_RECEPTIONNE->value)->count());
    }

    public function test_reception_partielle_seule_la_part_saine_entre_en_stock(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 4);

        $this->receptionner($commande, $retour, [[
            'id' => $this->ligneRetour($retour)->id,
            'quantite_recue_saine' => 1,
            'quantite_cassee' => 2,
            'quantite_perdue' => 1,
        ]])->assertSessionHasNoErrors();

        $this->assertSame(91, $this->stock($ligne));
        $ligneRetour = $this->ligneRetour($retour);
        $this->assertSame([1, 2, 1, 0, 0, 0], [
            $ligneRetour->quantite_recue_saine, $ligneRetour->quantite_cassee, $ligneRetour->quantite_perdue,
            $ligneRetour->quantite_restee_client, $ligneRetour->quantite_refus_annule, $ligneRetour->quantite_autre,
        ]);
        // Jamais de hausse de la facture à la réception (RETREC-008).
        $this->assertEquals(6 * self::PRIX_VENTE, (float) $commande->fresh()->facture->montant_net);
        $this->assertNull($retour->fresh()->suivi_commercial);
    }

    public function test_reception_sans_quantite_saine_ne_cree_aucun_mouvement(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 2);

        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_cassee' => 2]])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Retour réceptionné : aucune quantité saine, rien n\'entre en stock.');

        $this->assertSame(90, $this->stock($ligne));
        $this->assertSame(0, MouvementStock::where('source_type', CommandeVenteRetourLigne::class)->count());
        $this->assertSame(CommandeVenteRetour::RECEPTION_FAITE, $retour->fresh()->statut_reception);
    }

    public function test_une_quantite_restee_chez_le_client_ou_un_refus_annule_ouvre_le_suivi_commercial(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);

        $this->receptionner($commande, $retour, [[
            'id' => $this->ligneRetour($retour)->id,
            'quantite_recue_saine' => 1,
            'quantite_restee_client' => 1,
            'quantite_refus_annule' => 1,
        ]])->assertSessionHasNoErrors();

        $this->assertSame(91, $this->stock($ligne));
        $this->assertSame(CommandeVenteRetour::SUIVI_A_SUIVRE, $retour->fresh()->suivi_commercial);
        // Facture inchangée : le rétablissement d'une quantité refusée relève d'une autre décision.
        $this->assertEquals(7 * self::PRIX_VENTE, (float) $commande->fresh()->facture->montant_net);
    }

    public function test_autre_exige_une_justification(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 2);
        $id = $this->ligneRetour($retour)->id;

        $this->receptionner($commande, $retour, [['id' => $id, 'quantite_recue_saine' => 1, 'quantite_autre' => 1]])
            ->assertSessionHasErrors('lignes');
        $this->assertTrue($retour->fresh()->estEnAttenteReception());

        $this->receptionner($commande, $retour, [['id' => $id, 'quantite_recue_saine' => 1, 'quantite_autre' => 1, 'justification_autre' => 'Pack ouvert']])
            ->assertSessionHasNoErrors();
        $this->assertSame('Pack ouvert', $this->ligneRetour($retour)->justification_autre);
    }

    public function test_la_repartition_doit_egaler_exactement_la_quantite_declaree(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);
        $id = $this->ligneRetour($retour)->id;

        // Moins que déclaré, puis plus que déclaré (RETREC-007) : refusés, rien ne bouge.
        $this->receptionner($commande, $retour, [['id' => $id, 'quantite_recue_saine' => 2]])->assertSessionHasErrors('lignes');
        $this->receptionner($commande, $retour, [['id' => $id, 'quantite_recue_saine' => 4]])->assertSessionHasErrors('lignes');
        $this->receptionner($commande, $retour, [])->assertSessionHasErrors('lignes');
        $this->receptionner($commande, $retour, [['id' => $id, 'quantite_recue_saine' => -1, 'quantite_cassee' => 4]])->assertSessionHasErrors();

        $this->assertSame(90, $this->stock($ligne));
        $this->assertTrue($retour->fresh()->estEnAttenteReception());
    }

    public function test_un_retour_ne_se_receptionne_qu_une_fois(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);
        $lignes = [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3]];

        $this->receptionner($commande, $retour, $lignes)->assertSessionHasNoErrors();
        $this->receptionner($commande, $retour, $lignes)->assertSessionHasErrors(['reception' => 'Ce retour a déjà été réceptionné.']);

        $this->assertSame(93, $this->stock($ligne));
        $this->assertSame(1, MouvementStock::where('source_type', CommandeVenteRetourLigne::class)->count());
    }

    public function test_un_retour_d_une_autre_vente_est_refuse(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);
        ['commande' => $autre] = $this->commandeEnLivraison([5]);

        $this->receptionner($autre, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3]])
            ->assertSessionHasErrors(['reception' => 'Ce retour n\'appartient pas à cette vente.']);
        $this->assertTrue($retour->fresh()->estEnAttenteReception());
    }

    // ── Séparation des tâches ─────────────────────────────────────────────────

    public function test_le_declarant_ne_receptionne_pas_son_propre_retour_super_administrateur_compris(): void
    {
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $superAdmin = User::factory()->create(['organization_id' => $this->org->id]);
        $superAdmin->assignRole('super_admin');
        $superAdmin->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $this->declarer($commande, [['id' => $ligne->id, 'quantite' => 3]], $superAdmin)->assertSessionHasNoErrors();
        $retour = $commande->retours()->sole();
        $lignes = [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3]];

        $this->receptionner($commande, $retour, $lignes, $superAdmin)
            ->assertSessionHasErrors(['reception' => 'Vous avez déclaré ce retour : un autre utilisateur habilité doit le réceptionner.']);
        $this->assertSame(90, $this->stock($ligne));

        $this->receptionner($commande, $retour, $lignes)->assertSessionHasNoErrors();
        $this->assertSame(93, $this->stock($ligne));
    }

    public function test_la_derogation_de_l_organisation_autorise_le_declarant_et_reste_tracee(): void
    {
        $this->user->givePermissionTo('ventes.receptionner_retour');
        Parametre::setVentesRetourReceptionParDeclarant($this->org->id, true);

        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);

        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3]], $this->user)
            ->assertSessionHasNoErrors();

        $retour->refresh();
        $this->assertTrue($retour->derogation_meme_auteur);
        $this->assertSame($this->user->id, $retour->receptionne_par_id);
        $this->assertTrue($commande->activites()->where('action', 'retour_receptionne')->sole()->details['derogation_meme_auteur']);
    }

    public function test_la_derogation_est_desactivee_par_defaut(): void
    {
        $this->assertFalse(Parametre::isVentesRetourReceptionParDeclarantAutorisee($this->org->id));
    }

    // ── Permission et organisation ────────────────────────────────────────────

    public function test_permission_dediee_obligatoire(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);
        $sansDroit = $this->makeUserWithPermissions($this->org, ['ventes.read', 'ventes.enregistrer_retour']);
        $sansDroit->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3]], $sansDroit)
            ->assertForbidden();

        $this->expectException(ValidationException::class);
        ReceptionRetourVenteService::receptionner($commande, $retour->id, [], null, $sansDroit);
    }

    public function test_isolation_organisationnelle(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);

        $autreOrg = Organization::factory()->create();
        $etranger = $this->makeUserWithPermissions($autreOrg, ['ventes.read', 'ventes.receptionner_retour']);
        $siteEtranger = Site::create(['organization_id' => $autreOrg->id, 'nom' => 'Ailleurs', 'type' => 'depot', 'localisation' => 'Kindia']);
        $etranger->sites()->attach($siteEtranger->id, ['role' => 'employe', 'is_default' => true]);

        $reponse = $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3]], $etranger);
        $this->assertContains($reponse->status(), [403, 404]);
        $this->assertSame(90, $this->stock($ligne));
        $this->assertTrue($retour->fresh()->estEnAttenteReception());
    }

    // ── Marchandise revenue en plus (section 7) ───────────────────────────────

    public function test_marchandise_en_plus_refusee_tant_qu_un_retour_complementaire_est_possible(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);

        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3, 'quantite_mise_de_cote' => 1]])
            ->assertSessionHasErrors(['lignes' => 'La marchandise revenue en plus se déclare par un retour complémentaire : déclarez-le, puis réceptionnez-le.']);
        $this->assertTrue($retour->fresh()->estEnAttenteReception());
    }

    public function test_marchandise_en_plus_refusee_quand_la_regularisation_apres_encaissement_s_applique(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);
        $this->encaisser($commande, 7 * self::PRIX_VENTE);
        $this->assertSame(StatutCommandeVente::LIVREE, $commande->fresh()->statut);

        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 3, 'quantite_mise_de_cote' => 1]])
            ->assertSessionHasErrors(['lignes' => 'La marchandise revenue en plus se traite par la régularisation après encaissement de cette vente.']);
    }

    public function test_marchandise_en_plus_mise_de_cote_sans_mouvement_quand_aucun_outil_ne_s_applique(): void
    {
        // Retour total : la vente est retournée, ni retour complémentaire ni régularisation.
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 10);
        $this->assertSame(StatutCommandeVente::RETOURNEE, $commande->fresh()->statut);

        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 10, 'quantite_mise_de_cote' => 2]])
            ->assertSessionHasNoErrors();

        $this->assertSame(100, $this->stock($ligne));
        $this->assertSame(2, $this->ligneRetour($retour)->quantite_mise_de_cote);
        $this->assertSame(CommandeVenteRetour::SUIVI_A_SUIVRE, $retour->fresh()->suivi_commercial);
    }

    // ── Avertissement à l'ajustement de stock (RETREC-024, lot 5) ─────────────

    public function test_la_fiche_produit_transmet_la_mise_de_cote_au_site_de_la_vente(): void
    {
        ['commande' => $commande, 'retour' => $retour, 'produitId' => $produitId] = $this->miseDeCote(2);

        $this->actingAs($this->gestionnaireStock())
            ->get(route('produits.show', $produitId))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('mises_de_cote_retours', 1)
                ->where('mises_de_cote_retours.0', [
                    'produit_id' => $produitId,
                    'site_id' => (string) $this->site->id,
                    'quantite' => 2,
                    'vente_reference' => $commande->reference,
                    'retour_date' => $retour->created_at->format('d/m/Y'),
                ]));
    }

    public function test_la_liste_du_stock_transmet_la_mise_de_cote_des_produits_affiches(): void
    {
        ['produitId' => $produitId] = $this->miseDeCote(2);

        $this->actingAs($this->gestionnaireStock())
            ->get(route('produits.stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('mises_de_cote_retours', 1)
                ->where('mises_de_cote_retours.0.produit_id', $produitId)
                ->where('mises_de_cote_retours.0.quantite', 2));
    }

    public function test_sans_droit_d_ajustement_aucune_mise_de_cote_n_est_transmise(): void
    {
        ['produitId' => $produitId] = $this->miseDeCote(2);
        $lecteur = $this->makeUserWithPermissions($this->org, ['produits.read']);
        $lecteur->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->actingAs($lecteur)
            ->get(route('produits.show', $produitId))
            ->assertInertia(fn (Assert $page) => $page->where('mises_de_cote_retours', []));
        $this->actingAs($lecteur)
            ->get(route('produits.stock.index'))
            ->assertInertia(fn (Assert $page) => $page->where('mises_de_cote_retours', []));
    }

    public function test_mises_de_cote_isolees_par_organisation_et_limitees_au_suivi_ouvert(): void
    {
        ['retour' => $retour, 'produitId' => $produitId] = $this->miseDeCote(2);
        $this->assertCount(1, MisesDeCoteRetours::aSuivre((string) $this->org->id, [$produitId]));

        $autreOrg = Organization::factory()->create();
        $this->assertSame([], MisesDeCoteRetours::aSuivre((string) $autreOrg->id, [$produitId]));

        // Un suivi ouvert sans marchandise mise de côté (restée chez le client) n'avertit pas.
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $autreRetour = $this->declarerPuisLire($commande, $ligne, 2);
        $this->receptionner($commande, $autreRetour, [['id' => $this->ligneRetour($autreRetour)->id, 'quantite_restee_client' => 2]])
            ->assertSessionHasNoErrors();
        $this->assertSame([], MisesDeCoteRetours::aSuivre((string) $this->org->id, [$ligne->variante->produit_id]));

        // Suivi traité : plus d'avertissement.
        $retour->update(['suivi_commercial' => CommandeVenteRetour::SUIVI_TRAITE]);
        $this->assertSame([], MisesDeCoteRetours::aSuivre((string) $this->org->id, [$produitId]));
    }

    // ── Clôture ───────────────────────────────────────────────────────────────

    public function test_un_retour_en_attente_empeche_la_cloture_et_sa_reception_la_declenche(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $commande->forceFill(['commission_eligible_snapshot' => false])->saveQuietly();
        $retour = $this->declarerPuisLire($commande, $ligne, 3);

        $this->encaisser($commande, 7 * self::PRIX_VENTE);

        $commande->refresh();
        $this->assertTrue($commande->facture->isPayee());
        $this->assertSame(StatutCommandeVente::LIVREE, $commande->statut);
        $this->assertFalse($commande->cloturerSiComplete());

        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_restee_client' => 3]])
            ->assertSessionHasNoErrors();

        // Le suivi commercial ouvert ne bloque pas la clôture (RETREC-023).
        $this->assertSame(CommandeVenteRetour::SUIVI_A_SUIVRE, $retour->fresh()->suivi_commercial);
        $this->assertSame(StatutCommandeVente::CLOTUREE, $commande->fresh()->statut);
    }

    // ── Fiche de la vente (lot 3) ─────────────────────────────────────────────

    public function test_la_fiche_propose_la_reception_au_receptionnaire_et_pas_au_declarant(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);

        $this->actingAs($this->receptionnaire)->get(route('ventes.show', $commande))
            ->assertInertia(fn (Assert $page) => $page
                ->where('retours.0.id', $retour->id)
                ->where('retours.0.statut_reception', CommandeVenteRetour::RECEPTION_EN_ATTENTE)
                ->where('retours.0.statut_reception_label', 'En attente de réception')
                ->where('retours.0.livreur', $this->chauffeur->libelleAffichage())
                ->where('retours.0.can_receptionner', true)
                ->where('retours.0.reception_impossible', null)
                ->where('retours.0.mise_de_cote_permise', false)
                ->where('retours.0.lignes.0.id', $this->ligneRetour($retour)->id)
                ->where('retours.0.lignes.0.quantite', 3)
                ->where('retours.0.lignes.0.quantite_recue_saine', null));

        // Déclarant sans permission de réception : rien n'est proposé.
        $this->actingAs($this->user)->get(route('ventes.show', $commande))
            ->assertInertia(fn (Assert $page) => $page
                ->where('retours.0.can_receptionner', false)
                ->where('retours.0.reception_impossible', null));

        // Déclarant habilité, sans dérogation : action masquée, raison affichée.
        $this->user->givePermissionTo('ventes.receptionner_retour');
        $this->actingAs($this->user)->get(route('ventes.show', $commande))
            ->assertInertia(fn (Assert $page) => $page
                ->where('retours.0.can_receptionner', false)
                ->where('retours.0.reception_impossible', 'Vous avez déclaré ce retour : un autre utilisateur habilité doit le réceptionner.'));
    }

    public function test_la_fiche_montre_la_repartition_la_reception_et_le_suivi_commercial(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 3);
        $this->receptionner($commande, $retour, [[
            'id' => $this->ligneRetour($retour)->id,
            'quantite_recue_saine' => 1,
            'quantite_cassee' => 1,
            'quantite_restee_client' => 1,
        ]])->assertSessionHasNoErrors();

        $this->actingAs($this->receptionnaire)->get(route('ventes.show', $commande))
            ->assertInertia(fn (Assert $page) => $page
                ->where('retours.0.statut_reception', CommandeVenteRetour::RECEPTION_FAITE)
                ->where('retours.0.statut_reception_label', 'Réceptionné')
                ->where('retours.0.receptionne_par', $this->receptionnaire->name)
                ->where('retours.0.derogation_meme_auteur', false)
                ->where('retours.0.a_suivre', true)
                ->where('retours.0.can_receptionner', false)
                ->where('retours.0.lignes.0.quantite_recue_saine', 1)
                ->where('retours.0.lignes.0.quantite_cassee', 1)
                ->where('retours.0.lignes.0.quantite_restee_client', 1)
                ->where('retours.0.lignes.0.quantite_perdue', 0));
    }

    public function test_la_fiche_signale_quand_la_mise_de_cote_est_permise(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $this->declarerPuisLire($commande, $ligne, 10);

        $this->actingAs($this->receptionnaire)->get(route('ventes.show', $commande))
            ->assertInertia(fn (Assert $page) => $page->where('retours.0.mise_de_cote_permise', true));
    }

    // ── Historique ────────────────────────────────────────────────────────────

    public function test_un_retour_cree_sans_statut_de_reception_est_considere_receptionne(): void
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);

        // Comme les retours d'avant l'ADR 0082 et ceux de la régularisation après encaissement.
        $retour = CommandeVenteRetour::create([
            'organization_id' => $this->org->id,
            'commande_vente_id' => $commande->id,
            'motif' => 'client_absent',
            'quantite_totale' => 1,
            'montant_retourne' => self::PRIX_VENTE,
            'retour_total' => false,
            'created_by' => $this->user->id,
        ]);

        $this->assertSame(CommandeVenteRetour::RECEPTION_FAITE, $retour->fresh()->statut_reception);
        $this->assertFalse($retour->fresh()->estEnAttenteReception());
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    /**
     * Vente standard chargée en totalité et en livraison, véhicule avec un chauffeur. Stock initial :
     * 100 par produit.
     *
     * @param  list<int>  $quantites
     * @return array{commande: CommandeVente, lignes: list<CommandeVenteLigne>}
     */
    private function commandeEnLivraison(array $quantites): array
    {
        $vehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'capacite_packs' => 50]);
        $this->chauffeur = Livreur::factory()->create(['organization_id' => $this->org->id]);
        $equipe = EquipeLivraison::create([
            'organization_id' => $this->org->id,
            'vehicule_id' => $vehicule->id,
            'nom' => 'Équipe '.$vehicule->id,
            'is_active' => true,
        ]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $this->chauffeur->id, 'role' => 'chauffeur', 'ordre' => 0]);

        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'vehicule_id' => $vehicule->id,
            'statut' => StatutCommandeVente::BROUILLON,
            'total_commande' => array_sum($quantites) * self::PRIX_VENTE,
        ]);

        $lignes = [];
        foreach ($quantites as $i => $quantite) {
            $produit = $this->makeProduitAvecVariante(
                $this->org,
                ['nom' => 'Produit '.$commande->id.'-'.$i, 'categorie_id' => $this->categorie->id],
                ['prix_vente' => self::PRIX_VENTE, 'prix_usine' => 1500],
            );
            $this->seedVarianteStockSuffisant($produit->variantePrincipale()->first(), $this->site, 100);

            $lignes[] = $commande->lignes()->create([
                'variante_id' => $produit->variantePrincipale()->first()->id,
                'quantite_demandee' => $quantite,
                'prix_usine_snapshot' => 1500.0,
                'prix_vente_snapshot' => (float) self::PRIX_VENTE,
                'total_ligne' => $quantite * self::PRIX_VENTE,
            ]);
        }

        $this->actingAs($this->user);
        CommandeVenteService::confirmer($commande);
        CommandeVenteService::demarrerChargement($commande);
        CommandeVenteService::validerChargement($commande, array_map(fn (CommandeVenteLigne $l) => [
            'id' => $l->id,
            'quantite_chargee' => $l->quantite_demandee,
            'type_ecart' => 'conforme',
        ], $lignes));

        return ['commande' => $commande->fresh(), 'lignes' => $lignes];
    }

    /** @param  list<array{id: string, quantite: int}>  $lignes */
    private function declarer(CommandeVente $commande, array $lignes, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->post(route('ventes.retour.store', $commande), [
            'motif' => 'client_refus',
            'lignes' => $lignes,
        ]);
    }

    private function declarerPuisLire(CommandeVente $commande, CommandeVenteLigne $ligne, int $quantite): CommandeVenteRetour
    {
        $this->declarer($commande, [['id' => $ligne->id, 'quantite' => $quantite]])->assertSessionHasNoErrors();

        return $commande->retours()->latest('created_at')->firstOrFail();
    }

    /** @param  list<array<string, mixed>>  $lignes */
    private function receptionner(CommandeVente $commande, CommandeVenteRetour $retour, array $lignes, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->receptionnaire)->post(
            route('ventes.retours.reception.store', [$commande, $retour->id]),
            ['lignes' => $lignes],
        );
    }

    /**
     * Retour total réceptionné avec de la marchandise revenue en plus, mise de côté (vente
     * retournée : ni retour complémentaire ni régularisation possibles).
     *
     * @return array{commande: CommandeVente, retour: CommandeVenteRetour, produitId: string}
     */
    private function miseDeCote(int $quantite): array
    {
        ['commande' => $commande, 'lignes' => [$ligne]] = $this->commandeEnLivraison([10]);
        $retour = $this->declarerPuisLire($commande, $ligne, 10);
        $this->receptionner($commande, $retour, [['id' => $this->ligneRetour($retour)->id, 'quantite_recue_saine' => 10, 'quantite_mise_de_cote' => $quantite]])
            ->assertSessionHasNoErrors();

        return ['commande' => $commande, 'retour' => $retour->fresh(), 'produitId' => (string) $ligne->variante->produit_id];
    }

    /** Utilisateur qui peut ajuster le stock de toutes les agences (droit d'ajustement du rôle). */
    private function gestionnaireStock(): User
    {
        $gestionnaire = $this->makeUserWithPermissions($this->org, ['produits.read']);
        $gestionnaire->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);
        DroitAjustementStock::create([
            'organization_id' => $this->org->id,
            'role_name' => 'admin_entreprise',
            'perimetre' => 'toutes_agences',
            'sites' => null,
            'peut_augmenter' => true,
            'peut_diminuer' => true,
        ]);

        return $gestionnaire;
    }

    private function ligneRetour(CommandeVenteRetour $retour): CommandeVenteRetourLigne
    {
        return $retour->lignes()->sole();
    }

    private function encaisser(CommandeVente $commande, int $montant): void
    {
        /** @var FactureVente $facture */
        $facture = $commande->fresh()->facture;
        $banque = CompteTresorerie::firstOrCreate(
            ['organization_id' => $this->org->id, 'site_id' => $facture->site_id, 'type' => 'banque'],
            [
                'compte_comptable_id' => CompteComptable::where('organization_id', $this->org->id)->where('numero', '521000')->firstOrFail()->id,
                'libelle' => 'Banque test',
                'actif' => true,
            ],
        );

        $this->actingAs($this->user)
            ->post(route('encaissements.store', $facture), ['montant' => $montant, 'mode_paiement' => 'cheque', 'compte_tresorerie_id' => $banque->id])
            ->assertSessionHasNoErrors();
    }

    private function stock(CommandeVenteLigne $ligne): int
    {
        return (int) VarianteStock::where('produit_variante_id', $ligne->variante_id)
            ->where('site_id', $this->site->id)
            ->value('qte_stock');
    }
}
