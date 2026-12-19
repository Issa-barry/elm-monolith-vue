<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\Stock\PertesChargementService;
use App\Services\TransfertLogistiqueService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Pertes déclarées au chargement d'un transfert (ADR 0081, lot 3, ECLOG-008, ECLOG-009) : sorties
 * du stock du site source avec le chargé, jamais en négatif, sur le web comme par l'API ; aucune
 * sortie pour une perte constatée à la réception.
 */
class PertesChargementTransfertTest extends TestCase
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

        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Bidon'])->variantePrincipale()->first()->id;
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

    public function test_les_pertes_du_chargement_web_sortent_du_site_source(): void
    {
        $transfert = $this->enChargement(540);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 535,
            'ecarts' => [
                ['motif' => 'non_prepare', 'quantite' => 3],
                ['motif' => 'deterioration', 'quantite' => 2],
            ],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(1000 - 535 - 2, $this->qte($this->source));
        $perte = MouvementStock::where('source_type', EcartRepartition::class)->sole();
        $this->assertSame(['sortie', 2, 'Casse', $this->source->id], [$perte->type, $perte->quantite, $perte->notes, $perte->site_id]);
        $this->assertSame(535, (int) MouvementStock::where('source_type', TransfertLigne::class)->sole()->quantite);
    }

    public function test_les_pertes_envoyees_par_l_api_au_depart_sortent_au_nom_du_livreur(): void
    {
        $transfert = $this->enChargement(100);
        $livreur = $this->connecterLivreur($transfert);

        $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 96,
        ]]])->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'perte', 'quantite' => 4]],
        ]]])->assertOk();

        $perte = MouvementStock::where('source_type', EcartRepartition::class)->sole();
        $this->assertSame([4, 'Perte', $livreur->id], [$perte->quantite, $perte->notes, $perte->created_by]);
        $this->assertSame(900, $this->qte($this->source));
    }

    /** Chargé + pertes contrôlés contre le disponible ; jamais de stock négatif pour un transfert. */
    public function test_des_pertes_au_dela_du_stock_sont_refusees_meme_avec_la_vente_sans_stock(): void
    {
        Parametre::setVentesAutoriserStockNegatif($this->org->id, true);
        VarianteStock::where('site_id', $this->source->id)->update(['qte_stock' => 95]);
        $transfert = $this->enChargement(100);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 90,
            'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
        ]])->assertSessionHasErrors('statut');

        $this->assertContains(PertesChargementService::MESSAGE_DISPONIBILITE, session('errors')->get('statut'));
        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
        $this->assertSame(0, MouvementStock::count());
        $this->assertSame(0, EcartSaisie::count());
        $this->assertSame(95, $this->qte($this->source));
    }

    public function test_une_casse_constatee_a_la_reception_ne_cree_aucune_sortie(): void
    {
        $transfert = $this->enChargement(100);
        TransfertLogistiqueService::avancerStatut($transfert, StatutTransfert::CHARGEMENT, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 100,
            'ecarts' => [],
        ]]);

        $this->poster($transfert->fresh(), [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 92,
            'ecarts' => [['motif' => 'casse', 'quantite' => 8]],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(0, MouvementStock::where('source_type', EcartRepartition::class)->count());
        $this->assertSame(900, $this->qte($this->source));
        $this->assertSame(92, $this->qte($this->destination));
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function qte(Site $site): int
    {
        return (int) VarianteStock::where('site_id', $site->id)->value('qte_stock');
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
