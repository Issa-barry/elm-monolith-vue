<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutTransfert;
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
use App\Support\Logistique\SaisieEcartsApi;
use App\Support\Stock\Ecarts\EtapeEcart;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Contrat des écarts d'un transfert par l'API (ADR 0081, lot 6) : motifs, références et plafonds
 * exposés dans le détail, ancien format tracé puis refusé par le contrôle strict, contenu de la
 * répartition toujours contrôlé, double envoi et isolation entre organisations.
 */
class EcartsTransfertApiTest extends TestCase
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
        $this->source = $this->site($this->org, 'Source');
        $this->destination = $this->site($this->org, 'Destination');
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

        $this->admin = $this->administrateur($this->org, $this->destination);
        Sanctum::actingAs($this->admin);
    }

    // ── Détail exposé aux applications ────────────────────────────────────────

    public function test_le_detail_expose_les_motifs_la_reference_et_le_plafond_de_chaque_etape(): void
    {
        $transfert = $this->enTransit(100, 96, [['motif' => 'casse', 'quantite' => 4]]);
        $transfert->lignes()->sole()->update(['quantite_retournee' => 6]);

        $reponse = $this->getJson(route('api.backoffice.logistique.transferts.show', $transfert))->assertOk();

        $this->assertSame(
            // Gardé pour les anciennes applications, toujours faux (ECLOG-005 révisée le 20/12/2026).
            ['value' => 'autre', 'label' => 'Autre', 'commentaire_obligatoire' => false],
            collect($reponse->json('motifs_ecart.reception_transfert.manquant'))->firstWhere('value', 'autre'),
        );
        $this->assertContains('casse', array_column($reponse->json('motifs_ecart.chargement_transfert.manquant'), 'value'));
        $this->assertNotContains('excedent_constate', array_column($reponse->json('motifs_ecart.reception_transfert.surplus'), 'value'));

        $ecarts = $reponse->json('lignes.0.ecarts');
        $this->assertSame(['reference' => 100, 'plafond' => null], array_intersect_key($ecarts['chargement'], ['reference' => 0, 'plafond' => 0]));
        $this->assertSame([90, 90], [$ecarts['reception']['reference'], $ecarts['reception']['plafond']]);
        $this->assertSame('manquant', $ecarts['chargement']['ecart']['sens']);
        $this->assertSame(-4, $ecarts['chargement']['ecart']['ecart']);
        $this->assertSame([['motif' => 'casse', 'label' => 'Casse', 'quantite' => 4, 'commentaire' => null]], $ecarts['chargement']['ecart']['motifs']);
        $this->assertNull($ecarts['reception']['ecart']);
    }

    public function test_le_detail_renvoie_le_motif_et_l_excedent_de_la_reception(): void
    {
        $transfert = $this->enTransit(100);
        $this->saisirReception($transfert, 95)->assertOk();
        $this->validerReception($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [
                ['motif' => 'autre', 'quantite' => 5, 'commentaire' => 'Comptés deux fois'],
            ],
            'quantite_excedent' => 4,
            'commentaire_excedent' => 'Lot voisin',
        ]])->assertOk();

        $ecart = $this->getJson(route('api.backoffice.logistique.transferts.show', $transfert))->assertOk()->json('lignes.0.ecarts.reception.ecart');

        $this->assertSame(['manquant', 95, -5], [$ecart['sens'], $ecart['quantite_saisie'], $ecart['ecart']]);
        $this->assertSame([['autre', 5, 'Comptés deux fois']], array_map(fn ($m) => [$m['motif'], $m['quantite'], $m['commentaire']], $ecart['motifs']));
        $this->assertSame([
            'quantite' => 4,
            'commentaire' => 'Lot voisin',
            'motif' => 'excedent_constate',
            'motif_label' => 'Excédent constaté',
            'traitement_propose' => null,
            'traitement_propose_label' => null,
        ], $ecart['excedent']);
    }

    // ── Surplus saisi dans le reçu (révision du 20/12/2026) ───────────────────

    public function test_le_detail_expose_les_traitements_du_surplus(): void
    {
        $reponse = $this->getJson(route('api.backoffice.logistique.transferts.show', $this->enTransit(10)))->assertOk();

        $this->assertSame(['erreur_chargement', 'erreur_comptage', 'autre'], array_column($reponse->json('motifs_ecart.reception_transfert.surplus'), 'value'));
        $this->assertSame([
            ['value' => 'conserver', 'label' => 'Conserver à destination', 'commentaire_obligatoire' => false],
            ['value' => 'retourner', 'label' => 'Retourner au site source', 'commentaire_obligatoire' => false],
            ['value' => 'classer', 'label' => 'Classer sans suite', 'commentaire_obligatoire' => true],
        ], $reponse->json('traitements_surplus'));
    }

    public function test_un_surplus_saisi_dans_le_recu_par_l_application_reste_hors_stock(): void
    {
        $transfert = $this->enTransit(10);
        // Le reçu brut est enregistré tel quel, puis plafonné à la validation : le surplus est calculé.
        $this->saisirReception($transfert, 12)->assertOk();
        $this->validerReception($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'erreur_chargement', 'quantite' => 2]],
            'traitement_surplus' => 'retourner',
        ]])->assertOk();

        $this->assertSame(10, $this->ligne($transfert)->quantite_recue);
        $this->assertSame(10, (int) VarianteStock::where('site_id', $this->destination->id)->value('qte_stock'));

        $ecart = $this->getJson(route('api.backoffice.logistique.transferts.show', $transfert))->assertOk()->json('lignes.0.ecarts.reception.ecart');
        $this->assertSame([], $ecart['motifs']);
        $this->assertSame(
            [2, 'erreur_chargement', 'retourner'],
            [$ecart['excedent']['quantite'], $ecart['excedent']['motif'], $ecart['excedent']['traitement_propose']],
        );
    }

    public function test_un_surplus_saisi_par_l_application_sans_traitement_est_refuse(): void
    {
        $transfert = $this->enTransit(10);
        $this->saisirReception($transfert, 12)->assertOk();

        $reponse = $this->validerReception($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'erreur_chargement', 'quantite' => 2]],
        ]])->assertStatus(422);

        $this->assertStringContainsString('choisissez le traitement du surplus (+2)', (string) $reponse->json('message'));
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    public function test_le_detail_du_livreur_expose_les_motifs_et_la_reference_du_chargement(): void
    {
        $transfert = $this->enChargement(80);
        $this->connecterLivreur($transfert);

        $reponse = $this->getJson(route('client.logistique.show', $transfert))->assertOk();

        $this->assertNotEmpty($reponse->json('motifs_ecart.chargement_transfert.manquant'));
        $this->assertSame(80, $reponse->json('lignes.0.ecarts.chargement.reference'));
        $this->assertNull($reponse->json('lignes.0.ecarts.reception.reference'));
    }

    public function test_la_liste_n_expose_ni_motifs_ni_ecarts(): void
    {
        $this->enChargement(80);

        $reponse = $this->getJson(route('api.backoffice.logistique.transferts.index'))->assertOk();

        $this->assertStringNotContainsString('motifs_ecart', $reponse->getContent());
        $this->assertStringNotContainsString('"ecarts"', $reponse->getContent());
    }

    // ── Sans contrôle strict : ancien format accepté et tracé ────────────────

    public function test_sans_controle_strict_l_ancien_format_est_accepte_et_trace(): void
    {
        Log::spy();
        $transfert = $this->enTransit(100);

        $this->saisirReception($transfert, 97, ['ecart_type' => 'casse', 'ecart_motif' => 'Bidons fendus'])->assertOk();
        $this->validerReception($transfert)->assertOk();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        Log::shouldHaveReceived('warning')->with(SaisieEcartsApi::TRACE_ANCIEN_FORMAT, Mockery::on(fn (array $c) => $c['etape'] === 'reception' && $c['transfert_id'] === $transfert->id))->twice();
    }

    public function test_sans_controle_strict_un_depart_sans_repartition_est_converti_et_trace(): void
    {
        Log::spy();
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);

        $this->saisirChargement($transfert, 98, ['motif_ecart_chargement' => 'Deux bidons percés'])->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert))->assertOk();

        $part = EcartSaisie::sole()->repartitions->sole();
        $this->assertSame(['autre', 2, 'Deux bidons percés'], [$part->motif->value, $part->quantite, $part->commentaire]);
        Log::shouldHaveReceived('warning')->with(SaisieEcartsApi::TRACE_ANCIEN_FORMAT, Mockery::on(fn (array $c) => $c['etape'] === 'chargement'))->twice();
    }

    public function test_un_envoi_au_nouveau_format_n_est_pas_trace(): void
    {
        Log::spy();
        $transfert = $this->enTransit(100);

        $this->saisirReception($transfert, 98)->assertOk();
        $this->validerReception($transfert, [['id' => $this->ligne($transfert)->id, 'ecarts' => [['motif' => 'casse', 'quantite' => 2]]]])->assertOk();

        Log::shouldNotHaveReceived('warning', [SaisieEcartsApi::TRACE_ANCIEN_FORMAT, Mockery::any()]);
    }

    // ── Contrôle strict ───────────────────────────────────────────────────────

    public function test_le_controle_strict_refuse_un_depart_avec_ecart_sans_repartition(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);
        $this->saisirChargement($transfert, 97)->assertOk();

        $this->postJson(route('client.logistique.confirmer-depart', $transfert))
            ->assertStatus(422)
            ->assertExactJson([
                'message' => SaisieEcartsApi::messageValidation('Bidon', -3),
                'code' => SaisieEcartsApi::CODE_APPLICATION_A_METTRE_A_JOUR,
            ]);

        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
        $this->assertSame(0, EcartSaisie::count());
        $this->assertSame(0, MouvementStock::count());
    }

    public function test_le_controle_strict_refuse_une_reception_avec_ecart_sans_repartition(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enTransit(100);
        $this->saisirReception($transfert, 98)->assertOk();

        $this->validerReception($transfert, [['id' => $this->ligne($transfert)->id]])
            ->assertStatus(422)
            ->assertJson(['code' => SaisieEcartsApi::CODE_APPLICATION_A_METTRE_A_JOUR]);

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(0, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->count());
    }

    public function test_le_controle_strict_accepte_une_ligne_conforme_sans_repartition(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);
        $this->saisirChargement($transfert, 100)->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert))->assertOk();

        Sanctum::actingAs($this->admin);
        $this->saisirReception($transfert, 100, ['ecart_type' => 'conforme'])->assertOk();
        $this->validerReception($transfert)->assertOk();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
    }

    public function test_le_controle_strict_verifie_toujours_le_contenu_du_motif(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enTransit(100);
        $this->saisirReception($transfert, 95)->assertOk();

        $reponse = $this->validerReception($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'casse', 'quantite' => 3]],
        ]])->assertStatus(422);

        $this->assertStringContainsString('les motifs couvrent 3 sur un écart de -5', $reponse->json('message'));
        $this->assertArrayNotHasKey('code', $reponse->json());
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    public function test_le_controle_strict_accepte_autre_sans_commentaire(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enTransit(100);
        $this->saisirReception($transfert, 95)->assertOk();

        $this->validerReception($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'autre', 'quantite' => 5]],
        ]])->assertOk();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
    }

    public function test_le_controle_strict_accepte_le_nouveau_format_complet(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);
        $this->saisirChargement($transfert, 98)->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'casse', 'quantite' => 2]],
        ]]])->assertOk();

        Sanctum::actingAs($this->admin);
        $this->saisirReception($transfert, 98)->assertOk();
        $this->validerReception($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [],
            'quantite_excedent' => 1,
        ]])->assertOk();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertSame(1, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole()->quantite_excedent);
    }

    public function test_le_controle_strict_refuse_un_motif_aux_enregistrements_intermediaires(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);

        $this->saisirChargement($transfert, 97, ['motif_ecart_chargement' => 'Casse'])
            ->assertStatus(422)
            ->assertExactJson(['message' => SaisieEcartsApi::MESSAGE_BROUILLON, 'code' => SaisieEcartsApi::CODE_APPLICATION_A_METTRE_A_JOUR]);
        $this->assertNull($this->ligne($transfert)->quantite_chargee);

        $this->saisirChargement($transfert, 97)->assertOk();
        $this->assertSame(97, $this->ligne($transfert)->quantite_chargee);
    }

    public function test_le_controle_strict_refuse_un_type_ou_un_motif_a_la_saisie_de_la_reception(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enTransit(100);

        $this->saisirReception($transfert, 97, ['ecart_type' => 'manquant'])
            ->assertStatus(422)->assertJson(['code' => SaisieEcartsApi::CODE_APPLICATION_A_METTRE_A_JOUR]);
        $this->saisirReception($transfert, 97, ['ecart_motif' => 'Casse'])
            ->assertStatus(422)->assertJson(['code' => SaisieEcartsApi::CODE_APPLICATION_A_METTRE_A_JOUR]);
        $this->assertNull($this->ligne($transfert)->quantite_recue);

        $this->saisirReception($transfert, 97)->assertOk();
        $this->assertSame(97, $this->ligne($transfert)->quantite_recue);
    }

    public function test_le_controle_strict_ne_touche_pas_le_web(): void
    {
        config(['logistique.ecarts_api_stricts' => true]);
        $transfert = $this->enChargement(100);
        $this->actingAs($this->admin);

        $this->post(route('logistique.statut.avancer', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 97,
            'ecarts' => [['motif' => 'casse', 'quantite' => 3]],
        ]]])->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    // ── Double envoi ──────────────────────────────────────────────────────────

    public function test_une_double_confirmation_du_depart_n_ecrit_qu_une_fois(): void
    {
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);
        $this->saisirChargement($transfert, 98)->assertOk();
        $envoi = ['lignes' => [['id' => $this->ligne($transfert)->id, 'ecarts' => [['motif' => 'casse', 'quantite' => 2]]]]];

        $this->postJson(route('client.logistique.confirmer-depart', $transfert), $envoi)->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert), $envoi)->assertStatus(422);

        // Une seule sortie : 98 chargés + 2 cassés au chargement (ECLOG-008).
        $this->assertSame(1, EcartSaisie::count());
        $this->assertSame(900, (int) VarianteStock::where('site_id', $this->source->id)->value('qte_stock'));
    }

    public function test_une_double_validation_de_la_reception_n_ecrit_qu_une_fois(): void
    {
        $transfert = $this->enTransit(100);
        $this->saisirReception($transfert, 98)->assertOk();
        $envoi = [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'casse', 'quantite' => 2]],
            'quantite_excedent' => 3,
        ]];

        $this->validerReception($transfert, $envoi)->assertOk();
        $this->validerReception($transfert, $envoi)->assertStatus(422);

        $saisie = EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->sole();
        $this->assertSame(3, $saisie->quantite_excedent);
        $this->assertSame(98, (int) VarianteStock::where('site_id', $this->destination->id)->value('qte_stock'));
    }

    // ── Isolation entre organisations ─────────────────────────────────────────

    public function test_une_autre_organisation_ne_lit_ni_ne_valide_le_transfert(): void
    {
        $transfert = $this->enTransit(100);
        $this->saisirReception($transfert, 98)->assertOk();

        $autreOrg = Organization::factory()->create();
        Feature::for($autreOrg)->activate(ModuleFeature::LOGISTIQUE);
        Sanctum::actingAs($this->administrateur($autreOrg, $this->site($autreOrg, 'Ailleurs')));

        $detail = $this->getJson(route('api.backoffice.logistique.transferts.show', $transfert));
        $this->assertContains($detail->status(), [403, 404]);
        $this->assertStringNotContainsString('motifs_ecart', $detail->getContent());

        $validation = $this->validerReception($transfert, [['id' => $this->ligne($transfert)->id, 'ecarts' => [['motif' => 'casse', 'quantite' => 2]]]]);
        $this->assertContains($validation->status(), [403, 404]);

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(0, EcartSaisie::where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)->count());
    }

    public function test_un_livreur_d_une_autre_organisation_ne_lit_ni_ne_confirme_le_depart(): void
    {
        $transfert = $this->enChargement(100);
        $autre = $this->enChargement(100, $this->autreOrganisation());
        $this->connecterLivreur($autre);

        $this->assertContains($this->getJson(route('client.logistique.show', $transfert))->status(), [403, 404]);
        $this->assertContains($this->postJson(route('client.logistique.confirmer-depart', $transfert))->status(), [403, 404]);
        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function site(Organization $org, string $nom): Site
    {
        return Site::create([
            'organization_id' => $org->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    private function administrateur(Organization $org, Site $site): User
    {
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole('admin_entreprise');
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    /** @return array{org: Organization, source: Site, destination: Site, vehicule: Vehicule, variante: string} */
    private function autreOrganisation(): array
    {
        $org = Organization::factory()->create();
        Feature::for($org)->activate(ModuleFeature::LOGISTIQUE);

        return [
            'org' => $org,
            'source' => $this->site($org, 'Source B'),
            'destination' => $this->site($org, 'Destination B'),
            'vehicule' => Vehicule::factory()->create(['organization_id' => $org->id, 'livraison_vente' => false, 'livraison_logistique' => true, 'is_active' => true]),
            'variante' => $this->makeProduitAvecVariante($org, ['nom' => 'Bidon B'])->variantePrincipale()->first()->id,
        ];
    }

    /** @param ?array{org: Organization, source: Site, destination: Site, vehicule: Vehicule, variante: string} $ailleurs */
    private function enChargement(int $demandee, ?array $ailleurs = null): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $ailleurs['org']->id ?? $this->org->id,
            'site_source_id' => $ailleurs['source']->id ?? $this->source->id,
            'site_destination_id' => $ailleurs['destination']->id ?? $this->destination->id,
            'vehicule_id' => $ailleurs['vehicule']->id ?? $this->vehicule->id,
            'statut' => StatutTransfert::CHARGEMENT,
            'created_by' => $this->admin->id,
        ]);
        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $ailleurs['variante'] ?? $this->varianteId,
            'quantite_demandee' => $demandee,
        ]);

        return $transfert->fresh();
    }

    /** @param list<array<string, mixed>> $ecarts */
    private function enTransit(int $demandee, ?int $chargee = null, array $ecarts = []): TransfertLogistique
    {
        $transfert = $this->enChargement($demandee);
        TransfertLogistiqueService::avancerStatut($transfert, StatutTransfert::CHARGEMENT, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => $chargee ?? $demandee,
            'ecarts' => $ecarts,
        ]]);

        return $transfert->fresh();
    }

    private function ligne(TransfertLogistique $transfert): TransfertLigne
    {
        return $transfert->lignes()->sole();
    }

    /** @param array<string, mixed> $champs */
    private function saisirChargement(TransfertLogistique $transfert, int $chargee, array $champs = []): TestResponse
    {
        return $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => $chargee,
            ...$champs,
        ]]]);
    }

    /** @param array<string, mixed> $champs */
    private function saisirReception(TransfertLogistique $transfert, int $recue, array $champs = []): TestResponse
    {
        return $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), [
            'destination_attendue_id' => $transfert->site_destination_id,
            'lignes' => [['id' => $this->ligne($transfert)->id, 'quantite_recue' => $recue, ...$champs]],
        ]);
    }

    /** @param ?list<array<string, mixed>> $lignes */
    private function validerReception(TransfertLogistique $transfert, ?array $lignes = null): TestResponse
    {
        return $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), [
            'destination_attendue_id' => $transfert->site_destination_id,
            ...($lignes !== null ? ['lignes' => $lignes] : []),
        ]);
    }

    private function connecterLivreur(TransfertLogistique $transfert): User
    {
        $equipe = EquipeLivraison::create([
            'organization_id' => $transfert->organization_id,
            'vehicule_id' => $transfert->vehicule_id,
            'nom' => 'Équipe',
            'is_active' => true,
        ]);
        $transfert->update(['equipe_livraison_id' => $equipe->id]);

        $compte = User::factory()->create(['organization_id' => $transfert->organization_id]);
        $livreur = Livreur::factory()->create(['organization_id' => $transfert->organization_id]);
        Livreur::whereKey($livreur->id)->update(['user_id' => $compte->id]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $livreur->id, 'role' => 'chauffeur', 'ordre' => 0]);
        Sanctum::actingAs($compte);

        return $compte;
    }
}
