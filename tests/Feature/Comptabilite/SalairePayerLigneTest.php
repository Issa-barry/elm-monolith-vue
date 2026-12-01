<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\StatutPeriodePaie;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaieLigne;
use App\Models\Personne;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\HasCaissesDediees;
use Tests\Feature\Concerns\PrepareLaPaieDepuisLesRh;
use Tests\TestCase;

/**
 * Le paiement d'une ligne de paie ne doit être possible que si sa PaiePeriode est
 * VALIDE_RH/PAYE — même règle que PaiePaiementController, désormais partagée via
 * PaiePolicy::pay() (voir SalaireController::payerLigne).
 *
 * Depuis le 26/10/2026, payer un salaire exige `comptabilite.payer` (la permission du bouton) et
 * non plus `rh-paie.pay` : le premier test, qui refusait `comptabilite.payer` seule, est remplacé
 * par les deux tests de permission ci-dessous (décision : le paiement relève de la Comptabilité).
 */
class SalairePayerLigneTest extends TestCase
{
    use HasCaissesDediees, PrepareLaPaieDepuisLesRh, RefreshDatabase;

    private Organization $org;

    private Site $site;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        $this->site = Site::create(['organization_id' => $this->org->id, 'nom' => 'Dépôt', 'type' => 'depot']);
    }

    private function makeUser(array $permissions): User
    {
        Role::firstOrCreate(['name' => 'admin_entreprise', 'guard_name' => 'web']);
        foreach ($permissions as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }

        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole('admin_entreprise');
        $user->givePermissionTo($permissions);
        $user->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        return $this->user = $user;
    }

    private function makeLigne(StatutPeriodePaie $statutPeriode): PaieLigne
    {
        $personne = Personne::create([
            'organization_id' => $this->org->id,
            'nom' => 'CAMARA',
            'prenom' => 'Test',
            'telephone' => '+224'.fake()->unique()->numerify('#########'),
        ]);

        $employe = Employe::create([
            'organization_id' => $this->org->id,
            'personne_id' => $personne->id,
            'matricule' => '000001',
            'type_employe' => 'interne',
            'site_id' => $this->site->id,
            'statut' => 'actif',
        ]);

        Contrat::create([
            'organization_id' => $this->org->id,
            'employe_id' => $employe->id,
            'type_contrat' => 'cdi',
            'date_debut' => '2025-01-01',
            'salaire_base' => 1_000_000,
            'statut_contrat' => 'actif',
        ]);

        // Paie préparée comme en production (transmission RH reprise), puis statut voulu pour le test.
        $periode = $this->preparerPaieDepuisRh($this->org, 1, 2025, $statutPeriode);

        return PaieLigne::where('paie_periode_id', $periode->id)
            ->where('employe_id', $employe->id)
            ->firstOrFail();
    }

    public function test_payer_ligne_autorise_avec_comptabilite_payer_seule(): void
    {
        $ligne = $this->makeLigne(StatutPeriodePaie::VALIDE_RH);
        $user = $this->makeUser(['comptabilite.payer']); // pas de rh-paie.pay
        $this->equiperPayeurEspeces($user, $this->site->id);

        $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => 100_000,
                'date_paiement' => now()->toDateString(),
                'mode_paiement' => 'especes',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertEquals(100_000, (float) $ligne->fresh()->deja_paye);
    }

    public function test_payer_ligne_refuse_avec_rh_paie_pay_seule(): void
    {
        $ligne = $this->makeLigne(StatutPeriodePaie::VALIDE_RH);
        $user = $this->makeUser(['rh-paie.pay']); // pas de comptabilite.payer

        $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => 100_000,
                'date_paiement' => now()->toDateString(),
                'mode_paiement' => 'especes',
            ])
            ->assertStatus(403);

        $this->assertDatabaseCount('paie_paiements', 0);
    }

    public function test_payer_ligne_refuse_si_periode_brouillon(): void
    {
        $ligne = $this->makeLigne(StatutPeriodePaie::BROUILLON);
        $user = $this->makeUser(['comptabilite.payer', 'rh-paie.pay']);

        $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => 100_000,
                'date_paiement' => now()->toDateString(),
                'mode_paiement' => 'especes',
            ])
            ->assertStatus(403);

        $this->assertDatabaseCount('paie_paiements', 0);
    }

    public function test_payer_ligne_refuse_si_periode_calcule(): void
    {
        $ligne = $this->makeLigne(StatutPeriodePaie::CALCULE);
        $user = $this->makeUser(['comptabilite.payer', 'rh-paie.pay']);

        $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => 100_000,
                'date_paiement' => now()->toDateString(),
                'mode_paiement' => 'especes',
            ])
            ->assertStatus(403);

        $this->assertDatabaseCount('paie_paiements', 0);
    }

    public function test_payer_ligne_autorise_si_periode_valide_rh(): void
    {
        $ligne = $this->makeLigne(StatutPeriodePaie::VALIDE_RH);
        $user = $this->makeUser(['comptabilite.payer', 'rh-paie.pay']);
        $this->equiperPayeurEspeces($user, $this->site->id);

        $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('comptabilite.salaires.payer', $ligne), [
                'montant' => 100_000,
                'date_paiement' => now()->toDateString(),
                'mode_paiement' => 'especes',
            ])
            ->assertRedirect();

        $this->assertEquals(100_000, (float) $ligne->fresh()->deja_paye);
    }
}
