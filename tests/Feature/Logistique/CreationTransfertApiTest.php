<?php

namespace Tests\Feature\Logistique;

use App\Enums\CommissionActivationStatut;
use App\Enums\CommissionMode;
use App\Enums\CommissionScopeType;
use App\Enums\CommissionUniteCalcul;
use App\Features\ModuleFeature;
use App\Models\Categorie;
use App\Models\CommissionCibleType;
use App\Models\CommissionProcessus;
use App\Models\CommissionRegle;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Models\VehiculeCapacite;
use App\Services\Commission\CommissionProcessusDefaults;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/** Création d'un transfert par l'application Pro : mêmes contrôles que le web (ADR 0084, section 8). */
class CreationTransfertApiTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Vehicule $vehicule;

    private EquipeLivraison $equipe;

    private Categorie $categorie;

    private Produit $produit;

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
            'livraison_logistique' => true,
            'is_active' => true,
        ]);
        $this->equipe = EquipeLivraison::create(['organization_id' => $this->org->id, 'vehicule_id' => $this->vehicule->id, 'nom' => 'Équipe', 'is_active' => true]);
        $this->categorie = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Eau']);
        $this->produit = $this->produitEnStock('Bidon', 100);

        $admin = User::factory()->create(['organization_id' => $this->org->id]);
        $admin->assignRole('admin_entreprise');
        $this->actingAs($admin);
    }

    public function test_le_transfert_cree_porte_l_equipe_du_vehicule_et_sa_trace(): void
    {
        $this->creer()->assertCreated();

        $transfert = TransfertLogistique::sole();
        $this->assertSame($this->equipe->id, $transfert->equipe_livraison_id);
        $this->assertSame([3], $transfert->lignes->pluck('quantite_demandee')->all());
        $this->assertSame(1, TransfertActivite::where('transfert_logistique_id', $transfert->id)->where('action', 'creation')->count());
    }

    public function test_le_stock_disponible_au_depart_est_exige(): void
    {
        VarianteStock::query()->update(['qte_stock' => 10, 'qte_reservee' => 8]);

        $this->assertRefusee($this->creer(), 'lignes');
        $this->assertRefusee($this->creer(quantite: 2, site: $this->destination), 'lignes');
        $this->creer(quantite: 2)->assertCreated();
    }

    public function test_la_capacite_du_vehicule_est_exigee(): void
    {
        VehiculeCapacite::create(['organization_id' => $this->org->id, 'vehicule_id' => $this->vehicule->id, 'categorie_id' => $this->categorie->id, 'capacite_max' => 50]);

        $this->assertRefusee($this->creer(quantite: 51), 'lignes');

        $this->creer(quantite: 50)->assertCreated();
    }

    public function test_la_charge_totale_est_refusee_comme_sur_le_web(): void
    {
        $this->vehicule->update(['charge_utile_kg' => 1000]);
        $this->produit->variantePrincipale()->first()->update(['poids_kg' => 15]);

        $reponse = $this->creer(quantite: 70);
        $this->assertRefusee($reponse, 'lignes');
        $this->assertStringContainsString('dépassement de 50 kg', $reponse->json('errors.lignes.0'));

        $this->creer(quantite: 66)->assertCreated();
    }

    public function test_un_transport_hors_flotte_se_cree_par_l_api(): void
    {
        $this->assertRefusee($this->creer(extra: ['mode_transport' => 'autre', 'vehicule_id' => null]), 'transporteur_nom');

        $this->creer(extra: ['mode_transport' => 'autre', 'vehicule_id' => null, 'transporteur_nom' => 'Porteur'])->assertCreated();
        $transfert = TransfertLogistique::sole();
        $this->assertNull($transfert->vehicule_id);
        $this->assertSame('Porteur', $transfert->transporteur_nom);
    }

    public function test_un_vehicule_non_autorise_pour_la_logistique_est_refuse(): void
    {
        $this->vehicule->update(['livraison_logistique' => false]);

        $this->assertRefusee($this->creer(), 'vehicule_id');
    }

    public function test_un_partage_de_commission_non_conforme_est_refuse(): void
    {
        $processus = CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_LOGISTIQUE_TRANSFERT);
        $processus->update(['statut' => CommissionActivationStatut::ACTIF->value]);
        CommissionRegle::create([
            'organization_id' => $this->org->id,
            'processus_id' => $processus->id,
            'libelle' => 'Livraison',
            'scope_type' => CommissionScopeType::GLOBAL->value,
            'cible_type' => CommissionCibleType::CODE_EQUIPE_LIVRAISON,
            'mode' => CommissionMode::A_REPARTIR->value,
            'unite_calcul' => CommissionUniteCalcul::PAR_UNITE_VENDUE->value,
            'montant' => 200,
            'effective_from' => now()->subDay()->toDateString(),
            'statut' => 'active',
        ]);
        EquipeLivreur::create([
            'equipe_id' => $this->equipe->id,
            'livreur_id' => Livreur::factory()->create(['organization_id' => $this->org->id])->id,
            'taux_commission' => 100,
        ]);

        // Aucune part GNF pour cette catégorie : la commission resterait à régulariser.
        $this->assertRefusee($this->creer(), 'vehicule_id');
    }

    public function test_un_service_ne_se_transfere_pas(): void
    {
        $service = $this->makeProduitAvecVariante($this->org, ['nom' => 'Entretien', 'type' => 'service']);

        $this->assertRefusee($this->creer(produit: $service), 'lignes');
    }

    public function test_la_declinaison_d_un_autre_produit_est_refusee(): void
    {
        $autre = $this->produitEnStock('Sachet', 100);

        $this->assertRefusee($this->creer(varianteId: $autre->variantePrincipale()->first()->id), 'lignes');
    }

    public function test_une_arrivee_avant_le_depart_est_refusee(): void
    {
        $this->assertRefusee($this->creer(extra: ['date_depart_prevue' => '2027-01-10', 'date_arrivee_prevue' => '2027-01-09']), 'date_arrivee_prevue');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function assertRefusee(TestResponse $reponse, string $champ): void
    {
        $reponse->assertStatus(422)->assertJsonValidationErrors($champ);
        $this->assertSame(0, TransfertLogistique::count());
    }

    private function creer(int $quantite = 3, ?Site $site = null, ?Produit $produit = null, ?string $varianteId = null, array $extra = []): TestResponse
    {
        $depart = $site ?? $this->source;

        return $this->postJson(route('api.backoffice.logistique.transferts.store'), [
            'site_source_id' => $depart->id,
            'site_destination_id' => $depart->is($this->source) ? $this->destination->id : $this->source->id,
            'vehicule_id' => $this->vehicule->id,
            'lignes' => [array_filter([
                'produit_id' => ($produit ?? $this->produit)->id,
                'variante_id' => $varianteId,
                'quantite_demandee' => $quantite,
            ])],
            ...$extra,
        ]);
    }

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    private function produitEnStock(string $nom, int $quantite): Produit
    {
        $produit = $this->makeProduitAvecVariante($this->org, ['nom' => $nom, 'type' => 'fabricable', 'categorie_id' => $this->categorie->id]);
        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $produit->variantePrincipale()->first()->id,
            'site_id' => $this->source->id,
            'qte_stock' => $quantite,
        ]);

        return $produit;
    }
}
