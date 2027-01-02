<?php

namespace Tests\Feature\Vehicules;

use App\Enums\StatutCommandeVente;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\Categorie;
use App\Models\CommandeVente;
use App\Models\CommandeVenteRetour;
use App\Models\EquipeLivraison;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\TransfertLogistiqueService;
use App\Services\Vehicules\BlocageChargementVehiculeService;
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
 * Un retour de livraison déclaré mais pas encore réceptionné à l'agence bloque le véhicule de la
 * vente pour tout nouveau chargement (ADR 0082, RETREC-016 et 017), par le même contrôle que le
 * surplus non régularisé (BlocageChargementVehiculeService). Le blocage tombe à la réception, quelle
 * que soit la répartition ; le suivi commercial ne bloque pas.
 */
class BlocageRetourVehiculeTest extends TestCase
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

    public function test_un_retour_en_attente_bloque_vente_transfert_et_vente_au_comptoir_puis_la_reception_libere(): void
    {
        $retour = $this->retourEnAttente('VTE-RET-001');
        $message = $this->message('VTE-RET-001');

        $this->creerVente($this->vehicule)->assertSessionHasErrors(['vehicule_id' => $message]);
        $this->creerTransfert($this->vehicule)->assertSessionHasErrors(['vehicule_id' => $message]);
        $this->post(route('pdv.checkout'), [
            'mode' => 'Livreur',
            'vehicule_id' => $this->vehicule->id,
            'lignes' => [['produit_id' => $this->produit->id, 'quantite' => 1]],
        ])->assertSessionHasErrors(['vehicule_id' => $message]);
        $this->assertSame(0, TransfertLogistique::count());

        $this->receptionner($retour);

        $this->assertNull(BlocageChargementVehiculeService::message($this->org->id, $this->vehicule->id));
        $this->creerTransfert($this->vehicule)->assertSessionHasNoErrors();
        $this->creerVente($this->vehicule)->assertSessionHasNoErrors();
    }

    public function test_une_vente_preparee_avant_le_retour_ne_demarre_pas_son_chargement(): void
    {
        $preparee = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => StatutCommandeVente::A_CHARGER,
        ]);
        $this->retourEnAttente('VTE-RET-002');

        $this->post(route('ventes.statut.avancer', $preparee))->assertSessionHasErrors(['statut' => $this->message('VTE-RET-002')]);
        $this->assertSame(StatutCommandeVente::A_CHARGER, $preparee->fresh()->statut);
    }

    public function test_un_transfert_prepare_avant_le_retour_ne_demarre_pas_son_chargement(): void
    {
        $this->creerTransfert($this->vehicule)->assertSessionHasNoErrors();
        $prepare = TransfertLogistique::sole();
        $this->retourEnAttente('VTE-RET-003');

        $this->post("/backoffice/logistique/{$prepare->id}/statut/avancer")->assertSessionHasErrors(['statut' => $this->message('VTE-RET-003')]);
        $this->assertSame(StatutTransfert::BROUILLON, $prepare->fresh()->statut);
    }

    public function test_plusieurs_retours_en_attente_sont_tous_nommes(): void
    {
        $this->retourEnAttente('VTE-RET-010');
        $this->travel(1)->minutes();
        $this->retourEnAttente('VTE-RET-011');

        $this->assertSame(
            'Chargement impossible : ce véhicule a des retours qui n\'ont pas encore été réceptionnés à l\'agence, provenant des ventes VTE-RET-010 et VTE-RET-011. Faites réceptionner ces retours avant de procéder à un nouveau chargement.',
            BlocageChargementVehiculeService::message($this->org->id, $this->vehicule->id),
        );
    }

    public function test_surplus_et_retour_sont_nommes_dans_un_seul_message(): void
    {
        $transfert = $this->recuAvecSurplus();
        $this->retourEnAttente('VTE-RET-020');

        $this->assertSame(
            "Chargement impossible : ce véhicule possède un surplus provenant du transfert {$transfert->reference} qui n'a pas encore été régularisé. Veuillez régulariser cet écart avant de procéder à un nouveau chargement."
            .' De plus, ce véhicule a un retour de la vente VTE-RET-020 qui n\'a pas encore été réceptionné à l\'agence. Faites réceptionner ce retour avant de procéder à un nouveau chargement.',
            BlocageChargementVehiculeService::message($this->org->id, $this->vehicule->id),
        );
    }

    public function test_un_retour_receptionne_ou_en_suivi_commercial_ne_bloque_pas(): void
    {
        $this->retourEnAttente('VTE-RET-030', [
            'statut_reception' => CommandeVenteRetour::RECEPTION_FAITE,
            'suivi_commercial' => CommandeVenteRetour::SUIVI_A_SUIVRE,
        ]);

        $this->assertNull(BlocageChargementVehiculeService::message($this->org->id, $this->vehicule->id));
        $this->creerVente($this->vehicule)->assertSessionHasNoErrors();
    }

    public function test_les_autres_vehicules_et_les_autres_organisations_ne_sont_pas_concernes(): void
    {
        $this->retourEnAttente('VTE-RET-040');
        $autre = $this->vehicule();

        $this->assertNull(BlocageChargementVehiculeService::message($this->org->id, $autre->id));
        $this->creerVente($autre)->assertSessionHasNoErrors();

        $autreOrg = Organization::factory()->create();
        $this->assertTrue(BlocageChargementVehiculeService::messagesParVehicule($autreOrg->id)->isEmpty());
        $this->assertNull(BlocageChargementVehiculeService::message($autreOrg->id, $this->vehicule->id));
    }

    public function test_le_vehicule_bloque_reste_propose_avec_la_raison_web_et_application(): void
    {
        $this->retourEnAttente('VTE-RET-050');
        $autre = $this->vehicule();
        $attendu = [$this->vehicule->id => $this->message('VTE-RET-050'), $autre->id => null];
        ksort($attendu);
        $verifier = fn (AssertableInertia $page) => $page->where('vehicules', function ($vehicules) use ($attendu) {
            $lus = collect($vehicules)->pluck('blocage_surplus', 'id')->all();
            ksort($lus);

            return $lus === $attendu;
        });

        $this->get(route('logistique.create'))->assertInertia($verifier);
        $this->get(route('ventes.create'))->assertInertia($verifier);
        $this->get(route('pdv.index'))->assertInertia($verifier);

        Sanctum::actingAs($this->admin);
        $vehicules = collect($this->getJson('/api/v1/backoffice/logistique/ressources')->assertOk()->json('vehicules'))->keyBy('id');
        $this->assertSame($this->message('VTE-RET-050'), $vehicules[$this->vehicule->id]['blocage_surplus']);
        $this->assertNull($vehicules[$autre->id]['blocage_surplus']);
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function message(string $reference): string
    {
        return "Chargement impossible : ce véhicule a un retour de la vente {$reference} qui n'a pas encore été réceptionné à l'agence. Faites réceptionner ce retour avant de procéder à un nouveau chargement.";
    }

    /** @param  array<string, mixed>  $surcharge */
    private function retourEnAttente(string $reference, array $surcharge = []): CommandeVenteRetour
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'reference' => $reference,
            'statut' => StatutCommandeVente::LIVRAISON_EN_COURS,
        ]);

        return CommandeVenteRetour::create([
            'organization_id' => $this->org->id,
            'commande_vente_id' => $commande->id,
            'motif' => 'client_refus',
            'quantite_totale' => 1,
            'montant_retourne' => 5000,
            'retour_total' => false,
            'statut_reception' => CommandeVenteRetour::RECEPTION_EN_ATTENTE,
            'created_by' => $this->admin->id,
            ...$surcharge,
        ]);
    }

    /** Réception sans ligne de retour : seul compte ici le statut, qui lève le blocage. */
    private function receptionner(CommandeVenteRetour $retour): void
    {
        $retour->update(['statut_reception' => CommandeVenteRetour::RECEPTION_FAITE, 'receptionne_at' => now()]);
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

    private function creerTransfert(Vehicule $vehicule): TestResponse
    {
        return $this->actingAs($this->admin)->post('/backoffice/logistique', [
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $vehicule->id,
            'lignes' => [['produit_id' => $this->produit->id, 'quantite_demandee' => 5]],
        ]);
    }

    private function creerVente(Vehicule $vehicule): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('ventes.store'), [
            'vehicule_id' => $vehicule->id,
            'lignes' => [['produit_id' => $this->produit->id, 'qte' => 1, 'prix_vente' => 5000]],
        ]);
    }

    /** Transfert de 30 chargés et 32 reçus, surplus conservé mais pas encore approuvé (ADR 0081). */
    private function recuAvecSurplus(): TransfertLogistique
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

        TransfertLogistiqueService::avancerStatut($transfert);
        $ligne = $transfert->lignes()->sole();
        $ligne->update(['quantite_recue' => 32]);
        TransfertLogistiqueService::avancerStatut($transfert->fresh(), ecarts: [[
            'id' => $ligne->id,
            'ecarts' => [['motif' => MotifEcart::ERREUR_CHARGEMENT->value, 'quantite' => 2]],
            'traitement_surplus' => TraitementSurplus::CONSERVER->value,
        ]]);

        return $transfert->fresh();
    }
}
