<?php

namespace Tests\Feature;

use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutContrat;
use App\Enums\StatutEmploye;
use App\Enums\TypeContrat;
use App\Enums\TypeEmploye;
use App\Models\Absence;
use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\FonctionRh;
use App\Models\MotifAbsence;
use App\Models\Organization;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\Personne;
use App\Models\Site;
use App\Models\TransmissionPaie;
use App\Models\TransmissionPaieLigne;
use App\Models\TypeRemuneration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $user;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->site = Site::create(['organization_id' => $this->org->id, 'nom' => 'Dépôt', 'type' => 'depot']);
        $this->user = $this->makeUser(['rh-employes.read', 'rh-employes.create', 'rh-employes.update', 'rh-employes.delete']);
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
        $orgId = $overrides['organization_id'] ?? $this->org->id;
        $telephone = $overrides['telephone'] ?? ('+224'.fake()->unique()->numerify('#########'));

        $personne = Personne::create([
            'organization_id' => $orgId,
            'nom' => $overrides['nom'] ?? 'DIALLO',
            'prenom' => $overrides['prenom'] ?? 'Mamadou',
            'telephone' => $telephone,
            // Toujours en phase avec `telephone`, comme le fait Personne::resoudreOuCreer() en
            // usage réel — sinon les contrôles d'unicité par telephone_normalise (cf.
            // UpdateEmployeController::assertTelephoneUniqueInOrg) ne trouveraient jamais cette fixture.
            'telephone_normalise' => Personne::normaliserTelephone($telephone),
        ]);

        unset($overrides['nom'], $overrides['prenom'], $overrides['telephone']);

        return Employe::create(array_merge([
            'organization_id' => $orgId,
            'personne_id' => $personne->id,
            'matricule' => '000001',
            'type_employe' => TypeEmploye::INTERNE->value,
            'statut' => StatutEmploye::ACTIF->value,
        ], $overrides));
    }

    // ── index ─────────────────────────────────────────────────────────────────

    public function test_index_returns_200(): void
    {
        $this->actingAs($this->user)
            ->get(route('employes.index'))
            ->assertStatus(200);
    }

    public function test_le_filtre_recherche_trouve_par_matricule_exact_nom_prenom_telephone_et_e_mail(): void
    {
        $diallo = $this->makeEmploye(['matricule' => '000101', 'nom' => 'DIALLO', 'prenom' => 'Mamadou', 'telephone' => '+224621234567']);
        $diallo->personne->update(['email' => 'mamadou.diallo@exemple.test']);
        $this->makeEmploye(['matricule' => '000102', 'nom' => 'CAMARA', 'prenom' => 'Aïssatou', 'telephone' => '+224629876543']);

        $trouves = fn (string $recherche) => collect($this->actingAs($this->user)->get(route('employes.index', ['search' => $recherche]))
            ->assertOk()->viewData('page')['props']['employes'])->pluck('matricule')->all();

        $this->assertSame(['000101'], $trouves('000101'), 'matricule exact');
        $this->assertSame([], $trouves('00010'), 'matricule partiel : pas de correspondance');
        $this->assertSame(['000101'], $trouves('DIAL'), 'nom partiel');
        $this->assertSame(['000102'], $trouves('Aïss'), 'prénom partiel');
        $this->assertSame(['000102'], $trouves('29876543'), 'téléphone partiel');
        $this->assertSame(['000101'], $trouves('mamadou.diallo@'), 'e-mail partiel');
        $this->assertSame(['000101', '000102'], collect($trouves(''))->sort()->values()->all(), 'recherche vide : tous');
    }

    public function test_index_redirects_unauthenticated(): void
    {
        $this->get(route('employes.index'))->assertRedirect(route('login'));
    }

    public function test_index_returns_403_without_permission(): void
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $user->assignRole('manager');

        $this->actingAs($user)
            ->get(route('employes.index'))
            ->assertStatus(403);
    }

    // ── Filtres (les 3 obligatoires) ──────────────────────────────────────────

    public function test_index_filter_by_statut(): void
    {
        $this->makeEmploye(['statut' => StatutEmploye::ACTIF->value, 'matricule' => '000010']);
        $this->makeEmploye(['statut' => StatutEmploye::SORTI->value, 'matricule' => '000011']);

        $response = $this->actingAs($this->user)
            ->get(route('employes.index', ['statut' => 'actif']));

        $response->assertStatus(200);
        $employes = $response->original->getData()['page']['props']['employes'];
        $this->assertCount(1, $employes);
        $this->assertSame('actif', $employes[0]['statut']);
    }

    public function test_index_filter_by_type_employe(): void
    {
        $this->makeEmploye(['type_employe' => TypeEmploye::INTERNE->value, 'matricule' => '000020']);
        $this->makeEmploye(['type_employe' => TypeEmploye::EXTERNE->value, 'matricule' => '000021']);

        $response = $this->actingAs($this->user)
            ->get(route('employes.index', ['type_employe' => 'externe']));

        $employes = $response->original->getData()['page']['props']['employes'];
        $this->assertCount(1, $employes);
        $this->assertSame('externe', $employes[0]['type_employe']);
    }

    public function test_index_filter_by_type_contrat(): void
    {
        $e1 = $this->makeEmploye(['matricule' => '000030']);
        $e2 = $this->makeEmploye(['matricule' => '000031']);

        Contrat::create([
            'organization_id' => $this->org->id,
            'employe_id' => $e1->id,
            'type_contrat' => TypeContrat::CDI->value,
            'date_debut' => now(),
            'statut_contrat' => StatutContrat::ACTIF->value,
        ]);

        Contrat::create([
            'organization_id' => $this->org->id,
            'employe_id' => $e2->id,
            'type_contrat' => TypeContrat::CDD->value,
            'date_debut' => now(),
            'date_fin' => now()->addYear(),
            'statut_contrat' => StatutContrat::ACTIF->value,
        ]);

        $response = $this->actingAs($this->user)
            ->get(route('employes.index', ['type_contrat' => 'cdi']));

        $employes = $response->original->getData()['page']['props']['employes'];
        $this->assertCount(1, $employes);
        $this->assertSame($e1->id, $employes[0]['id']);
    }

    public function test_index_filtre_par_fonction(): void
    {
        $controleur = FonctionRh::create(['organization_id' => $this->org->id, 'libelle' => 'Contrôleur', 'code' => 'CTRL', 'is_active' => true]);
        $assistante = FonctionRh::create(['organization_id' => $this->org->id, 'libelle' => 'Assistante', 'code' => 'ASST', 'is_active' => true]);
        $e1 = $this->makeEmploye(['matricule' => '000050', 'fonction_rh_id' => $controleur->id]);
        $this->makeEmploye(['matricule' => '000051', 'fonction_rh_id' => $assistante->id]);
        $this->makeEmploye(['matricule' => '000052']);

        $employes = $this->actingAs($this->user)
            ->get(route('employes.index', ['fonction_rh_id' => $controleur->id]))
            ->assertOk()->viewData('page')['props']['employes'];

        $this->assertSame([$e1->id], collect($employes)->pluck('id')->all());
    }

    public function test_le_filtre_fonction_propose_les_fonctions_actives_et_celles_encore_portees(): void
    {
        FonctionRh::create(['organization_id' => $this->org->id, 'libelle' => 'Contrôleur', 'code' => 'CTRL', 'is_active' => true]);
        $ancienne = FonctionRh::create(['organization_id' => $this->org->id, 'libelle' => 'Ancienne fonction', 'code' => 'ANC', 'is_active' => false]);
        FonctionRh::create(['organization_id' => $this->org->id, 'libelle' => 'Inutilisée', 'code' => 'INU', 'is_active' => false]);
        $this->makeEmploye(['matricule' => '000060', 'fonction_rh_id' => $ancienne->id]);

        $autreOrg = Organization::factory()->create();
        FonctionRh::create(['organization_id' => $autreOrg->id, 'libelle' => 'Autre organisation', 'code' => 'AUT', 'is_active' => true]);

        $options = $this->actingAs($this->user)->get(route('employes.index'))
            ->assertOk()->viewData('page')['props']['fonction_options'];

        $this->assertSame(['Ancienne fonction', 'Contrôleur'], array_column($options, 'label'));
    }

    public function test_index_filters_are_combinable(): void
    {
        // Interne actif CDI
        $e1 = $this->makeEmploye(['matricule' => '000040', 'type_employe' => 'interne', 'statut' => 'actif']);
        Contrat::create(['organization_id' => $this->org->id, 'employe_id' => $e1->id, 'type_contrat' => 'cdi', 'date_debut' => now(), 'statut_contrat' => 'actif']);

        // Externe actif CDI → ne doit pas apparaître si on filtre interne
        $e2 = $this->makeEmploye(['matricule' => '000041', 'type_employe' => 'externe', 'statut' => 'actif']);
        Contrat::create(['organization_id' => $this->org->id, 'employe_id' => $e2->id, 'type_contrat' => 'cdi', 'date_debut' => now(), 'statut_contrat' => 'actif']);

        // Interne sorti CDI → ne doit pas apparaître si on filtre actif
        $e3 = $this->makeEmploye(['matricule' => '000042', 'type_employe' => 'interne', 'statut' => 'sorti']);
        Contrat::create(['organization_id' => $this->org->id, 'employe_id' => $e3->id, 'type_contrat' => 'cdi', 'date_debut' => now(), 'statut_contrat' => 'actif']);

        $response = $this->actingAs($this->user)->get(route('employes.index', [
            'statut' => 'actif',
            'type_employe' => 'interne',
            'type_contrat' => 'cdi',
        ]));

        $employes = $response->original->getData()['page']['props']['employes'];
        $this->assertCount(1, $employes);
        $this->assertSame($e1->id, $employes[0]['id']);
    }

    // ── store ─────────────────────────────────────────────────────────────────

    public function test_store_creates_employe_with_matricule(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('employes.store'), [
                'nom' => 'BARRY',
                'prenom' => 'Alpha',
                'telephone' => '+224622602693',
                'type_employe' => 'interne',
                'statut' => 'actif',
            ]);

        $employe = Employe::where('organization_id', $this->org->id)->firstOrFail();
        $response->assertRedirect(route('employes.edit', $employe));

        $this->assertNotNull($employe->matricule);
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $employe->matricule);
    }

    public function test_store_fails_without_required_fields(): void
    {
        $this->actingAs($this->user)
            ->post(route('employes.store'), [])
            ->assertSessionHasErrors(['nom', 'prenom', 'telephone', 'type_employe', 'statut']);
    }

    public function test_store_fails_with_invalid_type_employe(): void
    {
        $this->actingAs($this->user)
            ->post(route('employes.store'), [
                'nom' => 'TEST', 'prenom' => 'Test',
                'type_employe' => 'stagiaire',
                'statut' => 'actif',
            ])
            ->assertSessionHasErrors('type_employe');
    }

    // ── Matricule uniqueness per org ──────────────────────────────────────────

    public function test_matricule_is_unique_per_organization(): void
    {
        $otherOrg = Organization::factory()->create();

        // Same matricule allowed across different orgs
        $this->makeEmploye(['organization_id' => $this->org->id, 'matricule' => '000001', 'nom' => 'A', 'prenom' => 'A']);
        $this->makeEmploye(['organization_id' => $otherOrg->id, 'matricule' => '000001', 'nom' => 'B', 'prenom' => 'B']);

        $this->assertDatabaseCount('employes', 2);
    }

    // ── update ────────────────────────────────────────────────────────────────

    public function test_update_modifies_employe(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->put(route('employes.update', $employe), [
                'nom' => 'CAMARA',
                'prenom' => 'Fatoumata',
                'type_employe' => 'externe',
                'statut' => 'suspendu',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $this->assertDatabaseHas('employes', [
            'id' => $employe->id,
            'statut' => 'suspendu',
        ]);
        $this->assertDatabaseHas('personnes', [
            'id' => $employe->fresh()->personne_id,
            'nom' => 'CAMARA',
        ]);
    }

    /** Décision A9 du 29/11/2026 : contrat, absence, prime ou avantage enregistrés avant la date. */
    public function test_la_date_d_embauche_ne_peut_pas_suivre_le_premier_evenement_rh(): void
    {
        $employe = $this->makeEmploye(['date_embauche' => '2026-01-01']);
        Contrat::create(['organization_id' => $this->org->id, 'employe_id' => $employe->id, 'type_contrat' => 'cdi', 'date_debut' => '2026-03-01', 'statut_contrat' => 'actif']);
        $motif = MotifAbsence::where('organization_id', $this->org->id)->firstOrFail();
        Absence::create(['organization_id' => $this->org->id, 'employe_id' => $employe->id, 'motif_absence_id' => $motif->id, 'date_debut' => '2026-02-10', 'date_fin' => '2026-02-12', 'statut' => 'enregistree']);
        Absence::create(['organization_id' => $this->org->id, 'employe_id' => $employe->id, 'motif_absence_id' => $motif->id, 'date_debut' => '2026-01-20', 'date_fin' => '2026-01-21', 'statut' => 'annulee']);

        $modifier = fn (?string $date) => $this->actingAs($this->user)->from(route('employes.edit', $employe))
            ->put(route('employes.update', $employe), [
                'nom' => 'DIALLO', 'prenom' => 'Mamadou', 'type_employe' => 'interne', 'statut' => 'actif', 'date_embauche' => $date,
            ]);

        // L'absence annulée du 20/01 ne compte pas : le premier événement est l'absence du 10/02.
        $modifier('2026-02-11')->assertSessionHasErrors(['date_embauche' => 'La date d\'embauche ne peut pas suivre le premier événement RH enregistré (absence du 10/02/2026). Corrigez d\'abord cet élément.']);
        $this->assertSame('2026-01-01', $employe->fresh()->date_embauche->toDateString());

        $modifier('2026-02-10')->assertSessionHasNoErrors();
        $this->assertSame('2026-02-10', $employe->fresh()->date_embauche->toDateString());

        // Une prime ou un avantage compte aussi.
        $type = TypeRemuneration::create([
            'organization_id' => $this->org->id, 'code' => 'PRIM03', 'libelle' => 'Prime', 'categorie' => 'prime',
            'mode_calcul' => 'montant_fixe', 'periodicite' => 'mensuelle', 'nature_montant' => 'fixe', 'statut' => 'actif',
        ]);
        AffectationRemuneration::create([
            'organization_id' => $this->org->id, 'employe_id' => $employe->id, 'type_remuneration_id' => $type->id,
            'date_debut' => '2026-02-01', 'montant' => 500000, 'statut' => StatutAffectationRemuneration::VALIDEE->value,
        ]);
        $modifier('2026-02-02')->assertSessionHasErrors(['date_embauche' => 'La date d\'embauche ne peut pas suivre le premier événement RH enregistré (prime ou avantage du 01/02/2026). Corrigez d\'abord cet élément.']);

        // Une date déjà enregistrée n'est pas recontrôlée (données anciennes) ; l'effacer reste possible.
        $modifier('2026-02-10')->assertSessionHasNoErrors();
        $modifier(null)->assertSessionHasNoErrors();
        $this->assertNull($employe->fresh()->date_embauche);
    }

    public function test_matricule_cannot_be_changed_via_update(): void
    {
        $employe = $this->makeEmploye(['matricule' => '000099']);

        $this->actingAs($this->user)
            ->put(route('employes.update', $employe), [
                'nom' => $employe->nom,
                'prenom' => $employe->prenom,
                'type_employe' => $employe->type_employe->value,
                'statut' => $employe->statut->value,
                'matricule' => '999999',
            ]);

        $this->assertSame('000099', $employe->fresh()->matricule);
    }

    public function test_update_returns_403_for_other_organization(): void
    {
        $otherOrg = Organization::factory()->create();
        $employe = $this->makeEmploye(['organization_id' => $otherOrg->id]);

        $this->actingAs($this->user)
            ->put(route('employes.update', $employe), [
                'nom' => 'X', 'prenom' => 'X', 'type_employe' => 'interne', 'statut' => 'actif',
            ])
            ->assertStatus(403);
    }

    // ── destroy ───────────────────────────────────────────────────────────────

    public function test_destroy_soft_deletes_employe(): void
    {
        $employe = $this->makeEmploye();

        $this->actingAs($this->user)
            ->delete(route('employes.destroy', $employe))
            ->assertRedirect(route('employes.index'));

        $this->assertSoftDeleted('employes', ['id' => $employe->id]);
    }

    public function test_un_salarie_avec_un_contrat_actif_ne_se_supprime_pas(): void
    {
        $employe = $this->makeEmploye();
        Contrat::create(['organization_id' => $this->org->id, 'employe_id' => $employe->id, 'type_contrat' => 'cdi', 'date_debut' => '2026-01-01', 'statut_contrat' => 'actif']);

        $this->actingAs($this->user)->from(route('employes.index'))
            ->delete(route('employes.destroy', $employe))
            ->assertSessionHasErrors(['employe' => 'Ce salarié a un contrat actif : il ne peut pas être supprimé. Enregistrez son départ depuis sa fiche.']);

        $this->assertNotSoftDeleted($employe);
    }

    /** Contrat terminé, prime ou avantage, ligne de transmission ou de paie : la paie le connaît. */
    public function test_un_salarie_qui_a_des_donnees_de_paie_ne_se_supprime_pas(): void
    {
        $avecContratTermine = $this->makeEmploye(['matricule' => '000011']);
        Contrat::create(['organization_id' => $this->org->id, 'employe_id' => $avecContratTermine->id, 'type_contrat' => 'cdd', 'date_debut' => '2026-01-01', 'date_fin' => '2026-06-30', 'statut_contrat' => 'termine']);

        $avecPrime = $this->makeEmploye(['matricule' => '000012']);
        $type = TypeRemuneration::create([
            'organization_id' => $this->org->id, 'code' => 'PRIM01', 'libelle' => 'Prime', 'categorie' => 'prime',
            'mode_calcul' => 'montant_fixe', 'periodicite' => 'mensuelle', 'nature_montant' => 'fixe', 'statut' => 'actif',
        ]);
        AffectationRemuneration::create([
            'organization_id' => $this->org->id, 'employe_id' => $avecPrime->id, 'type_remuneration_id' => $type->id,
            'date_debut' => '2026-10-01', 'montant' => 500000, 'statut' => StatutAffectationRemuneration::A_VALIDER->value,
        ]);

        $avecTransmission = $this->makeEmploye(['matricule' => '000013']);
        $transmission = TransmissionPaie::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => 9, 'version' => 1, 'statut' => 'brouillon']);
        TransmissionPaieLigne::create([
            'transmission_paie_id' => $transmission->id, 'organization_id' => $this->org->id, 'employe_id' => $avecTransmission->id,
            'nom_salarie' => 'X', 'origine' => 'contrat', 'libelle' => 'Salaire', 'versement' => 'verse',
            'du' => '2026-09-01', 'au' => '2026-09-30', 'jours' => 30, 'jours_mois' => 30, 'montant' => 1, 'detail_calcul' => 'x',
        ]);

        $avecLigneDePaie = $this->makeEmploye(['matricule' => '000014']);
        $periode = PaiePeriode::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => 8, 'statut' => 'brouillon']);
        PaieLigne::create(['paie_periode_id' => $periode->id, 'employe_id' => $avecLigneDePaie->id, 'salaire_base' => 1000000]);

        foreach ([$avecContratTermine, $avecPrime, $avecTransmission, $avecLigneDePaie] as $employe) {
            $this->actingAs($this->user)->from(route('employes.index'))
                ->delete(route('employes.destroy', $employe))
                ->assertSessionHasErrors(['employe' => 'Ce salarié a des données de paie (contrat, prime ou avantage, paie) : il ne peut pas être supprimé. Enregistrez son départ depuis sa fiche.']);
            $this->assertNotSoftDeleted($employe);
        }
    }

    public function test_une_prime_annulee_n_empeche_pas_la_suppression_d_une_fiche_saisie_par_erreur(): void
    {
        $employe = $this->makeEmploye();
        $type = TypeRemuneration::create([
            'organization_id' => $this->org->id, 'code' => 'PRIM02', 'libelle' => 'Prime', 'categorie' => 'prime',
            'mode_calcul' => 'montant_fixe', 'periodicite' => 'mensuelle', 'nature_montant' => 'fixe', 'statut' => 'actif',
        ]);
        AffectationRemuneration::create([
            'organization_id' => $this->org->id, 'employe_id' => $employe->id, 'type_remuneration_id' => $type->id,
            'date_debut' => '2026-10-01', 'montant' => 500000, 'statut' => StatutAffectationRemuneration::ANNULEE->value,
        ]);

        $this->actingAs($this->user)->delete(route('employes.destroy', $employe))
            ->assertSessionHasNoErrors()->assertRedirect(route('employes.index'));
        $this->assertSoftDeleted($employe);
    }

    // ── Téléphone (indicatif pays) — cf. PhoneCountryInfo/PhoneCountryInput.vue ────────────────

    public function test_store_creates_employe_with_a_valid_guinean_phone(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('employes.store'), [
                'nom' => 'BARRY', 'prenom' => 'Alpha',
                'type_employe' => 'interne', 'statut' => 'actif',
                'telephone' => '+224613855281',
            ]);

        $employe = Employe::where('organization_id', $this->org->id)->firstOrFail();
        $response->assertRedirect(route('employes.edit', $employe));

        $this->assertDatabaseHas('personnes', [
            'id' => $employe->personne_id,
            'telephone' => '+224613855281',
            'telephone_normalise' => '224613855281',
            'code_pays' => 'GN',
            'pays' => 'Guinée',
            'code_phone_pays' => '+224',
        ]);
    }

    public function test_store_creates_employe_with_another_allowed_country(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('employes.store'), [
                'nom' => 'DUPONT', 'prenom' => 'Jean',
                'type_employe' => 'interne', 'statut' => 'actif',
                'telephone' => '+33612345678',
            ]);

        $employe = Employe::where('organization_id', $this->org->id)->firstOrFail();
        $response->assertRedirect(route('employes.edit', $employe));

        $this->assertDatabaseHas('personnes', [
            'id' => $employe->personne_id,
            'code_pays' => 'FR',
            'pays' => 'France',
            'code_phone_pays' => '+33',
        ]);
    }

    public function test_store_rejects_a_number_without_a_recognizable_country_prefix(): void
    {
        $this->actingAs($this->user)
            ->post(route('employes.store'), [
                'nom' => 'TEST', 'prenom' => 'Test',
                'type_employe' => 'interne', 'statut' => 'actif',
                'telephone' => '613855281',
            ])
            ->assertSessionHasErrors('telephone');

        $this->assertSame(0, Employe::where('organization_id', $this->org->id)->count());
    }

    public function test_store_rejects_an_invalid_number(): void
    {
        $this->actingAs($this->user)
            ->post(route('employes.store'), [
                'nom' => 'TEST', 'prenom' => 'Test',
                'type_employe' => 'interne', 'statut' => 'actif',
                'telephone' => '+2241',
            ])
            ->assertSessionHasErrors('telephone');

        $this->assertSame(0, Employe::where('organization_id', $this->org->id)->count());
    }

    public function test_update_modifies_the_phone_number_without_changing_the_country(): void
    {
        $employe = $this->makeEmploye(['telephone' => '+224611111111']);

        $this->actingAs($this->user)
            ->put(route('employes.update', $employe), [
                'nom' => $employe->nom, 'prenom' => $employe->prenom,
                'type_employe' => $employe->type_employe->value, 'statut' => $employe->statut->value,
                'telephone' => '+224622222222',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $this->assertDatabaseHas('personnes', [
            'id' => $employe->fresh()->personne_id,
            'telephone' => '+224622222222',
            'code_pays' => 'GN',
        ]);
    }

    public function test_update_changes_both_country_and_phone_number(): void
    {
        $employe = $this->makeEmploye(['telephone' => '+224611111111']);

        $this->actingAs($this->user)
            ->put(route('employes.update', $employe), [
                'nom' => $employe->nom, 'prenom' => $employe->prenom,
                'type_employe' => $employe->type_employe->value, 'statut' => $employe->statut->value,
                'telephone' => '+33612345678',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $this->assertDatabaseHas('personnes', [
            'id' => $employe->fresh()->personne_id,
            'telephone' => '+33612345678',
            'code_pays' => 'FR',
            'code_phone_pays' => '+33',
        ]);
    }

    /** Jamais un numéro comme "+224 +224613855281" : soumettre la valeur déjà en base ne doit
     * jamais la faire dériver ou la dupliquer. */
    public function test_update_without_changing_the_phone_preserves_it_exactly(): void
    {
        $employe = $this->makeEmploye(['telephone' => '+224611111111']);

        $this->actingAs($this->user)
            ->put(route('employes.update', $employe), [
                'nom' => $employe->nom, 'prenom' => $employe->prenom,
                'type_employe' => $employe->type_employe->value, 'statut' => $employe->statut->value,
                'telephone' => '+224611111111',
            ])
            ->assertRedirect(route('employes.edit', $employe));

        $this->assertDatabaseHas('personnes', [
            'id' => $employe->fresh()->personne_id,
            'telephone' => '+224611111111',
        ]);
    }

    /** Unicité (organization_id, telephone_normalise) scopée par organisation : le même numéro
     * dans une AUTRE organisation n'est jamais bloqué. */
    public function test_phone_uniqueness_is_isolated_per_organization(): void
    {
        $otherOrg = Organization::factory()->create();
        $this->makeEmploye(['organization_id' => $otherOrg->id, 'telephone' => '+224613855281']);

        $response = $this->actingAs($this->user)
            ->post(route('employes.store'), [
                'nom' => 'BARRY', 'prenom' => 'Alpha',
                'type_employe' => 'interne', 'statut' => 'actif',
                'telephone' => '+224613855281',
            ]);

        $response->assertRedirect();
        // Une Personne par organisation pour ce même numéro — jamais fusionnées/bloquées entre
        // organisations (assertion scopée, insensible aux autres Personne créées par ailleurs,
        // ex: celle du User de setUp()).
        $this->assertSame(2, Personne::where('telephone_normalise', '224613855281')->count());
    }

    /** Une modification directe de personne->update() (contrairement à store() qui réutilise via
     * Personne::resoudreOuCreer) doit être gardée explicitement — sinon la contrainte unique
     * (organization_id, telephone_normalise) remonte une QueryException brute (500). */
    public function test_update_rejects_a_phone_already_used_by_another_employee_in_the_same_organization(): void
    {
        $this->makeEmploye(['telephone' => '+224611111111', 'matricule' => '000050']);
        $employe2 = $this->makeEmploye(['telephone' => '+224622222222', 'matricule' => '000051']);

        $this->actingAs($this->user)
            ->put(route('employes.update', $employe2), [
                'nom' => $employe2->nom, 'prenom' => $employe2->prenom,
                'type_employe' => $employe2->type_employe->value, 'statut' => $employe2->statut->value,
                'telephone' => '+224611111111',
            ])
            ->assertSessionHasErrors('telephone');

        $this->assertDatabaseHas('personnes', [
            'id' => $employe2->fresh()->personne_id,
            'telephone' => '+224622222222',
        ]);
    }

    // ── show ──────────────────────────────────────────────────────────────────

    public function test_show_returns_200_and_exposes_the_expected_fields(): void
    {
        $employe = $this->makeEmploye();

        $response = $this->actingAs($this->user)->get(route('employes.show', $employe));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Employes/Show')
            ->where('employe.id', $employe->id)
            ->where('employe.nom_complet', $employe->nom_complet)
            ->where('employe.compte', null)
        );
    }

    public function test_show_returns_403_for_an_employe_from_another_organization(): void
    {
        $autreOrg = Organization::factory()->create();
        $employe = $this->makeEmploye(['organization_id' => $autreOrg->id]);

        $this->actingAs($this->user)->get(route('employes.show', $employe))->assertForbidden();
    }

    public function test_show_returns_403_without_rh_employes_read_permission(): void
    {
        $employe = $this->makeEmploye();
        $sansPermission = User::factory()->create(['organization_id' => $this->org->id]);
        $sansPermission->assignRole('admin_entreprise');
        $sansPermission->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->actingAs($sansPermission)->get(route('employes.show', $employe))->assertForbidden();
    }

    /**
     * Aucun compte utilisateur rattaché — l'employé RH existe indépendamment de tout compte
     * applicatif (cf. mission « jamais un compte utilisateur requis »).
     */
    public function test_show_indicates_no_account_when_employe_has_none(): void
    {
        $employe = $this->makeEmploye();

        $response = $this->actingAs($this->user)->get(route('employes.show', $employe));

        $response->assertInertia(fn ($page) => $page->where('employe.compte', null));
    }

    /**
     * Compte et profil d'accès (rôle Spatie) exposés SÉPARÉMENT de la fonction RH — jamais la
     * même notion (cf. mission).
     */
    public function test_show_exposes_compte_and_profil_dacces_when_a_user_account_exists(): void
    {
        $employe = $this->makeEmploye();
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web'], ['label' => 'Manager']);
        $compte = User::factory()->create([
            'organization_id' => $this->org->id,
            'personne_id' => $employe->personne_id,
            'is_active' => true,
        ]);
        $compte->assignRole('manager');

        $response = $this->actingAs($this->user)->get(route('employes.show', $employe));

        $response->assertInertia(fn ($page) => $page
            ->where('employe.compte.email', $compte->email)
            ->where('employe.compte.role_label', 'Manager')
            ->where('employe.compte.statut', 'actif')
        );
    }

    /**
     * La fiche employé n'expose plus aucune donnée de commission : la commission est désormais
     * attribuée directement au site métier de l'opération, jamais à un employé (décision produit
     * 2026-08-21) — la clé `commission_gerant_depot` n'existe plus du tout côté payload.
     */
    public function test_show_never_exposes_any_commission_data(): void
    {
        $employe = $this->makeEmploye();

        $response = $this->actingAs($this->user)->get(route('employes.show', $employe));

        $response->assertInertia(fn ($page) => $page
            ->component('Employes/Show')
            ->missing('employe.commission_gerant_depot')
        );
    }
}
