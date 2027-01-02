<?php

namespace Tests\Feature\Stock;

use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\Categorie;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\EcartRegularisation;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\CommandeVenteService;
use App\Services\TransfertLogistiqueService;
use App\Services\Vehicules\BlocageSurplusVehiculeService;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Un surplus de réception non régularisé bloque le véhicule, et lui seul, pour tout nouveau
 * chargement (ADR 0081, révision du 21/12/2026) : création et démarrage, transfert et vente, web et
 * applications. Le blocage tombe avec le dernier surplus traité ; l'encaissement n'est pas concerné
 * (SurplusReceptionVenteTest).
 */
class BlocageSurplusVehiculeTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Vehicule $vehicule;

    private User $admin;

    private Categorie $categorie;

    private Produit $produit;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        foreach (ModuleFeature::ALL as $module) {
            Feature::for($this->org)->activate($module);
        }
        $this->source = $this->site('Source');
        $this->destination = $this->site('Destination');
        $this->categorie = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Eau']);
        $this->vehicule = $this->vehicule();
        $this->produit = $this->makeProduitAvecVariante($this->org, ['nom' => 'Bidon', 'categorie_id' => $this->categorie->id], ['prix_vente' => 5000]);
        $this->varianteId = $this->produit->variantePrincipale()->first()->id;
        foreach ([$this->source, $this->destination] as $site) {
            VarianteStock::create([
                'organization_id' => $this->org->id,
                'produit_variante_id' => $this->varianteId,
                'site_id' => $site->id,
                'qte_stock' => 1000,
            ]);
        }
        Parametre::setVentesAutoriserStockNegatif($this->org->id, true);

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($this->admin);
    }

    // ── Transferts ────────────────────────────────────────────────────────────

    public function test_un_surplus_en_attente_bloque_un_nouveau_transfert_puis_l_approbation_libere_le_vehicule(): void
    {
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);

        // Avant l'approbation : aucune régularisation (REGUL-002) et véhicule bloqué.
        $this->creerTransfert($this->vehicule)->assertSessionHasErrors(['vehicule_id' => $this->message($transfert)]);
        $this->assertSame(0, EcartRegularisation::count());
        $this->assertSame(1, TransfertLogistique::count());

        $this->approuver($transfert)->assertSessionHasNoErrors();

        $this->creerTransfert($this->vehicule)->assertSessionHasNoErrors();
        $this->assertSame(2, TransfertLogistique::count());
    }

    public function test_un_surplus_renvoye_bloque_jusqu_a_la_confirmation_de_son_arrivee(): void
    {
        $transfert = $this->recuAvecSurplus(TraitementSurplus::RETOURNER);
        $this->approuver($transfert)->assertSessionHasNoErrors();

        $this->creerTransfert($this->vehicule)->assertSessionHasErrors(['vehicule_id' => $this->message($transfert)]);

        $this->post("/backoffice/logistique/{$transfert->id}/regularisations/".EcartRegularisation::sole()->id.'/arrivee')->assertSessionHasNoErrors();

        $this->creerTransfert($this->vehicule)->assertSessionHasNoErrors();
    }

    public function test_plusieurs_surplus_bloquent_jusqu_au_dernier_regularise(): void
    {
        $premier = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);
        $this->travel(1)->minutes();
        $second = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);

        $this->assertSame(
            "Chargement impossible : ce véhicule possède des surplus qui n'ont pas encore été régularisés, provenant du transfert {$premier->reference} et du transfert {$second->reference}. Veuillez régulariser ces écarts avant de procéder à un nouveau chargement.",
            BlocageSurplusVehiculeService::message($this->org->id, $this->vehicule->id),
        );

        $this->approuver($premier);
        $this->creerTransfert($this->vehicule)->assertSessionHasErrors(['vehicule_id' => $this->message($second)]);

        $this->approuver($second);
        $this->creerTransfert($this->vehicule)->assertSessionHasNoErrors();
    }

    public function test_les_autres_vehicules_continuent_de_charger(): void
    {
        $this->recuAvecSurplus(TraitementSurplus::CONSERVER);
        $autre = $this->vehicule();

        $this->creerTransfert($autre)->assertSessionHasNoErrors();
        $this->assertNull(BlocageSurplusVehiculeService::message($this->org->id, $autre->id));
    }

    public function test_sans_surplus_ou_reception_en_manque_le_vehicule_reste_libre(): void
    {
        $this->recuAvecSurplus(null, 30);
        $this->recuAvecSurplus(null, 28);

        $this->assertNull(BlocageSurplusVehiculeService::message($this->org->id, $this->vehicule->id));
    }

    public function test_le_vehicule_bloque_reste_propose_avec_la_raison(): void
    {
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);
        $autre = $this->vehicule();
        $attendu = [$this->vehicule->id => $this->message($transfert), $autre->id => null];
        ksort($attendu);
        $verifier = fn (string $cle) => fn (AssertableInertia $page) => $page->where($cle, function ($vehicules) use ($attendu) {
            $lus = collect($vehicules)->pluck('blocage_surplus', 'id')->all();
            ksort($lus);

            return $lus === $attendu;
        });

        $this->get(route('logistique.create'))->assertInertia($verifier('vehicules'));
        $this->get(route('ventes.create'))->assertInertia($verifier('vehicules'));
        $this->get(route('pdv.index'))->assertInertia($verifier('vehicules'));
    }

    public function test_un_transfert_cree_avant_le_surplus_ne_demarre_pas_son_chargement(): void
    {
        $this->creerTransfert($this->vehicule)->assertSessionHasNoErrors();
        $prepare = TransfertLogistique::sole();
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);

        $this->post("/backoffice/logistique/{$prepare->id}/statut/avancer")->assertSessionHasErrors(['statut' => $this->message($transfert)]);
        $this->assertSame(StatutTransfert::BROUILLON, $prepare->fresh()->statut);

        $this->approuver($transfert);
        $this->post("/backoffice/logistique/{$prepare->id}/statut/avancer")->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfert::CHARGEMENT, $prepare->fresh()->statut);
    }

    public function test_un_chargement_deja_commence_peut_partir(): void
    {
        $enCours = $this->transfertEnChargement();
        $this->recuAvecSurplus(TraitementSurplus::CONSERVER);

        TransfertLogistiqueService::avancerStatut($enCours);

        $this->assertSame(StatutTransfert::TRANSIT, $enCours->fresh()->statut);
    }

    public function test_un_transfert_ne_peut_pas_etre_modifie_vers_un_vehicule_bloque(): void
    {
        $autre = $this->vehicule();
        $this->creerTransfert($autre)->assertSessionHasNoErrors();
        $brouillon = TransfertLogistique::sole();
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);

        $this->put("/backoffice/logistique/{$brouillon->id}", $this->donneesTransfert($this->vehicule))
            ->assertSessionHasErrors(['vehicule_id' => $this->message($transfert)]);
        $this->assertSame($autre->id, $brouillon->fresh()->vehicule_id);
    }

    // ── Applications mobiles ──────────────────────────────────────────────────

    public function test_l_application_pro_ne_cree_pas_de_transfert_avec_un_vehicule_bloque(): void
    {
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);
        Sanctum::actingAs($this->admin);
        $donnees = ['site_source_id' => $this->source->id, ...$this->donneesTransfert($this->vehicule)];

        $this->postJson('/api/v1/backoffice/logistique/transferts', $donnees)
            ->assertStatus(422)
            ->assertJsonPath('errors.vehicule_id.0', $this->message($transfert));
        $this->assertSame(1, TransfertLogistique::count());

        $this->postJson('/api/v1/backoffice/logistique/transferts', [...$donnees, 'vehicule_id' => $this->vehicule()->id])->assertCreated();
    }

    public function test_l_application_pro_recoit_la_raison_du_blocage_avec_la_liste_des_vehicules(): void
    {
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);
        $autre = $this->vehicule();
        Sanctum::actingAs($this->admin);
        $lire = fn () => $this->getJson('/api/v1/backoffice/logistique/ressources')->assertOk()->json('vehicules');

        $vehicules = collect($lire())->keyBy('id');
        $this->assertCount(2, $vehicules);
        $this->assertSame(['id', 'nom_vehicule', 'immatriculation', 'blocage_surplus'], array_keys($vehicules[$autre->id]));
        $this->assertSame($this->message($transfert), $vehicules[$this->vehicule->id]['blocage_surplus']);
        $this->assertNull($vehicules[$autre->id]['blocage_surplus']);

        $this->actingAs($this->admin);
        $this->approuver($transfert)->assertSessionHasNoErrors();
        Sanctum::actingAs($this->admin);

        $this->assertSame([null, null], array_column($lire(), 'blocage_surplus'));
    }

    public function test_l_application_livreur_ne_demarre_pas_le_chargement_d_un_vehicule_bloque(): void
    {
        $compte = User::factory()->create(['organization_id' => $this->org->id, 'telephone' => '+224620000777']);
        $livreur = Livreur::factory()->create(['organization_id' => $this->org->id, 'telephone' => '+224620000777', 'user_id' => $compte->id, 'is_active' => true]);
        $equipe = EquipeLivraison::where('vehicule_id', $this->vehicule->id)->sole();
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $livreur->id, 'role' => 'chauffeur', 'montant_par_pack' => 0, 'ordre' => 1]);

        $this->creerTransfert($this->vehicule, ['equipe_livraison_id' => $equipe->id])->assertSessionHasNoErrors();
        $prepare = TransfertLogistique::sole();
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);

        Sanctum::actingAs($compte);
        $this->postJson("/api/v1/mobile/livraisons-transferts/{$prepare->id}/demarrer-chargement")
            ->assertStatus(422)
            ->assertExactJson(['message' => $this->message($transfert)]);
        $this->assertSame(StatutTransfert::BROUILLON, $prepare->fresh()->statut);
    }

    // ── Ventes ────────────────────────────────────────────────────────────────

    public function test_un_surplus_de_transfert_bloque_la_vente_la_vente_au_comptoir_et_leur_chargement(): void
    {
        $this->creerVente($this->vehicule)->assertSessionHasNoErrors();
        $commande = CommandeVente::sole();
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);
        // Refusé même si le contrôle des impayés est désactivé.
        Parametre::setVentesControleImpayes($this->org->id, false, 0);

        $this->creerVente($this->vehicule)->assertSessionHasErrors(['vehicule_id' => $this->message($transfert)]);
        $this->post(route('pdv.checkout'), [
            'mode' => 'Livreur',
            'vehicule_id' => $this->vehicule->id,
            'lignes' => [['produit_id' => $this->produit->id, 'quantite' => 1]],
        ])->assertRedirect()->assertSessionHasErrors(['vehicule_id' => $this->message($transfert)]);

        $commande->update(['statut' => StatutCommandeVente::A_CHARGER]);
        $this->post(route('ventes.statut.avancer', $commande))->assertSessionHasErrors(['statut' => $this->message($transfert)]);
        $this->assertSame(StatutCommandeVente::A_CHARGER, $commande->fresh()->statut);
        $this->assertSame(1, CommandeVente::count());

        $this->approuver($transfert);
        $this->post(route('ventes.statut.avancer', $commande))->assertSessionHasNoErrors();
        $this->assertSame(StatutCommandeVente::CHARGEMENT_EN_COURS, $commande->fresh()->statut);
    }

    public function test_un_surplus_refuse_par_le_client_bloque_le_vehicule_de_la_vente_jusqu_a_son_arrivee(): void
    {
        [$commande, $ligne] = $this->venteEnChargement();
        CommandeVenteService::validerChargement($commande->fresh(), [['id' => $ligne->id, 'quantite_chargee' => 50, 'ecarts' => []]]);
        $this->assertNull(BlocageSurplusVehiculeService::message($this->org->id, $this->vehicule->id));

        $this->post(route('ventes.statut.avancer', $commande), ['lignes' => [[
            'id' => $ligne->id,
            'quantite_livree' => 60,
            'ecarts' => [['motif' => MotifEcart::ERREUR_CHARGEMENT->value, 'quantite' => 10]],
            'traitement_surplus' => TraitementSurplus::REFUSER->value,
        ]]])->assertSessionHasNoErrors();

        $this->creerTransfert($this->vehicule)->assertSessionHasErrors([
            'vehicule_id' => "Chargement impossible : ce véhicule possède un surplus provenant de la vente {$commande->reference} qui n'a pas encore été régularisé. Veuillez régulariser cet écart avant de procéder à un nouveau chargement.",
        ]);

        $this->post(route('ventes.surplus.arrivee.store', [$commande, EcartRegularisation::sole()->id]))->assertSessionHasNoErrors();
        $this->creerTransfert($this->vehicule)->assertSessionHasNoErrors();
    }

    public function test_un_chargement_de_vente_deja_commence_peut_partir(): void
    {
        [$commande, $ligne] = $this->venteEnChargement();
        $this->recuAvecSurplus(TraitementSurplus::CONSERVER);
        $this->assertNotNull(BlocageSurplusVehiculeService::message($this->org->id, $this->vehicule->id));

        $this->post(route('ventes.statut.avancer', $commande), ['lignes' => [
            ['id' => $ligne->id, 'quantite_chargee' => 50, 'ecarts' => []],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->fresh()->statut);
    }

    public function test_une_vente_ne_peut_pas_etre_modifiee_vers_un_vehicule_bloque(): void
    {
        $autre = $this->vehicule();
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->destination->id,
            'vehicule_id' => $autre->id,
            'statut' => StatutCommandeVente::BROUILLON,
        ]);
        $transfert = $this->recuAvecSurplus(TraitementSurplus::CONSERVER);

        $this->put(route('ventes.update', $commande), [
            'vehicule_id' => $this->vehicule->id,
            'lignes' => [['produit_id' => $this->produit->id, 'qte' => 1, 'prix_vente' => 5000]],
        ])->assertRedirect()->assertSessionHasErrors(['vehicule_id' => $this->message($transfert)]);

        $this->assertSame($autre->id, $commande->fresh()->vehicule_id);
    }

    // ── Organisations ─────────────────────────────────────────────────────────

    public function test_le_blocage_ne_se_lit_pas_depuis_une_autre_organisation(): void
    {
        $this->recuAvecSurplus(TraitementSurplus::CONSERVER);
        $autre = Organization::factory()->create();

        $this->assertTrue(BlocageSurplusVehiculeService::messagesParVehicule($autre->id)->isEmpty());
        $this->assertNull(BlocageSurplusVehiculeService::message($autre->id, $this->vehicule->id));
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function message(TransfertLogistique $transfert): string
    {
        return "Chargement impossible : ce véhicule possède un surplus provenant du transfert {$transfert->reference} qui n'a pas encore été régularisé. Veuillez régulariser cet écart avant de procéder à un nouveau chargement.";
    }

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    private function vehicule(): Vehicule
    {
        $vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'livraison_vente' => true,
            'livraison_logistique' => true,
            'is_active' => true,
        ]);
        $vehicule->capacites()->create(['organization_id' => $this->org->id, 'categorie_id' => $this->categorie->id, 'capacite_max' => 99999]);
        // Un transfert de la flotte exige une équipe sur le véhicule (ADR 0084, TRL-008).
        EquipeLivraison::create(['organization_id' => $this->org->id, 'vehicule_id' => $vehicule->id, 'nom' => 'Équipe', 'is_active' => true]);

        return $vehicule;
    }

    /** @return array<string, mixed> */
    private function donneesTransfert(Vehicule $vehicule): array
    {
        return [
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $vehicule->id,
            'lignes' => [['produit_id' => $this->produit->id, 'quantite_demandee' => 5]],
        ];
    }

    /** @param  array<string, mixed>  $surcharge */
    private function creerTransfert(Vehicule $vehicule, array $surcharge = []): TestResponse
    {
        return $this->actingAs($this->admin)->post('/backoffice/logistique', [
            'site_source_id' => $this->source->id,
            ...$this->donneesTransfert($vehicule),
            ...$surcharge,
        ]);
    }

    private function creerVente(Vehicule $vehicule): TestResponse
    {
        return $this->post(route('ventes.store'), [
            'vehicule_id' => $vehicule->id,
            'lignes' => [['produit_id' => $this->produit->id, 'qte' => 1, 'prix_vente' => 5000]],
        ]);
    }

    /** @return array{0: CommandeVente, 1: CommandeVenteLigne} */
    private function venteEnChargement(): array
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'nature_operation' => NatureOperation::DISTRIBUTION_CLIENT,
            'statut' => StatutCommandeVente::CHARGEMENT_EN_COURS,
        ]);
        $ligne = $commande->lignes()->create([
            'variante_id' => $this->varianteId,
            'quantite_demandee' => 50,
            'prix_usine_snapshot' => 1500,
            'prix_vente_snapshot' => 5000,
            'total_ligne' => 250000,
        ]);

        return [$commande, $ligne];
    }

    private function transfertEnChargement(): TransfertLogistique
    {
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
            'quantite_demandee' => 30,
            'quantite_chargee' => 30,
        ]);

        return $transfert;
    }

    /** 30 chargés, puis $recue reçus (32 par défaut : surplus de 2) avec le traitement proposé. */
    private function recuAvecSurplus(?TraitementSurplus $traitement, int $recue = 32): TransfertLogistique
    {
        $transfert = $this->transfertEnChargement();
        TransfertLogistiqueService::avancerStatut($transfert);
        $ligne = $transfert->lignes()->sole();
        $ligne->update(['quantite_recue' => $recue]);

        TransfertLogistiqueService::avancerStatut($transfert->fresh(), ecarts: [array_filter([
            'id' => $ligne->id,
            'ecarts' => $recue !== 30 ? [['motif' => MotifEcart::ERREUR_CHARGEMENT->value, 'quantite' => abs($recue - 30)]] : null,
            'traitement_surplus' => $traitement?->value,
        ], fn ($v) => $v !== null)]);

        return $transfert->fresh();
    }

    private function approuver(TransfertLogistique $transfert): TestResponse
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'accord']);
    }
}
