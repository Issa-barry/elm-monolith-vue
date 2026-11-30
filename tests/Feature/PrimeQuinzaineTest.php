<?php

namespace Tests\Feature;

use App\Enums\PeriodiciteRemuneration;
use App\Enums\RythmePaie;
use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutTypeRemuneration;
use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaieRythme;
use App\Models\Site;
use App\Models\TypeRemuneration;
use App\Models\User;
use App\Services\Rh\AffectationRemunerationService;
use App\Services\Rh\DocumentContratService;
use App\Services\Rh\Paie\CalculElementsPaieService;
use App\Services\Rh\Paie\RythmePaieService;
use App\Services\Rh\Paie\TransmissionPaieService;
use App\Services\Rh\RemunerationMensuelleService;
use App\Services\Rh\TypeRemunerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Paie deux fois par mois, lot 3 (ADR 0073) : prime « Tous les 2 semaines » — montant fixe versé
 * dans chaque quinzaine (1er au 15, 16 à la fin du mois), au prorata des jours de la quinzaine,
 * refusée au rythme mensuel, figée quinzaine par quinzaine ; PRIME-007, fiche salarié, contrat.
 *
 * Novembre 2026 payé au mois ; décembre 2026 payé deux fois (2e quinzaine de 16 jours).
 */
class PrimeQuinzaineTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, RefreshDatabase;

    private Site $site;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 09:00:00');
        config(['paie.quinzaines_disponibles' => true]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['rh-transmissions-paie.read', 'rh-transmissions-paie.preparer', 'rh-transmissions-paie.valider', 'parametres.update'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $this->initOrgAndUser([]);
        $this->site = Site::where('organization_id', $this->org->id)->firstOrFail();
        $this->super = $this->superAdmin();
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
        $user->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function parQuinzaineDepuis(string $du): void
    {
        PaieRythme::create(['organization_id' => $this->org->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => $du]);
    }

    private function salarie(float $salaire = 3_000_000, array $employe = []): Employe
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
        ]);

        return $e;
    }

    private function type(array $surcharge = []): TypeRemuneration
    {
        static $n = 0;
        $n++;

        return TypeRemuneration::create([
            'organization_id' => $this->org->id,
            'code' => 'QZ'.$n,
            'libelle' => 'Prime quinzaine '.$n,
            'categorie' => 'prime',
            'mode_calcul' => 'montant_fixe',
            'periodicite' => PeriodiciteRemuneration::QUINZAINE->value,
            'nature_montant' => 'fixe',
            'proratisable' => true,
            'statut' => StatutTypeRemuneration::ACTIF->value,
            ...$surcharge,
        ]);
    }

    /** Affectation posée directement (calcul seul, hors contrôles d'écriture). */
    private function affectation(Employe $e, TypeRemuneration $t, string $debut, float $montant = 500_000, ?string $fin = null): AffectationRemuneration
    {
        return AffectationRemuneration::create([
            'organization_id' => $this->org->id,
            'employe_id' => $e->id,
            'type_remuneration_id' => $t->id,
            'date_debut' => $debut,
            'date_fin' => $fin,
            'montant' => $montant,
            'statut' => StatutAffectationRemuneration::VALIDEE->value,
        ]);
    }

    /** Attribution par le service, comme depuis la fiche salarié. */
    private function attribuer(Employe $e, TypeRemuneration $t, string $debut): AffectationRemuneration
    {
        return app(AffectationRemunerationService::class)->affecter([
            'employe_id' => $e->id, 'type_remuneration_id' => $t->id, 'date_debut' => $debut, 'montant' => 500_000,
        ], $this->super, valider: true);
    }

    /** @return array<string, float> montant par libellé */
    private function montants(int $mois, int $quinzaine, Employe $e): array
    {
        $r = app(CalculElementsPaieService::class)->calculer($this->org->id, 2026, $mois, $quinzaine);
        $montants = [];
        foreach ($r['lignes'] as $l) {
            if ($l['employe_id'] === $e->id) {
                $montants[$l['libelle']] = ($montants[$l['libelle']] ?? 0) + $l['montant'];
            }
        }

        return $montants;
    }

    private function donnees(array $surcharge = []): array
    {
        return [
            'libelle' => 'Prime de transport',
            'mode_calcul' => 'montant_fixe',
            'periodicite' => PeriodiciteRemuneration::QUINZAINE->value,
            'nature_montant' => 'fixe',
            'montant_defaut' => 500_000,
            'proratisable' => true,
            ...$surcharge,
        ];
    }

    private function refus(callable $action): ValidationException
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return $e;
        }
        $this->fail('Une ValidationException était attendue.');
    }

    // ── Référentiel ───────────────────────────────────────────────────────────

    public function test_la_periodicite_n_est_proposee_et_acceptee_qu_a_la_paie_par_quinzaine(): void
    {
        $this->assertSame('Tous les 2 semaines', PeriodiciteRemuneration::QUINZAINE->label());

        // Organisation payée au mois : refus serveur, même par requête directe.
        $this->actingAs($this->super)->from(route('types-remuneration.index'))
            ->post(route('types-remuneration.store'), $this->donnees())
            ->assertSessionHasErrors(['periodicite' => 'La périodicité « Tous les 2 semaines » n’est possible que si la paie se fait deux fois par mois (Paramètres → RH → Rythme de paie). Votre organisation est payée au mois.']);
        $this->assertSame(0, TypeRemuneration::count());
        $this->actingAs($this->super)->get(route('types-remuneration.index'))
            ->assertInertia(fn (Assert $page) => $page->where('paie_par_quinzaine', false));

        // Paie par quinzaine programmée : accepté.
        $this->parQuinzaineDepuis('2026-12-01');
        $this->actingAs($this->super)->from(route('types-remuneration.index'))
            ->post(route('types-remuneration.store'), $this->donnees())
            ->assertSessionHasNoErrors();
        $this->assertSame(PeriodiciteRemuneration::QUINZAINE, TypeRemuneration::sole()->periodicite);
        $this->actingAs($this->super)->get(route('types-remuneration.index'))
            ->assertInertia(fn (Assert $page) => $page->where('paie_par_quinzaine', true)
                ->where('periodicites.2', ['value' => 'quinzaine', 'label' => 'Tous les 2 semaines']));
    }

    public function test_seul_un_montant_fixe_est_accepte(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');

        $this->actingAs($this->super)->from(route('types-remuneration.index'))
            ->post(route('types-remuneration.store'), $this->donnees(['mode_calcul' => 'pourcentage_salaire_base', 'taux_defaut' => 10, 'montant_defaut' => null]))
            ->assertSessionHasErrors('mode_calcul');
        $this->actingAs($this->super)->from(route('types-remuneration.index'))
            ->post(route('types-remuneration.store'), $this->donnees(['nature_montant' => 'variable']))
            ->assertSessionHasErrors('nature_montant');
        $this->assertSame(0, TypeRemuneration::count());
    }

    public function test_prime_007_le_passage_a_tous_les_2_semaines_ou_le_retour_suit_la_regle_des_mois_ouverts(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $e = $this->salarie();
        $mensuelle = $this->type(['periodicite' => 'mensuelle']);
        $this->affectation($e, $mensuelle, '2026-01-01');
        $quinzaine = $this->type();
        $this->affectation($e, $quinzaine, '2026-12-01');
        $service = app(TypeRemunerationService::class);
        $donnees = fn (TypeRemuneration $t, string $periodicite) => ['libelle' => $t->libelle, 'mode_calcul' => 'montant_fixe', 'periodicite' => $periodicite, 'nature_montant' => 'fixe'];

        foreach ([[$mensuelle, 'quinzaine'], [$quinzaine, 'mensuelle']] as [$type, $vers]) {
            $refus = $this->refus(fn () => $service->modifier($type, $donnees($type, $vers), $this->super));
            $this->assertStringContainsString('leur montant serait versé à chaque quinzaine au lieu d’une fois par mois', $refus->errors()['periodicite'][0]);
            $this->assertSame($type->periodicite, $type->fresh()->periodicite);
        }

        // Sans attribution sur un mois ouvert, le changement passe.
        $libre = $this->type(['periodicite' => 'mensuelle']);
        $service->modifier($libre, $donnees($libre, 'quinzaine'), $this->super);
        $this->assertSame(PeriodiciteRemuneration::QUINZAINE, $libre->fresh()->periodicite);
    }

    // ── Attribution et gel ────────────────────────────────────────────────────

    public function test_l_attribution_est_refusee_sur_un_mois_paye_au_mois(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $e = $this->salarie();
        $type = $this->type();

        $refus = $this->refus(fn () => $this->attribuer($e, $type, '2026-11-20'));
        $this->assertStringContainsString('la paie de novembre 2026 est mensuelle', $refus->errors()['date_debut'][0]);

        $this->assertSame(StatutAffectationRemuneration::VALIDEE, $this->attribuer($e, $type, '2026-12-01')->statut);
    }

    public function test_le_gel_est_independant_pour_chaque_quinzaine(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $e = $this->salarie();
        $rh = app(TransmissionPaieService::class);
        $rh->valider($rh->preparer($this->super, 2026, 12, null, 1), $this->super);

        // 1re quinzaine figée : une prime « Tous les 2 semaines » ne peut plus la toucher…
        $refus = $this->refus(fn () => $this->attribuer($e, $this->type(), '2026-12-10'));
        $this->assertSame("La paie est figée jusqu'au 15/12/2026 : une affectation prend effet au plus tôt le 16/12/2026.", $refus->errors()['date_debut'][0]);
        // … mais la 2e quinzaine reste ouverte.
        $this->assertNotNull($this->attribuer($e, $this->type(), '2026-12-16'));
        // Une prime mensuelle reste contrôlée au mois : versée avec la 2e quinzaine, elle passe.
        $this->assertNotNull($this->attribuer($e, $this->type(['periodicite' => 'mensuelle']), '2026-12-10'));
    }

    public function test_le_retour_au_rythme_mensuel_est_refuse_tant_qu_une_prime_est_versee(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $affectation = $this->attribuer($this->salarie(), $this->type(), '2026-12-01');
        $rythmes = app(RythmePaieService::class);

        $refus = $this->refus(fn () => $rythmes->definir($this->super, RythmePaie::MENSUEL));
        $this->assertStringContainsString('1 prime(s) « Tous les 2 semaines » sont encore versées', $refus->errors()['rythme'][0]);
        $this->assertSame(RythmePaie::QUINZAINE, $rythmes->rythmeDuMois($this->org->id, 2026, 12));

        app(AffectationRemunerationService::class)->annuler($affectation, 'Erreur', $this->super);
        $rythmes->definir($this->super, RythmePaie::MENSUEL);
        $this->assertSame(RythmePaie::MENSUEL, $rythmes->rythmeDuMois($this->org->id, 2026, 12));
    }

    // ── Calcul de la paie ─────────────────────────────────────────────────────

    public function test_le_montant_est_verse_dans_chaque_quinzaine_au_prorata_de_ses_jours(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $e = $this->salarie();
        $this->affectation($e, $this->type(['libelle' => 'Transport']), '2026-12-10');
        $this->affectation($e, $this->type(['libelle' => 'Repas', 'proratisable' => false]), '2026-12-10', 100_000);
        $this->affectation($e, $this->type(['libelle' => 'Logement', 'periodicite' => 'mensuelle']), '2026-01-01', 200_000);

        // 1re quinzaine : 6 jours sur 15 (prorata) ; non proratisable : montant entier ; rien de mensuel.
        $this->assertEquals(['Salaire de base (contrat CDI)' => 1_500_000, 'Repas' => 100_000, 'Transport' => 200_000], $this->montants(12, 1, $e));
        // 2e quinzaine : 16 jours sur 16 ; la prime mensuelle est versée entière avec elle.
        $this->assertEquals(['Salaire de base (contrat CDI)' => 1_500_000, 'Logement' => 200_000, 'Repas' => 100_000, 'Transport' => 500_000], $this->montants(12, 2, $e));

        $ligne = collect(app(CalculElementsPaieService::class)->calculer($this->org->id, 2026, 12, 1)['lignes'])->firstWhere('libelle', 'Transport');
        $this->assertSame([6, 15, 'quinzaine', '500 000 GNF × 6/15 jours (tous les 2 semaines)'], [$ligne['jours'], $ligne['jours_mois'], $ligne['periodicite'], $ligne['detail_calcul']]);
    }

    public function test_un_depart_en_cours_de_quinzaine_proratise_la_prime(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $e = $this->salarie(employe: ['date_sortie' => '2026-12-20']);
        $this->affectation($e, $this->type(['libelle' => 'Transport']), '2026-12-01');

        $this->assertSame(500_000.0, $this->montants(12, 1, $e)['Transport']);
        // Du 16 au 20 : 5 jours sur 16.
        $this->assertSame(156_250.0, $this->montants(12, 2, $e)['Transport']);
    }

    public function test_une_paie_mensuelle_signale_une_prime_tous_les_2_semaines(): void
    {
        $e = $this->salarie();
        $this->affectation($e, $this->type(['libelle' => 'Transport']), '2026-11-01');

        $r = app(CalculElementsPaieService::class)->calculer($this->org->id, 2026, 11);

        $this->assertSame(['periodicite_incompatible', 'bloquante'], [$r['anomalies'][0]['code'], $r['anomalies'][0]['niveau']]);
        $this->assertArrayNotHasKey('Transport', $this->montants(11, 0, $e));
    }

    // ── Fiche salarié et contrat ──────────────────────────────────────────────

    public function test_la_fiche_salarie_compte_deux_quinzaines_par_mois(): void
    {
        $this->parQuinzaineDepuis('2026-12-01');
        $e = $this->salarie();
        $this->affectation($e, $this->type(['libelle' => 'Transport']), '2026-12-01');
        $this->affectation($e, $this->type(['libelle' => 'Logement', 'periodicite' => 'mensuelle']), '2026-01-01', 200_000);

        $r = app(RemunerationMensuelleService::class)->calculer($e);

        $this->assertSame([1_200_000.0, 4_200_000.0], [$r['total_primes'], $r['total']]);
        $transport = collect($r['primes'])->firstWhere('libelle', 'Transport');
        $this->assertSame([1_000_000.0, '500 000 GNF tous les 2 semaines (2 quinzaines par mois)'], [$transport['montant'], $transport['detail']]);
        $this->assertSame('Montant mensuel', collect($r['primes'])->firstWhere('libelle', 'Logement')['detail']);
    }

    public function test_le_contrat_precise_les_deux_periodes_de_versement(): void
    {
        $e = $this->salarie();
        $quinzaine = $this->affectation($e, $this->type(['libelle' => 'Transport']), '2026-12-01');
        $mensuelle = $this->affectation($e, $this->type(['libelle' => 'Logement', 'periodicite' => 'mensuelle']), '2026-01-01', 200_000);
        $documents = app(DocumentContratService::class);

        $this->assertStringEndsWith('tous les 2 semaines, du 1er au 15 et du 16 au dernier jour du mois)', $documents->texteAvantage($quinzaine->load('type')));
        $this->assertStringEndsWith(' par mois)', $documents->texteAvantage($mensuelle->load('type')));
    }
}
