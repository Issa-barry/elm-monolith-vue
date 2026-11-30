<?php

namespace Tests\Feature;

use App\Enums\StatutContrat;
use App\Enums\StatutDocumentContrat;
use App\Enums\TypeContrat;
use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\DocumentContrat;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\Personne;
use App\Models\SaisieRemuneration;
use App\Models\Site;
use App\Models\TypeRemuneration;
use App\Models\User;
use App\Services\Rh\DocumentContratService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\DesigneUnPdg;
use Tests\TestCase;

class ContratTest extends TestCase
{
    use DesigneUnPdg;
    use RefreshDatabase;

    private Organization $org;

    private User $user;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->site = Site::create(['organization_id' => $this->org->id, 'nom' => 'Dépôt', 'type' => 'depot']);
        $this->designerPdg($this->org);
        $this->activerModelesContrat($this->org);
        $this->user = $this->makeUser([
            'rh-contrats.read', 'rh-contrats.create', 'rh-contrats.update', 'rh-contrats.delete',
            'rh-employes.read',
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

    private function makeEmploye(array $overrides = []): Employe
    {
        static $seq = 0;
        $seq++;

        $orgId = $overrides['organization_id'] ?? $this->org->id;

        $personne = Personne::create([
            'organization_id' => $orgId,
            'nom' => $overrides['nom'] ?? 'DIALLO',
            'prenom' => $overrides['prenom'] ?? 'Mamadou',
            'telephone' => $overrides['telephone'] ?? ('+224'.fake()->unique()->numerify('#########')),
        ]);

        unset($overrides['nom'], $overrides['prenom'], $overrides['telephone']);

        return Employe::create(array_merge([
            'organization_id' => $orgId,
            'personne_id' => $personne->id,
            'matricule' => str_pad((string) $seq, 6, '0', STR_PAD_LEFT),
            'type_employe' => 'interne',
            'statut' => 'actif',
        ], $overrides));
    }

    private function makeContrat(Employe $employe, array $overrides = []): Contrat
    {
        return Contrat::create(array_merge([
            'organization_id' => $this->org->id,
            'employe_id' => $employe->id,
            'type_contrat' => TypeContrat::CDI->value,
            'date_debut' => now()->toDateString(),
            'statut_contrat' => StatutContrat::ACTIF->value,
        ], $overrides));
    }

    // ── index ─────────────────────────────────────────────────────────────────

    public function test_index_returns_200(): void
    {
        $this->actingAs($this->user)
            ->get(route('contrats.index'))
            ->assertStatus(200);
    }

    public function test_index_redirects_unauthenticated(): void
    {
        $this->get(route('contrats.index'))->assertRedirect(route('login'));
    }

    public function test_index_returns_403_without_permission(): void
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $user->assignRole('manager');

        $this->actingAs($user)
            ->get(route('contrats.index'))
            ->assertStatus(403);
    }

    // ── index : nombre de primes (AFF-004 bis) ────────────────────────────────

    private function typePrime(string $libelle, string $periodicite = 'mensuelle', ?Organization $org = null, string $nature = 'fixe'): TypeRemuneration
    {
        return TypeRemuneration::create([
            'organization_id' => ($org ?? $this->org)->id, 'code' => strtoupper(substr($libelle, 0, 4)).fake()->unique()->numerify('###'),
            'libelle' => $libelle, 'categorie' => 'prime', 'mode_calcul' => 'montant_fixe', 'periodicite' => $periodicite,
            'nature_montant' => $nature, 'statut' => 'actif',
        ]);
    }

    private function attribuer(Employe $employe, TypeRemuneration $type, array $attributs = []): AffectationRemuneration
    {
        return AffectationRemuneration::create([
            'organization_id' => $employe->organization_id, 'employe_id' => $employe->id, 'type_remuneration_id' => $type->id,
            'date_debut' => today()->subMonths(3)->toDateString(), 'montant' => 50000, 'statut' => 'validee',
            ...$attributs,
        ]);
    }

    /** @return array<string, int|null> nombre de primes par matricule */
    private function primesAffichees(User $user, array $query = []): array
    {
        $reponse = $this->actingAs($user)->get(route('contrats.index', $query));
        $reponse->assertInertia(fn (Assert $page) => $page->component('Contrats/Index'));

        return collect($reponse->viewData('page')['props']['contrats'])
            ->mapWithKeys(fn ($c) => [$c['employe_matricule'] => $c['primes_count']])->all();
    }

    public function test_la_liste_compte_les_primes_attribuees_une_fois_par_type(): void
    {
        $user = $this->makeUser(['rh-contrats.read', 'rh-affectations-remuneration.read']);
        $transport = $this->typePrime('Transport');
        $logement = $this->typePrime('Logement');
        $variable = $this->typePrime('Rendement', nature: 'variable');
        $ponctuelle = $this->typePrime('Fin d\'année', 'ponctuelle');

        $sansPrime = $this->makeEmploye(['matricule' => '000100', 'site_id' => $this->site->id]);
        $unePrime = $this->makeEmploye(['matricule' => '000200', 'site_id' => $this->site->id]);
        $plusieurs = $this->makeEmploye(['matricule' => '000300', 'site_id' => $this->site->id]);
        foreach ([$sansPrime, $unePrime, $plusieurs] as $e) {
            $this->makeContrat($e);
        }

        $this->attribuer($unePrime, $transport);
        // Annulée, terminée, proposition à valider : pas retenues.
        $this->attribuer($sansPrime, $transport, ['statut' => 'annulee']);
        $this->attribuer($sansPrime, $logement, ['date_fin' => today()->subDay()->toDateString()]);
        $this->attribuer($sansPrime, $variable, ['statut' => 'a_valider', 'montant' => null]);

        // Changement de montant validé : l'ancienne attribution et celle qui lui succède = une seule prime.
        $ancienne = $this->attribuer($plusieurs, $transport, ['date_fin' => today()->addMonth()->toDateString()]);
        $this->attribuer($plusieurs, $transport, ['date_debut' => today()->addMonth()->addDay()->toDateString(), 'montant' => 60000, 'remplace_affectation_id' => $ancienne->id]);
        // Prime mensuelle saisie trois mois : comptée une fois.
        $mensuelle = $this->attribuer($plusieurs, $variable, ['montant' => null]);
        foreach ([8, 9, 10] as $mois) {
            SaisieRemuneration::create(['organization_id' => $this->org->id, 'affectation_id' => $mensuelle->id, 'annee' => 2026, 'mois' => $mois, 'montant' => 10000, 'statut' => 'validee']);
        }
        // Prime ponctuelle validée à venir : comptée ; proposition à valider : non.
        $this->attribuer($plusieurs, $ponctuelle, ['date_debut' => today()->addMonth()->startOfMonth()->toDateString(), 'date_fin' => today()->addMonth()->endOfMonth()->toDateString()]);
        $this->attribuer($plusieurs, $logement, ['statut' => 'a_valider']);

        // Primes d'une autre organisation, même sur un employé homonyme : jamais comptées.
        $autreOrg = Organization::factory()->create();
        $etranger = $this->makeEmploye(['organization_id' => $autreOrg->id, 'matricule' => '000100']);
        $this->attribuer($etranger, $this->typePrime('Transport', org: $autreOrg));

        $affiche = collect($this->primesAffichees($user))->sortKeys()->all();
        $this->assertSame(['000100' => 0, '000200' => 1, '000300' => 3], $affiche);

        // Même règle que les primes reprises dans le contrat PDF, comptées par type.
        foreach (Contrat::with('employe')->get() as $contrat) {
            $this->assertSame(
                $affiche[$contrat->employe->matricule],
                app(DocumentContratService::class)->avantagesDisponibles($contrat)->pluck('type_remuneration_id')->unique()->count(),
            );
        }
    }

    public function test_le_nombre_de_primes_suit_les_filtres_et_reste_masque_sans_droit(): void
    {
        $avecPrime = $this->makeEmploye(['matricule' => '000400', 'site_id' => $this->site->id]);
        $this->makeContrat($avecPrime, ['type_contrat' => TypeContrat::CDD->value, 'date_fin' => today()->addYear()->toDateString()]);
        $this->makeContrat($this->makeEmploye(['matricule' => '000500', 'site_id' => $this->site->id]));
        $this->attribuer($avecPrime, $this->typePrime('Transport'));

        $lecteur = $this->makeUser(['rh-contrats.read', 'rh-affectations-remuneration.read']);
        $this->assertSame(['000400' => 1], $this->primesAffichees($lecteur, ['type_contrat' => 'cdd']));
        $this->assertSame(['000500' => 0], $this->primesAffichees($lecteur, ['type_contrat' => 'cdi']));

        $this->assertSame(['000400' => null, '000500' => null], collect($this->primesAffichees($this->user))->sortKeys()->all());
    }

    // ── agence de rattachement : contrat d'un salarié supprimé, liste du formulaire ──

    private function gerantDuDepot(array $permissions): User
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        foreach ($permissions as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $gerant = User::factory()->create(['organization_id' => $this->org->id]);
        $gerant->assignRole('manager');
        $gerant->givePermissionTo($permissions);
        $gerant->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        return $gerant;
    }

    public function test_le_contrat_d_un_salarie_supprime_reste_soumis_a_l_agence_de_ce_salarie(): void
    {
        $kaloum = Site::create(['organization_id' => $this->org->id, 'nom' => 'Kaloum', 'type' => 'depot']);
        $horsAgence = $this->makeEmploye(['site_id' => $kaloum->id]);
        // Contrats terminés : un contrat actif ne se supprime jamais (test dédié plus bas).
        $contratHorsAgence = $this->makeContrat($horsAgence, ['statut_contrat' => StatutContrat::TERMINE->value]);
        $dansAgence = $this->makeEmploye(['site_id' => $this->site->id]);
        $contratDansAgence = $this->makeContrat($dansAgence, ['statut_contrat' => StatutContrat::TERMINE->value]);
        $horsAgence->delete();
        $dansAgence->delete();

        $gerant = $this->gerantDuDepot(['rh-contrats.read', 'rh-contrats.update', 'rh-contrats.delete']);

        $this->actingAs($gerant)->get(route('contrats.edit', $contratHorsAgence))->assertForbidden();
        $this->actingAs($gerant)->delete(route('contrats.destroy', $contratHorsAgence))->assertForbidden();
        $this->assertNotSoftDeleted($contratHorsAgence);

        $this->actingAs($gerant)->delete(route('contrats.destroy', $contratDansAgence))->assertRedirect();
        $this->assertSoftDeleted($contratDansAgence);
    }

    public function test_le_formulaire_de_modification_ne_propose_que_les_salaries_des_agences_de_rattachement(): void
    {
        $kaloum = Site::create(['organization_id' => $this->org->id, 'nom' => 'Kaloum', 'type' => 'depot']);
        $titulaire = $this->makeEmploye(['site_id' => $this->site->id]);
        $collegue = $this->makeEmploye(['site_id' => $this->site->id]);
        $horsAgence = $this->makeEmploye(['site_id' => $kaloum->id]);
        $contrat = $this->makeContrat($titulaire);

        $proposes = fn (User $user) => collect($this->actingAs($user)->get(route('contrats.edit', $contrat))
            ->assertOk()->viewData('page')['props']['employes'])->pluck('value')->sort()->values()->all();

        $gerant = $this->gerantDuDepot(['rh-contrats.read', 'rh-contrats.update']);
        $this->assertSame(collect([$titulaire->id, $collegue->id])->sort()->values()->all(), $proposes($gerant));

        // Administrateur : toutes les agences, comme à la création.
        $this->assertContains($horsAgence->id, $proposes($this->user));
    }

    // ── index : filtres statut et agence ──────────────────────────────────────

    /** @return list<string> matricules affichés, triés */
    private function matriculesAffiches(User $user, array $query = []): array
    {
        $reponse = $this->actingAs($user)->get(route('contrats.index', $query));
        $reponse->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contrats/Index'));

        return collect($reponse->viewData('page')['props']['contrats'])->pluck('employe_matricule')->sort()->values()->all();
    }

    public function test_la_liste_filtre_par_statut_de_contrat(): void
    {
        $this->makeContrat($this->makeEmploye(['matricule' => '000610', 'site_id' => $this->site->id]));
        $this->makeContrat($this->makeEmploye(['matricule' => '000620', 'site_id' => $this->site->id]), [
            'statut_contrat' => StatutContrat::TERMINE->value,
            'date_fin' => today()->subDay()->toDateString(),
        ]);

        $this->assertSame(['000610', '000620'], $this->matriculesAffiches($this->user));
        $this->assertSame(['000620'], $this->matriculesAffiches($this->user, ['statut_contrat' => StatutContrat::TERMINE->value]));
        $this->assertSame(['000610'], $this->matriculesAffiches($this->user, ['statut_contrat' => StatutContrat::ACTIF->value]));
    }

    public function test_la_liste_filtre_par_agence_et_respecte_le_perimetre_de_consultation(): void
    {
        $kaloum = Site::create(['organization_id' => $this->org->id, 'nom' => 'Kaloum', 'type' => 'depot']);
        $this->makeContrat($this->makeEmploye(['matricule' => '000710', 'site_id' => $this->site->id]));
        $this->makeContrat($this->makeEmploye(['matricule' => '000720', 'site_id' => $kaloum->id]));

        // Toutes agences : le filtre Agence restreint la liste et est renvoyé au formulaire.
        $this->assertSame(['000710', '000720'], $this->matriculesAffiches($this->user));
        $this->assertSame(['000720'], $this->matriculesAffiches($this->user, ['site_ids' => [$kaloum->id]]));
        $this->actingAs($this->user)->get(route('contrats.index', ['site_ids' => [$kaloum->id]]))
            ->assertInertia(fn (Assert $page) => $page->where('filters.site_ids', [$kaloum->id]));

        // Agence de rattachement seulement : ses contrats, et le filtre Agence est ignoré.
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'rh-contrats.read', 'guard_name' => 'web']);
        $gerant = User::factory()->create(['organization_id' => $this->org->id]);
        $gerant->assignRole('manager');
        $gerant->givePermissionTo('rh-contrats.read');
        $gerant->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->assertSame(['000710'], $this->matriculesAffiches($gerant));
        $this->assertSame(['000710'], $this->matriculesAffiches($gerant, ['site_ids' => [$kaloum->id]]));
        $this->actingAs($gerant)->get(route('contrats.index', ['site_ids' => [$kaloum->id]]))
            ->assertInertia(fn (Assert $page) => $page->where('filters.site_ids', []));
    }

    // ── store : règles CDI ────────────────────────────────────────────────────

    public function test_store_cdi_creates_contrat_without_date_fin(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $contrat = Contrat::where('employe_id', $employe->id)->firstOrFail();
        $this->assertNull($contrat->date_fin);
        $this->assertSame('cdi', $contrat->type_contrat->value);
        $this->assertSame('actif', $contrat->statut_contrat->value);
    }

    public function test_store_cdi_ignores_date_fin_even_if_provided(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
                'date_fin' => '2026-12-31',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $this->assertNull(Contrat::where('employe_id', $employe->id)->firstOrFail()->date_fin);
    }

    // ── store : règles CDD ────────────────────────────────────────────────────

    public function test_store_cdd_requires_date_fin(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdd',
                'date_debut' => '2025-01-01',
            ])
            ->assertSessionHasErrors('date_fin');
    }

    public function test_store_cdd_requires_date_fin_after_or_equal_date_debut(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdd',
                'date_debut' => '2025-06-01',
                'date_fin' => '2025-01-01',
            ])
            ->assertSessionHasErrors('date_fin');
    }

    public function test_store_cdd_creates_contrat_with_date_fin(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdd',
                'date_debut' => '2025-01-01',
                'date_fin' => '2025-12-31',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $contrat = Contrat::where('employe_id', $employe->id)->firstOrFail();
        $this->assertSame('2025-12-31', $contrat->date_fin->format('Y-m-d'));
    }

    // ── Contrat actif unique ──────────────────────────────────────────────────

    public function test_cannot_create_second_active_contrat_for_same_employe(): void
    {
        $employe = $this->makeEmploye();
        $this->makeContrat($employe);

        $response = $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-06-01',
            ]);

        $response->assertSessionHasErrors('employe_id');
        $this->assertDatabaseCount('contrats', 1);
    }

    public function test_create_signale_le_contrat_actif_de_chaque_employe(): void
    {
        $avecContrat = $this->makeEmploye(['nom' => 'SIDIBE', 'prenom' => 'Fatoumata']);
        $contrat = $this->makeContrat($avecContrat, ['date_debut' => '2026-11-01']);
        $sansContrat = $this->makeEmploye(['nom' => 'BAH', 'prenom' => 'Aissatou']);
        $this->makeContrat($sansContrat, ['statut_contrat' => StatutContrat::TERMINE->value]);

        $this->actingAs($this->user)
            ->get(route('contrats.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Contrats/Create')
                ->where('employes', fn ($employes) => collect($employes)->firstWhere('value', $avecContrat->id)['contrat_actif'] === [
                    'id' => $contrat->id,
                    'type_contrat_label' => TypeContrat::CDI->label(),
                    'date_debut' => '01/11/2026',
                ] && collect($employes)->firstWhere('value', $sansContrat->id)['contrat_actif'] === null));
    }

    public function test_can_create_contrat_after_previous_one_is_terminated(): void
    {
        $employe = $this->makeEmploye();
        $this->makeContrat($employe, ['statut_contrat' => StatutContrat::TERMINE->value]);

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-06-01',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $this->assertDatabaseCount('contrats', 2);
    }

    // ── store : validation générale ──────────────────────────────────────────

    public function test_store_fails_without_required_fields(): void
    {
        $this->actingAs($this->user)
            ->post(route('contrats.store'), [])
            ->assertSessionHasErrors(['employe_id', 'type_contrat', 'date_debut']);
    }

    public function test_store_fails_with_invalid_type_contrat(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'ctt',
                'date_debut' => '2025-01-01',
            ])
            ->assertSessionHasErrors('type_contrat');
    }

    // ── Isolation organisation ────────────────────────────────────────────────

    public function test_store_rejects_employe_from_other_organization(): void
    {
        $otherOrg = Organization::factory()->create();
        $otherEmploye = $this->makeEmploye(['organization_id' => $otherOrg->id, 'matricule' => '999999', 'nom' => 'Autre', 'prenom' => 'Org']);

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $otherEmploye->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
            ])
            ->assertStatus(404);
    }

    public function test_update_returns_403_for_other_organization(): void
    {
        $otherOrg = Organization::factory()->create();
        $otherEmploye = $this->makeEmploye(['organization_id' => $otherOrg->id, 'matricule' => '999998', 'nom' => 'Autre', 'prenom' => 'Org']);
        $contrat = $this->makeContrat($otherEmploye, ['organization_id' => $otherOrg->id]);

        $this->actingAs($this->user)
            ->put(route('contrats.update', $contrat), [
                'employe_id' => $otherEmploye->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
            ])
            ->assertStatus(403);
    }

    // ── update : organisation et contrat actif unique ─────────────────────────

    public function test_update_refuse_de_rattacher_le_contrat_a_un_employe_d_une_autre_organisation(): void
    {
        $employe = $this->makeEmploye();
        $contrat = $this->makeContrat($employe);
        $otherOrg = Organization::factory()->create();
        $otherEmploye = $this->makeEmploye(['organization_id' => $otherOrg->id, 'matricule' => '999997']);

        $this->actingAs($this->user)
            ->put(route('contrats.update', $contrat), [
                'employe_id' => $otherEmploye->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
            ])
            ->assertStatus(404);

        $this->assertSame($employe->id, $contrat->fresh()->employe_id);
    }

    public function test_update_refuse_d_activer_un_second_contrat(): void
    {
        $employe = $this->makeEmploye();
        $this->makeContrat($employe);
        $ancien = $this->makeContrat($employe, ['statut_contrat' => StatutContrat::TERMINE->value, 'date_debut' => '2024-01-01']);

        $this->actingAs($this->user)
            ->put(route('contrats.update', $ancien), [
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2024-01-01',
                'statut_contrat' => 'actif',
            ])
            ->assertSessionHasErrors('employe_id');

        $this->assertSame(StatutContrat::TERMINE, $ancien->fresh()->statut_contrat);
    }

    public function test_update_refuse_de_deplacer_un_contrat_actif_vers_un_employe_qui_en_a_deja_un(): void
    {
        $employeA = $this->makeEmploye();
        $employeB = $this->makeEmploye();
        $contratA = $this->makeContrat($employeA);
        $this->makeContrat($employeB);

        $this->actingAs($this->user)
            ->put(route('contrats.update', $contratA), [
                'employe_id' => $employeB->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
            ])
            ->assertSessionHasErrors('employe_id');

        $this->assertSame($employeA->id, $contratA->fresh()->employe_id);
    }

    public function test_update_sans_statut_conserve_le_statut_actuel(): void
    {
        $employe = $this->makeEmploye();
        $contrat = $this->makeContrat($employe);

        $this->actingAs($this->user)
            ->put(route('contrats.update', $contrat), [
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-02-01',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $fresh = $contrat->fresh();
        $this->assertSame(StatutContrat::ACTIF, $fresh->statut_contrat);
        $this->assertSame('2025-02-01', $fresh->date_debut->format('Y-m-d'));
    }

    // ── Salaire : réservé à rh-remunerations.read (27/10/2026) ───────────────

    public function test_sans_rh_remunerations_read_le_salaire_n_est_ni_saisi_ni_affiche(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
                'salaire_base' => 3_000_000,
            ])
            ->assertSessionHasNoErrors();

        $contrat = Contrat::where('employe_id', $employe->id)->firstOrFail();
        $this->assertNull($contrat->salaire_base);
    }

    public function test_sans_rh_remunerations_read_une_modification_garde_le_salaire_existant(): void
    {
        $employe = $this->makeEmploye();
        $contrat = $this->makeContrat($employe, ['salaire_base' => 2_000_000]);

        $this->actingAs($this->user)
            ->get(route('contrats.edit', $contrat))
            ->assertInertia(fn ($page) => $page->where('contrat.salaire_base', null));

        $this->actingAs($this->user)
            ->put(route('contrats.update', $contrat), [
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
                'salaire_base' => 1,
            ])
            ->assertSessionHasNoErrors();

        $this->assertEquals(2_000_000, (float) $contrat->fresh()->salaire_base);
    }

    public function test_avec_rh_remunerations_read_le_salaire_est_saisi_et_affiche(): void
    {
        Permission::firstOrCreate(['name' => 'rh-remunerations.read', 'guard_name' => 'web']);
        $this->user->givePermissionTo('rh-remunerations.read');
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [
                ...$this->conditionsContrat(),
                'employe_id' => $employe->id,
                'type_contrat' => 'cdi',
                'date_debut' => '2025-01-01',
                'salaire_base' => 3_000_000,
            ])
            ->assertSessionHasNoErrors();

        $contrat = Contrat::where('employe_id', $employe->id)->firstOrFail();
        $this->assertEquals(3_000_000, (float) $contrat->salaire_base);

        $this->actingAs($this->user)
            ->get(route('contrats.edit', $contrat))
            ->assertInertia(fn ($page) => $page->where('contrat.salaire_base', fn ($v) => (float) $v === 3_000_000.0));
    }

    /**
     * Le champ formaté (« 750 500 ») envoie un nombre propre ; un champ vidé envoie null. Un texte
     * avec séparateurs n'est jamais accepté tel quel par le serveur.
     */
    public function test_le_salaire_est_recu_comme_un_nombre_sans_separateur(): void
    {
        Permission::firstOrCreate(['name' => 'rh-remunerations.read', 'guard_name' => 'web']);
        $this->user->givePermissionTo('rh-remunerations.read');
        $employe = $this->makeEmploye();
        $donnees = [...$this->conditionsContrat(), 'employe_id' => $employe->id, 'type_contrat' => 'cdi', 'date_debut' => '2025-01-01'];

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [...$donnees, 'salaire_base' => '750 000'])
            ->assertSessionHasErrors('salaire_base');
        $this->assertSame(0, Contrat::where('employe_id', $employe->id)->count());

        $this->actingAs($this->user)
            ->post(route('contrats.store'), [...$donnees, 'salaire_base' => 750_500])
            ->assertSessionHasNoErrors();
        $contrat = Contrat::where('employe_id', $employe->id)->sole();
        $this->assertEquals(750_500, (float) $contrat->salaire_base);

        $this->actingAs($this->user)
            ->put(route('contrats.update', $contrat), [...$donnees, 'salaire_base' => null])
            ->assertSessionHasNoErrors();
        $this->assertNull($contrat->fresh()->salaire_base);
    }

    // ── update ────────────────────────────────────────────────────────────────

    public function test_update_modifies_contrat(): void
    {
        $employe = $this->makeEmploye();
        $contrat = $this->makeContrat($employe, [
            'type_contrat' => 'cdd',
            'date_debut' => '2025-01-01',
            'date_fin' => '2025-06-30',
        ]);

        $this->actingAs($this->user)
            ->put(route('contrats.update', $contrat), [
                'employe_id' => $employe->id,
                'type_contrat' => 'cdd',
                'date_debut' => '2025-01-01',
                'date_fin' => '2025-12-31',
                'statut_contrat' => 'termine',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $fresh = $contrat->fresh();
        $this->assertSame('2025-12-31', $fresh->date_fin->format('Y-m-d'));
        $this->assertSame('termine', $fresh->statut_contrat->value);
    }

    // ── destroy ───────────────────────────────────────────────────────────────

    public function test_destroy_soft_deletes_contrat(): void
    {
        // Seul un contrat ni actif ni signé se supprime (décision du 29/11/2026).
        $employe = $this->makeEmploye();
        $contrat = $this->makeContrat($employe, ['statut_contrat' => StatutContrat::TERMINE->value]);

        $this->actingAs($this->user)
            ->delete(route('contrats.destroy', $contrat))
            ->assertRedirect(route('employes.edit', $employe));

        $this->assertSoftDeleted('contrats', ['id' => $contrat->id]);
    }

    public function test_un_contrat_actif_ne_se_supprime_pas(): void
    {
        $contrat = $this->makeContrat($this->makeEmploye());

        $this->actingAs($this->user)->from(route('contrats.index'))
            ->delete(route('contrats.destroy', $contrat))
            ->assertSessionHasErrors(['contrat' => 'Un contrat actif ne peut pas être supprimé : terminez-le ou rompez-le depuis « Modifier ».']);

        $this->assertNotSoftDeleted($contrat);
    }

    public function test_un_contrat_dont_une_version_est_signee_ne_se_supprime_pas(): void
    {
        $signe = $this->makeContrat($this->makeEmploye(), ['statut_contrat' => StatutContrat::TERMINE->value]);
        DocumentContrat::create(['organization_id' => $this->org->id, 'contrat_id' => $signe->id, 'version' => 1, 'donnees' => [], 'fichier_path' => 'contrats/test.pdf', 'empreinte' => str_repeat('0', 64), 'statut' => StatutDocumentContrat::SIGNE->value, 'signe_le' => '2026-01-05']);
        $aSigner = $this->makeContrat($this->makeEmploye(), ['statut_contrat' => StatutContrat::TERMINE->value]);
        DocumentContrat::create(['organization_id' => $this->org->id, 'contrat_id' => $aSigner->id, 'version' => 1, 'donnees' => [], 'fichier_path' => 'contrats/test.pdf', 'empreinte' => str_repeat('0', 64), 'statut' => StatutDocumentContrat::A_SIGNER->value]);

        $this->actingAs($this->user)->from(route('contrats.index'))
            ->delete(route('contrats.destroy', $signe))
            ->assertSessionHasErrors(['contrat' => 'Ce contrat a une version signée : il ne peut pas être supprimé. Corrigez-le depuis « Modifier ».']);
        $this->assertNotSoftDeleted($signe);

        $this->actingAs($this->user)->delete(route('contrats.destroy', $aSigner))->assertSessionHasNoErrors();
        $this->assertSoftDeleted($aSigner);
    }
}
