<?php

namespace Tests\Feature;

use App\Enums\StatutLignePaie;
use App\Enums\StatutPeriodePaie;
use App\Enums\TypeVariablePaie;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\PaieVariable;
use App\Models\Personne;
use App\Models\Site;
use App\Models\User;
use App\Services\PaieCalculService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\HasCaissesDediees;
use Tests\Feature\Concerns\PrepareLaPaieDepuisLesRh;
use Tests\TestCase;

class PaieTest extends TestCase
{
    use HasCaissesDediees, PrepareLaPaieDepuisLesRh, RefreshDatabase;

    private Organization $org;

    private User $user;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->site = Site::create(['organization_id' => $this->org->id, 'nom' => 'Dépôt', 'type' => 'depot']);
        // comptabilite.payer : depuis le 26/10/2026, payer un salaire (même par l'ancienne route
        // Paie RH) exige la permission de la Comptabilité (PaiePolicy::pay). Annuler un paiement a sa
        // propre permission depuis le 02/12/2026 (décision D9).
        $this->user = $this->makeUser([
            'rh-paie.read', 'rh-paie.create', 'rh-paie.update', 'rh-paie.delete',
            'rh-paie.validate', 'rh-paie.pay', 'rh-paie.close', 'comptabilite.payer',
            'comptabilite.annuler_paiement_salaire',
        ]);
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

        return $user;
    }

    private function makeEmployeAvecContrat(string $dateDebut, ?string $dateFin = null, float $salaire = 1_000_000): array
    {
        static $seq = 0;
        $seq++;

        $personne = Personne::create([
            'organization_id' => $this->org->id,
            'nom' => 'BARRY',
            'prenom' => 'Test',
            'telephone' => '+224'.fake()->unique()->numerify('#########'),
        ]);

        $employe = Employe::create([
            'organization_id' => $this->org->id,
            'personne_id' => $personne->id,
            'matricule' => str_pad((string) $seq, 6, '0', STR_PAD_LEFT),
            'type_employe' => 'interne',
            'site_id' => $this->site->id,
            'statut' => 'actif',
        ]);

        $contrat = Contrat::create([
            'organization_id' => $this->org->id,
            'employe_id' => $employe->id,
            'type_contrat' => 'cdi',
            'date_debut' => $dateDebut,
            'date_fin' => $dateFin,
            'salaire_base' => $salaire,
            'statut_contrat' => 'actif',
        ]);

        return [$employe, $contrat];
    }

    private function makePeriode(array $overrides = []): PaiePeriode
    {
        return PaiePeriode::create(array_merge([
            'organization_id' => $this->org->id,
            'mois' => 1,
            'annee' => 2025,
            'statut' => StatutPeriodePaie::BROUILLON,
        ], $overrides));
    }

    /**
     * Lignes de la période préparées comme en production (transmission RH du mois reprise par la
     * Comptabilité, ADR 0041), puis retour au statut que le test a demandé.
     */
    private function preparerLignes(PaiePeriode $periode): PaiePeriode
    {
        $statut = $periode->statut;
        $periode->update(['statut' => StatutPeriodePaie::BROUILLON]);

        return $this->preparerPaieDepuisRh(
            Organization::findOrFail($periode->organization_id),
            $periode->mois,
            $periode->annee,
            $statut === StatutPeriodePaie::BROUILLON ? null : $statut,
        );
    }

    // ── index ─────────────────────────────────────────────────────────────────

    public function test_index_retourne_200(): void
    {
        $this->actingAs($this->user)
            ->get(route('paie.index'))
            ->assertStatus(200);
    }

    public function test_index_redirige_non_authentifie(): void
    {
        $this->get(route('paie.index'))->assertRedirect(route('login'));
    }

    public function test_index_retourne_403_sans_permission(): void
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $user->assignRole('manager');

        $this->actingAs($user)->get(route('paie.index'))->assertStatus(403);
    }

    // ── show ──────────────────────────────────────────────────────────────────

    public function test_show_retourne_200(): void
    {
        $periode = $this->makePeriode();

        $this->actingAs($this->user)
            ->get(route('paie.show', $periode))
            ->assertStatus(200);
    }

    public function test_show_retourne_403_autre_org(): void
    {
        $autreOrg = Organization::factory()->create();
        $periode = PaiePeriode::create([
            'organization_id' => $autreOrg->id,
            'mois' => 1,
            'annee' => 2025,
            'statut' => StatutPeriodePaie::BROUILLON,
        ]);

        $this->actingAs($this->user)
            ->get(route('paie.show', $periode))
            ->assertStatus(403);
    }

    // ── calcul salaire complet ────────────────────────────────────────────────

    public function test_calcul_brut_net_sans_variable(): void
    {
        $periode = $this->makePeriode(['mois' => 1, 'annee' => 2025]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)
            ->where('employe_id', $employe->id)
            ->firstOrFail();

        $this->assertEquals(1_000_000, (float) $ligne->salaire_base);
        $this->assertEquals(1_000_000, (float) $ligne->brut);
        $this->assertEquals(0, (float) $ligne->deductions);
        $this->assertEquals(1_000_000, (float) $ligne->net);
        $this->assertEquals(StatutLignePaie::CALCULE, $ligne->statut);
    }

    /**
     * Depuis la reprise de la transmission RH (ADR 0041), les gains viennent uniquement des RH : une
     * ancienne variable de prime saisie à la main n'est plus comptée, une retenue l'est toujours.
     * (Remplace test_calcul_avec_prime_et_retenue, qui attendait la prime manuelle dans le brut.)
     */
    public function test_calcul_ignore_une_prime_manuelle_et_deduit_la_retenue(): void
    {
        $periode = $this->makePeriode(['mois' => 2, 'annee' => 2025]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 500_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)
            ->where('employe_id', $employe->id)
            ->firstOrFail();

        PaieVariable::create([
            'paie_ligne_id' => $ligne->id,
            'type' => TypeVariablePaie::PRIME->value,
            'libelle' => 'Prime transport',
            'montant' => 50_000,
        ]);

        PaieVariable::create([
            'paie_ligne_id' => $ligne->id,
            'type' => TypeVariablePaie::RETENUE->value,
            'libelle' => 'Mutuelle',
            'montant' => 20_000,
        ]);

        app(PaieCalculService::class)->calculerLigne($ligne->fresh());
        $ligne->refresh();

        $this->assertEquals(500_000, (float) $ligne->brut);
        $this->assertEquals(20_000, (float) $ligne->deductions);
        $this->assertEquals(480_000, (float) $ligne->net);
    }

    // ── prorata ───────────────────────────────────────────────────────────────

    public function test_prorata_contrat_mi_mois(): void
    {
        // Janvier 2025 = 31 jours, contrat commence le 16 → 16 jours actifs
        $periode = $this->makePeriode(['mois' => 1, 'annee' => 2025]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-16', null, 310_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)
            ->where('employe_id', $employe->id)
            ->firstOrFail();

        // jours actifs = 31 - 16 + 1 = 16
        $this->assertEquals(16, (float) $ligne->jours_travailles);
        $this->assertEquals(31, $ligne->jours_periode);

        $expected = round(310_000 * 16 / 31, 2);
        $this->assertEquals($expected, (float) $ligne->salaire_base);
    }

    public function test_prorata_contrat_plein_mois_pas_de_prorata(): void
    {
        $periode = $this->makePeriode(['mois' => 1, 'annee' => 2025]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)
            ->where('employe_id', $employe->id)
            ->firstOrFail();

        $this->assertEquals(31, (float) $ligne->jours_travailles);
        $this->assertEquals(1_000_000, (float) $ligne->salaire_base);
    }

    // ── paiements partiels ────────────────────────────────────────────────────

    public function test_paiement_partiel_met_a_jour_reste(): void
    {
        $this->equiperPayeurEspeces($this->user, $this->site->id);
        $periode = $this->makePeriode(['statut' => StatutPeriodePaie::VALIDE_RH]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('paie-paiements.store', $ligne), [
                'montant' => 400_000,
                'date_paiement' => '2025-01-31',
                'mode_paiement' => 'especes',
            ])
            ->assertRedirect();

        $ligne->refresh();
        $this->assertEquals(400_000, (float) $ligne->deja_paye);
        $this->assertEquals(600_000, (float) $ligne->reste_a_payer);
        $this->assertEquals(StatutLignePaie::PARTIELLEMENT_PAYE, $ligne->statut);
    }

    public function test_paiement_complet_marque_paye(): void
    {
        $this->equiperPayeurEspeces($this->user, $this->site->id);
        $periode = $this->makePeriode(['statut' => StatutPeriodePaie::VALIDE_RH]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('paie-paiements.store', $ligne), [
                'montant' => 1_000_000,
                'date_paiement' => '2025-01-31',
                'mode_paiement' => 'especes',
            ])
            ->assertRedirect();

        $ligne->refresh();
        $this->assertEquals(StatutLignePaie::PAYE, $ligne->statut);
        $this->assertEquals(0, (float) $ligne->reste_a_payer);
    }

    public function test_paiement_depasse_reste_est_rejete(): void
    {
        $periode = $this->makePeriode(['statut' => StatutPeriodePaie::VALIDE_RH]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 500_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('paie-paiements.store', $ligne), [
                'montant' => 999_999,
                'date_paiement' => '2025-01-31',
                'mode_paiement' => 'especes',
            ])
            ->assertSessionHasErrors('montant');
    }

    public function test_store_paiement_retourne_403_sans_permission(): void
    {
        $periode = $this->makePeriode(['statut' => StatutPeriodePaie::VALIDE_RH]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        $user = User::factory()->create(['organization_id' => $this->org->id]);
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $user->assignRole('manager');

        $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('paie-paiements.store', $ligne), [
                'montant' => 100_000,
                'date_paiement' => '2025-01-31',
                'mode_paiement' => 'especes',
            ])
            ->assertStatus(403);
    }

    public function test_store_paiement_retourne_403_autre_organisation(): void
    {
        $autreOrg = Organization::factory()->create();
        $periode = PaiePeriode::create([
            'organization_id' => $autreOrg->id,
            'mois' => 1,
            'annee' => 2025,
            'statut' => StatutPeriodePaie::VALIDE_RH,
        ]);
        $personne = Personne::create([
            'organization_id' => $autreOrg->id,
            'nom' => 'AUTRE',
            'prenom' => 'Org',
            'telephone' => '+224'.fake()->unique()->numerify('#########'),
        ]);
        $employe = Employe::create([
            'organization_id' => $autreOrg->id,
            'personne_id' => $personne->id,
            'matricule' => '999999',
            'type_employe' => 'interne',
            'statut' => 'actif',
        ]);
        $ligne = PaieLigne::create([
            'paie_periode_id' => $periode->id,
            'employe_id' => $employe->id,
            'salaire_base' => 1_000_000,
            'brut' => 1_000_000,
            'net' => 1_000_000,
            'reste_a_payer' => 1_000_000,
            'statut' => StatutLignePaie::CALCULE,
        ]);

        $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('paie-paiements.store', $ligne), [
                'montant' => 100_000,
                'date_paiement' => '2025-01-31',
                'mode_paiement' => 'especes',
            ])
            ->assertStatus(403);
    }

    // ── destroy paiement ──────────────────────────────────────────────────────

    public function test_destroy_paiement_annule_et_recalcule_le_reste(): void
    {
        $this->equiperPayeurEspeces($this->user, $this->site->id);
        $periode = $this->makePeriode(['statut' => StatutPeriodePaie::VALIDE_RH]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('paie-paiements.store', $ligne), [
                'montant' => 400_000,
                'date_paiement' => '2025-01-31',
                'mode_paiement' => 'especes',
            ])
            ->assertRedirect();

        $paiement = $ligne->fresh()->paiements()->firstOrFail();

        $this->actingAs($this->user)
            ->delete(route('paie-paiements.destroy', $paiement), ['motif' => 'Saisie en double'])
            ->assertRedirect();

        $ligne->refresh();
        $this->assertEquals(0, (float) $ligne->deja_paye);
        $this->assertEquals(1_000_000, (float) $ligne->reste_a_payer);
        $this->assertEquals(StatutLignePaie::CALCULE, $ligne->statut);
    }

    public function test_destroy_paiement_retourne_403_sans_permission(): void
    {
        $this->equiperPayeurEspeces($this->user, $this->site->id);
        $periode = $this->makePeriode(['statut' => StatutPeriodePaie::VALIDE_RH]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('paie-paiements.store', $ligne), [
                'montant' => 400_000,
                'date_paiement' => '2025-01-31',
                'mode_paiement' => 'especes',
            ]);

        $paiement = $ligne->fresh()->paiements()->firstOrFail();

        $user = User::factory()->create(['organization_id' => $this->org->id]);
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $user->assignRole('manager');

        $this->actingAs($user)
            ->delete(route('paie-paiements.destroy', $paiement))
            ->assertStatus(403);
    }

    public function test_destroy_paiement_retourne_403_autre_organisation(): void
    {
        $autreOrg = Organization::factory()->create();
        $autreSite = Site::create(['organization_id' => $autreOrg->id, 'nom' => 'Dépôt', 'type' => 'depot']);
        $autreUser = User::factory()->create(['organization_id' => $autreOrg->id]);
        Role::firstOrCreate(['name' => 'admin_entreprise', 'guard_name' => 'web']);
        $autreUser->assignRole('admin_entreprise');
        Permission::firstOrCreate(['name' => 'comptabilite.payer', 'guard_name' => 'web']);
        $autreUser->givePermissionTo(['rh-paie.read', 'rh-paie.pay', 'comptabilite.payer']);
        $autreUser->sites()->attach($autreSite->id, ['role' => 'employe', 'is_default' => true]);
        $this->equiperPayeurEspeces($autreUser, $autreSite->id);

        $periode = PaiePeriode::create([
            'organization_id' => $autreOrg->id,
            'mois' => 1,
            'annee' => 2025,
            'statut' => StatutPeriodePaie::VALIDE_RH,
        ]);
        $personne = Personne::create([
            'organization_id' => $autreOrg->id,
            'nom' => 'AUTRE',
            'prenom' => 'Org',
            'telephone' => '+224'.fake()->unique()->numerify('#########'),
        ]);
        $employe = Employe::create([
            'organization_id' => $autreOrg->id,
            'personne_id' => $personne->id,
            'matricule' => '999998',
            'type_employe' => 'interne',
            'site_id' => $autreSite->id,
            'statut' => 'actif',
        ]);
        Contrat::create([
            'organization_id' => $autreOrg->id,
            'employe_id' => $employe->id,
            'type_contrat' => 'cdi',
            'date_debut' => '2025-01-01',
            'salaire_base' => 1_000_000,
            'statut_contrat' => 'actif',
        ]);

        $periode = $this->preparerLignes($periode);
        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        $this->actingAs($autreUser)
            ->withHeader('Idempotency-Key', (string) Str::ulid())->post(route('paie-paiements.store', $ligne), [
                'montant' => 400_000,
                'date_paiement' => '2025-01-31',
                'mode_paiement' => 'especes',
            ])
            ->assertRedirect();

        $paiement = $ligne->fresh()->paiements()->firstOrFail();

        $this->actingAs($this->user)
            ->delete(route('paie-paiements.destroy', $paiement))
            ->assertStatus(403);
    }

    // ── modification bloquée sur période verrouillée ──────────────────────────

    public function test_une_variable_de_gain_est_refusee(): void
    {
        $periode = $this->makePeriode();
        $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);
        $periode = $this->preparerLignes($periode);
        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        foreach (['prime', 'autre_gain'] as $type) {
            $this->actingAs($this->user)
                ->post(route('paie-variables.store', $ligne), [
                    'type' => $type,
                    'libelle' => 'Bonus',
                    'montant' => 10_000,
                ])
                ->assertSessionHasErrors('type');
        }
        $this->assertSame(0, PaieVariable::count());
    }

    public function test_variable_bloquee_si_periode_verrouillee(): void
    {
        $periode = $this->makePeriode(['statut' => StatutPeriodePaie::VALIDE_RH]);
        [$employe, $contrat] = $this->makeEmployeAvecContrat('2025-01-01', null, 1_000_000);

        $periode = $this->preparerLignes($periode);

        $ligne = PaieLigne::where('paie_periode_id', $periode->id)->firstOrFail();

        $this->actingAs($this->user)
            ->post(route('paie-variables.store', $ligne), [
                'type' => 'retenue',
                'libelle' => 'Retenue',
                'montant' => 10_000,
            ])
            ->assertSessionHasErrors('statut');
    }
}
