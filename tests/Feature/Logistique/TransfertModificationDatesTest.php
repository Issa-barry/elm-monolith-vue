<?php

namespace Tests\Feature\Logistique;

use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\EquipeLivraison;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Recette du 31/12/2026 : le formulaire de modification recevait les dates prévues au format
 * d'affichage (« 05/01/2027 ») et les renvoyait telles quelles. Laravel les lisait à l'américaine
 * (1er mai) sans message, ou les refusait sans erreur visible (« 31/12/2026 »).
 */
class TransfertModificationDatesTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private User $user;

    private Site $siteSource;

    private Site $siteDestination;

    private Vehicule $vehicule;

    private Produit $produit;

    private TransfertLogistique $transfert;

    protected function setUp(): void
    {
        parent::setUp();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(ModuleFeature::LOGISTIQUE);

        Role::firstOrCreate(['name' => 'admin_entreprise', 'guard_name' => 'web']);
        foreach (['logistique.read', 'logistique.update'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $this->user = User::factory()->create(['organization_id' => $this->org->id]);
        $this->user->assignRole('admin_entreprise');
        $this->user->givePermissionTo(['logistique.read', 'logistique.update']);

        $this->siteSource = Site::create(['organization_id' => $this->org->id, 'nom' => 'Usine', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->siteDestination = Site::create(['organization_id' => $this->org->id, 'nom' => 'Matoto', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->user->sites()->attach($this->siteSource->id, ['role' => 'employe', 'is_default' => true]);

        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'livraison_vente' => false,
            'livraison_logistique' => true,
            'is_active' => true,
        ]);
        // Un transfert de la flotte exige une équipe sur le véhicule (ADR 0084, TRL-008).
        EquipeLivraison::create(['organization_id' => $this->org->id, 'vehicule_id' => $this->vehicule->id, 'nom' => 'Équipe', 'is_active' => true]);
        $this->produit = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack', 'type' => 'materiel']);
        $variante = $this->produit->variantePrincipale()->first();
        VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $variante->id, 'site_id' => $this->siteSource->id, 'qte_stock' => 50]);

        $this->transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->siteSource->id,
            'site_destination_id' => $this->siteDestination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => StatutTransfert::BROUILLON,
            'date_depart_prevue' => '2027-01-05',
            'date_arrivee_prevue' => '2027-01-06',
            'created_by' => $this->user->id,
        ]);
        TransfertLigne::create(['transfert_logistique_id' => $this->transfert->id, 'variante_id' => $variante->id, 'quantite_demandee' => 5]);
    }

    public function test_le_formulaire_de_modification_recoit_les_dates_au_format_aaaa_mm_jj(): void
    {
        $this->actingAs($this->user)
            ->get(route('logistique.edit', $this->transfert))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Logistique/Create')
                ->where('transfert.date_depart_prevue', '2027-01-05')
                ->where('transfert.date_arrivee_prevue', '2027-01-06')
            );
    }

    public function test_les_dates_renvoyees_par_le_formulaire_sont_conservees_exactement(): void
    {
        $this->modifier(['date_depart_prevue' => '2027-01-05', 'date_arrivee_prevue' => '2027-01-06'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->transfert->refresh();
        $this->assertSame('2027-01-05', $this->transfert->date_depart_prevue->format('Y-m-d'));
        $this->assertSame('2027-01-06', $this->transfert->date_arrivee_prevue->format('Y-m-d'));
    }

    public function test_une_date_au_format_jj_mm_aaaa_est_refusee_avec_un_message_jamais_inversee(): void
    {
        $this->modifier(['date_depart_prevue' => '05/01/2027', 'date_arrivee_prevue' => '31/12/2027'])
            ->assertSessionHasErrors([
                'date_depart_prevue' => 'La date de départ prévue n\'est pas valide (format attendu : AAAA-MM-JJ).',
                'date_arrivee_prevue',
            ]);

        $this->assertSame('2027-01-05', $this->transfert->refresh()->date_depart_prevue->format('Y-m-d'));
    }

    private function modifier(array $dates)
    {
        return $this->actingAs($this->user)->put(route('logistique.update', $this->transfert), [
            'site_destination_id' => $this->siteDestination->id,
            'vehicule_id' => $this->vehicule->id,
            ...$dates,
            'lignes' => [['produit_id' => $this->produit->id, 'quantite_demandee' => 5, 'notes' => '']],
        ]);
    }
}
