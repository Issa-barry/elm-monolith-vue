<?php

namespace Tests\Feature\Stock;

use App\Enums\MotifRetourTransfert;
use App\Enums\NatureValorisation;
use App\Enums\StatutCommandeAchat;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\CommandeAchat;
use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\EntrepriseTierce;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\TransfertRetourLigne;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Models\Vehicule;
use App\Services\Achats\ReceptionAchatService;
use App\Services\MouvementStockMotifService;
use App\Services\Stock\RapprochementValorisationService;
use App\Services\Stock\RegularisationEcartsService;
use App\Services\Stock\ValorisationStockService;
use App\Services\TransfertLogistiqueService;
use App\Services\TransfertRetourService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Régularisation des écarts d'un transfert sur sa fiche (ADR 0081, lot 4, REGUL-001 à 010) :
 * décisions, compensation, blocage de l'invalidation après une régularisation avec mouvement,
 * permissions et sites couverts. Chaque test vérifie les mouvements : jamais de double entrée ni
 * de double sortie.
 */
class RegularisationEcartsTransfertTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Vehicule $vehicule;

    private User $admin;

    private string $varianteId;

    /** CUMP d'ouverture de la valorisation, avant le départ du transfert ; null : variante non valorisée. */
    private ?float $cumpOuverture = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(ModuleFeature::LOGISTIQUE);
        $this->source = $this->site('Source');
        $this->destination = $this->site('Destination');
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'livraison_vente' => false,
            'livraison_logistique' => true,
            'is_active' => true,
        ]);
        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Bidon'])->variantePrincipale()->first()->id;

        // Le préréglage administrateur porte les trois permissions (seeder et migration du 18/12/2026).
        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($this->admin);
    }

    // ── Décisions (REGUL-003) ─────────────────────────────────────────────────

    public function test_provenance_confirmee_sort_du_site_source_et_entre_a_destination(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $part = $this->part(MotifEcart::EXCEDENT_CONSTATE);

        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 2)
            ->assertSessionHasNoErrors()
            ->assertRedirect("/backoffice/logistique/{$transfert->id}");

        $this->assertSame([68, 32], [$this->stock($this->source), $this->stock($this->destination)]);

        $decision = EcartRegularisation::sole();
        $this->assertSame(DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, $decision->decision);
        $this->assertSame([2, $this->admin->id], [$decision->quantite, $decision->auteur_id]);
        $this->assertSame([EcartRegularisation::class, $decision->id], [$decision->source_type, $decision->source_id]);

        // Un mouvement par site, chacun rattaché à la décision (JOURNAL-004).
        $mouvements = MouvementStock::where('source_type', EcartRegularisation::class)->get();
        $this->assertCount(2, $mouvements);
        $this->assertEqualsCanonicalizing(
            [[$this->source->id, 'sortie', 2], [$this->destination->id, 'entree', 2]],
            $mouvements->map(fn ($m) => [$m->site_id, $m->type, $m->quantite])->all(),
        );
        $this->assertTrue($mouvements->every(fn ($m) => $m->source_id === $decision->id));

        $this->assertSame(EcartRepartition::REGULARISATION_REGULARISEE, $part->fresh()->regularisation_statut);
        $this->assertSame(0, $part->fresh()->quantiteEnAttente());

        $trace = TransfertActivite::where('action', 'regularisation_decidee')->sole();
        $this->assertSame('Provenance du site source confirmée', $trace->details['decision_label']);
        $this->assertSame(['Bidon', 'Excédent constaté', 2], [$trace->details['produit'], $trace->details['motif_ecart'], $trace->details['quantite']]);
        $this->assertSame($this->admin->id, $trace->user_id);
        $this->assertSame($this->vehicule->id, $trace->details['vehicule_id']);
        $this->assertArrayHasKey('equipe_livraison_id', $trace->details);
    }

    public function test_provenance_inconnue_exige_un_commentaire_et_n_entre_qu_a_destination(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $part = $this->part(MotifEcart::EXCEDENT_CONSTATE);

        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_INCONNUE, 2, '   ')
            ->assertSessionHasErrors(['commentaire' => 'Un commentaire est obligatoire pour « Provenance inconnue ».']);
        $this->assertSame(0, EcartRegularisation::count());

        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_INCONNUE, 2, 'Origine non retrouvée')->assertSessionHasNoErrors();

        $this->assertSame([70, 32], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(1, MouvementStock::where('source_type', EcartRegularisation::class)->count());
        $this->assertSame('Origine non retrouvée', EcartRegularisation::sole()->commentaire);
    }

    public function test_retrouve_au_site_source_reintegre_l_erreur_de_chargement_en_partie(): void
    {
        $transfert = $this->recu(25, [['motif' => 'erreur_chargement', 'quantite' => 5]]);
        $part = $this->part(MotifEcart::ERREUR_CHARGEMENT);

        $this->decider($transfert, $part, DecisionRegularisation::RETROUVE_SITE_SOURCE, 3)->assertSessionHasNoErrors();

        $this->assertSame([73, 25], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(2, $part->fresh()->quantiteEnAttente());
        $this->assertSame(EcartRepartition::REGULARISATION_EN_ATTENTE, $part->fresh()->regularisation_statut);

        // Le reste ne revient qu'une fois : par retour (2 au plus), jamais 3 de plus (REGUL-010).
        $this->assertRefuse(fn () => $this->retourner($transfert, 3), 'lignes');
        $this->retourner($transfert, 2);
        $this->assertSame(75, $this->stock($this->source));
        $this->assertSame(0, $part->fresh()->quantiteEnAttente());
        $this->assertSame(EcartRepartition::REGULARISATION_REGULARISEE, $part->fresh()->regularisation_statut);
    }

    public function test_classer_sans_suite_ne_cree_aucun_mouvement(): void
    {
        $transfert = $this->recu(25, [['motif' => 'ramene_site_source', 'quantite' => 5]]);
        $part = $this->part(MotifEcart::RAMENE_SITE_SOURCE);

        $this->decider($transfert, $part, DecisionRegularisation::CLASSEE_SANS_SUITE, 5)
            ->assertSessionHasErrors('commentaire');
        $this->decider($transfert, $part, DecisionRegularisation::CLASSEE_SANS_SUITE, 5, 'Bidons donnés au client')->assertSessionHasNoErrors();

        $this->assertSame([70, 25], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(0, MouvementStock::where('source_type', EcartRegularisation::class)->count());
        $this->assertSame(EcartRepartition::REGULARISATION_CLASSEE_SANS_SUITE, $part->fresh()->regularisation_statut);
        $this->assertNull(EcartRegularisation::sole()->source_type);
        // Plus rien à retourner : la part est classée.
        $this->assertFalse($transfert->fresh()->isRetournable());
    }

    public function test_une_decision_qui_ne_s_applique_pas_au_motif_est_refusee(): void
    {
        $transfert = $this->recuAvecExcedent(2);

        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::RETROUVE_SITE_SOURCE, 2)
            ->assertSessionHasErrors(['decision' => '« Retrouvé au site source » ne s\'applique pas à un écart « Excédent constaté ».']);

        $this->assertAucuneRegularisation();
    }

    public function test_une_part_documentee_ou_en_perte_n_est_pas_regularisable(): void
    {
        $transfert = $this->recu(26, [['motif' => 'casse', 'quantite' => 4]]);

        $this->decider($transfert, $this->part(MotifEcart::CASSE), DecisionRegularisation::CLASSEE_SANS_SUITE, 4, 'Test')
            ->assertSessionHasErrors(['regularisation' => 'Cet écart n\'est pas à régulariser sur une réception active de ce transfert.']);

        $this->assertAucuneRegularisation();
    }

    // ── Accord de la réception (REGUL-002) ────────────────────────────────────

    public function test_aucune_decision_avant_l_accord_ni_apres_un_refus(): void
    {
        $transfert = $this->recuAvecExcedent(2, approuver: false);
        $part = $this->part(MotifEcart::EXCEDENT_CONSTATE);

        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 2)
            ->assertSessionHasErrors(['regularisation' => 'La réception doit d\'abord être approuvée : un écart ne se régularise qu\'après l\'accord de la réception.']);

        $transfert->update(['validation_reception' => 'refus']);
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 2)
            ->assertSessionHasErrors(['regularisation' => 'La réception a été refusée : un écart ne se régularise qu\'après l\'accord de la réception.']);

        $this->assertAucuneRegularisation();
        $this->assertSame(30, $this->stock($this->destination));
    }

    public function test_une_part_en_attente_reste_regularisable_apres_la_cloture(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $transfert->update(['statut' => StatutTransfert::CLOTURE->value]);

        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_INCONNUE, 2, 'Trouvé à la clôture')
            ->assertSessionHasNoErrors();

        $this->assertSame(32, $this->stock($this->destination));
    }

    // ── Quantité, stock et concurrence (REGUL-004, REGUL-010) ─────────────────

    public function test_une_quantite_au_dela_de_l_attente_est_refusee(): void
    {
        $transfert = $this->recuAvecExcedent(2);

        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_INCONNUE, 3, 'Trop')
            ->assertSessionHasErrors(['quantite' => 'Seules 2 unité(s) de cet écart restent à régulariser : 3 demandées.']);

        $this->assertAucuneRegularisation();
    }

    public function test_provenance_confirmee_refusee_si_le_stock_source_ne_suffit_pas(): void
    {
        $transfert = $this->recuAvecExcedent(5);
        // 70 au site source, dont 67 promis à des commandes : 3 disponibles.
        VarianteStock::where('site_id', $this->source->id)->update(['qte_reservee' => 67]);

        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 5)
            ->assertSessionHasErrors(['quantite' => 'Stock disponible insuffisant au site source pour confirmer la provenance : 5 à retirer, 3 disponible(s) ; faites d\'abord l\'inventaire du site source (REGUL-004).']);

        $this->assertAucuneRegularisation();
        $this->assertSame([70, 30], [$this->stock($this->source), $this->stock($this->destination)]);
    }

    /** Double envoi du formulaire : la quantité vue a changé, le second est refusé sans rien écrire. */
    public function test_un_double_envoi_ne_regularise_qu_une_fois(): void
    {
        $transfert = $this->recu(20, [['motif' => 'erreur_chargement', 'quantite' => 10]]);
        $part = $this->part(MotifEcart::ERREUR_CHARGEMENT);

        $this->decider($transfert, $part, DecisionRegularisation::RETROUVE_SITE_SOURCE, 4, null, enAttente: 10)->assertSessionHasNoErrors();
        $this->decider($transfert, $part, DecisionRegularisation::RETROUVE_SITE_SOURCE, 4, null, enAttente: 10)
            ->assertSessionHasErrors(['regularisation' => RegularisationEcartsService::MESSAGE_PART_CHANGEE]);

        $this->assertSame(1, EcartRegularisation::count());
        $this->assertSame(1, MouvementStock::where('source_type', EcartRegularisation::class)->count());
        $this->assertSame(74, $this->stock($this->source));
        $this->assertSame(6, $part->fresh()->quantiteEnAttente());
    }

    /** Un retour et une décision qui ont lu la même part : le second relit l'attente sous verrou. */
    public function test_un_retour_puis_une_decision_sur_la_meme_quantite_ne_regularisent_pas_deux_fois(): void
    {
        $transfert = $this->recu(25, [['motif' => 'ramene_site_source', 'quantite' => 5]]);
        $part = $this->part(MotifEcart::RAMENE_SITE_SOURCE);
        $vue = $transfert->fresh();

        $this->retourner($transfert, 5);

        $this->assertRefuse(
            fn () => RegularisationEcartsService::decider($vue, $part->id, DecisionRegularisation::CLASSEE_SANS_SUITE, 5, 'Vu avant le retour', 5, $this->admin->id),
            'regularisation',
        );

        $this->assertSame(5, (int) EcartRegularisation::sum('quantite'));
        $this->assertSame(75, $this->stock($this->source));
        $this->assertSame(1, MouvementStock::where('site_id', $this->source->id)->where('type', 'entree')->count());
    }

    // ── Compensation (REGUL-005) ──────────────────────────────────────────────

    public function test_la_compensation_annule_les_mouvements_et_remet_la_part_en_attente(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $part = $this->part(MotifEcart::EXCEDENT_CONSTATE);
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 2);
        $decision = EcartRegularisation::sole();

        $this->compenser($transfert, $decision, '')->assertSessionHasErrors('motif');
        $this->compenser($transfert, $decision, 'Provenance confirmée par erreur')
            ->assertSessionHasNoErrors()
            ->assertRedirect("/backoffice/logistique/{$transfert->id}");

        $this->assertSame([70, 30], [$this->stock($this->source), $this->stock($this->destination)]);

        // Contre-mouvements rattachés aux mouvements d'origine (annule_par_id), une fois chacun.
        $originaux = MouvementStock::where('source_id', $decision->id)->whereNotNull('annule_par_id')->get();
        $this->assertCount(2, $originaux);
        $this->assertSame(4, MouvementStock::where('source_id', $decision->id)->count());

        $decision->refresh();
        $compensation = EcartRegularisation::where('decision', DecisionRegularisation::COMPENSATION->value)->sole();
        $this->assertSame($compensation->id, $decision->compensee_par_id);
        $this->assertNotNull($decision->compensee_at);
        $this->assertSame(['Provenance confirmée par erreur', 2], [$compensation->commentaire, $compensation->quantite]);

        $this->assertSame(EcartRepartition::REGULARISATION_EN_ATTENTE, $part->fresh()->regularisation_statut);
        $this->assertSame(2, $part->fresh()->quantiteEnAttente());
        $this->assertSame(1, TransfertActivite::where('action', 'regularisation_compensee')->count());

        // Une nouvelle décision peut être prise.
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_INCONNUE, 2, 'Origine inconnue finalement')->assertSessionHasNoErrors();
        $this->assertSame([70, 32], [$this->stock($this->source), $this->stock($this->destination)]);
    }

    public function test_une_decision_ne_se_compense_qu_une_fois(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_INCONNUE, 2, 'Inconnue');
        $decision = EcartRegularisation::sole();

        $this->compenser($transfert, $decision, 'Erreur')->assertSessionHasNoErrors();
        $this->compenser($transfert, $decision, 'Erreur rejouée')
            ->assertSessionHasErrors(['regularisation' => 'Cette décision a déjà été compensée.']);

        $compensation = EcartRegularisation::where('decision', DecisionRegularisation::COMPENSATION->value)->sole();
        $this->compenser($transfert, $compensation, 'Compenser la compensation')
            ->assertSessionHasErrors(['regularisation' => 'Une compensation ne se compense pas : prenez une nouvelle décision.']);

        $this->assertSame(30, $this->stock($this->destination));
        $this->assertSame(2, MouvementStock::where('source_id', $decision->id)->count());
        $this->assertSame(2, EcartRegularisation::count());
    }

    public function test_la_compensation_d_un_retour_apres_reception_ressort_la_marchandise_du_site_source(): void
    {
        $transfert = $this->recu(25, [['motif' => 'ramene_site_source', 'quantite' => 5]]);
        $this->retourner($transfert, 5);
        $this->assertSame(75, $this->stock($this->source));
        $retour = EcartRegularisation::sole();

        $this->compenser($transfert, $retour, 'Retour saisi par erreur')->assertSessionHasNoErrors();

        $this->assertSame([70, 25], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(0, (int) $this->ligne($transfert)->quantite_retournee);

        $compensation = EcartRegularisation::where('decision', DecisionRegularisation::COMPENSATION->value)->sole();
        $sortie = MouvementStock::where('source_type', EcartRegularisation::class)->sole();
        $this->assertSame([$compensation->id, $this->source->id, 'sortie', 5], [$sortie->source_id, $sortie->site_id, $sortie->type, $sortie->quantite]);
        // L'entrée du retour reste intacte au journal.
        $this->assertNull(MouvementStock::where('source_type', TransfertRetourLigne::class)->sole()->annule_par_id);

        $part = $this->part(MotifEcart::RAMENE_SITE_SOURCE);
        $this->assertSame(EcartRepartition::REGULARISATION_EN_ATTENTE, $part->regularisation_statut);
        $transfert = $transfert->fresh();
        $transfert->lignes->each->setRelation('transfert', $transfert);
        $this->assertSame(5, $transfert->lignes->first()->quantite_retournable);
    }

    public function test_la_compensation_est_refusee_si_la_marchandise_n_est_plus_disponible(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_INCONNUE, 2, 'Inconnue');
        // 32 à destination, dont 31 promis : 1 seul disponible.
        VarianteStock::where('site_id', $this->destination->id)->update(['qte_reservee' => 31]);

        $this->compenser($transfert, EcartRegularisation::sole(), 'Erreur')
            ->assertSessionHasErrors(['quantite' => 'La marchandise régularisée n\'est plus disponible : 2 à retirer, 1 disponible(s) ; corrigez d\'abord le stock du site par un ajustement d\'inventaire.']);

        $this->assertSame(32, $this->stock($this->destination));
        $this->assertNull(EcartRegularisation::sole()->compensee_par_id);
    }

    // ── Invalidation de la réception (REGUL-006) ──────────────────────────────

    public function test_une_reception_suivie_d_un_retour_regularise_ne_peut_pas_etre_invalidee(): void
    {
        $transfert = $this->recu(25, [['motif' => 'ramene_site_source', 'quantite' => 5]]);
        $this->retourner($transfert, 5);

        $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider'])
            ->assertSessionHasErrors('decision');
        $this->assertStringContainsString('Compensez-les d\'abord', session('errors')->first('decision'));

        $this->assertInvalidationSansEffet($transfert, source: 75, destination: 25);

        // Après la compensation tracée, l'invalidation redevient possible.
        $this->compenser($transfert, EcartRegularisation::sole(), 'Retour à reprendre')->assertSessionHasNoErrors();
        $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider'])
            ->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame([70, 0], [$this->stock($this->source), $this->stock($this->destination)]);
    }

    public function test_l_invalidation_par_l_api_est_refusee_tant_qu_une_decision_avec_mouvement_n_est_pas_compensee(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 2);

        $this->postJson(route('api.backoffice.logistique.transferts.validation-admin', $transfert), ['decision' => 'invalider'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('decision');

        $this->assertInvalidationSansEffet($transfert, source: 68, destination: 32);
    }

    public function test_un_classement_sans_suite_ne_bloque_pas_l_invalidation(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::CLASSEE_SANS_SUITE, 2, 'Rien à faire');

        $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider'])
            ->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(EcartSaisie::STATUT_REMPLACE, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole()->statut);
    }

    // ── Valorisation au CUMP (ADR 0079) ───────────────────────────────────────

    public function test_la_provenance_confirmee_ne_change_pas_la_valeur_et_la_provenance_inconnue_entre_au_cump(): void
    {
        $this->cumpOuverture = 1_000;
        $transfert = $this->recuAvecExcedent(2);
        $this->assertValorisation(100, 100_000, 1_000);
        // Un achat change le CUMP entre le départ et la décision.
        $this->acheter(10, 2_000);
        $this->assertValorisation(110, 120_000, 1_090.9091);
        $part = $this->part(MotifEcart::EXCEDENT_CONSTATE);

        // Transfert non enregistré du site source vers la destination : la valeur ne bouge pas.
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 2)->assertSessionHasNoErrors();
        $this->assertValorisation(110, 120_000, 1_090.9091);
        $mouvements = MouvementStock::where('source_type', EcartRegularisation::class)->get();
        $this->assertTrue($mouvements->every(fn ($m) => $m->nature_valorisation === NatureValorisation::TRANSFERT && $m->valorisation_quantite === 0 && (float) $m->valorisation_valeur === 0.0));

        // La compensation annule exactement : aucun effet non plus.
        $this->compenser($transfert, EcartRegularisation::sole(), 'Erreur de décision')->assertSessionHasNoErrors();
        $this->assertValorisation(110, 120_000, 1_090.9091);

        // Provenance inconnue : une entrée au CUMP du moment, comme un ajustement d'inventaire.
        $this->decider($transfert, $part->fresh(), DecisionRegularisation::PROVENANCE_INCONNUE, 2, 'Origine non retrouvée')->assertSessionHasNoErrors();
        $this->assertValorisation(112, 122_181.82, 1_090.9091);

        $this->assertRapprochementSansEcart();
    }

    public function test_retrouve_au_site_source_et_retour_reviennent_a_la_valeur_de_la_sortie_et_se_compensent_exactement(): void
    {
        $this->cumpOuverture = 1_000;
        $transfert = $this->recu(25, [['motif' => 'erreur_chargement', 'quantite' => 5]]);
        // Les 5 non reçus ont quitté la valeur à la réception, comme une perte.
        $this->assertValorisation(95, 95_000, 1_000);
        $this->acheter(10, 2_000);
        $this->assertValorisation(105, 115_000, 1_095.2381);
        $part = $this->part(MotifEcart::ERREUR_CHARGEMENT);

        // Retrouvé au site source : à la valeur unitaire de la sortie au départ (1 000), pas au CUMP
        // du moment (1 095,24), comme un retour au site source (STK-022 b).
        $this->decider($transfert, $part, DecisionRegularisation::RETROUVE_SITE_SOURCE, 3)->assertSessionHasNoErrors();
        $this->assertValorisation(108, 118_000, 1_092.5926);
        $entree = MouvementStock::where('source_type', EcartRegularisation::class)->sole();
        $this->assertSame(NatureValorisation::RETOUR, $entree->nature_valorisation);
        $this->assertEqualsWithDelta(1_000, (float) $entree->valeur_unitaire, 0.0001);

        $this->retourner($transfert, 2);
        $this->assertValorisation(110, 120_000, 1_090.9091);

        // La compensation du retour retire la valeur que le retour a ajoutée, pas le CUMP du moment.
        $retour = EcartRegularisation::where('decision', DecisionRegularisation::RETOUR_SITE_SOURCE->value)->sole();
        $this->compenser($transfert, $retour, 'Retour saisi par erreur')->assertSessionHasNoErrors();
        $this->assertValorisation(108, 118_000, 1_092.5926);
        $sortie = MouvementStock::where('source_type', EcartRegularisation::class)->where('source_id', $retour->fresh()->compensee_par_id)->sole();
        $this->assertSame(NatureValorisation::ANNULATION, $sortie->nature_valorisation);
        $this->assertEqualsWithDelta(1_000, (float) $sortie->valeur_unitaire, 0.0001);

        $retrouve = EcartRegularisation::where('decision', DecisionRegularisation::RETROUVE_SITE_SOURCE->value)->sole();
        $this->compenser($transfert, $retrouve, 'Décision prise par erreur')->assertSessionHasNoErrors();
        $this->assertValorisation(105, 115_000, 1_095.2381);

        $this->assertRapprochementSansEcart();
    }

    // ── Permissions et sites (ADR 0081, section 9 ; REGUL-008) ────────────────

    public function test_chaque_decision_exige_sa_permission_sans_dispense_de_role(): void
    {
        $transfert = $this->recuAvecExcedent(4);
        $part = $this->part(MotifEcart::EXCEDENT_CONSTATE);

        // Administrateur dont le rôle n'a plus les permissions : aucune dispense de rôle.
        Role::findByName('admin_entreprise', 'web')->revokePermissionTo([
            DecisionRegularisation::PERMISSION_REGULARISER,
            DecisionRegularisation::PERMISSION_SANS_PROVENANCE,
            DecisionRegularisation::PERMISSION_ANNULER,
        ]);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->actingAs($this->utilisateur(['logistique.read', 'logistique.update'], site: $this->destination, role: 'admin_entreprise'));
        foreach (DecisionRegularisation::deFiche() as $decision) {
            $this->decider($transfert, $part, $decision, 1, 'Test')->assertForbidden();
        }

        // `regulariser_ecarts` ne donne pas la provenance inconnue, et inversement.
        $this->actingAs($this->utilisateur(['logistique.read', 'logistique.regulariser_ecarts'], toutesAgences: true));
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_INCONNUE, 1, 'Test')->assertForbidden();
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 1)->assertSessionHasNoErrors();

        $this->actingAs($this->utilisateur(['logistique.read', 'logistique.regulariser_ecarts_sans_provenance'], toutesAgences: true));
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 1)->assertForbidden();
        $this->decider($transfert, $part, DecisionRegularisation::CLASSEE_SANS_SUITE, 1, 'Test')->assertForbidden();
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_INCONNUE, 1, 'Test')->assertSessionHasNoErrors();

        $this->assertSame(2, EcartRegularisation::count());
    }

    public function test_l_utilisateur_doit_couvrir_chaque_site_dont_le_stock_bouge(): void
    {
        $transfert = $this->recuAvecExcedent(3);
        $part = $this->part(MotifEcart::EXCEDENT_CONSTATE);
        $permissions = ['logistique.read', 'logistique.regulariser_ecarts', 'logistique.regulariser_ecarts_sans_provenance'];

        // Affecté à la destination seulement : la provenance confirmée touche aussi le site source.
        $this->actingAs($this->utilisateur($permissions, site: $this->destination));
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 1)->assertForbidden();
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_INCONNUE, 1, 'Test')->assertSessionHasNoErrors();

        // Affecté aux deux sites.
        $deuxSites = $this->utilisateur($permissions, site: $this->destination);
        $deuxSites->sites()->attach($this->source->id, ['role' => 'employe', 'is_default' => false]);
        $this->actingAs($deuxSites);
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 1)->assertSessionHasNoErrors();

        // Aucun mouvement, aucun site à couvrir : le classement sans suite suit la seule permission.
        $this->actingAs($this->utilisateur($permissions, site: $this->source));
        $this->decider($transfert, $part, DecisionRegularisation::CLASSEE_SANS_SUITE, 1, 'Test')->assertSessionHasNoErrors();

        $this->assertSame(3, EcartRegularisation::count());
    }

    public function test_la_compensation_exige_sa_permission_et_les_sites_touches(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 2);
        $decision = EcartRegularisation::sole();

        $this->actingAs($this->utilisateur(['logistique.read', 'logistique.regulariser_ecarts'], toutesAgences: true));
        $this->compenser($transfert, $decision, 'Test')->assertForbidden();

        $this->actingAs($this->utilisateur(['logistique.read', 'logistique.annuler_regularisation'], site: $this->destination));
        $this->compenser($transfert, $decision, 'Test')->assertForbidden();

        $this->assertNull($decision->fresh()->compensee_par_id);
        $this->assertSame([68, 32], [$this->stock($this->source), $this->stock($this->destination)]);
    }

    public function test_une_autre_organisation_ne_peut_ni_decider_ni_compenser(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $part = $this->part(MotifEcart::EXCEDENT_CONSTATE);
        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_INCONNUE, 1, 'Test');
        $decision = EcartRegularisation::sole();

        $autreOrg = Organization::factory()->create();
        Feature::for($autreOrg)->activate(ModuleFeature::LOGISTIQUE);
        $intrus = User::factory()->create(['organization_id' => $autreOrg->id]);
        $intrus->assignRole('admin_entreprise');
        $siteIntrus = Site::create(['organization_id' => $autreOrg->id, 'nom' => 'Ailleurs', 'type' => 'depot', 'localisation' => 'Kindia']);
        $intrus->sites()->attach($siteIntrus->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($intrus);

        $this->decider($transfert, $part, DecisionRegularisation::PROVENANCE_INCONNUE, 1, 'Intrus')->assertForbidden();
        $this->compenser($transfert, $decision, 'Intrus')->assertForbidden();

        $this->assertSame(1, EcartRegularisation::count());
        $this->assertNull($decision->fresh()->compensee_par_id);
    }

    // ── Fiche du transfert (REGUL-001) ────────────────────────────────────────

    public function test_la_fiche_liste_les_ecarts_les_decisions_et_les_actions_permises(): void
    {
        // Un seul motif par ligne (D8 révisée) : 5 laissés au site source, dont 3 ramenés par un retour.
        $transfert = $this->recu(25, [['motif' => 'erreur_chargement', 'quantite' => 5]], approuver: true);
        $this->retourner($transfert, 3);

        $this->get("/backoffice/logistique/{$transfert->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Logistique/Show')
                ->has('regularisations.parts', 1)
                ->where('regularisations.raison_decision_impossible', null)
                ->where('regularisations.raison_invalidation_impossible', fn ($raison) => str_contains((string) $raison, '1 régularisation(s)'))
                ->where('regularisations.parts.0.motif', 'erreur_chargement')
                ->where('regularisations.parts.0.decisions.0.decision_label', 'Retour au site source')
                ->where('regularisations.parts.0.decisions.0.peut_compenser', true)
                ->where('regularisations.parts.0.quantite_en_attente', 2)
                ->has('regularisations.parts.0.equipe_livraison_id')
                ->where('regularisations.parts.0.decisions_possibles', fn ($options) => collect($options)->pluck('value')->all() === ['retrouve_site_source', 'classee_sans_suite'])
            );

        // Lecture seule : ni décision ni compensation proposées.
        $this->actingAs($this->utilisateur(['logistique.read'], toutesAgences: true));
        $this->get("/backoffice/logistique/{$transfert->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('regularisations.parts.0.decisions_possibles', [])
                ->where('regularisations.parts.0.decisions.0.peut_compenser', false)
            );
    }

    // ── Historique du stock (JOURNAL-004) et migration des permissions ────────

    public function test_les_mouvements_de_regularisation_s_affichent_sous_ecart_logistique(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_INCONNUE, 2, 'Inconnue');

        $mouvement = MouvementStock::where('source_type', EcartRegularisation::class)->sole();
        MouvementStockMotifService::annoter(collect([$mouvement]));

        $this->assertSame(MouvementStockMotifService::KEY_ECART_LOGISTIQUE, $mouvement->motif_type);
        $this->assertSame("Écart logistique (Provenance inconnue) — {$transfert->reference}", $mouvement->motif_label);

        [$expression, $liaisons] = MouvementStockMotifService::expressionSql('m');
        $this->assertSame(
            ['ecart_logistique'],
            DB::table('mouvements_stock as m')->where('m.source_type', EcartRegularisation::class)->selectRaw("{$expression} as motif", $liaisons)->pluck('motif')->all(),
        );
        $this->assertSame(1, MouvementStockMotifService::appliquerFiltre(MouvementStock::query(), 'ecart_logistique')->count());
    }

    /** L2-06 (recette du 31/12/2026) : ni « inconnu », ni identifiant interne du mouvement annulé. */
    public function test_les_contre_mouvements_affichent_le_motif_et_le_transfert_du_mouvement_annule(): void
    {
        $transfert = $this->recuAvecExcedent(2);
        $this->decider($transfert, $this->part(MotifEcart::EXCEDENT_CONSTATE), DecisionRegularisation::PROVENANCE_INCONNUE, 2, 'Inconnue');
        $this->compenser($transfert, EcartRegularisation::sole(), 'Décision prise par erreur')->assertSessionHasNoErrors();

        $contreMouvements = MouvementStock::where('notes', 'like', 'Contre-mouvement%')->get();
        $this->assertNotEmpty($contreMouvements);
        MouvementStockMotifService::annoter($contreMouvements);
        foreach ($contreMouvements as $contreMouvement) {
            $this->assertSame(MouvementStockMotifService::KEY_ECART_LOGISTIQUE, $contreMouvement->motif_type);
            $this->assertSame("Annulation — Écart logistique (Provenance inconnue) — {$transfert->reference}", $contreMouvement->motif_label);
        }

        // Invalidation de la réception : les entrées du transfert sont annulées à leur tour.
        $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider'])
            ->assertSessionHasNoErrors();
        $annulationsReception = MouvementStock::where('notes', 'like', 'Contre-mouvement%')
            ->where('source_type', TransfertLigne::class)
            ->get();
        $this->assertNotEmpty($annulationsReception);
        MouvementStockMotifService::annoter($annulationsReception);
        foreach ($annulationsReception as $contreMouvement) {
            $this->assertSame(MouvementStockMotifService::KEY_TRANSFERT, $contreMouvement->motif_type);
            $this->assertSame("Annulation — Transfert — {$transfert->reference}", $contreMouvement->motif_label);
            $this->assertStringNotContainsString('annule le mouvement', $contreMouvement->motif_label);
        }
    }

    public function test_la_migration_accorde_les_trois_permissions_au_seul_administrateur(): void
    {
        $permissions = [DecisionRegularisation::PERMISSION_REGULARISER, DecisionRegularisation::PERMISSION_SANS_PROVENANCE, DecisionRegularisation::PERMISSION_ANNULER];
        $admin = Role::findByName('admin_entreprise', 'web');
        $admin->revokePermissionTo($permissions);
        Permission::whereIn('name', $permissions)->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $migration = require database_path('migrations/2026_12_18_100000_backfill_logistique_regularisation_ecarts_permissions.php');
        $migration->up();
        $migration->up();

        foreach ($permissions as $permission) {
            $this->assertSame(1, Permission::where('name', $permission)->count());
            $this->assertTrue($admin->fresh()->hasPermissionTo($permission));
            $this->assertFalse(Role::findByName('manager', 'web')->hasPermissionTo($permission));
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    /**
     * Compte du back-office aux seules permissions données, par un rôle sans permission : « toutes
     * agences » par le rôle superviseur, qui n'a aucune des trois permissions de régularisation.
     * Sans site demandé, il est affecté à une agence étrangère au transfert (le back-office exige
     * un site).
     *
     * @param  list<string>  $permissions
     */
    private function utilisateur(array $permissions, ?Site $site = null, bool $toutesAgences = false, ?string $role = null): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole($role ?? Role::firstOrCreate(['name' => 'agent_logistique_test', 'guard_name' => 'web']));
        if ($toutesAgences) {
            $user->assignRole(Role::firstOrCreate(['name' => User::ROLE_SUPERVISEUR, 'guard_name' => 'web']));
        }
        $user->givePermissionTo($permissions);
        $site ??= Site::firstOrCreate(['organization_id' => $this->org->id, 'nom' => 'Autre agence'], ['type' => 'depot', 'localisation' => 'Conakry']);
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function stock(Site $site): int
    {
        return (int) VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $site->id)->value('qte_stock');
    }

    private function ligne(TransfertLogistique $transfert): TransfertLigne
    {
        return $transfert->fresh()->lignes()->firstOrFail();
    }

    private function part(MotifEcart $motif): EcartRepartition
    {
        return EcartRepartition::where('motif', $motif->value)->sole();
    }

    /** Transfert parti : 30 chargés sortis du stock source (100 → 70). */
    private function enTransit(int $chargee = 30): TransfertLogistique
    {
        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->varianteId,
            'site_id' => $this->source->id,
            'qte_stock' => 100,
        ]);
        if ($this->cumpOuverture !== null) {
            ValorisationStockService::ouvrir(ProduitVariante::findOrFail($this->varianteId), (string) $this->cumpOuverture, 'Inventaire initial', 'Inventaire du 18/12/2026', 100, $this->admin);
        }

        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => StatutTransfert::CHARGEMENT,
        ]);
        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $chargee,
            'quantite_chargee' => $chargee,
        ]);

        TransfertLogistiqueService::avancerStatut($transfert);

        return $transfert->fresh();
    }

    /**
     * Réception validée avec sa répartition, puis accord (REGUL-002) sauf demande contraire.
     *
     * @param  list<array<string, mixed>>  $ecarts
     */
    private function recu(int $recue, array $ecarts = [], int $excedent = 0, bool $approuver = true): TransfertLogistique
    {
        $transfert = $this->enTransit();
        $this->ligne($transfert)->update(['quantite_recue' => $recue, 'ecart_type' => null, 'ecart_motif' => null]);

        TransfertLogistiqueService::avancerStatut($transfert->fresh(), ecarts: [array_filter([
            'id' => $this->ligne($transfert)->id,
            'ecarts' => $ecarts,
            'quantite_excedent' => $excedent ?: null,
            'commentaire_excedent' => $excedent ? 'Bidons en trop dans le camion' : null,
        ], fn ($v) => $v !== null)]);

        if ($approuver) {
            $transfert->fresh()->update(['validation_reception' => 'accord', 'validated_by' => $this->admin->id, 'validated_at' => now()]);
        }

        return $transfert->fresh();
    }

    private function recuAvecExcedent(int $excedent, bool $approuver = true): TransfertLogistique
    {
        return $this->recu(30, [], $excedent, $approuver);
    }

    /** Réception d'un achat au site source, au coût donné : change le CUMP (STK-021). */
    private function acheter(int $qte, float $prix): void
    {
        $entreprise = EntrepriseTierce::create(['organization_id' => $this->org->id, 'raison_sociale' => 'FOURNISSEUR '.Str::random(4)]);
        $fournisseur = Fournisseur::create(['organization_id' => $this->org->id, 'entreprise_tierce_id' => $entreprise->id, 'is_active' => true]);
        $commande = CommandeAchat::create([
            'organization_id' => $this->org->id,
            'site_id' => $this->source->id,
            'fournisseur_id' => $fournisseur->id,
            'total_commande' => $qte * $prix,
            'statut' => StatutCommandeAchat::VALIDEE,
            'validee_at' => now(),
        ]);
        $ligne = $commande->lignes()->create([
            'variante_id' => $this->varianteId,
            'qte' => $qte,
            'prix_achat_snapshot' => $prix,
            'total_ligne' => $qte * $prix,
            'libelle_snapshot' => 'Bidon',
        ]);

        app(ReceptionAchatService::class)->receptionner($commande->fresh(), $this->admin, [
            'date_reception' => now()->toDateString(),
            'lignes' => [['id' => $ligne->id, 'qte_recue' => $qte]],
        ]);
    }

    private function assertValorisation(int $quantite, float $valeur, float $cump): void
    {
        $v = VarianteValorisation::where('produit_variante_id', $this->varianteId)->sole();
        $this->assertSame($quantite, $v->quantite, 'quantité valorisée');
        $this->assertEqualsWithDelta($valeur, (float) $v->valeur, 0.001, 'valeur valorisée');
        $this->assertEqualsWithDelta($cump, (float) $v->cump, 0.0001, 'CUMP');
    }

    private function assertRapprochementSansEcart(): void
    {
        foreach (app(RapprochementValorisationService::class)->rapprocher($this->org->id) as $ligne) {
            $this->assertSame([], $ligne['ecarts'], implode(' ; ', $ligne['ecarts']));
        }
    }

    private function retourner(TransfertLogistique $transfert, int $quantite): void
    {
        TransfertRetourService::enregistrer(
            $transfert->fresh(),
            [['id' => $this->ligne($transfert)->id, 'quantite' => $quantite]],
            MotifRetourTransfert::ERREUR_CHARGEMENT,
        );
    }

    private function decider(TransfertLogistique $transfert, EcartRepartition $part, DecisionRegularisation $decision, int $quantite, ?string $commentaire = null, ?int $enAttente = null): TestResponse
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/ecarts/{$part->id}/regularisations", array_filter([
                'decision' => $decision->value,
                'quantite' => $quantite,
                'commentaire' => $commentaire,
                'en_attente' => $enAttente,
            ], fn ($v) => $v !== null));
    }

    private function compenser(TransfertLogistique $transfert, EcartRegularisation $decision, string $motif): TestResponse
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/regularisations/{$decision->id}/compensation", ['motif' => $motif]);
    }

    private function assertRefuse(callable $operation, string $cle): void
    {
        try {
            $operation();
            $this->fail('L\'opération aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($cle, $e->errors());
        }
    }

    private function assertAucuneRegularisation(): void
    {
        $this->assertSame(0, EcartRegularisation::count());
        $this->assertSame(0, MouvementStock::where('source_type', EcartRegularisation::class)->count());
    }

    private function assertInvalidationSansEffet(TransfertLogistique $transfert, int $source, int $destination): void
    {
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertSame([$source, $destination], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(EcartSaisie::STATUT_ACTIF, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole()->statut);
        $this->assertSame(0, TransfertActivite::where('action', 'reception_invalidee')->count());
    }
}
