<?php

namespace Tests\Feature;

use App\Enums\RythmePaie;
use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutTypeRemuneration;
use App\Models\AffectationRemuneration;
use App\Models\AuditLog;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaiePeriode;
use App\Models\PaieRythme;
use App\Models\Site;
use App\Models\TransmissionPaie;
use App\Models\TypeRemuneration;
use App\Models\User;
use App\Services\Comptabilite\ReprisePaieService;
use App\Services\Rh\Paie\CalculElementsPaieService;
use App\Services\Rh\Paie\CalendrierPaieService;
use App\Services\Rh\Paie\RythmePaieService;
use App\Services\Rh\Paie\TransmissionPaieService;
use App\Support\Rh\Paie\PeriodePaie;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Paie deux fois par mois, lot 1 (ADR 0073) : rythme de l'organisation, calcul et transmission RH
 * par quinzaine (1er au 15, 16 à la fin du mois), gel par période, garde de la Comptabilité.
 *
 * Décembre 2026 : 31 jours (2e quinzaine de 16 jours). Février 2027 : 28 jours (13 jours) ;
 * février 2028 : 29 jours (14 jours).
 */
class PaieQuinzaineTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 09:00:00');
        config(['paie.quinzaines_disponibles' => true]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['rh-transmissions-paie.read', 'rh-transmissions-paie.preparer', 'rh-transmissions-paie.valider', 'parametres.read', 'parametres.update'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $this->initOrgAndUser(['rh-transmissions-paie.read', 'rh-transmissions-paie.preparer']);
        $this->site = Site::where('organization_id', $this->org->id)->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Aides ─────────────────────────────────────────────────────────────────

    private function superAdmin(?Organization $org = null): User
    {
        $org ??= $this->org;
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole('super_admin');
        $site = Site::where('organization_id', $org->id)->first()
            ?? Site::create(['organization_id' => $org->id, 'nom' => 'Autre', 'type' => 'depot']);
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function salarie(float $salaire = 3000000, array $contrat = [], array $employe = []): Employe
    {
        $e = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'date_embauche' => '2025-01-01',
            ...$employe,
        ]);
        Contrat::create([
            'organization_id' => $this->org->id,
            'employe_id' => $e->id,
            'type_contrat' => 'cdi',
            'date_debut' => '2025-01-01',
            'salaire_base' => $salaire,
            'statut_contrat' => 'actif',
            ...$contrat,
        ]);

        return $e;
    }

    private function prime(Employe $e, array $affectation = [], array $type = []): AffectationRemuneration
    {
        static $n = 0;
        $n++;
        $t = TypeRemuneration::create([
            'organization_id' => $this->org->id,
            'code' => 'Q'.$n,
            'libelle' => 'Prime '.$n,
            'categorie' => 'prime',
            'mode_calcul' => 'montant_fixe',
            'periodicite' => 'mensuelle',
            'nature_montant' => 'fixe',
            'proratisable' => true,
            'statut' => StatutTypeRemuneration::ACTIF->value,
            ...$type,
        ]);

        return AffectationRemuneration::create([
            'organization_id' => $this->org->id,
            'employe_id' => $e->id,
            'type_remuneration_id' => $t->id,
            'date_debut' => '2026-01-01',
            'montant' => 500000,
            'statut' => StatutAffectationRemuneration::VALIDEE->value,
            ...$affectation,
        ]);
    }

    private function parQuinzaineDepuis(string $du, ?Organization $org = null): void
    {
        PaieRythme::create(['organization_id' => ($org ?? $this->org)->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => $du]);
    }

    /** @return list<array<string, mixed>> */
    private function lignes(int $annee, int $mois, int $quinzaine, Employe $e): array
    {
        $r = app(CalculElementsPaieService::class)->calculer($this->org->id, $annee, $mois, $quinzaine);

        return array_values(array_filter($r['lignes'], fn ($l) => $l['employe_id'] === $e->id));
    }

    private function transmissions(): TransmissionPaieService
    {
        return app(TransmissionPaieService::class);
    }

    // ── Périodes ──────────────────────────────────────────────────────────────

    public function test_les_quinzaines_sont_fixes_du_1er_au_15_et_du_16_a_la_fin_du_mois(): void
    {
        $this->assertSame(['2026-12-01', '2026-12-15', 15], [(new PeriodePaie(2026, 12, 1))->du()->toDateString(), (new PeriodePaie(2026, 12, 1))->au()->toDateString(), (new PeriodePaie(2026, 12, 1))->jours()]);
        $this->assertSame(['2026-12-16', '2026-12-31', 16], [(new PeriodePaie(2026, 12, 2))->du()->toDateString(), (new PeriodePaie(2026, 12, 2))->au()->toDateString(), (new PeriodePaie(2026, 12, 2))->jours()]);
        $this->assertSame(['2026-11-16', '2026-11-30', 15], [(new PeriodePaie(2026, 11, 2))->du()->toDateString(), (new PeriodePaie(2026, 11, 2))->au()->toDateString(), (new PeriodePaie(2026, 11, 2))->jours()]);
        $this->assertSame(13, (new PeriodePaie(2027, 2, 2))->jours());
        $this->assertSame(14, (new PeriodePaie(2028, 2, 2))->jours());
        $this->assertSame('décembre 2026, 2e quinzaine (16 au 31)', (new PeriodePaie(2026, 12, 2))->libelle());
        $this->assertSame('novembre 2026', (new PeriodePaie(2026, 11))->libelle());
    }

    // ── Calcul ────────────────────────────────────────────────────────────────

    public function test_moitie_du_salaire_par_quinzaine_et_primes_du_mois_avec_la_deuxieme(): void
    {
        $e = $this->salarie(3000000);
        $this->prime($e);

        $p1 = $this->lignes(2026, 12, 1, $e);
        $this->assertCount(1, $p1, 'Aucune prime mensuelle dans la 1re quinzaine.');
        $this->assertSame('contrat', $p1[0]['origine']);
        $this->assertSame(1500000.0, $p1[0]['montant']);
        $this->assertSame(['2026-12-01', '2026-12-15', 15, 15], [$p1[0]['du'], $p1[0]['au'], $p1[0]['jours'], $p1[0]['jours_mois']]);
        $this->assertSame(3000000.0, $p1[0]['montant_reference']);

        $p2 = $this->lignes(2026, 12, 2, $e);
        $this->assertCount(2, $p2);
        $this->assertSame(1500000.0, $p2[0]['montant']);
        $this->assertSame(['2026-12-16', '2026-12-31', 16, 16], [$p2[0]['du'], $p2[0]['au'], $p2[0]['jours'], $p2[0]['jours_mois']]);
        // La prime garde son calcul au mois et est versée en entier avec la 2e quinzaine.
        $this->assertSame('affectation', $p2[1]['origine']);
        $this->assertSame(500000.0, $p2[1]['montant']);
        $this->assertSame(['2026-12-01', '2026-12-31', 31], [$p2[1]['du'], $p2[1]['au'], $p2[1]['jours_mois']]);

        // Le mois entier (rythme mensuel) reste inchangé.
        $mois = $this->lignes(2026, 12, 0, $e);
        $this->assertSame([3000000.0, 500000.0], array_column($mois, 'montant'));
    }

    public function test_entree_en_cours_de_premiere_quinzaine_proratisee_sur_ses_jours(): void
    {
        $e = $this->salarie(3000000, ['date_debut' => '2026-12-10'], ['date_embauche' => '2026-12-10']);
        $this->prime($e, ['date_debut' => '2026-12-10']);

        $p1 = $this->lignes(2026, 12, 1, $e);
        $this->assertSame(600000.0, $p1[0]['montant'], '1 500 000 × 6/15');
        $this->assertSame([6, 15], [$p1[0]['jours'], $p1[0]['jours_mois']]);
        $this->assertStringContainsString('6/15 jours', $p1[0]['detail_calcul']);

        $p2 = $this->lignes(2026, 12, 2, $e);
        $this->assertSame(1500000.0, $p2[0]['montant']);
        // Prime proratisable : prorata au mois, comme aujourd'hui (22 jours sur 31).
        $this->assertSame(round(500000 * 22 / 31, 2), $p2[1]['montant']);
    }

    public function test_depart_en_deuxieme_quinzaine_et_entree_en_deuxieme_quinzaine(): void
    {
        $parti = $this->salarie(3000000, [], ['date_sortie' => '2026-12-20']);
        $p2 = $this->lignes(2026, 12, 2, $parti);
        $this->assertSame(468750.0, $p2[0]['montant'], '1 500 000 × 5/16');
        $this->assertSame(1500000.0, $this->lignes(2026, 12, 1, $parti)[0]['montant']);

        $arrive = $this->salarie(3000000, ['date_debut' => '2026-12-16'], ['date_embauche' => '2026-12-16']);
        $this->assertSame([], $this->lignes(2026, 12, 1, $arrive), 'Rien dans la 1re quinzaine.');
        $this->assertSame(1500000.0, $this->lignes(2026, 12, 2, $arrive)[0]['montant']);
    }

    public function test_un_salarie_parti_avant_le_16_sans_prime_n_apparait_pas_en_deuxieme_quinzaine(): void
    {
        $e = $this->salarie(3000000, ['date_fin' => '2026-12-10', 'statut_contrat' => 'termine'], ['site_id' => null]);

        $r = app(CalculElementsPaieService::class)->calculer($this->org->id, 2026, 12, 2);

        $this->assertSame([], array_values(array_filter($r['lignes'], fn ($l) => $l['employe_id'] === $e->id)));
        $this->assertSame([], array_values(array_filter($r['anomalies'], fn ($a) => $a['employe_id'] === $e->id)));
        $this->assertSame(1000000.0, $this->lignes(2026, 12, 1, $e)[0]['montant'], '1 500 000 × 10/15');
    }

    public function test_fevrier_deuxieme_quinzaine_de_13_ou_14_jours(): void
    {
        $e = $this->salarie(2800000);
        $this->assertSame([1400000.0, 13], [$this->lignes(2027, 2, 2, $e)[0]['montant'], $this->lignes(2027, 2, 2, $e)[0]['jours_mois']]);
        $this->assertSame([1400000.0, 14], [$this->lignes(2028, 2, 2, $e)[0]['montant'], $this->lignes(2028, 2, 2, $e)[0]['jours_mois']]);

        $arrive = $this->salarie(2800000, ['date_debut' => '2028-02-20'], ['date_embauche' => '2028-02-20']);
        $ligne = $this->lignes(2028, 2, 2, $arrive)[0];
        $this->assertSame([10, 14], [$ligne['jours'], $ligne['jours_mois']]);
        $this->assertSame(1000000.0, $ligne['montant'], '1 400 000 × 10/14');
    }

    public function test_une_prime_a_valider_ne_bloque_que_la_deuxieme_quinzaine(): void
    {
        $e = $this->salarie();
        $this->prime($e, ['statut' => StatutAffectationRemuneration::A_VALIDER->value]);
        $calcul = app(CalculElementsPaieService::class);

        $this->assertSame([], array_filter($calcul->calculer($this->org->id, 2026, 12, 1)['anomalies'], fn ($a) => $a['niveau'] === 'bloquante'));
        $this->assertNotEmpty(array_filter($calcul->calculer($this->org->id, 2026, 12, 2)['anomalies'], fn ($a) => $a['code'] === 'affectation_a_valider'));
    }

    // ── Transmission ─────────────────────────────────────────────────────────

    public function test_chaque_quinzaine_a_ses_propres_versions_et_se_valide_seule(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $super = $this->superAdmin();
        $e = $this->salarie();
        $this->prime($e);

        $p1 = $this->transmissions()->preparer($super, 2026, 12, null, 1);
        $this->assertSame([1, 1, 1500000.0], [$p1->quinzaine, $p1->version, (float) $p1->total_verse]);
        $p1 = $this->transmissions()->valider($p1, $super);

        // La 1re quinzaine validée ne fige pas la 2e : sa propre version 1, sans motif.
        $p2 = $this->transmissions()->preparer($super, 2026, 12, null, 2);
        $this->assertSame([2, 1, 2000000.0], [$p2->quinzaine, $p2->version, (float) $p2->total_verse]);
        $this->assertSame('transmise', $p1->fresh()->statut->value);

        // Une correction de la 1re quinzaine est une version 2 de la 1re quinzaine seulement.
        $correction = $this->transmissions()->preparer($super, 2026, 12, 'Correction', 1);
        $this->assertSame([1, 2], [$correction->quinzaine, $correction->version]);
        $this->assertSame(1, TransmissionPaie::where('quinzaine', 2)->count());

        // La Comptabilité valide la 1re quinzaine : la 2e reste ouverte.
        $this->transmissions()->abandonner($correction, $super);
        PaiePeriode::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => 12, 'quinzaine' => 1, 'statut' => 'valide_rh']);
        $this->assertTrue($this->transmissions()->comptabiliteAValide($this->org->id, 2026, 12, 1));
        $this->assertFalse($this->transmissions()->comptabiliteAValide($this->org->id, 2026, 12, 2));
        $this->transmissions()->recalculer($p2, $super);
        $this->transmissions()->valider($p2->fresh(), $super);
        $this->assertSame('transmise', $p2->fresh()->statut->value);
    }

    public function test_la_periode_preparee_doit_suivre_le_rythme_du_mois(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $this->salarie();

        // Novembre reste mensuel : le mois entier seulement.
        $this->actingAs($this->user)->from(route('transmissions-paie.index'))
            ->post(route('transmissions-paie.preparer'), ['annee' => 2026, 'mois' => 11, 'quinzaine' => 1])
            ->assertSessionHasErrors('quinzaine');
        $this->actingAs($this->user)->from(route('transmissions-paie.index'))
            ->post(route('transmissions-paie.preparer'), ['annee' => 2026, 'mois' => 11])
            ->assertSessionHasNoErrors();

        // Décembre est payé deux fois : le mois entier est refusé.
        $this->actingAs($this->user)->from(route('transmissions-paie.index'))
            ->post(route('transmissions-paie.preparer'), ['annee' => 2026, 'mois' => 12])
            ->assertSessionHasErrors('quinzaine');
        $this->actingAs($this->user)->from(route('transmissions-paie.index'))
            ->post(route('transmissions-paie.preparer'), ['annee' => 2026, 'mois' => 12, 'quinzaine' => 2])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->user)->from(route('transmissions-paie.index'))
            ->post(route('transmissions-paie.preparer'), ['annee' => 2026, 'mois' => 12, 'quinzaine' => 3])
            ->assertSessionHasErrors('quinzaine');

        $this->assertSame([[11, 0], [12, 2]], TransmissionPaie::orderBy('mois')->get()->map(fn ($t) => [$t->mois, $t->quinzaine])->all());

        $this->actingAs($this->user)->get(route('transmissions-paie.index', ['annee' => 2026]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transmissions.0.libelle_mois', 'Décembre 2026, 2e quinzaine (16 au 31)')
                ->where('transmissions.0.quinzaine', 2)
                ->where('rythmes_paie.0.rythme', 'quinzaine'));
    }

    public function test_la_comptabilite_ne_reprend_pas_une_quinzaine_dans_une_paie_mensuelle(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $super = $this->superAdmin();
        $this->salarie();
        $p1 = $this->transmissions()->valider($this->transmissions()->preparer($super, 2026, 12, null, 1), $super);
        $mensuelle = PaiePeriode::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => 12, 'statut' => 'brouillon']);

        $this->expectException(InvalidArgumentException::class);
        app(ReprisePaieService::class)->reprendre($mensuelle, $p1->id, $super);
    }

    // ── Gel ───────────────────────────────────────────────────────────────────

    public function test_une_premiere_quinzaine_figee_fige_le_1er_au_15_mais_pas_les_primes_du_mois(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $super = $this->superAdmin();
        $e = $this->salarie();
        $this->transmissions()->valider($this->transmissions()->preparer($super, 2026, 12, null, 1), $super);
        $calendrier = app(CalendrierPaieService::class);

        $this->assertSame('2026-12-16', $calendrier->premierJourModifiable($this->org->id)?->toDateString());
        $this->assertSame('2026-12-01', $calendrier->premierJourModifiableMensuel($this->org->id)?->toDateString());

        // Un départ le 10 toucherait la 1re quinzaine : refusé.
        try {
            $calendrier->exigerModifiable($this->org->id, Carbon::parse('2026-12-10'), 'date_sortie', 'le départ peut être daté');
            $this->fail('La 1re quinzaine figée a été modifiée.');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('figée jusqu\'au 15/12/2026', $ex->errors()['date_sortie'][0]);
        }

        // Une prime du mois, versée avec la 2e quinzaine, peut encore commencer le 10.
        Permission::firstOrCreate(['name' => 'rh-affectations-remuneration.create', 'guard_name' => 'web']);
        $type = $this->prime($this->salarie())->type;
        $this->actingAs($super)->from(route('transmissions-paie.index'))
            ->post(route('affectations-remuneration.store'), [
                'employe_id' => $e->id, 'type_remuneration_id' => $type->id, 'date_debut' => '2026-12-10', 'montant' => 1000,
            ])->assertSessionDoesntHaveErrors('date_debut');
        $this->assertTrue(AffectationRemuneration::where('employe_id', $e->id)->whereDate('date_debut', '2026-12-10')->exists());

        // La 2e quinzaine figée fige le mois entier (la proposition à valider, bloquante, est retirée).
        AffectationRemuneration::where('statut', StatutAffectationRemuneration::A_VALIDER->value)->delete();
        $this->transmissions()->valider($this->transmissions()->preparer($super, 2026, 12, null, 2), $super);
        $this->assertSame('2027-01-01', $calendrier->premierJourModifiableMensuel($this->org->id)?->toDateString());
    }

    // ── Rythme de l'organisation ─────────────────────────────────────────────

    public function test_sans_choix_la_paie_est_mensuelle_et_le_rythme_ne_concerne_qu_une_organisation(): void
    {
        $autre = Organization::factory()->create();
        $this->parQuinzaineDepuis('2026-12-01', $autre);
        $service = app(RythmePaieService::class);

        $this->assertSame(RythmePaie::MENSUEL, $service->rythmeDuMois($this->org->id, 2027, 6));
        $this->assertSame(RythmePaie::QUINZAINE, $service->rythmeDuMois($autre->id, 2027, 6));
        $this->assertSame(RythmePaie::MENSUEL, $service->rythmeDuMois($autre->id, 2026, 11));
        $this->assertSame([1, 2], array_map(fn (PeriodePaie $p) => $p->quinzaine, $service->periodesDuMois($autre->id, 2026, 12)));
    }

    public function test_le_rythme_par_quinzaine_est_refuse_tant_que_la_comptabilite_n_est_pas_prete(): void
    {
        config(['paie.quinzaines_disponibles' => false]);
        $super = $this->superAdmin();

        $this->actingAs($super)->from('/settings/paie')->put('/settings/paie', ['rythme' => 'quinzaine'])
            ->assertSessionHasErrors('rythme');
        $this->assertSame(0, PaieRythme::count());

        $this->actingAs($super)->get('/settings/paie')
            ->assertInertia(fn (Assert $page) => $page->component('settings/RythmePaie')
                ->where('quinzaines_disponibles', false)
                ->where('rythme_actuel', 'mensuel'));
    }

    public function test_le_changement_prend_effet_au_premier_mois_non_fige_jamais_dans_le_passe(): void
    {
        $super = $this->superAdmin();
        $this->salarie();

        // Rien de figé : le mois en cours (décembre), jamais un mois passé.
        $this->assertSame('2026-12-01', app(RythmePaieService::class)->premierMoisApplicable($this->org->id)->toDateString());

        // Décembre transmis et figé : janvier 2027.
        $this->transmissions()->valider($this->transmissions()->preparer($super, 2026, 12), $super);
        PaiePeriode::create(['organization_id' => $this->org->id, 'annee' => 2027, 'mois' => 1, 'statut' => 'brouillon']);

        $this->actingAs($super)->from('/settings/paie')->put('/settings/paie', ['rythme' => 'quinzaine'])
            ->assertSessionHasNoErrors();

        $entree = PaieRythme::sole();
        $this->assertSame(['quinzaine', '2027-01-01', $super->id], [$entree->rythme->value, $entree->applicable_du->toDateString(), $entree->defini_par]);
        // La période vide de janvier, créée à la consultation, est retirée ; décembre reste mensuel.
        $this->assertSame(0, PaiePeriode::where('mois', 1)->count());
        $this->assertSame(RythmePaie::MENSUEL, app(RythmePaieService::class)->rythmeDuMois($this->org->id, 2026, 12));
        $this->assertTrue(AuditLog::where('auditable_id', $entree->id)->where('event_code', 'created')->exists());

        // Déjà ce rythme : refus.
        $this->actingAs($super)->from('/settings/paie')->put('/settings/paie', ['rythme' => 'quinzaine'])
            ->assertSessionHasErrors('rythme');
    }

    public function test_retour_au_mensuel_apres_une_premiere_quinzaine_figee(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $super = $this->superAdmin();
        $this->salarie();
        $this->transmissions()->valider($this->transmissions()->preparer($super, 2026, 12, null, 1), $super);

        // Décembre est entamé (1re quinzaine figée) : le retour au mensuel vaut pour janvier.
        app(RythmePaieService::class)->definir($super, RythmePaie::MENSUEL);

        $service = app(RythmePaieService::class);
        $this->assertSame(RythmePaie::QUINZAINE, $service->rythmeDuMois($this->org->id, 2026, 12));
        $this->assertSame(RythmePaie::MENSUEL, $service->rythmeDuMois($this->org->id, 2027, 1));
        $this->assertSame(2, PaieRythme::count());
    }

    public function test_le_changement_est_refuse_pendant_une_preparation_ou_une_paie_entamee(): void
    {
        $super = $this->superAdmin();
        $this->salarie();
        $brouillon = $this->transmissions()->preparer($super, 2026, 12);

        try {
            app(RythmePaieService::class)->definir($super, RythmePaie::QUINZAINE);
            $this->fail('Le rythme a changé pendant une préparation.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('abandonnez ce brouillon', $e->errors()['rythme'][0]);
        }

        $this->transmissions()->abandonner($brouillon, $super);
        PaiePeriode::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => 12, 'statut' => 'brouillon', 'notes' => 'À vérifier']);
        try {
            app(RythmePaieService::class)->definir($super, RythmePaie::QUINZAINE);
            $this->fail('Le rythme a changé sur une paie entamée.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('déjà commencé la paie', $e->errors()['rythme'][0]);
        }
        $this->assertSame(0, PaieRythme::count());
        $this->assertSame(1, PaiePeriode::count());
    }

    public function test_seul_un_administrateur_des_parametres_change_le_rythme(): void
    {
        $this->actingAs($this->user)->get('/settings/paie')->assertForbidden();
        $this->actingAs($this->user)->put('/settings/paie', ['rythme' => 'quinzaine'])->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(RythmePaieService::class)->definir($this->user, RythmePaie::QUINZAINE);
    }
}
