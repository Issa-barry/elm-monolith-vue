<?php

namespace Tests\Feature;

use App\Enums\CategorieDepense;
use App\Enums\CategorieVehicule;
use App\Enums\StatutDepense;
use App\Models\AuditLog;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\DroitCreationDepense;
use App\Models\Employe;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\TypeVehicule;
use App\Models\Vehicule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

class DepenseTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, RefreshDatabase;

    private DepenseType $typeInterne;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser([
            'depenses.read',
            'depenses.create',
            'depenses.update',
            'depenses.delete',
            'depenses.valider',
            'depenses.rejeter',
        ]);
        $this->actingAs($this->user);

        $this->typeInterne = DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'Restauration',
            'code' => 'bouffe',
        ]);

        // Admin Entreprise ($this->user via initOrgAndUser) reste soumis au
        // plafond de montant depuis le 04/09/2026 (cf.
        // docs/depenses-validation.md, DEPVAL-001) — plafond très haut ici
        // car ce fichier ne teste pas le plafond lui-même (cf.
        // DepenseValidationTest pour les tests dédiés au plafond).
        DroitCreationDepense::create([
            'organization_id' => $this->org->id,
            'role_name' => 'admin_entreprise',
            'perimetre' => 'toutes_agences',
            'sites' => null,
            'peut_valider' => true,
            'plafond_validation' => 999_999_999,
        ]);
    }

    // ── Index ────────────────────────────────────────────────────────────────

    public function test_index_renders_depenses(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get('/backoffice/depenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Depenses/Index')
                ->has('depenses.data', 1)
                ->has('types')
                ->has('categories')
                ->has('statuts')
            );
    }

    public function test_index_does_not_return_other_org_depenses(): void
    {
        Depense::factory()->create(['organization_id' => $this->org->id, 'user_id' => $this->user->id, 'depense_type_id' => $this->typeInterne->id]);
        Depense::factory()->create(); // autre org

        $this->get('/backoffice/depenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    // ── Create / Store ───────────────────────────────────────────────────────

    public function test_create_renders_form_with_props(): void
    {
        $this->get('/backoffice/depenses/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Depenses/Create')
                ->has('types')
                ->has('vehicules')
                ->has('sites')
                ->has('employes')
                ->has('livreurs')
                ->has('proprietaires')
            );
    }

    /**
     * `categorie` (INTERNE/PARTENAIRE, cf. Vehicule::categorie) est la vraie propriété du
     * véhicule — totalement indépendante de l'usage vente/logistique. Contrairement à
     * l'ancien modèle où elle était reconstruite depuis livraison_logistique ('interne' si
     * logistique, 'externe' sinon, confusion usage/propriété), un véhicule PARTENAIRE utilisé
     * pour la logistique reste PARTENAIRE : DepenseFormOptionsLoader::vehicules() doit exposer la
     * vraie colonne, pas un proxy d'usage.
     */
    public function test_create_expose_la_vraie_categorie_des_vehicules_independamment_de_lusage(): void
    {
        Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'nom_vehicule' => 'Camion interne',
            'categorie' => CategorieVehicule::INTERNE,
            'proprietaire_id' => null,
            'livraison_logistique' => true,
        ]);
        Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'nom_vehicule' => 'Camion partenaire',
            'categorie' => CategorieVehicule::PARTENAIRE,
            'livraison_logistique' => true,
        ]);

        $this->get('/backoffice/depenses/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicules', fn ($vehicules) => collect($vehicules)
                    ->firstWhere('nom_vehicule', 'Camion interne')['categorie'] === 'interne'
                    && collect($vehicules)
                        ->firstWhere('nom_vehicule', 'Camion partenaire')['categorie'] === 'partenaire'
                )
            );
    }

    public function test_create_expose_le_type_des_vehicules_pour_le_picker(): void
    {
        $type = TypeVehicule::factory()->create(['organization_id' => $this->org->id, 'nom' => 'Camionnette picker']);
        Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'nom_vehicule' => 'ACHOUR',
            'type_vehicule_id' => $type->id,
        ]);

        $this->get('/backoffice/depenses/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehicules', fn ($vehicules) => collect($vehicules)
                    ->firstWhere('nom_vehicule', 'ACHOUR')['type_vehicule_nom'] === 'Camionnette picker'
                )
            );
    }

    public function test_store_creates_interne_depense(): void
    {
        $this->post('/backoffice/depenses', [
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $this->user->sites()->first()->id,
            'montant' => 25000,
            'date_depense' => now()->toDateString(),
            'statut' => StatutDepense::BROUILLON->value,
        ])->assertRedirect('/backoffice/depenses');

        $this->assertDatabaseHas('depenses', [
            'organization_id' => $this->org->id,
            'depense_type_id' => $this->typeInterne->id,
            'montant' => 25000,
            'statut' => StatutDepense::BROUILLON->value,
            'beneficiaire_type' => null,
            'beneficiaire_id' => null,
        ]);
    }

    public function test_store_with_vehicule_type_requires_beneficiaire(): void
    {
        $typeVehicule = DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id]);

        $this->post('/backoffice/depenses', [
            'depense_type_id' => $typeVehicule->id,
            'montant' => 50000,
            'date_depense' => now()->toDateString(),
            'statut' => StatutDepense::BROUILLON->value,
            // beneficiaire_id manquant
        ])->assertSessionHasErrors(['beneficiaire_id']);
    }

    public function test_store_with_employe_type_saves_beneficiaire(): void
    {
        $typeEmploye = DepenseType::factory()->employe()->create(['organization_id' => $this->org->id]);
        $employe = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
        ]);

        $this->post('/backoffice/depenses', [
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_id' => $employe->id,
            'site_id' => $this->user->sites()->first()->id,
            'montant' => 100000,
            'date_depense' => now()->toDateString(),
            'statut' => StatutDepense::BROUILLON->value,
        ])->assertRedirect('/backoffice/depenses');

        $this->assertDatabaseHas('depenses', [
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $employe->id,
        ]);
    }

    public function test_store_requires_montant_positive(): void
    {
        $this->post('/backoffice/depenses', [
            'depense_type_id' => $this->typeInterne->id,
            'montant' => 0,
            'date_depense' => now()->toDateString(),
            'statut' => StatutDepense::BROUILLON->value,
        ])->assertSessionHasErrors(['montant']);
    }

    public function test_store_rejects_inactive_type(): void
    {
        $inactiveType = DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
            'is_active' => false,
        ]);

        $this->post('/backoffice/depenses', [
            'depense_type_id' => $inactiveType->id,
            'montant' => 10000,
            'date_depense' => now()->toDateString(),
            'statut' => StatutDepense::BROUILLON->value,
        ])->assertSessionHasErrors(['depense_type_id']);
    }

    public function test_store_rejects_type_from_other_org(): void
    {
        $otherOrgType = DepenseType::factory()->interne()->create(); // autre org

        $this->post('/backoffice/depenses', [
            'depense_type_id' => $otherOrgType->id,
            'montant' => 10000,
            'date_depense' => now()->toDateString(),
            'statut' => StatutDepense::BROUILLON->value,
        ])->assertSessionHasErrors(['depense_type_id']);
    }

    // ── Show ─────────────────────────────────────────────────────────────────

    public function test_show_renders_depense_detail(): void
    {
        $depense = Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get("/backoffice/depenses/{$depense->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Depenses/Show')
                ->has('depense')
            );
    }

    // ── Edit / Update ────────────────────────────────────────────────────────

    public function test_edit_renders_form_for_brouillon(): void
    {
        $depense = Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get("/backoffice/depenses/{$depense->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Depenses/Edit'));
    }

    public function test_edit_forbidden_for_soumis(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get("/backoffice/depenses/{$depense->id}/edit")->assertForbidden();
    }

    public function test_update_modifies_brouillon_depense(): void
    {
        $depense = Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'montant' => 10000,
        ]);

        $this->put("/backoffice/depenses/{$depense->id}", [
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $this->user->sites()->first()->id,
            'montant' => 20000,
            'date_depense' => now()->toDateString(),
        ])->assertRedirect();

        $this->assertDatabaseHas('depenses', ['id' => $depense->id, 'montant' => 20000]);
    }

    // ── Workflow ─────────────────────────────────────────────────────────────

    public function test_soumettre_transitions_brouillon_to_soumis(): void
    {
        $depense = Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/soumettre")->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::SOUMIS->value,
        ]);
    }

    public function test_soumettre_fails_if_already_soumis(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/soumettre")
            ->assertSessionHasErrors(['statut']);
    }

    public function test_valider_transitions_soumis_to_valide(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/valider")->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
            'validateur_id' => $this->user->id,
        ]);
    }

    public function test_rejeter_requires_motif(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/rejeter", [])
            ->assertSessionHasErrors(['motif_rejet']);
    }

    public function test_rejeter_transitions_soumis_to_rejete(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/rejeter", [
            'motif_rejet' => 'Non conforme',
        ])->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::REJETE->value,
            'motif_rejet' => 'Non conforme',
            'commentaire_rejet' => null,
        ]);
    }

    public function test_rejeter_rejects_invalid_motif_value(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/rejeter", [
            'motif_rejet' => 'Justificatif insuffisant.',
        ])->assertSessionHasErrors(['motif_rejet']);
    }

    public function test_rejeter_autre_requires_commentaire(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/rejeter", [
            'motif_rejet' => 'Autre',
        ])->assertSessionHasErrors(['commentaire_rejet']);
    }

    public function test_rejeter_autre_commentaire_too_short_fails(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/rejeter", [
            'motif_rejet' => 'Autre',
            'commentaire_rejet' => 'abc',
        ])->assertSessionHasErrors(['commentaire_rejet']);
    }

    public function test_rejeter_autre_saves_commentaire_rejet(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/rejeter", [
            'motif_rejet' => 'Autre',
            'commentaire_rejet' => 'Montant incohérent avec le justificatif fourni.',
        ])->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::REJETE->value,
            'motif_rejet' => 'Autre',
            'commentaire_rejet' => 'Montant incohérent avec le justificatif fourni.',
        ]);
    }

    public function test_rejeter_non_conforme_sets_null_commentaire(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/rejeter", [
            'motif_rejet' => 'Non conforme',
            'commentaire_rejet' => 'Ce commentaire doit être ignoré.',
        ])->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'motif_rejet' => 'Non conforme',
            'commentaire_rejet' => null,
        ]);
    }

    public function test_show_includes_commentaire_rejet(): void
    {
        $depense = Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'statut' => StatutDepense::REJETE->value,
            'motif_rejet' => 'Autre',
            'commentaire_rejet' => 'Montant incohérent.',
        ]);

        $this->get("/backoffice/depenses/{$depense->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Depenses/Show')
                ->where('depense.motif_rejet', 'Autre')
                ->where('depense.commentaire_rejet', 'Montant incohérent.')
            );
    }

    public function test_valider_auto_imputes_employe_depense(): void
    {
        $typeEmploye = DepenseType::factory()->employe()->create(['organization_id' => $this->org->id]);
        $employe = Employe::factory()->create(['organization_id' => $this->org->id, 'statut' => 'actif']);

        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $employe->id,
            'montant' => 50000,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/valider")->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'statut' => StatutDepense::VALIDE->value,
        ]);
        $this->assertDatabaseHas('depense_imputations', [
            'depense_id' => $depense->id,
            'beneficiaire_id' => $employe->id,
            'montant' => 50000,
            'statut' => 'impute',
        ]);
    }

    // ── Search ───────────────────────────────────────────────────────────────

    public function test_search_finds_by_commentaire(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'commentaire' => 'Achat gasoil pour groupe electrogene',
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'commentaire' => 'Frais de deplacement divers',
        ]);

        $this->get('/backoffice/depenses?search=gasoil')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_search_finds_by_type_libelle(): void
    {
        $typeSpecial = DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'Carburant groupe',
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeSpecial->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get('/backoffice/depenses?search=Carburant')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_search_does_not_leak_other_org(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'commentaire' => 'Achat materiel',
        ]);
        Depense::factory()->create(['commentaire' => 'Achat materiel']); // autre org

        $this->get('/backoffice/depenses?search=materiel')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_search_finds_by_vehicule_nom(): void
    {
        $typeVehicule = DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id]);
        $vehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'nom_vehicule' => 'Camion ELM 12']);
        $autreVehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'nom_vehicule' => 'Moto 7']);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $vehicule->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $autreVehicule->id,
        ]);

        $this->get('/backoffice/depenses?search=Camion')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_search_finds_by_vehicule_immatriculation(): void
    {
        $typeVehicule = DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id]);
        $vehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'immatriculation' => 'ELM-001-GN']);
        $autreVehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'immatriculation' => 'ELM-999-GN']);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $vehicule->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $autreVehicule->id,
        ]);

        $this->get('/backoffice/depenses?search=ELM-001')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_search_finds_by_concerne_nom(): void
    {
        $typeEmploye = DepenseType::factory()->employe()->create(['organization_id' => $this->org->id]);
        $employe = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
            'nom' => 'Diallo',
            'prenom' => 'Amadou',
        ]);
        $autreEmploye = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
            'nom' => 'Camara',
            'prenom' => 'Fatou',
        ]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $employe->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $autreEmploye->id,
        ]);

        $this->get('/backoffice/depenses?search=Diallo')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_search_finds_by_concerne_telephone(): void
    {
        $typeLivreur = DepenseType::factory()->livreur()->create([
            'organization_id' => $this->org->id,
        ]);
        $livreur = Livreur::factory()->create([
            'organization_id' => $this->org->id,
            'telephone' => '+224611223344',
        ]);
        $autreLivreur = Livreur::factory()->create([
            'organization_id' => $this->org->id,
            'telephone' => '+224699887766',
        ]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeLivreur->id,
            'beneficiaire_type' => CategorieDepense::LIVREUR->value,
            'beneficiaire_id' => $livreur->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeLivreur->id,
            'beneficiaire_type' => CategorieDepense::LIVREUR->value,
            'beneficiaire_id' => $autreLivreur->id,
        ]);

        $this->get('/backoffice/depenses?search=611223344')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_search_with_nonexistent_value_returns_empty_without_error(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'commentaire' => 'Achat materiel',
        ]);

        $this->get('/backoffice/depenses?search=zzzzznotfound')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 0));
    }

    public function test_search_empty_does_not_crash_and_returns_all(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get('/backoffice/depenses?search=')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 2));
    }

    public function test_search_does_not_crash_when_no_depenses_have_vehicule_beneficiaire(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'beneficiaire_type' => null,
            'beneficiaire_id' => null,
        ]);

        $this->get('/backoffice/depenses?search=ELM-001')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 0));
    }

    public function test_index_includes_vehicule_nom_in_data(): void
    {
        $typeVehicule = DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id]);
        $vehicule = Vehicule::factory()->create(['organization_id' => $this->org->id]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $vehicule->id,
        ]);

        $this->get('/backoffice/depenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Depenses/Index')
                ->where('depenses.data.0.vehicule_nom', $vehicule->nom_vehicule)
            );
    }

    public function test_index_vehicule_nom_is_null_for_non_vehicule_depense(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get('/backoffice/depenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.vehicule_nom', null)
            );
    }

    public function test_index_includes_validateur_after_validation(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}/valider");

        $this->get('/backoffice/depenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.validateur.name', $this->user->name)
            );
    }

    public function test_index_validateur_is_null_for_non_validated_depense(): void
    {
        Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get('/backoffice/depenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('depenses.data.0.validateur', null)
            );
    }

    // ── Exports ──────────────────────────────────────────────────────────────

    public function test_export_excel_returns_csv_download(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $response = $this->get('/backoffice/depenses/export/excel');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_export_excel_respects_statut_filter(): void
    {
        Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);
        Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $response = $this->get('/backoffice/depenses/export/excel?statut=brouillon');

        $response->assertOk();
        $content = $response->streamedContent();
        $lines = array_filter(explode("\n", $content));
        $this->assertCount(2, $lines); // header + 1 data row
    }

    public function test_export_excel_has_reference_column(): void
    {
        $response = $this->get('/backoffice/depenses/export/excel');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Référence', $content);
    }

    public function test_export_excel_has_valide_par_column(): void
    {
        $response = $this->get('/backoffice/depenses/export/excel');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Validé par', $content);
    }

    public function test_export_excel_has_no_signature_column(): void
    {
        $response = $this->get('/backoffice/depenses/export/excel');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringNotContainsString('Signature', $content);
    }

    public function test_export_excel_includes_validateur_name_when_validated(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);
        $this->patch("/backoffice/depenses/{$depense->id}/valider");

        $response = $this->get('/backoffice/depenses/export/excel?statut=valide');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString($this->user->name, $content);
    }

    public function test_export_excel_includes_depense_id_as_reference(): void
    {
        $depense = Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $response = $this->get('/backoffice/depenses/export/excel');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString($depense->id, $content);
    }

    public function test_export_excel_has_telephone_concerne_column(): void
    {
        $response = $this->get('/backoffice/depenses/export/excel');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Téléphone concerné', $content);
    }

    public function test_export_excel_has_frais_column(): void
    {
        $response = $this->get('/backoffice/depenses/export/excel');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Dépenses', $content);
    }

    public function test_export_excel_includes_telephone_for_employe_beneficiaire(): void
    {
        $typeEmploye = DepenseType::factory()->employe()->create(['organization_id' => $this->org->id]);
        $employe = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
            'telephone' => '+224600000000',
        ]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $employe->id,
        ]);

        $response = $this->get('/backoffice/depenses/export/excel');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('+224600000000', $content);
    }

    public function test_pdf_route_no_longer_exists(): void
    {
        $this->get('/backoffice/depenses/export/pdf')->assertNotFound();
    }

    // ── Filtre véhicule ──────────────────────────────────────────────────────

    public function test_filtre_vehicule_par_nom(): void
    {
        $typeVehicule = DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id]);
        $vehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'nom_vehicule' => 'Camion ELM 12']);
        $autreVehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'nom_vehicule' => 'Moto 7']);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $vehicule->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $autreVehicule->id,
        ]);

        $this->get('/backoffice/depenses?vehicule=Camion')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_filtre_vehicule_par_immatriculation(): void
    {
        $typeVehicule = DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id]);
        $vehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'immatriculation' => 'ELM-001-GN']);
        $autreVehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'immatriculation' => 'ELM-999-GN']);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $vehicule->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeVehicule->id,
            'beneficiaire_type' => 'vehicule',
            'beneficiaire_id' => $autreVehicule->id,
        ]);

        $this->get('/backoffice/depenses?vehicule=ELM-001')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    // ── Filtre concerné ──────────────────────────────────────────────────────

    public function test_filtre_concerne_par_nom(): void
    {
        $typeEmploye = DepenseType::factory()->employe()->create(['organization_id' => $this->org->id]);
        $employe = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
            'nom' => 'Diallo',
            'prenom' => 'Amadou',
        ]);
        $autreEmploye = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
            'nom' => 'Camara',
            'prenom' => 'Fatou',
        ]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $employe->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $autreEmploye->id,
        ]);

        $this->get('/backoffice/depenses?concerne=Diallo')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    public function test_filtre_concerne_par_telephone(): void
    {
        $typeEmploye = DepenseType::factory()->employe()->create(['organization_id' => $this->org->id]);
        $employe = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
            'telephone' => '+224611223344',
        ]);
        $autreEmploye = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
            'telephone' => '+224699887766',
        ]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $employe->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $typeEmploye->id,
            'beneficiaire_type' => CategorieDepense::EMPLOYE->value,
            'beneficiaire_id' => $autreEmploye->id,
        ]);

        $this->get('/backoffice/depenses?concerne=611223344')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 1));
    }

    // ── Filtre montant ───────────────────────────────────────────────────────

    public function test_filtre_montant_exact(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'montant' => 75000,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'montant' => 30000,
        ]);

        $this->get('/backoffice/depenses?montant=75000')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('depenses.data', 1)
                ->where('depenses.data.0.montant', 75000)
            );
    }

    // ── Filtre agence (site_ids) ────────────────────────────────────────────

    public function test_filtre_site_ids_retourne_uniquement_depenses_des_sites_selectionnes(): void
    {
        $site1 = $this->user->sites()->first();
        $site2 = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Site 2',
            'type' => 'depot',
            'localisation' => 'Kindia',
        ]);
        $site3 = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Site 3',
            'type' => 'depot',
            'localisation' => 'Mamou',
        ]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $site1->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $site2->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $site3->id,
        ]);

        $this->get('/backoffice/depenses?'.http_build_query(['site_ids' => [$site1->id, $site2->id]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 2));
    }

    public function test_filtre_site_ids_est_renvoye_dans_les_filters_pour_persister_apres_apply(): void
    {
        $site = $this->user->sites()->first();

        $this->get('/backoffice/depenses?'.http_build_query(['site_ids' => [$site->id]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.site_ids', [$site->id])
            );
    }

    public function test_filtre_site_ids_vide_retourne_toutes_les_depenses(): void
    {
        $site2 = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Site 2',
            'type' => 'depot',
            'localisation' => 'Kindia',
        ]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $this->user->sites()->first()->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $site2->id,
        ]);

        $this->get('/backoffice/depenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('depenses.data', 2)
                ->where('filters.site_ids', [])
            );
    }

    // ── Popups détail ────────────────────────────────────────────────────────

    public function test_concerne_detail_endpoint_returns_employe_info(): void
    {
        $employe = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'statut' => 'actif',
            'nom' => 'Diallo',
            'prenom' => 'Amadou',
            'telephone' => '+224600000000',
        ]);

        $response = $this->getJson("/backoffice/depenses/concerne-detail?type=employe&id={$employe->id}");

        $response->assertOk()
            ->assertJson([
                'type' => 'employe',
                'nom' => 'Amadou Diallo',
                'telephone' => '+224600000000',
            ]);
    }

    public function test_concerne_detail_endpoint_returns_404_for_unknown_id(): void
    {
        $this->getJson('/backoffice/depenses/concerne-detail?type=employe&id=unknown')
            ->assertNotFound();
    }

    /**
     * Non-régression (25/08/2026) : EquipeLivraison::nom est un accesseur PHP calculé
     * (vehicule?->nom_vehicule), jamais une colonne réelle de equipes_livraison — sélectionner
     * `equipes:id,nom` via with() levait une QueryException ("Unknown column"), jamais couvert
     * par un test avant ce correctif (seul le cas employe l'était).
     */
    public function test_concerne_detail_endpoint_returns_livreur_info_avec_equipe(): void
    {
        $livreur = Livreur::factory()->create([
            'organization_id' => $this->org->id,
            'nom' => 'Camara',
            'prenom' => 'Ibrahima',
            'telephone' => '+224611000000',
        ]);

        $proprietaire = Proprietaire::factory()->create(['organization_id' => $this->org->id]);
        $vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'proprietaire_id' => $proprietaire->id,
            'nom_vehicule' => 'ABARRY',
        ]);
        $equipe = EquipeLivraison::create([
            'organization_id' => $this->org->id,
            'vehicule_id' => $vehicule->id,
            'proprietaire_id' => $proprietaire->id,
            'is_active' => true,
        ]);
        EquipeLivreur::create([
            'equipe_id' => $equipe->id,
            'livreur_id' => $livreur->id,
            'role' => 'chauffeur',
            'ordre' => 0,
        ]);

        $response = $this->getJson("/backoffice/depenses/concerne-detail?type=livreur&id={$livreur->id}");

        $response->assertOk()
            ->assertJson([
                'type' => 'livreur',
                'nom' => 'Ibrahima Camara',
                'telephone' => '+224611000000',
                'equipe' => 'ABARRY',
            ]);
    }

    public function test_concerne_detail_endpoint_returns_livreur_info_sans_equipe(): void
    {
        $livreur = Livreur::factory()->create([
            'organization_id' => $this->org->id,
            'nom' => 'Bah',
            'prenom' => 'Fatoumata',
            'telephone' => '+224622000000',
        ]);

        $response = $this->getJson("/backoffice/depenses/concerne-detail?type=livreur&id={$livreur->id}");

        $response->assertOk()
            ->assertJson([
                'type' => 'livreur',
                'nom' => 'Fatoumata Bah',
                'telephone' => '+224622000000',
                'equipe' => '—',
            ]);
    }

    public function test_vehicule_detail_endpoint_returns_vehicule_info(): void
    {
        $vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'nom_vehicule' => 'Camion ELM 12',
            'immatriculation' => 'ELM-001-GN',
            'categorie' => CategorieVehicule::INTERNE,
            'proprietaire_id' => null,
            'livraison_logistique' => true,
        ]);

        $response = $this->getJson("/backoffice/depenses/vehicule-detail?id={$vehicule->id}");

        // `categorie` = vraie propriété du véhicule (INTERNE ici), indépendante de l'usage
        // logistique — cf. test_create_expose_la_vraie_categorie_des_vehicules_independamment_de_lusage.
        $response->assertOk()
            ->assertJson([
                'nom' => 'Camion ELM 12',
                'immatriculation' => 'ELM-001-GN',
                'categorie' => 'interne',
            ]);
    }

    public function test_vehicule_detail_endpoint_returns_404_for_unknown_id(): void
    {
        $this->getJson('/backoffice/depenses/vehicule-detail?id=unknown')
            ->assertNotFound();
    }

    // ── Destroy ──────────────────────────────────────────────────────────────

    public function test_destroy_deletes_brouillon(): void
    {
        $depense = Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->delete("/backoffice/depenses/{$depense->id}")->assertRedirect();

        $this->assertSoftDeleted('depenses', ['id' => $depense->id]);
    }

    public function test_destroy_forbidden_for_soumis(): void
    {
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->delete("/backoffice/depenses/{$depense->id}")->assertForbidden();
    }

    public function test_destroy_forbidden_for_other_org(): void
    {
        $otherDepense = Depense::factory()->brouillon()->create();

        $this->delete("/backoffice/depenses/{$otherDepense->id}")->assertForbidden();
    }

    // ── Filtre REJETE ─────────────────────────────────────────────────────────

    public function test_filtre_rejete_retourne_depenses_rejetees(): void
    {
        Depense::factory()->rejete()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);
        Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->get('/backoffice/depenses?statut=rejete')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('depenses.data', 1)
                ->where('depenses.data.0.statut', 'rejete')
            );
    }

    public function test_update_allowed_from_rejete_status(): void
    {
        $depense = Depense::factory()->rejete()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $this->patch("/backoffice/depenses/{$depense->id}", [
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $this->user->sites()->first()->id,
            'montant' => 75000,
            'date_depense' => '2026-06-14',
            'commentaire' => 'Corrigé après rejet',
        ])->assertRedirect();

        $this->assertDatabaseHas('depenses', [
            'id' => $depense->id,
            'montant' => 75000,
        ]);
    }

    // ── Imprimer ──────────────────────────────────────────────────────────────

    public function test_imprimer_returns_ok_html(): void
    {
        $this->get('/backoffice/depenses/imprimer')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    public function test_imprimer_has_signature_column(): void
    {
        $content = $this->get('/backoffice/depenses/imprimer')->content();
        $this->assertStringContainsString('Signature', $content);
    }

    public function test_imprimer_has_no_valide_par_column(): void
    {
        $content = $this->get('/backoffice/depenses/imprimer')->content();
        $this->assertStringNotContainsString('Validé par', $content);
    }

    public function test_imprimer_has_window_print_script(): void
    {
        $content = $this->get('/backoffice/depenses/imprimer')->content();
        $this->assertStringContainsString('window.print()', $content);
    }

    public function test_imprimer_has_a4_print_rule(): void
    {
        $content = $this->get('/backoffice/depenses/imprimer')->content();
        $this->assertStringContainsString('size: A4', $content);
    }

    public function test_imprimer_respects_statut_filter(): void
    {
        // Dates distinctes visibles dans le rendu (d/m/Y)
        Depense::factory()->brouillon()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'date_depense' => '2020-01-15',
        ]);
        Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'date_depense' => '2020-02-20',
        ]);

        $content = $this->get('/backoffice/depenses/imprimer?statut=brouillon')->content();
        $this->assertStringContainsString('15/01/2020', $content);
        $this->assertStringNotContainsString('20/02/2020', $content);
    }

    public function test_imprimer_groups_by_site_with_page_break(): void
    {
        $site1 = Site::factory()->create(['organization_id' => $this->org->id, 'nom' => 'Matoto']);
        $site2 = Site::factory()->create(['organization_id' => $this->org->id, 'nom' => 'Dabompa']);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $site1->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $site2->id,
        ]);

        $content = $this->get('/backoffice/depenses/imprimer')->content();
        $this->assertStringContainsString('page-break-after', $content);
        $this->assertStringContainsString('Matoto', $content);
        $this->assertStringContainsString('Dabompa', $content);
    }

    public function test_imprimer_single_site_filter_shows_only_that_site(): void
    {
        $site1 = Site::factory()->create(['organization_id' => $this->org->id, 'nom' => 'Conakry']);
        $site2 = Site::factory()->create(['organization_id' => $this->org->id, 'nom' => 'Kindia']);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $site1->id,
        ]);
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
            'site_id' => $site2->id,
        ]);

        $content = $this->get('/backoffice/depenses/imprimer?'.http_build_query(['site_ids' => [$site1->id]]))->content();
        $this->assertStringContainsString('Conakry', $content);
        $this->assertStringNotContainsString('Kindia', $content);
    }

    public function test_imprimer_shows_org_name(): void
    {
        // Le nom org n'est rendu que si au moins une dépense existe (dans le @foreach)
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $content = $this->get('/backoffice/depenses/imprimer')->content();
        $this->assertStringContainsString($this->org->name, $content);
    }

    public function test_imprimer_shows_printed_by(): void
    {
        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $content = $this->get('/backoffice/depenses/imprimer')->content();
        $this->assertStringContainsString($this->user->name, $content);
    }

    public function test_imprimer_forbidden_for_unauthenticated(): void
    {
        $this->app['auth']->logout();
        $this->get('/backoffice/depenses/imprimer')->assertRedirect('/login');
    }

    // ── Historique ───────────────────────────────────────────────────────────

    public function test_historique_returns_logs_with_description(): void
    {
        $depense = Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        AuditLog::create([
            'organization_id' => $this->org->id,
            'auditable_type' => $depense->getMorphClass(),
            'auditable_id' => $depense->id,
            'event_code' => 'created',
            'event_label' => 'Créée',
            'actor_id' => $this->user->id,
            'actor_name_snapshot' => $this->user->name,
            'created_at' => now(),
        ]);

        $this->get("/backoffice/depenses/{$depense->id}/historique")
            ->assertOk()
            ->assertJson(['logs' => [
                ['event_code' => 'created', 'description' => 'Dépense créée'],
            ]]);
    }

    public function test_historique_forbidden_sans_permission(): void
    {
        $depense = Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $this->typeInterne->id,
        ]);

        $other = $this->makeUserWithPermissions($this->org, []);

        $this->actingAs($other)
            ->get("/backoffice/depenses/{$depense->id}/historique")
            ->assertForbidden();
    }

    public function test_historique_forbidden_for_other_org(): void
    {
        $otherDepense = Depense::factory()->create();

        $this->get("/backoffice/depenses/{$otherDepense->id}/historique")->assertForbidden();
    }
    // ── Filtre Propriétaire → Véhicules (docs/depenses-filtres.md) ────────────

    /** @return array{0: Proprietaire, 1: Vehicule, 2: Vehicule, 3: Vehicule} */
    private function proprietaireAvecTroisVehicules(): array
    {
        $proprietaire = Proprietaire::factory()->create([
            'organization_id' => $this->org->id,
            'prenom' => 'Mamadou',
            'nom' => 'DIALLO',
            'telephone' => '+224 623 16 48 33',
        ]);
        $vehicules = collect([['FANTA', 'JA473'], ['TOYOTA', 'RC125'], ['TRICYCLE', 'AB456']])
            ->map(fn ($v) => Vehicule::factory()->create([
                'organization_id' => $this->org->id,
                'proprietaire_id' => $proprietaire->id,
                'nom_vehicule' => $v[0],
                'immatriculation' => $v[1],
            ]));

        return [$proprietaire, ...$vehicules->all()];
    }

    private function depenseSur(string $beneficiaireType, string $beneficiaireId): Depense
    {
        $type = DepenseType::factory()->{$beneficiaireType}()->create(['organization_id' => $this->org->id]);

        return Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $type->id,
            'beneficiaire_type' => $beneficiaireType,
            'beneficiaire_id' => $beneficiaireId,
        ]);
    }

    public function test_index_propose_les_proprietaires_et_tous_leurs_vehicules_meme_sans_depense(): void
    {
        [$proprietaire] = $this->proprietaireAvecTroisVehicules();
        Proprietaire::factory()->create(['organization_id' => $this->org->id]); // sans véhicule
        Vehicule::factory()->create(); // autre organisation

        $this->get('/backoffice/depenses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('proprietaires', 1)
                ->where('proprietaires.0.value', $proprietaire->id)
                ->where('proprietaires.0.label', 'Mamadou DIALLO — +224 623 16 48 33')
                ->where('proprietaires.0.recherche', 'Mamadou DIALLO 224623164833')
                ->has('vehicules', 3)
                ->where('vehicules', fn ($vehicules) => collect($vehicules)->every(fn ($v) => $v['proprietaire_id'] === $proprietaire->id)
                    && collect($vehicules)->pluck('label')->sort()->values()->all() === ['FANTA — JA473', 'TOYOTA — RC125', 'TRICYCLE — AB456'])
            );
    }

    public function test_filtre_proprietaire_retourne_les_depenses_de_ses_vehicules_et_pas_celles_ou_il_est_concerne(): void
    {
        [$proprietaire, $fanta, $toyota] = $this->proprietaireAvecTroisVehicules();
        $depFanta = $this->depenseSur('vehicule', $fanta->id);
        $depToyota = $this->depenseSur('vehicule', $toyota->id);
        $this->depenseSur('proprietaire', $proprietaire->id); // avance : il est le concerné
        $this->depenseSur('vehicule', Vehicule::factory()->create(['organization_id' => $this->org->id])->id);

        $this->get("/backoffice/depenses?proprietaire_id={$proprietaire->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('depenses.data', 2)
                ->where('depenses.data', fn ($data) => collect($data)->pluck('id')->sort()->values()->all()
                    === collect([$depFanta->id, $depToyota->id])->sort()->values()->all())
                ->where('filters.proprietaire_id', $proprietaire->id)
            );
    }

    public function test_filtre_plusieurs_vehicules(): void
    {
        [, $fanta, $toyota, $tricycle] = $this->proprietaireAvecTroisVehicules();
        $this->depenseSur('vehicule', $fanta->id);
        $this->depenseSur('vehicule', $toyota->id);
        $this->depenseSur('vehicule', $tricycle->id);

        $this->get("/backoffice/depenses?vehicule_ids[]={$fanta->id}&vehicule_ids[]={$tricycle->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('depenses.data', 2)
                ->where('depenses.data', fn ($data) => collect($data)->pluck('vehicule_id')->sort()->values()->all()
                    === collect([$fanta->id, $tricycle->id])->sort()->values()->all())
                ->where('stats.total', 2)
            );
    }

    public function test_filtre_vehicule_hors_du_parc_du_proprietaire_ne_retourne_rien(): void
    {
        [$proprietaire, $fanta] = $this->proprietaireAvecTroisVehicules();
        $autre = Vehicule::factory()->create(['organization_id' => $this->org->id]);
        $this->depenseSur('vehicule', $fanta->id);
        $this->depenseSur('vehicule', $autre->id);

        $this->get("/backoffice/depenses?proprietaire_id={$proprietaire->id}&vehicule_ids[]={$autre->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 0));
    }

    public function test_filtre_proprietaire_d_une_autre_organisation_ne_retourne_rien(): void
    {
        [, $fanta] = $this->proprietaireAvecTroisVehicules();
        $this->depenseSur('vehicule', $fanta->id);
        $etranger = Proprietaire::factory()->create();
        Vehicule::factory()->create(['organization_id' => $etranger->organization_id, 'proprietaire_id' => $etranger->id]);

        $this->get("/backoffice/depenses?proprietaire_id={$etranger->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('depenses.data', 0));
    }
}
