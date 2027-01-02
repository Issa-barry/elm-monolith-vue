<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Features\ModuleFeature;
use App\Models\EcartSaisie;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\TransfertLogistiqueService;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\SensEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use App\Support\Stock\SaisieQuantites;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Écarts du chargement et de la réception d'un transfert branchés sur la qualification et le
 * journal, sur le web et par l'API (ADR 0081, lot 2).
 */
class EcartsTransfertTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Vehicule $vehicule;

    private User $admin;

    private string $varianteId;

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

        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Bidon', 'type' => 'fabricable'])->variantePrincipale()->first()->id;
        foreach ([[$this->source, 1000], [$this->destination, 0]] as [$site, $quantite]) {
            VarianteStock::create([
                'organization_id' => $this->org->id,
                'produit_variante_id' => $this->varianteId,
                'site_id' => $site->id,
                'qte_stock' => $quantite,
            ]);
        }

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($this->admin);
    }

    // ── Chargement ────────────────────────────────────────────────────────────

    public function test_le_chargement_web_qualifie_l_ecart_et_l_ecrit_au_journal_du_site_source(): void
    {
        $transfert = $this->enChargement(540);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 535,
            'ecarts' => [['motif' => 'deterioration', 'quantite' => 5]],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame('Détérioration 5', $this->ligne($transfert)->motif_ecart_chargement);

        $saisie = EcartSaisie::sole();
        $this->assertSame(EtapeEcart::CHARGEMENT_TRANSFERT, $saisie->etape);
        $this->assertSame([540, 535, -5], [$saisie->quantite_reference, $saisie->quantite_saisie, $saisie->ecart]);
        $this->assertSame($this->source->id, $saisie->site_id);
        $this->assertNull($saisie->site_origine_id);
        $this->assertSame([TraitementEcart::PERTE], $saisie->repartitions->pluck('traitement')->all());
    }

    public function test_l_api_envoie_la_repartition_avec_la_confirmation_du_depart(): void
    {
        $transfert = $this->enChargement(100);
        $livreur = $this->connecterLivreur($transfert);

        $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 104,
        ]]])->assertOk();

        $this->postJson(route('client.logistique.confirmer-depart', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'ajout_demande', 'quantite' => 4, 'commentaire' => 'Demandé par le dépôt']],
        ]]])->assertOk();

        $saisie = EcartSaisie::sole();
        $this->assertSame(SensEcart::SURPLUS, $saisie->sens);
        $this->assertSame(MotifEcart::AJOUT_DEMANDE, $saisie->repartitions->sole()->motif);
        $this->assertSame($livreur->id, $saisie->auteur_id);
    }

    public function test_l_api_refuse_une_repartition_impossible_au_depart(): void
    {
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);
        $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 96,
        ]]])->assertOk();

        $this->postJson(route('client.logistique.confirmer-depart', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'refus_client', 'quantite' => 4]],
        ]]])->assertStatus(422)
            ->assertJson(['message' => '« Bidon » : le motif « Refus du client » n\'est pas possible pour un Manquant (Chargement d\'un transfert).']);

        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
        $this->assertSame(0, EcartSaisie::count());
        $this->assertSame(0, MouvementStock::count());
    }

    // ── Réception ─────────────────────────────────────────────────────────────

    public function test_l_api_valide_la_reception_avec_son_motif_et_l_excedent(): void
    {
        $transfert = $this->enTransit(100);

        $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 95,
            'ecart_type' => 'surplus', // falsifié : jamais cru
        ]]])->assertOk();

        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'casse', 'quantite' => 5]],
            'quantite_excedent' => 1,
            'commentaire_excedent' => 'Un bidon d\'un autre lot',
        ]]])->assertOk();

        $ligne = $this->ligne($transfert);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertSame(TypeEcartLogistique::MANQUANT, $ligne->ecart_type);
        // Entrée à destination = reçu en bon état ; casse et excédent restent hors stock (D1, D16).
        $this->assertSame(95, (int) VarianteStock::where('site_id', $this->destination->id)->value('qte_stock'));

        $saisie = EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole();
        $this->assertSame([100, 95, -5, 1], [$saisie->quantite_reference, $saisie->quantite_saisie, $saisie->ecart, $saisie->quantite_excedent]);
        $this->assertSame($this->destination->id, $saisie->site_id);
        $this->assertSame($this->source->id, $saisie->site_origine_id);
        $this->assertSame(
            [MotifEcart::CASSE, MotifEcart::EXCEDENT_CONSTATE],
            $saisie->repartitions->pluck('motif')->all(),
        );
    }

    /** D8 révisée le 20/12/2026 : l'API refuse plusieurs motifs sur une ligne, même s'ils couvrent l'écart. */
    public function test_l_api_refuse_plusieurs_motifs_a_la_validation_de_la_reception(): void
    {
        $transfert = $this->enTransit(100);

        $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 95,
        ]]])->assertOk();

        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [
                ['motif' => 'casse', 'quantite' => 3],
                ['motif' => 'erreur_chargement', 'quantite' => 2],
            ],
        ]]])->assertStatus(422)->assertJsonValidationErrors(['lignes.0.ecarts' => 'Un seul motif par ligne']);

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(0, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->count());
    }

    public function test_l_api_refuse_plusieurs_motifs_a_la_confirmation_du_depart(): void
    {
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);

        $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 95,
        ]]])->assertOk();

        $this->postJson(route('client.logistique.confirmer-depart', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [
                ['motif' => 'non_prepare', 'quantite' => 3],
                ['motif' => 'deterioration', 'quantite' => 2],
            ],
        ]]])->assertStatus(422)->assertJsonValidationErrors(['lignes.0.ecarts' => 'Un seul motif par ligne']);

        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
        $this->assertSame(0, EcartSaisie::count());
    }

    /**
     * Contrat de l'écran web commun (lot 5, D8 révisée le 20/12/2026) : un seul motif et l'excédent
     * déclaré à part, envoyés avec la réception ; l'excédent reste hors stock (ECLOG-010).
     */
    public function test_la_reception_web_envoie_son_motif_et_l_excedent(): void
    {
        $transfert = $this->enTransit(100);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 95,
            'ecarts' => [
                ['motif' => 'erreur_chargement', 'quantite' => 5, 'commentaire' => 'Laissés au dépôt'],
            ],
            'quantite_excedent' => 4,
            'commentaire_excedent' => null,
        ]])->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertSame('Erreur de chargement 5 (Laissés au dépôt) ; Excédent constaté 4', $this->ligne($transfert)->ecart_motif);
        $this->assertSame(95, (int) VarianteStock::where('site_id', $this->destination->id)->value('qte_stock'));

        $saisie = EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole();
        $this->assertSame([100, 95, -5, 4], [$saisie->quantite_reference, $saisie->quantite_saisie, $saisie->ecart, $saisie->quantite_excedent]);
        $this->assertSame(
            [[MotifEcart::ERREUR_CHARGEMENT, 5, 'Laissés au dépôt'], [MotifEcart::EXCEDENT_CONSTATE, 4, null]],
            $saisie->repartitions->map(fn ($p) => [$p->motif, $p->quantite, $p->commentaire])->all(),
        );
        $this->assertSame(TraitementEcart::A_REGULARISER, $saisie->repartitions->last()->traitement);
    }

    public function test_la_reception_web_refuse_plusieurs_motifs_sur_une_ligne(): void
    {
        $transfert = $this->enTransit(100);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 95,
            'ecarts' => [
                ['motif' => 'casse', 'quantite' => 3],
                ['motif' => 'erreur_chargement', 'quantite' => 2],
            ],
        ]])->assertSessionHasErrors(['lignes.0.ecarts' => 'Un seul motif par ligne : choisissez le motif de l\'écart dans la liste.']);

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(0, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->count());
    }

    public function test_la_reception_est_bornee_au_charge_par_l_api(): void
    {
        $transfert = $this->enTransit(100);

        $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 103,
            'ecart_motif' => 'Trois en trop',
        ]]])->assertOk();

        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert))
            ->assertStatus(422);

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(0, (int) VarianteStock::where('site_id', $this->destination->id)->value('qte_stock'));
    }

    /** JOURNAL-002 : la réception invalidée passe au statut remplacé ; la nouvelle est un nouveau passage. */
    public function test_une_reception_invalidee_est_remplacee_au_journal(): void
    {
        $transfert = $this->enTransit(100);
        $this->receptionner($transfert, 90, [['motif' => 'casse', 'quantite' => 10]]);

        $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider'])
            ->assertRedirect("/backoffice/logistique/{$transfert->id}");
        $this->receptionner($transfert, 98, [['motif' => 'casse', 'quantite' => 2]]);

        $saisies = EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->orderBy('passage')->get();
        $this->assertSame([1, 2], $saisies->pluck('passage')->all());
        $this->assertSame([EcartSaisie::STATUT_REMPLACE, EcartSaisie::STATUT_ACTIF], $saisies->pluck('statut')->all());
        $this->assertSame($this->admin->id, $saisies[0]->annule_par_id);
        $this->assertSame(98, (int) VarianteStock::where('site_id', $this->destination->id)->value('qte_stock'));
    }

    public function test_l_invalidation_par_l_api_remplace_aussi_la_saisie(): void
    {
        $transfert = $this->enTransit(100);
        $this->receptionner($transfert, 100);

        $this->postJson(route('api.backoffice.logistique.transferts.validation-admin', $transfert), ['decision' => 'invalider'])->assertOk();

        $this->assertSame(EcartSaisie::STATUT_REMPLACE, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole()->statut);
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    /** Deux réceptions ont lu le transfert en livraison : une seule saisie active, une seule entrée. */
    public function test_deux_receptions_simultanees_ne_laissent_qu_une_saisie_et_une_entree(): void
    {
        $transfert = $this->enTransit(100);
        $premiere = $transfert->fresh();
        $seconde = $transfert->fresh();

        TransfertLogistiqueService::avancerStatut($premiere, StatutTransfert::TRANSIT, [$this->reception($transfert, 100)], $this->destination->id);

        try {
            TransfertLogistiqueService::avancerStatut($seconde, StatutTransfert::TRANSIT, [$this->reception($transfert, 90, [['motif' => 'casse', 'quantite' => 10]])], $this->destination->id);
            $this->fail('La seconde réception aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertSame([SaisieQuantites::MESSAGE_ETAPE_CHANGEE], $e->errors()['statut']);
        }

        $this->assertSame(1, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->count());
        $this->assertSame(SensEcart::CONFORME, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole()->sens);
        $this->assertSame(1, MouvementStock::where('site_id', $this->destination->id)->where('type', 'entree')->count());
        $this->assertSame(100, (int) VarianteStock::where('site_id', $this->destination->id)->value('qte_stock'));
    }

    /** Un ancien client (motif libre) reste accepté ; son type n'est jamais cru. */
    public function test_l_ancienne_reception_par_l_api_reste_acceptee(): void
    {
        $transfert = $this->enTransit(100);

        $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 97,
            'ecart_type' => 'casse',
            'ecart_motif' => 'Bidons fendus',
        ]]])->assertOk();
        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert))->assertOk();

        $this->assertSame(TypeEcartLogistique::MANQUANT, $this->ligne($transfert)->ecart_type);
        $part = EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole()->repartitions->sole();
        $this->assertSame([MotifEcart::CASSE, 3, 'Bidons fendus'], [$part->motif, $part->quantite, $part->commentaire]);
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function site(string $nom): Site
    {
        return Site::create([
            'organization_id' => $this->org->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    private function enChargement(int $demandee): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => StatutTransfert::CHARGEMENT,
            'created_by' => $this->admin->id,
        ]);
        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $demandee,
        ]);

        return $transfert->fresh();
    }

    private function enTransit(int $quantite): TransfertLogistique
    {
        $transfert = $this->enChargement($quantite);
        TransfertLogistiqueService::avancerStatut($transfert, StatutTransfert::CHARGEMENT, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => $quantite,
            'ecarts' => [],
        ]]);

        return $transfert->fresh();
    }

    /** @param list<array<string, mixed>> $ecarts */
    private function reception(TransfertLogistique $transfert, int $recue, array $ecarts = []): array
    {
        return ['id' => $this->ligne($transfert)->id, 'quantite_recue' => $recue, 'ecarts' => $ecarts];
    }

    /** @param list<array<string, mixed>> $ecarts */
    private function receptionner(TransfertLogistique $transfert, int $recue, array $ecarts = []): void
    {
        $this->poster($transfert, [$this->reception($transfert, $recue, $ecarts)])->assertSessionHasNoErrors();
    }

    private function ligne(TransfertLogistique $transfert): TransfertLigne
    {
        return $transfert->lignes()->sole();
    }

    private function poster(TransfertLogistique $transfert, array $lignes)
    {
        return $this->post(route('logistique.statut.avancer', $transfert), [
            'destination_attendue_id' => $transfert->fresh()->site_destination_id,
            'lignes' => $lignes,
        ]);
    }

    private function connecterLivreur(TransfertLogistique $transfert): User
    {
        $equipe = EquipeLivraison::create([
            'organization_id' => $this->org->id,
            'vehicule_id' => $this->vehicule->id,
            'nom' => 'Équipe',
            'is_active' => true,
        ]);
        $transfert->update(['equipe_livraison_id' => $equipe->id]);

        $compte = User::factory()->create(['organization_id' => $this->org->id]);
        $livreur = Livreur::factory()->create(['organization_id' => $this->org->id]);
        Livreur::whereKey($livreur->id)->update(['user_id' => $compte->id]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $livreur->id, 'role' => 'chauffeur', 'ordre' => 0]);
        Sanctum::actingAs($compte);

        return $compte;
    }
}
