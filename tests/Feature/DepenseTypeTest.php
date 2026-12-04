<?php

namespace Tests\Feature;

use App\Enums\CategorieDepense;
use App\Models\Depense;
use App\Models\DepenseType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Types de dépense — module Dépenses (déménagé des Paramètres le 2026-08-24,
 * cf. redirection de l'ancienne URL testée ci-dessous).
 */
class DepenseTypeTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser(['parametres.read', 'parametres.update']);
        $this->actingAs($this->user);
    }

    // ── Index ────────────────────────────────────────────────────────────────

    public function test_index_renders_with_types_and_categories(): void
    {
        DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'Restauration',
            'code' => 'bouffe',
        ]);

        $this->get('/backoffice/depenses/types')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Depenses/Types/Index')
                ->has('types', 1)
                ->has('categories')
            );
    }

    public function test_index_does_not_return_other_org_types(): void
    {
        DepenseType::factory()->create(['organization_id' => $this->org->id]);
        DepenseType::factory()->create(); // autre org

        $this->get('/backoffice/depenses/types')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('types', 1));
    }

    public function test_index_forbidden_sans_permission(): void
    {
        $other = $this->makeUserWithPermissions($this->org, []);

        $this->actingAs($other)
            ->get('/backoffice/depenses/types')
            ->assertForbidden();
    }

    // ── Ancienne URL Paramètres → redirection ───────────────────────────────

    public function test_old_settings_url_redirects_to_new_location(): void
    {
        $this->get('/settings/depense-types')
            ->assertRedirect('/backoffice/depenses/types');
    }

    // ── Store ────────────────────────────────────────────────────────────────

    public function test_store_creates_type_without_providing_code(): void
    {
        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Carburant',
            'categorie' => CategorieDepense::VEHICULE->value,
            'commentaire_obligatoire' => false,
            'justificatif_obligatoire' => false,
            'is_active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('depense_types', [
            'organization_id' => $this->org->id,
            'libelle' => 'Carburant',
            'categorie' => CategorieDepense::VEHICULE->value,
        ]);
    }

    public function test_store_generates_code_from_libelle(): void
    {
        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Achat pneu',
            'categorie' => CategorieDepense::VEHICULE->value,
            'is_active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('depense_types', [
            'organization_id' => $this->org->id,
            'code' => 'achat_pneu',
        ]);
    }

    // ── Libellé unique (ADR 0076) ────────────────────────────────────────────
    // Remplace l'ancien comportement (second « Carburant » créé avec le code `carburant_2`),
    // à l'origine des doublons constatés en production le 03/12/2026.

    public function test_store_refuse_un_libelle_deja_utilise_majuscules_accents_et_espaces_ignores(): void
    {
        DepenseType::factory()->vehicule()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'Électricité bureau',
        ]);

        foreach (['Électricité bureau', 'ELECTRICITE BUREAU', '  electricité   bureau '] as $libelle) {
            $this->post('/backoffice/depenses/types', [
                'libelle' => $libelle,
                'categorie' => CategorieDepense::VEHICULE->value,
            ])->assertSessionHasErrors(['libelle' => 'Le type de dépense « Électricité bureau » existe déjà (réf. 1, Véhicule).']);
        }

        $this->assertSame(1, DepenseType::where('organization_id', $this->org->id)->count());
    }

    public function test_store_refuse_le_meme_libelle_pour_un_autre_concerne(): void
    {
        DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id, 'libelle' => 'Carburant']);

        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Carburant',
            'categorie' => CategorieDepense::INTERNE->value,
        ])->assertSessionHasErrors('libelle');

        $this->assertSame(1, DepenseType::where('organization_id', $this->org->id)->count());
    }

    public function test_store_refuse_le_libelle_d_un_type_desactive_et_invite_a_le_reactiver(): void
    {
        DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'Carburant',
            'is_active' => false,
        ]);

        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Carburant',
            'categorie' => CategorieDepense::INTERNE->value,
        ])->assertSessionHasErrors(['libelle' => 'Le type de dépense « Carburant » existe déjà (réf. 1, Interne). Il est désactivé : réactivez-le plutôt que de créer un doublon.']);
    }

    public function test_store_accepte_un_libelle_utilise_dans_une_autre_organisation(): void
    {
        DepenseType::factory()->interne()->create(['libelle' => 'Carburant']);

        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Carburant',
            'categorie' => CategorieDepense::INTERNE->value,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, DepenseType::where('organization_id', $this->org->id)->count());
    }

    public function test_la_base_refuse_un_doublon_de_libelle_hors_validation(): void
    {
        DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'Carburant']);

        $this->expectException(UniqueConstraintViolationException::class);

        DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id, 'libelle' => 'CARBURANT']);
    }

    // ── Référence (ADR 0076) ─────────────────────────────────────────────────

    public function test_la_reference_est_incrementee_de_un_par_organisation(): void
    {
        foreach (['Carburant', 'Vidange', 'Loyer'] as $libelle) {
            $this->post('/backoffice/depenses/types', [
                'libelle' => $libelle,
                'categorie' => CategorieDepense::INTERNE->value,
            ])->assertSessionHasNoErrors();
        }
        $autreOrganisation = DepenseType::factory()->interne()->create(['libelle' => 'Carburant']);

        $this->assertSame(
            ['Carburant' => 1, 'Vidange' => 2, 'Loyer' => 3],
            DepenseType::where('organization_id', $this->org->id)->orderBy('reference')->pluck('reference', 'libelle')->all(),
        );
        $this->assertSame(1, $autreOrganisation->reference);
    }

    public function test_la_reference_d_un_type_supprime_n_est_jamais_reutilisee(): void
    {
        $premier = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);
        $second = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);
        $second->delete();

        $troisieme = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);

        $this->assertSame([1, 2, 3], [$premier->reference, $second->reference, $troisieme->reference]);
    }

    public function test_la_reference_ne_se_modifie_pas(): void
    {
        $type = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'Loyer']);

        $this->put("/backoffice/depenses/types/{$type->id}", [
            'libelle' => 'Loyer',
            'reference' => 99,
            'categorie' => CategorieDepense::INTERNE->value,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $type->fresh()->reference);
    }

    public function test_index_expose_la_reference(): void
    {
        DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);

        $this->get('/backoffice/depenses/types')
            ->assertInertia(fn (Assert $page) => $page->where('types.0.reference', 1));
    }

    public function test_store_generates_new_code_when_matching_code_is_soft_deleted(): void
    {
        $type = DepenseType::factory()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'Carburant',
            'code' => 'carburant',
        ]);
        $type->delete();

        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Carburant',
            'categorie' => CategorieDepense::VEHICULE->value,
            'is_active' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('depense_types', [
            'organization_id' => $this->org->id,
            'code' => 'carburant_2',
            'deleted_at' => null,
        ]);
    }

    public function test_store_requires_libelle(): void
    {
        $this->post('/backoffice/depenses/types', [
            'categorie' => CategorieDepense::VEHICULE->value,
            'is_active' => true,
        ])->assertSessionHasErrors(['libelle']);
    }

    public function test_store_requires_categorie(): void
    {
        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Test',
            'is_active' => true,
        ])->assertSessionHasErrors(['categorie']);
    }

    public function test_store_rejects_invalid_categorie(): void
    {
        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Test',
            'categorie' => 'invalid_categorie',
            'is_active' => true,
        ])->assertSessionHasErrors(['categorie']);
    }

    public function test_store_forbidden_sans_permission_gestion(): void
    {
        $readOnly = $this->makeUserWithPermissions($this->org, ['parametres.read']);

        $this->actingAs($readOnly)
            ->post('/backoffice/depenses/types', [
                'libelle' => 'Test',
                'categorie' => CategorieDepense::INTERNE->value,
                'is_active' => true,
            ])
            ->assertForbidden();
    }

    // ── Update ───────────────────────────────────────────────────────────────

    public function test_update_modifies_type(): void
    {
        $type = DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'Ancien libellé',
        ]);

        $this->put("/backoffice/depenses/types/{$type->id}", [
            'libelle' => 'Nouveau libellé',
            'categorie' => CategorieDepense::EMPLOYE->value,
            'commentaire_obligatoire' => true,
            'justificatif_obligatoire' => false,
            'is_active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('depense_types', [
            'id' => $type->id,
            'libelle' => 'Nouveau libellé',
            'categorie' => CategorieDepense::EMPLOYE->value,
            'commentaire_obligatoire' => true,
        ]);
    }

    // ── Effet sur la paie (type_paie) : retenues seulement ──────────────────

    public function test_un_type_employe_peut_etre_une_avance_sur_salaire(): void
    {
        $type = DepenseType::factory()->employe()->create([
            'organization_id' => $this->org->id,
            'libelle' => 'AVANCE SUR SALAIRE-SALARIE',
            'type_paie' => null,
        ]);

        $this->put("/backoffice/depenses/types/{$type->id}", [
            'libelle' => 'AVANCE SUR SALAIRE-SALARIE',
            'categorie' => CategorieDepense::EMPLOYE->value,
            'type_paie' => 'avance',
            'is_active' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame('avance', $type->fresh()->type_paie);
    }

    public function test_une_depense_ne_peut_plus_creer_de_prime_ni_d_autre_gain(): void
    {
        foreach (['prime', 'autre_gain'] as $gain) {
            $this->post('/backoffice/depenses/types', [
                'libelle' => "Type {$gain}",
                'categorie' => CategorieDepense::EMPLOYE->value,
                'type_paie' => $gain,
            ])->assertSessionHasErrors('type_paie');
        }

        $this->assertDatabaseMissing('depense_types', ['type_paie' => 'prime']);
        $this->assertDatabaseMissing('depense_types', ['type_paie' => 'autre_gain']);
    }

    public function test_un_type_existant_ne_peut_pas_passer_en_prime(): void
    {
        $type = DepenseType::factory()->employe()->create(['organization_id' => $this->org->id, 'type_paie' => null]);

        $this->put("/backoffice/depenses/types/{$type->id}", [
            'libelle' => $type->libelle,
            'categorie' => CategorieDepense::EMPLOYE->value,
            'type_paie' => 'prime',
            'is_active' => true,
        ])->assertSessionHasErrors('type_paie');

        $this->assertNull($type->fresh()->type_paie);
    }

    public function test_seul_un_type_employe_peut_avoir_un_effet_sur_la_paie(): void
    {
        $this->post('/backoffice/depenses/types', [
            'libelle' => 'Carburant',
            'categorie' => CategorieDepense::VEHICULE->value,
            'type_paie' => 'retenue',
        ])->assertSessionHasErrors('type_paie');
    }

    public function test_un_remboursement_de_frais_reste_hors_paie(): void
    {
        $this->post('/backoffice/depenses/types', [
            'libelle' => 'REMBOURSEMENT-SALARIE',
            'categorie' => CategorieDepense::EMPLOYE->value,
            'type_paie' => '',
        ])->assertSessionHasNoErrors();

        $this->assertNull(DepenseType::where('libelle', 'REMBOURSEMENT-SALARIE')->firstOrFail()->type_paie);
    }

    public function test_l_ecran_ne_propose_que_les_retenues(): void
    {
        $this->get('/backoffice/depenses/types')
            ->assertInertia(fn (Assert $page) => $page
                ->has('type_paie_options', 4)
                ->where('type_paie_options.0.value', 'avance'));
    }

    public function test_update_does_not_change_code(): void
    {
        $type = DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
            'code' => 'code_original',
            'libelle' => 'Ancien libellé',
        ]);

        $this->put("/backoffice/depenses/types/{$type->id}", [
            'libelle' => 'Nouveau libellé',
            'categorie' => CategorieDepense::INTERNE->value,
            'is_active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('depense_types', [
            'id' => $type->id,
            'code' => 'code_original',
        ]);
    }

    public function test_update_refuse_de_renommer_avec_le_libelle_d_un_autre_type(): void
    {
        DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'Carburant']);
        $type = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'Gasoil']);

        $this->put("/backoffice/depenses/types/{$type->id}", [
            'libelle' => 'carburant',
            'categorie' => CategorieDepense::INTERNE->value,
        ])->assertSessionHasErrors('libelle');

        $this->assertSame('Gasoil', $type->fresh()->libelle);
    }

    /** Rattrapage des doublons par renommage (ADR 0076) : l'historique des dépenses reste intact. */
    public function test_renommer_un_type_ne_modifie_aucune_depense(): void
    {
        $type = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'CARBURANT', 'code' => 'carburant_2']);
        $depense = Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $type->id,
            'montant' => 4_000_000,
        ]);
        $avant = $depense->fresh()->getAttributes();

        $this->travel(1)->hours();
        $this->put("/backoffice/depenses/types/{$type->id}", [
            'libelle' => 'CARBURANT INTERNE',
            'categorie' => CategorieDepense::INTERNE->value,
        ])->assertSessionHasNoErrors();

        $this->assertSame($avant, $depense->fresh()->getAttributes());
        $this->assertSame(['carburant_2', 1], [$type->fresh()->code, $type->fresh()->reference]);
    }

    public function test_update_garde_son_propre_libelle_meme_en_changeant_la_casse(): void
    {
        $type = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'CARBURANT INTERNE']);

        $this->put("/backoffice/depenses/types/{$type->id}", [
            'libelle' => 'Carburant interne',
            'categorie' => CategorieDepense::INTERNE->value,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Carburant interne', $type->fresh()->libelle);
    }

    public function test_update_d_un_type_d_une_autre_organisation_ne_revele_pas_ses_libelles(): void
    {
        $autre = DepenseType::factory()->interne()->create(['libelle' => 'Secret']);
        DepenseType::factory()->interne()->create(['organization_id' => $autre->organization_id, 'libelle' => 'Libellé confidentiel']);

        $this->put("/backoffice/depenses/types/{$autre->id}", [
            'libelle' => 'Libellé confidentiel',
            'categorie' => CategorieDepense::INTERNE->value,
        ])->assertForbidden();
    }

    public function test_update_cannot_touch_other_org_type(): void
    {
        $otherType = DepenseType::factory()->interne()->create();

        $this->put("/backoffice/depenses/types/{$otherType->id}", [
            'libelle' => 'Hack',
            'categorie' => CategorieDepense::INTERNE->value,
            'is_active' => true,
        ])->assertForbidden();
    }

    // ── Toggle ───────────────────────────────────────────────────────────────

    public function test_toggle_flips_is_active(): void
    {
        $type = DepenseType::factory()->interne()->create([
            'organization_id' => $this->org->id,
            'is_active' => true,
        ]);

        $this->patch("/backoffice/depenses/types/{$type->id}/toggle")
            ->assertRedirect();

        $this->assertDatabaseHas('depense_types', ['id' => $type->id, 'is_active' => false]);
    }

    public function test_toggle_forbidden_sans_permission(): void
    {
        $readOnly = $this->makeUserWithPermissions($this->org, ['parametres.read']);
        $type = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);

        $this->actingAs($readOnly)
            ->patch("/backoffice/depenses/types/{$type->id}/toggle")
            ->assertForbidden();
    }

    public function test_toggle_cannot_touch_other_org_type(): void
    {
        $otherType = DepenseType::factory()->interne()->create();

        $this->patch("/backoffice/depenses/types/{$otherType->id}/toggle")
            ->assertForbidden();
    }

    // ── Destroy ──────────────────────────────────────────────────────────────

    public function test_destroy_deletes_unused_type(): void
    {
        $type = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);

        $this->delete("/backoffice/depenses/types/{$type->id}")->assertRedirect();

        $this->assertSoftDeleted('depense_types', ['id' => $type->id]);
    }

    public function test_destroy_blocked_when_type_has_depenses(): void
    {
        $type = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);

        Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'depense_type_id' => $type->id,
        ]);

        $this->delete("/backoffice/depenses/types/{$type->id}")
            ->assertSessionHasErrors(['delete']);

        $this->assertDatabaseHas('depense_types', ['id' => $type->id, 'deleted_at' => null]);
    }

    public function test_destroy_forbidden_sans_permission(): void
    {
        $readOnly = $this->makeUserWithPermissions($this->org, ['parametres.read']);
        $type = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);

        $this->actingAs($readOnly)
            ->delete("/backoffice/depenses/types/{$type->id}")
            ->assertForbidden();
    }

    public function test_destroy_cannot_touch_other_org_type(): void
    {
        $otherType = DepenseType::factory()->interne()->create();

        $this->delete("/backoffice/depenses/types/{$otherType->id}")
            ->assertForbidden();
    }

    // ── Filtrage par concerné ────────────────────────────────────────────────

    public function test_index_returns_categorie_options_for_concerne_selector(): void
    {
        $this->get('/backoffice/depenses/types')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('categories')
                ->where('categories.0.value', CategorieDepense::VEHICULE->value)
                ->where('categories.1.value', CategorieDepense::PROPRIETAIRE->value)
            );
    }

    public function test_types_per_concerne_are_independent(): void
    {
        DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id, 'libelle' => 'Carburant']);
        DepenseType::factory()->employe()->create(['organization_id' => $this->org->id, 'libelle' => 'Avance salaire']);
        DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'Électricité']);

        $this->get('/backoffice/depenses/types')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('types', 3));
    }

    // ── Export Excel ─────────────────────────────────────────────────────────

    public function test_export_excel_returns_xlsx_file(): void
    {
        DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'Électricité']);

        $response = $this->get('/backoffice/depenses/types/export/excel');

        $response->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml',
            $response->headers->get('content-type')
        );
    }

    public function test_export_excel_respects_categorie_filter(): void
    {
        DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'Électricité']);
        DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id, 'libelle' => 'Carburant']);

        $this->get('/backoffice/depenses/types/export/excel?categorie='.CategorieDepense::VEHICULE->value)
            ->assertOk();
    }

    public function test_export_excel_forbidden_sans_permission_gestion(): void
    {
        $readOnly = $this->makeUserWithPermissions($this->org, ['parametres.read']);

        $this->actingAs($readOnly)
            ->get('/backoffice/depenses/types/export/excel')
            ->assertForbidden();
    }

    // ── Export PDF ───────────────────────────────────────────────────────────

    public function test_export_pdf_returns_pdf_file(): void
    {
        DepenseType::factory()->interne()->create(['organization_id' => $this->org->id, 'libelle' => 'Électricité']);

        $response = $this->get('/backoffice/depenses/types/export/pdf');

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_export_pdf_forbidden_sans_permission_gestion(): void
    {
        $readOnly = $this->makeUserWithPermissions($this->org, ['parametres.read']);

        $this->actingAs($readOnly)
            ->get('/backoffice/depenses/types/export/pdf')
            ->assertForbidden();
    }

    // ── Modèle d'import ──────────────────────────────────────────────────────

    public function test_import_template_downloads_xlsx(): void
    {
        $response = $this->get('/backoffice/depenses/types/import/modele');

        $response->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml',
            $response->headers->get('content-type')
        );
    }

    public function test_import_template_forbidden_sans_permission_gestion(): void
    {
        $readOnly = $this->makeUserWithPermissions($this->org, ['parametres.read']);

        $this->actingAs($readOnly)
            ->get('/backoffice/depenses/types/import/modele')
            ->assertForbidden();
    }
}
