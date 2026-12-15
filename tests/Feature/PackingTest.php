<?php

namespace Tests\Feature;

use App\Enums\PackingShift;
use App\Enums\PackingStatut;
use App\Features\ModuleFeature;
use App\Models\Organization;
use App\Models\Packing;
use App\Models\Personne;
use App\Models\Prestataire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Pennant\Feature;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

class PackingTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser(['packings.read', 'packings.create', 'packings.update', 'packings.delete']);
        Feature::for($this->org)->activate(ModuleFeature::PACKINGS);
    }

    private function makePrestataire(Organization $org): Prestataire
    {
        return Prestataire::create([
            'organization_id' => $org->id,
            'nom' => 'MACHINISTE TEST',
            'type' => 'machiniste',
            'is_active' => true,
        ]);
    }

    private function makePacking(Organization $org, Prestataire $prestataire, array $overrides = []): Packing
    {
        return Packing::create(array_merge([
            'organization_id' => $org->id,
            'prestataire_id' => $prestataire->id,
            'date' => now()->toDateString(),
            'nb_rouleaux' => 10,
            'prix_par_rouleau' => 5000,
            'statut' => PackingStatut::IMPAYEE,
        ], $overrides));
    }

    // ── index ─────────────────────────────────────────────────────────────────

    public function test_index_returns_200_for_authorized_user(): void
    {
        $this->actingAs($this->user)
            ->get(route('packings.index'))
            ->assertStatus(200);
    }

    public function test_index_redirects_unauthenticated_user(): void
    {
        $this->get(route('packings.index'))->assertRedirect(route('login'));
    }

    public function test_index_returns_403_without_permission(): void
    {
        $user = $this->makeAdminUser();

        $this->actingAs($user)
            ->get(route('packings.index'))
            ->assertStatus(403);
    }

    public function test_index_filtre_par_statut_recherche_et_periode_cote_serveur(): void
    {
        $this->travelTo('2026-11-20 10:00:00');
        $prestataire = $this->makePrestataire($this->org);
        $prestataire->forceFill(['personne_id' => Personne::factory()->create(['organization_id' => $this->org->id, 'nom' => 'MACHINISTE', 'prenom' => 'Test'])->id])->save();
        $autre = $this->makePrestataire($this->org);
        $hier = $this->makePacking($this->org, $prestataire, ['date' => '2026-11-19']);
        $octobre = $this->makePacking($this->org, $prestataire, ['date' => '2026-10-31', 'statut' => PackingStatut::PAYEE]);
        $autreHier = $this->makePacking($this->org, $autre, ['date' => '2026-11-19']);

        $references = fn (array $filtres) => collect($this->actingAs($this->user)
            ->get(route('packings.index', $filtres))
            ->assertOk()
            ->assertSessionHasNoErrors()
            ->viewData('page')['props']['packings'])->pluck('reference')->sort()->values()->all();
        $tri = fn (Packing ...$packings) => collect($packings)->pluck('reference')->sort()->values()->all();

        $this->assertSame($tri($hier, $autreHier), $references(['periode' => 'hier']));
        $this->assertSame($tri($octobre), $references(['periode' => 'mois_precedent']));
        $this->assertSame($tri($octobre), $references(['statut' => 'payee']));
        $this->assertSame($tri($hier, $octobre), $references(['recherche' => 'machiniste']));
        $this->assertSame($tri($autreHier), $references(['recherche' => $autreHier->reference]));
        $this->assertSame($tri($hier), $references(['recherche' => 'MACHINISTE', 'date_debut' => '2026-11-01', 'date_fin' => '2026-11-20']));

        $this->actingAs($this->user)
            ->get(route('packings.index', ['statut' => 'payee', 'periode' => 'hier']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.statut', 'payee')
                ->where('filters.periode', 'hier')
                ->where('statut_options', PackingStatut::options()));
    }

    public function test_index_refuse_un_filtre_invalide(): void
    {
        $this->actingAs($this->user)
            ->get(route('packings.index', ['statut' => 'inconnu']))
            ->assertSessionHasErrors('statut');
        $this->actingAs($this->user)
            ->get(route('packings.index', ['date_debut' => '2026-11-04', 'date_fin' => '2026-11-01']))
            ->assertSessionHasErrors(['date_fin' => 'La date de fin doit être postérieure ou égale à la date de début.']);
    }

    // ── create ────────────────────────────────────────────────────────────────

    public function test_create_returns_200_for_authorized_user(): void
    {
        $this->actingAs($this->user)
            ->get(route('packings.create'))
            ->assertStatus(200);
    }

    // ── store ─────────────────────────────────────────────────────────────────

    public function test_store_creates_packing_and_redirects(): void
    {
        $prestataire = $this->makePrestataire($this->org);

        $response = $this->actingAs($this->user)
            ->post(route('packings.store'), [
                'prestataire_id' => $prestataire->id,
                'date' => now()->toDateString(),
                'shift' => 'jour',
                'nb_rouleaux' => 5,
                'prix_par_rouleau' => 1000,
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('packings', [
            'organization_id' => $this->org->id,
            'prestataire_id' => $prestataire->id,
            'nb_rouleaux' => 5,
            'shift' => 'jour',
        ]);
    }

    public function test_store_fails_with_empty_data(): void
    {
        $this->actingAs($this->user)
            ->post(route('packings.store'), [])
            ->assertSessionHasErrors(['prestataire_id', 'date', 'shift', 'nb_rouleaux', 'prix_par_rouleau']);
    }

    public function test_store_creates_packing_with_nuit_shift(): void
    {
        $prestataire = $this->makePrestataire($this->org);

        $this->actingAs($this->user)
            ->post(route('packings.store'), [
                'prestataire_id' => $prestataire->id,
                'date' => now()->toDateString(),
                'shift' => 'nuit',
                'nb_rouleaux' => 3,
                'prix_par_rouleau' => 2000,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('packings', [
            'organization_id' => $this->org->id,
            'shift' => 'nuit',
        ]);
    }

    public function test_store_fails_with_invalid_shift(): void
    {
        $prestataire = $this->makePrestataire($this->org);

        $this->actingAs($this->user)
            ->post(route('packings.store'), [
                'prestataire_id' => $prestataire->id,
                'date' => now()->toDateString(),
                'shift' => 'matin',
                'nb_rouleaux' => 5,
                'prix_par_rouleau' => 1000,
            ])
            ->assertSessionHasErrors('shift');
    }

    public function test_store_fails_with_prestataire_from_other_org(): void
    {
        $otherOrg = Organization::factory()->create();
        $prestataire = $this->makePrestataire($otherOrg);

        $this->actingAs($this->user)
            ->post(route('packings.store'), [
                'prestataire_id' => $prestataire->id,
                'date' => now()->toDateString(),
                'nb_rouleaux' => 5,
                'prix_par_rouleau' => 1000,
            ])
            ->assertSessionHasErrors('prestataire_id');
    }

    // ── show ──────────────────────────────────────────────────────────────────

    public function test_show_returns_200_for_authorized_user(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire);

        $this->actingAs($this->user)
            ->get(route('packings.show', $packing))
            ->assertStatus(200);
    }

    public function test_show_returns_403_for_other_organization(): void
    {
        $otherOrg = Organization::factory()->create();
        $prestataire = $this->makePrestataire($otherOrg);
        $packing = $this->makePacking($otherOrg, $prestataire);

        $this->actingAs($this->user)
            ->get(route('packings.show', $packing))
            ->assertStatus(403);
    }

    // ── edit ──────────────────────────────────────────────────────────────────

    public function test_edit_returns_200_for_impayee_packing(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire);

        $this->actingAs($this->user)
            ->get(route('packings.edit', $packing))
            ->assertStatus(200);
    }

    public function test_edit_returns_403_for_paid_packing(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire, ['statut' => PackingStatut::PAYEE]);

        $this->actingAs($this->user)
            ->get(route('packings.edit', $packing))
            ->assertStatus(403);
    }

    // ── update ────────────────────────────────────────────────────────────────

    public function test_update_modifies_impayee_packing_and_redirects(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire);

        $this->actingAs($this->user)
            ->put(route('packings.update', $packing), [
                'prestataire_id' => $prestataire->id,
                'date' => now()->toDateString(),
                'shift' => 'nuit',
                'nb_rouleaux' => 20,
                'prix_par_rouleau' => 2000,
            ])
            ->assertRedirect(route('packings.show', $packing));

        $this->assertDatabaseHas('packings', [
            'id' => $packing->id,
            'nb_rouleaux' => 20,
            'montant' => 40000,
            'shift' => 'nuit',
        ]);
    }

    public function test_update_returns_403_for_paid_packing(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire, ['statut' => PackingStatut::PAYEE]);

        $this->actingAs($this->user)
            ->put(route('packings.update', $packing), [
                'prestataire_id' => $prestataire->id,
                'date' => now()->toDateString(),
                'shift' => 'jour',
                'nb_rouleaux' => 20,
                'prix_par_rouleau' => 2000,
            ])
            ->assertStatus(403);
    }

    public function test_update_fails_with_invalid_shift(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire);

        $this->actingAs($this->user)
            ->put(route('packings.update', $packing), [
                'prestataire_id' => $prestataire->id,
                'date' => now()->toDateString(),
                'shift' => 'soir',
                'nb_rouleaux' => 10,
                'prix_par_rouleau' => 1000,
            ])
            ->assertSessionHasErrors('shift');
    }

    public function test_shift_default_is_jour(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire);

        $this->assertEquals(PackingShift::JOUR, $packing->fresh()->shift);
    }

    public function test_packingdata_includes_shift(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire, ['shift' => PackingShift::NUIT]);

        $response = $this->actingAs($this->user)
            ->get(route('packings.show', $packing));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Packings/Show')
            ->where('packing.shift', 'nuit')
            ->where('packing.shift_label', 'Nuit')
        );
    }

    // ── destroy ───────────────────────────────────────────────────────────────

    public function test_destroy_deletes_impayee_packing_and_redirects(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire);

        $this->actingAs($this->user)
            ->delete(route('packings.destroy', $packing))
            ->assertRedirect(route('packings.index'));

        $this->assertSoftDeleted('packings', ['id' => $packing->id]);
    }

    public function test_destroy_returns_403_for_paid_packing(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire, ['statut' => PackingStatut::PAYEE]);

        $this->actingAs($this->user)
            ->delete(route('packings.destroy', $packing))
            ->assertStatus(403);
    }

    // ── annuler ───────────────────────────────────────────────────────────────

    public function test_annuler_sets_statut_to_annulee(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire);

        $this->actingAs($this->user)
            ->patch(route('packings.annuler', $packing))
            ->assertRedirect();

        $this->assertEquals(PackingStatut::ANNULEE, $packing->fresh()->statut);
    }

    public function test_annuler_returns_403_if_already_annulee(): void
    {
        $prestataire = $this->makePrestataire($this->org);
        $packing = $this->makePacking($this->org, $prestataire, ['statut' => PackingStatut::ANNULEE]);

        $this->actingAs($this->user)
            ->patch(route('packings.annuler', $packing))
            ->assertStatus(403);
    }
}
