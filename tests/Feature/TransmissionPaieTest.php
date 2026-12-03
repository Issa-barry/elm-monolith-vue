<?php

namespace Tests\Feature;

use App\Contracts\Rh\SourceDonneesPaie;
use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutTransmissionPaie;
use App\Enums\StatutTypeRemuneration;
use App\Models\AffectationRemuneration;
use App\Models\AuditLog;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaiePeriode;
use App\Models\SaisieRemuneration;
use App\Models\Site;
use App\Models\TransmissionPaie;
use App\Models\TypeRemuneration;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Rh\Paie\CalculElementsPaieService;
use App\Services\Rh\Paie\CalendrierPaieService;
use App\Services\Rh\Paie\TransmissionPaieService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\Feature\Concerns\SimuleUnePanneDuJournal;
use Tests\TestCase;

/**
 * Transmission mensuelle RH → Comptabilité (docs/transmission-paie.md, ADR 0040) : calcul par
 * partie du mois depuis les contrats et les affectations validées, anomalies bloquantes, gel et
 * empreinte, versions et corrections, transmission unique, droits séparés, cloisonnement.
 *
 * Novembre 2026 : 30 jours.
 */
class TransmissionPaieTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, RefreshDatabase, SimuleUnePanneDuJournal;

    private const RH = ['rh-transmissions-paie.read', 'rh-transmissions-paie.preparer'];

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 09:00:00');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['rh-transmissions-paie.valider', 'rh-transmissions-paie.transmettre'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $this->initOrgAndUser(self::RH);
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

    private function managerAgence(Site $site, array $permissions): User
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        foreach ($permissions as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $user = User::factory()->create(['organization_id' => $site->organization_id]);
        $user->assignRole('manager');
        $user->givePermissionTo($permissions);
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function salarie(float $salaire = 3000000, array $contrat = [], array $employe = [], ?Site $site = null): Employe
    {
        $e = Employe::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => ($site ?? $this->site)->id,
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

    private function type(array $attributs = []): TypeRemuneration
    {
        static $n = 0;
        $n++;

        return TypeRemuneration::create([
            'organization_id' => $this->org->id,
            'code' => 'T'.$n,
            'libelle' => 'Type '.$n,
            'categorie' => 'prime',
            'mode_calcul' => 'montant_fixe',
            'periodicite' => 'mensuelle',
            'nature_montant' => 'fixe',
            'proratisable' => true,
            'statut' => StatutTypeRemuneration::ACTIF->value,
            ...$attributs,
        ]);
    }

    private function affectation(Employe $e, TypeRemuneration $t, array $attributs = []): AffectationRemuneration
    {
        return AffectationRemuneration::create([
            'organization_id' => $this->org->id,
            'employe_id' => $e->id,
            'type_remuneration_id' => $t->id,
            'date_debut' => '2026-01-01',
            'montant' => 500000,
            'statut' => StatutAffectationRemuneration::VALIDEE->value,
            ...$attributs,
        ]);
    }

    /** @return array<string, mixed> */
    private function calcul(int $mois = 11): array
    {
        return app(CalculElementsPaieService::class)->calculer($this->org->id, 2026, $mois);
    }

    /** @param  array<string, mixed>  $resultat */
    private function lignesDe(array $resultat, Employe $e): array
    {
        return array_values(array_filter($resultat['lignes'], fn ($l) => $l['employe_id'] === $e->id));
    }

    private function preparer(?User $user = null, array $donnees = [])
    {
        return $this->actingAs($user ?? $this->user)
            ->from(route('transmissions-paie.index'))
            ->post(route('transmissions-paie.preparer'), ['annee' => 2026, 'mois' => 11, ...$donnees]);
    }

    private function brouillon(): TransmissionPaie
    {
        $this->preparer()->assertSessionHasNoErrors();

        return TransmissionPaie::where('statut', 'brouillon')->sole();
    }

    // ── Calcul ────────────────────────────────────────────────────────────────

    public function test_salaire_de_base_et_prime_proratises_selon_la_presence(): void
    {
        $plein = $this->salarie(3000000);
        $arrive = $this->salarie(3000000, ['date_debut' => '2026-11-16']);
        $prime = $this->type();
        $this->affectation($plein, $prime);
        $this->affectation($arrive, $prime, ['date_debut' => '2026-11-16', 'montant' => 300000]);

        $r = $this->calcul();

        $lignesPlein = $this->lignesDe($r, $plein);
        $this->assertCount(2, $lignesPlein);
        $this->assertSame('contrat', $lignesPlein[0]['origine']);
        $this->assertSame(3000000.0, $lignesPlein[0]['montant']);
        $this->assertSame(500000.0, $lignesPlein[1]['montant']);

        $lignesArrive = $this->lignesDe($r, $arrive);
        $this->assertSame(1500000.0, $lignesArrive[0]['montant']);
        $this->assertSame(15, $lignesArrive[0]['jours']);
        $this->assertSame(150000.0, $lignesArrive[1]['montant']);
        $this->assertSame('300 000 GNF × 15/30 jours', $lignesArrive[1]['detail_calcul']);
        $this->assertSame(5150000.0, $r['total_verse']);
        $this->assertSame([], $r['anomalies']);
    }

    public function test_un_salarie_sans_prime_ne_transmet_que_son_salaire_de_base(): void
    {
        $seul = $this->salarie(2000000);
        $lignes = $this->lignesDe($this->calcul(), $seul);

        $this->assertCount(1, $lignes);
        $this->assertSame('Salaire de base (contrat CDI)', $lignes[0]['libelle']);
        $this->assertNull($lignes[0]['type_remuneration_id']);
    }

    public function test_un_changement_de_montant_en_cours_de_mois_donne_deux_parties(): void
    {
        $e = $this->salarie();
        $prime = $this->type();
        $ancienne = $this->affectation($e, $prime, ['date_fin' => '2026-11-14', 'montant' => 500000]);
        $this->affectation($e, $prime, ['date_debut' => '2026-11-15', 'montant' => 600000, 'remplace_affectation_id' => $ancienne->id]);

        $primes = array_values(array_filter($this->lignesDe($this->calcul(), $e), fn ($l) => $l['origine'] === 'affectation'));

        $this->assertCount(2, $primes);
        $this->assertSame(['2026-11-01', '2026-11-14'], [$primes[0]['du'], $primes[0]['au']]);
        $this->assertSame(233333.33, $primes[0]['montant']);
        $this->assertSame(['2026-11-15', '2026-11-30'], [$primes[1]['du'], $primes[1]['au']]);
        $this->assertSame(320000.0, $primes[1]['montant']);
    }

    public function test_non_proratisable_montant_entier_et_nouveau_montant_pour_le_mois(): void
    {
        $e = $this->salarie(3000000, ['date_debut' => '2026-11-16']);
        $prime = $this->type(['proratisable' => false]);
        $ancienne = $this->affectation($e, $prime, ['date_fin' => '2026-11-19', 'montant' => 500000]);
        $this->affectation($e, $prime, ['date_debut' => '2026-11-20', 'montant' => 600000, 'remplace_affectation_id' => $ancienne->id]);

        $primes = array_values(array_filter($this->lignesDe($this->calcul(), $e), fn ($l) => $l['origine'] === 'affectation'));

        $this->assertCount(1, $primes);
        $this->assertSame(600000.0, $primes[0]['montant']);
    }

    public function test_pourcentage_du_salaire_de_base_de_la_meme_partie_du_mois(): void
    {
        $e = $this->salarie(2000000, ['date_debut' => '2026-11-16']);
        $this->affectation($e, $this->type(['mode_calcul' => 'pourcentage_salaire_base']), ['montant' => null, 'taux' => 10]);

        $ligne = $this->lignesDe($this->calcul(), $e)[1];

        $this->assertSame(1000000.0, $ligne['base_calcul']);
        $this->assertSame(10.0, $ligne['taux']);
        $this->assertSame(100000.0, $ligne['montant']);
    }

    // ── Primes en pourcentage du salaire de base (M8, audit Paie du 29/11/2026) ─

    public function test_pourcentage_non_proratisable_sur_le_salaire_mensuel_du_contrat(): void
    {
        $e = $this->salarie(2000000, ['date_debut' => '2026-11-16']);
        $this->affectation($e, $this->type(['mode_calcul' => 'pourcentage_salaire_base', 'proratisable' => false]), ['montant' => null, 'taux' => 10]);

        $ligne = $this->lignesDe($this->calcul(), $e)[1];

        $this->assertSame([2000000.0, 10.0, 200000.0], [$ligne['base_calcul'], $ligne['taux'], $ligne['montant']]);
        $this->assertStringContainsString('salaire mensuel du contrat', $ligne['detail_calcul']);
    }

    public function test_pourcentage_proratisable_suit_chaque_contrat_du_mois(): void
    {
        $e = $this->salarie(2000000, ['date_fin' => '2026-11-15', 'statut_contrat' => 'termine']);
        Contrat::create([
            'organization_id' => $this->org->id, 'employe_id' => $e->id, 'type_contrat' => 'cdi',
            'date_debut' => '2026-11-16', 'salaire_base' => 3000000, 'statut_contrat' => 'actif',
        ]);
        $this->affectation($e, $this->type(['mode_calcul' => 'pourcentage_salaire_base']), ['montant' => null, 'taux' => 10]);

        $primes = array_values(array_filter($this->lignesDe($this->calcul(), $e), fn ($l) => $l['origine'] === 'affectation'));

        // Novembre : 15 jours sur chaque contrat (30 jours).
        $this->assertSame([[1000000.0, 100000.0], [1500000.0, 150000.0]], array_map(fn ($l) => [$l['base_calcul'], $l['montant']], $primes));
    }

    public function test_taux_saisi_chaque_mois_applique_au_salaire_du_contrat(): void
    {
        $e = $this->salarie(3000000);
        $affectation = $this->affectation($e, $this->type(['mode_calcul' => 'pourcentage_salaire_base', 'nature_montant' => 'variable']), ['montant' => null, 'taux' => null]);
        SaisieRemuneration::create([
            'organization_id' => $this->org->id, 'affectation_id' => $affectation->id,
            'annee' => 2026, 'mois' => 11, 'montant' => null, 'taux' => 5, 'statut' => 'validee',
        ]);

        $r = $this->calcul();
        $ligne = $this->lignesDe($r, $e)[1];

        $this->assertSame([], $r['anomalies']);
        $this->assertSame([3000000.0, 5.0, 150000.0], [$ligne['base_calcul'], $ligne['taux'], $ligne['montant']]);
    }

    public function test_pourcentage_non_proratisable_quand_le_contrat_finit_dans_le_mois(): void
    {
        // La période d'emploi s'arrête avec le contrat : le taux s'applique au salaire mensuel de ce
        // contrat, sans anomalie.
        $e = $this->salarie(2000000, ['date_fin' => '2026-11-15', 'statut_contrat' => 'termine']);
        $this->affectation($e, $this->type(['mode_calcul' => 'pourcentage_salaire_base', 'proratisable' => false]), ['montant' => null, 'taux' => 10]);

        $r = $this->calcul();
        $primes = array_values(array_filter($this->lignesDe($r, $e), fn ($l) => $l['origine'] === 'affectation'));

        $this->assertSame([], array_filter($r['anomalies'], fn ($a) => $a['code'] === 'base_absente'));
        $this->assertSame([[2000000.0, 200000.0]], array_map(fn ($l) => [$l['base_calcul'], $l['montant']], $primes));
    }

    public function test_avantage_en_nature_valorise_hors_net_a_payer(): void
    {
        $e = $this->salarie(1000000);
        $this->affectation($e, $this->type(['categorie' => 'avantage_nature']), ['montant' => 150000]);

        $r = $this->calcul();

        $this->assertSame('valorise', $this->lignesDe($r, $e)[1]['versement']);
        $this->assertSame(1000000.0, $r['total_verse']);
        $this->assertSame(150000.0, $r['total_valorise']);
    }

    public function test_element_saisi_chaque_mois(): void
    {
        $e = $this->salarie();
        $affectation = $this->affectation($e, $this->type(['nature_montant' => 'variable']), ['montant' => null]);

        $r = $this->calcul();
        $this->assertCount(1, $this->lignesDe($r, $e));
        $this->assertSame('montant_mois_absent', $r['anomalies'][0]['code']);
        $this->assertSame('avertissement', $r['anomalies'][0]['niveau']);

        $saisie = SaisieRemuneration::create([
            'organization_id' => $this->org->id, 'affectation_id' => $affectation->id,
            'annee' => 2026, 'mois' => 11, 'montant' => 80000, 'statut' => 'a_valider',
        ]);
        $this->assertSame('bloquante', $this->calcul()['anomalies'][0]['niveau']);

        $saisie->update(['statut' => 'validee']);
        $r = $this->calcul();
        $this->assertSame([], $r['anomalies']);
        $this->assertSame(80000.0, $this->lignesDe($r, $e)[1]['montant']);
        $this->assertSame($saisie->id, $this->lignesDe($r, $e)[1]['saisie_id']);
    }

    public function test_prime_ponctuelle_seulement_dans_son_mois(): void
    {
        $e = $this->salarie();
        $this->affectation($e, $this->type(['periodicite' => 'ponctuelle']), ['date_debut' => '2026-12-01', 'date_fin' => '2026-12-31', 'montant' => 400000]);

        $this->assertCount(1, $this->lignesDe($this->calcul(11), $e));
        $this->assertSame(400000.0, $this->lignesDe($this->calcul(12), $e)[1]['montant']);
    }

    public function test_un_salarie_sorti_est_proratise_puis_absent(): void
    {
        $e = $this->salarie(3000000, [], ['date_sortie' => '2026-11-10']);
        $this->affectation($e, $this->type(), ['montant' => 300000]);

        $novembre = $this->lignesDe($this->calcul(11), $e);
        $this->assertSame(1000000.0, $novembre[0]['montant']);
        $this->assertSame(100000.0, $novembre[1]['montant']);

        $decembre = $this->calcul(12);
        $this->assertSame([], $this->lignesDe($decembre, $e));
        $this->assertSame('hors_emploi', $decembre['anomalies'][0]['code']);
    }

    /** ADR 0052 : le contrat change, la prime continue, sans nouvelle attribution ni doublon. */
    public function test_une_prime_continue_sans_interruption_du_cdd_au_cdi(): void
    {
        $e = $this->salarie(3000000, ['type_contrat' => 'cdd', 'date_debut' => '2026-05-01', 'date_fin' => '2026-11-15', 'statut_contrat' => 'termine']);
        Contrat::create([
            'organization_id' => $this->org->id, 'employe_id' => $e->id, 'type_contrat' => 'cdi',
            'date_debut' => '2026-11-16', 'salaire_base' => 3000000, 'statut_contrat' => 'actif',
        ]);
        $this->affectation($e, $this->type(), ['date_debut' => '2026-05-01', 'montant' => 300000]);

        $calcul = $this->calcul(11);
        $lignes = collect($this->lignesDe($calcul, $e));
        $primes = $lignes->where('origine', 'affectation');

        $this->assertSame([], collect($calcul['anomalies'])->where('niveau', 'bloquante')->values()->all());
        $this->assertCount(2, $lignes->where('origine', 'contrat'));
        $this->assertCount(1, $primes);
        $this->assertSame(300000.0, $primes->first()['montant']);
    }

    /** ADR 0052 : la prime ne s'arrête plus avec le CDD ; sans suite au contrat, la paie reste bloquée. */
    public function test_une_prime_sans_contrat_apres_la_fin_du_cdd_bloque_le_mois(): void
    {
        $e = $this->salarie(3000000, ['type_contrat' => 'cdd', 'date_debut' => '2026-05-01', 'date_fin' => '2026-10-31', 'statut_contrat' => 'termine']);
        $this->affectation($e, $this->type(), ['date_debut' => '2026-05-01', 'montant' => 300000]);

        $anomalies = collect($this->calcul(11)['anomalies'])->where('employe_id', $e->id);

        $this->assertSame(['contrat_absent'], $anomalies->where('niveau', 'bloquante')->pluck('code')->values()->all());
    }

    public function test_un_type_desactive_ne_produit_plus_rien_apres_sa_date(): void
    {
        $e = $this->salarie();
        // Affectation restée ouverte par erreur : la date de désactivation du type fait foi.
        $this->affectation($e, $this->type(['statut' => 'inactif', 'desactive_au' => '2026-11-16']), ['montant' => 300000]);

        $prime = $this->lignesDe($this->calcul(11), $e)[1];
        $this->assertSame('2026-11-15', $prime['au']);
        $this->assertSame(150000.0, $prime['montant']);
        $this->assertCount(1, $this->lignesDe($this->calcul(12), $e));
    }

    public function test_anomalies_bloquantes(): void
    {
        $prime = $this->type();
        $sansContrat = Employe::factory()->create(['organization_id' => $this->org->id, 'site_id' => $this->site->id]);
        $this->affectation($sansContrat, $prime);
        $proposition = $this->salarie();
        $this->affectation($proposition, $prime, ['statut' => 'a_valider']);
        $finDemandee = $this->salarie();
        $this->affectation($finDemandee, $prime, ['date_fin_demandee' => '2026-11-20']);
        $sansSalaire = $this->salarie(0);

        $codes = collect($this->calcul()['anomalies'])->where('niveau', 'bloquante')->pluck('code')->sort()->values()->all();

        $this->assertSame(['affectation_a_valider', 'contrat_absent', 'fin_a_valider', 'salaire_absent'], $codes);
    }

    // ── Cycle : préparer, valider (figer), transmettre ────────────────────────

    public function test_preparer_valider_et_transmettre_avec_des_droits_separes(): void
    {
        $super = $this->superAdmin();
        $e = $this->salarie();
        $this->affectation($e, $this->type());

        $transmission = $this->brouillon();
        $this->assertSame(1, $transmission->version);
        $this->assertSame(2, $transmission->lignes()->count());
        $this->assertSame('3500000.00', $transmission->total_verse);

        // Préparer ne donne ni la validation ni la transmission, même par requête directe.
        $this->actingAs($this->user)->post(route('transmissions-paie.valider', $transmission))->assertForbidden();
        $this->actingAs($super)->post(route('transmissions-paie.transmettre', $transmission))->assertSessionHasErrors('transmission');

        // ADR 0047 : valider fige ET met la version à disposition de la Comptabilité, sans autre clic.
        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission))->assertSessionHasNoErrors();
        $transmission->refresh();
        $this->assertSame(StatutTransmissionPaie::TRANSMISE, $transmission->statut);
        $this->assertSame($super->id, $transmission->validee_par);
        $this->assertSame($super->id, $transmission->transmise_par);
        $this->assertTrue(app(TransmissionPaieService::class)->estIntegre($transmission));

        $this->actingAs($super)->from(route('transmissions-paie.index'))
            ->post(route('transmissions-paie.transmettre', $transmission))->assertSessionHasErrors('transmission');
        $this->assertSame($transmission->id, app(SourceDonneesPaie::class)->transmissionCourante($this->org->id, 2026, 11)?->id);
    }

    public function test_une_version_validee_ne_se_modifie_ni_ne_se_supprime(): void
    {
        $super = $this->superAdmin();
        $this->salarie();
        $transmission = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission));
        $transmission->refresh();

        $ligne = $transmission->lignes()->first();
        try {
            $ligne->update(['montant' => 1]);
            $this->fail('Une ligne figée a été modifiée.');
        } catch (LogicException) {
        }
        try {
            $transmission->update(['total_verse' => 1]);
            $this->fail('Une version figée a été modifiée.');
        } catch (LogicException) {
        }
        try {
            $transmission->delete();
            $this->fail('Une version figée a été supprimée.');
        } catch (LogicException) {
        }
        $this->actingAs($super)->from(route('transmissions-paie.index'))
            ->post(route('transmissions-paie.recalculer', $transmission))->assertSessionHasErrors('transmission');

        $this->assertSame('3000000.00', $ligne->fresh()->montant);
    }

    public function test_une_alteration_directe_en_base_empeche_la_transmission(): void
    {
        $super = $this->superAdmin();
        $this->salarie();
        $transmission = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission));

        DB::table('transmission_paie_lignes')->where('transmission_paie_id', $transmission->id)->update(['montant' => 1]);

        $this->assertFalse(app(TransmissionPaieService::class)->estIntegre($transmission->fresh()));
        // La Comptabilité refuse de lire un contenu altéré.
        try {
            app(SourceDonneesPaie::class)->lignes($transmission->fresh());
            $this->fail('Des lignes altérées ont été lues par la Comptabilité.');
        } catch (ValidationException) {
        }
    }

    public function test_la_validation_est_refusee_si_une_anomalie_bloque_ou_si_les_donnees_ont_change(): void
    {
        $super = $this->superAdmin();
        $e = $this->salarie();
        $proposition = $this->affectation($e, $this->type(), ['statut' => 'a_valider']);
        $transmission = $this->brouillon();
        $this->assertTrue($transmission->aDesAnomaliesBloquantes());

        $valider = fn () => $this->actingAs($super)->from(route('transmissions-paie.index'))->post(route('transmissions-paie.valider', $transmission));
        $valider()->assertSessionHasErrors('transmission');

        // L'anomalie est corrigée mais le brouillon n'a pas été recalculé : la validation le recalcule
        // d'abord et refuse, pour que la version validée soit celle consultée (ADR 0047).
        $proposition->update(['statut' => 'validee']);
        $valider()->assertSessionHasErrors('transmission');
        $this->assertStringContainsString('vient d\'être recalculé', session('errors')->first('transmission'));
        $this->assertFalse($transmission->fresh()->aDesAnomaliesBloquantes());

        $valider()->assertSessionHasNoErrors();
        $this->assertSame(StatutTransmissionPaie::TRANSMISE, $transmission->fresh()->statut);
    }

    // ── Versions et corrections ───────────────────────────────────────────────

    public function test_une_correction_ouvre_une_nouvelle_version_et_conserve_les_precedentes(): void
    {
        $super = $this->superAdmin();
        $e = $this->salarie(3000000);
        $v1 = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $v1));

        // Correction du salaire du contrat après validation.
        Contrat::where('employe_id', $e->id)->update(['salaire_base' => 3300000]);
        $changements = app(TransmissionPaieService::class)->changementsDepuis($v1->fresh());
        $this->assertCount(1, $changements);
        $this->assertSame(300000.0, $changements[0]['ecart']);

        $this->preparer()->assertSessionHasErrors('motif');
        $this->preparer(null, ['motif' => 'Salaire corrigé'])->assertSessionHasNoErrors();
        $v2 = TransmissionPaie::where('version', 2)->sole();
        $this->assertSame($v1->id, $v2->version_precedente_id);
        $this->assertSame('Salaire corrigé', $v2->motif);
        // Un seul brouillon à la fois.
        $this->preparer(null, ['motif' => 'Encore'])->assertSessionHasErrors('mois');

        // Tant que la v2 est en brouillon, la Comptabilité lit toujours la v1 ; dès sa validation, la v2.
        $this->assertSame($v1->id, app(SourceDonneesPaie::class)->transmissionCourante($this->org->id, 2026, 11)?->id);
        $this->actingAs($super)->post(route('transmissions-paie.valider', $v2));
        $this->assertSame(StatutTransmissionPaie::REMPLACEE, $v1->fresh()->statut);
        $this->assertSame($v2->id, app(SourceDonneesPaie::class)->transmissionCourante($this->org->id, 2026, 11)?->id);
        $this->assertSame('3000000.00', $v1->fresh()->lignes()->first()->montant);
        $this->assertSame('3300000.00', $v2->fresh()->lignes()->first()->montant);

        $this->actingAs($this->user)->get(route('transmissions-paie.show', $v2))
            ->assertInertia(fn (Assert $page) => $page
                ->component('TransmissionsPaie/Show')
                ->where('transmission.version_precedente', 1)
                ->has('ecarts_precedente', 1)
                ->where('ecarts_precedente.0.avant', 3000000)
                ->where('ecarts_precedente.0.apres', 3300000)
                ->has('versions', 2));
    }

    /**
     * ADR 0040, maintenu le 29/11/2026 (décision A6) : l'écran Contrats ne bloque pas un mois figé ;
     * la version validée ne change pas, l'écart est signalé et la correction passe par une
     * nouvelle version.
     */
    public function test_un_contrat_modifie_depuis_l_ecran_contrats_ne_change_pas_la_version_figee(): void
    {
        $super = $this->superAdmin();
        $e = $this->salarie(3000000);
        $v1 = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $v1))->assertSessionHasNoErrors();
        $contrat = Contrat::where('employe_id', $e->id)->sole();

        $this->actingAs($super)->from(route('contrats.edit', $contrat))->put(route('contrats.update', $contrat), [
            'employe_id' => $e->id, 'type_contrat' => 'cdi', 'date_debut' => '2025-01-01', 'salaire_base' => 3300000,
            'statut_contrat' => 'actif', 'periode_essai_duree' => 3, 'periode_essai_unite' => 'mois', 'heures_hebdomadaires' => 40,
        ])->assertSessionHasNoErrors();

        $this->assertSame('3300000.00', $contrat->fresh()->salaire_base);
        $this->assertSame('3000000.00', $v1->fresh()->lignes()->first()->montant);
        $changements = app(TransmissionPaieService::class)->changementsDepuis($v1->fresh());
        $this->assertCount(1, $changements);
        $this->assertSame(300000.0, $changements[0]['ecart']);
        $this->preparer(null, ['motif' => 'Salaire corrigé'])->assertSessionHasNoErrors();
        $this->assertSame('3300000.00', TransmissionPaie::where('version', 2)->sole()->lignes()->first()->montant);
    }

    public function test_un_brouillon_abandonne_garde_son_numero(): void
    {
        $this->salarie();
        $v1 = $this->brouillon();
        $this->actingAs($this->user)->post(route('transmissions-paie.abandonner', $v1))->assertSessionHasNoErrors();
        $this->assertSame(StatutTransmissionPaie::ABANDONNEE, $v1->fresh()->statut);

        $this->preparer()->assertSessionHasNoErrors();
        $this->assertSame(2, TransmissionPaie::where('statut', 'brouillon')->sole()->version);
    }

    public function test_plus_de_nouvelle_version_quand_la_comptabilite_a_valide_le_mois(): void
    {
        PaiePeriode::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => 11, 'statut' => 'valide_rh']);
        $this->salarie();

        $this->preparer()->assertSessionHasErrors('mois');
        $this->assertSame(0, TransmissionPaie::count());
    }

    public function test_une_version_transmise_n_est_reprise_qu_une_fois_par_la_comptabilite(): void
    {
        $super = $this->superAdmin();
        $this->salarie();
        $transmission = $this->brouillon();
        $source = app(SourceDonneesPaie::class);

        try {
            $source->prendreEnCharge($transmission, $super, 'periode-11');
            $this->fail('Un brouillon a été repris.');
        } catch (ValidationException) {
        }

        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission));

        $repris = $source->prendreEnCharge($transmission->fresh(), $super, 'periode-11');
        $this->assertNotNull($repris->prise_en_charge_le);
        $this->assertCount(1, $source->lignes($repris));

        $this->expectException(ValidationException::class);
        $source->prendreEnCharge($transmission->fresh(), $super, 'periode-11-bis');
    }

    public function test_apres_validation_le_mois_est_fige_pour_les_affectations(): void
    {
        $super = $this->superAdmin();
        $e = $this->salarie();
        $transmission = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission));

        Permission::firstOrCreate(['name' => 'rh-affectations-remuneration.create', 'guard_name' => 'web']);
        $this->actingAs($super)->from(route('transmissions-paie.index'))
            ->post(route('affectations-remuneration.store'), [
                'employe_id' => $e->id, 'type_remuneration_id' => $this->type()->id, 'date_debut' => '2026-11-15', 'montant' => 1000,
            ])->assertSessionHasErrors('date_debut');
    }

    // ── Droits et cloisonnement ───────────────────────────────────────────────

    public function test_la_consultation_ne_montre_que_les_agences_consultables(): void
    {
        $autreSite = Site::create(['organization_id' => $this->org->id, 'nom' => 'Kindia', 'type' => 'depot']);
        $chezMoi = $this->salarie(1000000);
        $this->salarie(2000000, [], [], $autreSite);
        $transmission = $this->brouillon();
        $lecteur = $this->managerAgence($this->site, ['rh-transmissions-paie.read']);

        $this->actingAs($lecteur)->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page
                ->has('salaries', 1)
                ->where('salaries.0.employe_id', $chezMoi->id)
                ->where('totaux_visibles.verse', 1000000)
                ->where('transmission.total_verse_organisation', null));

        $this->actingAs($lecteur)->get(route('transmissions-paie.index'))
            ->assertInertia(fn (Assert $page) => $page->where('transmissions.0.total_verse', null));
        $this->actingAs($this->user)->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page->has('salaries', 2)->where('transmission.total_verse_organisation', 3000000));
    }

    /**
     * ADR 0067 : « Primes et avantages » = tout ce qui est accordé au-delà du salaire de base, payé
     * (prime) ou non (avantage en nature). Affichage seulement : total versé, total valorisé stocké,
     * lignes et empreinte d'une version figée restent identiques.
     */
    public function test_primes_et_avantages_affiches_sans_modifier_la_version_figee(): void
    {
        $super = $this->superAdmin();
        $autreSite = Site::create(['organization_id' => $this->org->id, 'nom' => 'Kindia', 'type' => 'depot']);
        $moussa = $this->salarie(1000000);
        $this->affectation($moussa, $this->type(['libelle' => 'vacance']), ['montant' => 200000]);
        $this->affectation($moussa, $this->type(['libelle' => 'TRANSPORT']), ['montant' => 500000]);
        $loge = $this->salarie(1000000, [], [], $autreSite);
        $this->affectation($loge, $this->type(['categorie' => 'avantage_nature']), ['montant' => 150000]);
        $sansPrime = $this->salarie(800000);

        $transmission = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission))->assertSessionHasNoErrors();
        $transmission->refresh();
        $this->assertTrue($transmission->statut->estFigee());
        $avant = $transmission->getAttributes();
        $lignesAvant = $transmission->lignes()->orderBy('id')->get()->map->getAttributes()->all();

        // Total versé = salaires + primes payées ; l'avantage en nature n'y est pas.
        $this->assertSame('3500000.00', $transmission->total_verse);
        $this->assertSame('150000.00', $transmission->total_valorise);

        $this->actingAs($this->user)->get(route('transmissions-paie.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transmissions.0.total_verse', 3500000)
                ->where('transmissions.0.total_primes_avantages', 850000)
                ->missing('transmissions.0.total_valorise'));

        $parSalarie = fn (Employe $e) => fn ($salaries) => collect($salaries)->firstWhere('employe_id', $e->id);
        $this->actingAs($this->user)->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transmission.total_verse_organisation', 3500000)
                ->where('transmission.total_primes_avantages_organisation', 850000)
                ->where('totaux_visibles.verse', 3500000)
                ->where('totaux_visibles.primes_avantages', 850000)
                ->where('salaries', function ($salaries) use ($parSalarie, $moussa, $loge, $sansPrime) {
                    $m = $parSalarie($moussa)($salaries);
                    $l = $parSalarie($loge)($salaries);
                    $s = $parSalarie($sansPrime)($salaries);

                    return (float) $m['total_verse'] === 1700000.0 && (float) $m['total_primes_avantages'] === 700000.0
                        && (float) $l['total_verse'] === 1000000.0 && (float) $l['total_primes_avantages'] === 150000.0
                        && (float) $s['total_primes_avantages'] === 0.0;
                }));

        // Résultats filtrés : seulement les salariés retenus.
        $this->actingAs($this->user)->get(route('transmissions-paie.show', [$transmission, 'site_ids' => [$autreSite->id]]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('totaux_visibles.verse', 1000000)
                ->where('totaux_visibles.primes_avantages', 150000)
                ->where('transmission.total_primes_avantages_organisation', 850000));

        // Utilisateur limité à son agence : pas de total de l'organisation.
        $lecteur = $this->managerAgence($this->site, ['rh-transmissions-paie.read']);
        $this->actingAs($lecteur)->get(route('transmissions-paie.index'))
            ->assertInertia(fn (Assert $page) => $page->where('transmissions.0.total_primes_avantages', null));
        $this->actingAs($lecteur)->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transmission.total_primes_avantages_organisation', null)
                ->where('totaux_visibles.primes_avantages', 700000));

        // La version figée est strictement inchangée : montants, empreinte, lignes.
        $transmission->refresh();
        $this->assertSame($avant, $transmission->getAttributes());
        $this->assertSame($lignesAvant, $transmission->lignes()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertTrue(app(TransmissionPaieService::class)->estIntegre($transmission));
    }

    public function test_preparer_exige_d_agir_sur_toutes_les_agences(): void
    {
        $this->salarie();
        $limite = $this->managerAgence($this->site, self::RH);

        $this->preparer($limite)->assertForbidden();
        $this->assertSame(0, TransmissionPaie::count());
    }

    public function test_sans_permission_et_entre_organisations(): void
    {
        $this->salarie();
        $transmission = $this->brouillon();
        $sans = $this->managerAgence($this->site, []);
        $autreOrg = Organization::factory()->create();
        Site::create(['organization_id' => $autreOrg->id, 'nom' => 'Ailleurs', 'type' => 'depot']);
        $superAilleurs = $this->superAdmin($autreOrg);

        $this->actingAs($sans)->get(route('transmissions-paie.index'))->assertForbidden();
        $this->actingAs($sans)->get(route('transmissions-paie.show', $transmission))->assertForbidden();
        $this->actingAs($sans)->post(route('transmissions-paie.preparer'), [])->assertForbidden();

        $this->actingAs($superAilleurs)->get(route('transmissions-paie.show', $transmission))->assertForbidden();
        $this->actingAs($superAilleurs)->post(route('transmissions-paie.valider', $transmission))->assertForbidden();
        $this->actingAs($superAilleurs)->getJson(route('transmissions-paie.historique', $transmission))->assertForbidden();
        $this->assertSame(StatutTransmissionPaie::BROUILLON, $transmission->fresh()->statut);
    }

    public function test_l_historique_de_la_version_retrace_le_cycle(): void
    {
        $super = $this->superAdmin();
        $this->salarie();
        $transmission = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission));

        $this->actingAs($this->user)->getJson(route('transmissions-paie.historique', $transmission))
            ->assertOk()
            // ADR 0047 : préparation puis validation (qui met à disposition) ; plus d'étape « transmise » séparée.
            ->assertJsonCount(2)
            ->assertJsonFragment(['event_code' => 'validated'])
            ->assertJsonFragment(['module_label' => 'Transmission de paie']);
    }

    // ── Scénario du guide de test, de bout en bout par les écrans ─────────────

    public function test_scenario_du_guide_novembre_de_l_attribution_a_l_ecran_de_transmission(): void
    {
        foreach (['rh-affectations-remuneration.create', 'rh-affectations-remuneration.read'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
            $this->user->givePermissionTo($p);
        }
        $super = $this->superAdmin();
        $a = $this->salarie(3000000, [], ['nom' => 'ALPHA', 'prenom' => 'Ali']);
        $b = $this->salarie(3000000, ['date_debut' => '2026-11-16'], ['nom' => 'BRAVO', 'prenom' => 'Bah']);
        $prime = $this->type(['libelle' => 'Prime de transport', 'code' => 'TRANSPORT']);

        // Attribution par RH, validation par le super administrateur, changement de montant au 15/11.
        $this->actingAs($this->user)->post(route('affectations-remuneration.store'), [
            'employe_id' => $a->id, 'type_remuneration_id' => $prime->id, 'date_debut' => '2026-11-01', 'montant' => 500000,
        ])->assertSessionHasNoErrors();
        $initiale = AffectationRemuneration::sole();
        $this->actingAs($super)->patch(route('affectations-remuneration.valider', $initiale))->assertSessionHasNoErrors();
        $this->actingAs($super)->post(route('affectations-remuneration.changement-montant', $initiale), [
            'date_effet' => '2026-11-15', 'montant' => 600000, 'valider' => true,
        ])->assertSessionHasNoErrors();

        $this->preparer()->assertSessionHasNoErrors();
        $transmission = TransmissionPaie::sole();

        $this->actingAs($this->user)->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page
                ->has('salaries', 2)
                ->where('salaries.0.salarie', $a->fresh()->nom_complet)
                ->where('salaries.0.lignes.0.montant', 3000000)
                ->where('salaries.0.lignes.1.du', '01/11/2026')
                ->where('salaries.0.lignes.1.au', '14/11/2026')
                ->where('salaries.0.lignes.1.montant_reference', 500000)
                ->where('salaries.0.lignes.1.montant', 233333.33)
                ->where('salaries.0.lignes.2.du', '15/11/2026')
                ->where('salaries.0.lignes.2.montant_reference', 600000)
                ->where('salaries.0.lignes.2.montant', 320000)
                ->where('salaries.0.total_verse', 3553333.33)
                ->where('salaries.1.lignes.0.du', '16/11/2026')
                ->where('salaries.1.lignes.0.jours', 15)
                ->where('salaries.1.lignes.0.montant', 1500000)
                ->where('totaux_visibles.verse', 5053333.33)
                ->where('transmission.est_figee', false)
                ->has('anomalies', 0));
    }

    public function test_cdd_et_contrats_termines_ou_rompus_en_cours_de_mois(): void
    {
        $cdd = $this->salarie(3000000, ['type_contrat' => 'cdd', 'date_debut' => '2026-01-01', 'date_fin' => '2026-11-20']);
        $rompu = $this->salarie(3000000, ['statut_contrat' => 'rompu', 'date_fin' => '2026-11-10']);
        $termineAvant = $this->salarie(3000000, ['statut_contrat' => 'termine', 'date_fin' => '2026-10-31']);
        $termineSansDate = $this->salarie(3000000, ['statut_contrat' => 'termine', 'date_fin' => null]);

        $r = $this->calcul();

        $this->assertSame(2000000.0, $this->lignesDe($r, $cdd)[0]['montant']);
        $this->assertSame('Salaire de base (contrat CDD)', $this->lignesDe($r, $cdd)[0]['libelle']);
        $this->assertSame(1000000.0, $this->lignesDe($r, $rompu)[0]['montant']);
        $this->assertSame([], $this->lignesDe($r, $termineAvant));
        // Un contrat terminé sans date de fin ne peut pas être daté : jamais repris.
        $this->assertSame([], $this->lignesDe($r, $termineSansDate));
    }

    // ── Atomicité : une panne en cours d'opération ne laisse rien à moitié ────

    public function test_une_panne_pendant_la_preparation_ne_laisse_aucune_version(): void
    {
        $this->salarie();
        $this->simulerPanneDuJournal();

        try {
            app(TransmissionPaieService::class)->preparer($this->user, 2026, 11);
            $this->fail('La préparation aurait dû échouer.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, TransmissionPaie::count());
        $this->assertSame(0, DB::table('transmission_paie_lignes')->count());
    }

    public function test_une_panne_pendant_la_validation_ou_la_reprise_ne_change_rien(): void
    {
        $super = $this->superAdmin();
        $this->salarie();
        $transmission = $this->brouillon();
        $this->simulerPanneDuJournal();

        try {
            app(TransmissionPaieService::class)->valider($transmission, $super);
            $this->fail('La validation aurait dû échouer.');
        } catch (\RuntimeException) {
        }
        $this->assertSame(StatutTransmissionPaie::BROUILLON, $transmission->fresh()->statut);
        $this->assertNull($transmission->fresh()->validee_par);

        // Version transmise (journal rétabli), puis panne pendant la reprise par la Comptabilité.
        $this->app->forgetInstance(AuditLogService::class);
        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission));
        $this->simulerPanneDuJournal();
        try {
            app(SourceDonneesPaie::class)->prendreEnCharge($transmission->fresh(), $super, 'periode-11');
            $this->fail('La reprise aurait dû échouer.');
        } catch (\RuntimeException) {
        }
        $this->assertNull($transmission->fresh()->prise_en_charge_le);
    }

    // ── ADR 0047 : brouillon toujours à jour, validation = mise à disposition, annulation ──

    public function test_le_brouillon_se_recalcule_a_l_ouverture_pour_qui_prepare_la_paie(): void
    {
        $e = $this->salarie(3000000);
        $transmission = $this->brouillon();
        Contrat::where('employe_id', $e->id)->update(['salaire_base' => 3300000]);

        // Un lecteur sans droit de préparer voit seulement qu'il est à recalculer.
        $lecteur = $this->managerAgence($this->site, ['rh-transmissions-paie.read', 'sites.lecture_toutes_agences']);
        $this->actingAs($lecteur)->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page->where('transmission.a_jour', false));
        $this->assertSame('3000000.00', (string) $transmission->fresh()->total_verse);

        $this->actingAs($this->superAdmin())->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page->where('transmission.a_jour', true));
        $this->assertSame('3300000.00', (string) $transmission->fresh()->total_verse);
        $this->assertSame(StatutTransmissionPaie::BROUILLON, $transmission->fresh()->statut);
    }

    public function test_la_comptabilite_voit_le_brouillon_en_lecture_seule_sans_pouvoir_le_reprendre(): void
    {
        $this->salarie(3000000);
        $transmission = $this->brouillon();
        $source = app(SourceDonneesPaie::class);

        $brouillon = $source->brouillonEnCours($this->org->id, 2026, 11);
        $this->assertSame(1, $brouillon['version']);
        $this->assertSame(3000000.0, $brouillon['total_verse']);
        $this->assertTrue($brouillon['a_jour']);
        $this->assertNull($source->transmissionCourante($this->org->id, 2026, 11));
        try {
            $source->lignes($transmission);
            $this->fail('La Comptabilité a lu les lignes d\'un brouillon.');
        } catch (ValidationException) {
        }
    }

    public function test_annuler_la_validation_conserve_la_version_et_ouvre_un_brouillon(): void
    {
        $super = $this->superAdmin();
        $this->salarie(3000000);
        $v1 = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $v1))->assertSessionHasNoErrors();
        $this->assertNotNull(app(CalendrierPaieService::class)->premierJourModifiable($this->org->id));

        $this->actingAs($super)->from(route('transmissions-paie.show', $v1))
            ->post(route('transmissions-paie.annuler-validation', $v1), ['motif' => '  '])->assertSessionHasErrors('motif');
        $this->actingAs($super)->post(route('transmissions-paie.annuler-validation', $v1), ['motif' => 'Prime de transport oubliée'])
            ->assertSessionHasNoErrors();

        $v1->refresh();
        $this->assertSame(StatutTransmissionPaie::VALIDATION_ANNULEE, $v1->statut);
        $this->assertSame(1, $v1->lignes()->count());
        $this->assertTrue(app(TransmissionPaieService::class)->estIntegre($v1));
        $v2 = TransmissionPaie::where('version', 2)->sole();
        $this->assertSame(StatutTransmissionPaie::BROUILLON, $v2->statut);
        $this->assertSame('Validation de la version 1 annulée : Prime de transport oubliée', $v2->motif);
        // Le mois redevient modifiable côté RH ; la Comptabilité n'a plus de version.
        $this->assertNull(app(CalendrierPaieService::class)->premierJourModifiable($this->org->id));
        $this->assertNull(app(SourceDonneesPaie::class)->transmissionCourante($this->org->id, 2026, 11));
        $this->assertTrue(AuditLog::where('auditable_id', $v1->id)->where('event_code', 'cancelled')->exists());

        // La version annulée reste intacte.
        try {
            $v1->lignes()->first()->update(['montant' => 1]);
            $this->fail('Une ligne d\'une version annulée a été modifiée.');
        } catch (LogicException) {
        }
    }

    public function test_annuler_la_validation_d_une_correction_rend_la_version_precedente(): void
    {
        $super = $this->superAdmin();
        $e = $this->salarie(3000000);
        $v1 = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $v1));
        Contrat::where('employe_id', $e->id)->update(['salaire_base' => 3300000]);
        $this->preparer(null, ['motif' => 'Salaire corrigé'])->assertSessionHasNoErrors();
        $v2 = TransmissionPaie::where('version', 2)->sole();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $v2))->assertSessionHasNoErrors();
        $this->assertSame(StatutTransmissionPaie::REMPLACEE, $v1->fresh()->statut);

        $this->actingAs($super)->post(route('transmissions-paie.annuler-validation', $v2), ['motif' => 'Mauvais salaire'])
            ->assertSessionHasNoErrors();

        $this->assertSame(StatutTransmissionPaie::VALIDATION_ANNULEE, $v2->fresh()->statut);
        $this->assertSame(StatutTransmissionPaie::TRANSMISE, $v1->fresh()->statut);
        $this->assertSame($v1->id, app(SourceDonneesPaie::class)->transmissionCourante($this->org->id, 2026, 11)?->id);
        $this->assertSame(StatutTransmissionPaie::BROUILLON, TransmissionPaie::where('version', 3)->sole()->statut);
    }

    public function test_l_annulation_est_refusee_apres_reprise_ou_validation_comptable_et_sans_droit(): void
    {
        $super = $this->superAdmin();
        $this->salarie();
        $transmission = $this->brouillon();
        $this->actingAs($super)->post(route('transmissions-paie.valider', $transmission));
        $annuler = fn (User $u) => $this->actingAs($u)->from(route('transmissions-paie.show', $transmission))
            ->post(route('transmissions-paie.annuler-validation', $transmission), ['motif' => 'Erreur']);

        $annuler($this->user)->assertForbidden();
        $this->actingAs($this->user)->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page->where('transmission.peut_annuler_validation', false));
        $this->actingAs($super)->get(route('transmissions-paie.show', $transmission))
            ->assertInertia(fn (Assert $page) => $page->where('transmission.peut_annuler_validation', true));

        // Reprise par la Comptabilité : la correction passe par une nouvelle version.
        DB::table('transmissions_paie')->where('id', $transmission->id)->update(['prise_en_charge_reference' => 'paie_periode:test']);
        $annuler($super)->assertSessionHasErrors('transmission');
        DB::table('transmissions_paie')->where('id', $transmission->id)->update(['prise_en_charge_reference' => null]);

        // Paie du mois validée par la Comptabilité.
        PaiePeriode::create(['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => 11, 'statut' => 'valide_rh']);
        $annuler($super)->assertSessionHasErrors('transmission');

        $this->assertSame(StatutTransmissionPaie::TRANSMISE, $transmission->fresh()->statut);
        $this->assertSame(1, TransmissionPaie::count());
    }

    public function test_l_annulation_respecte_l_organisation(): void
    {
        $this->salarie();
        $transmission = $this->brouillon();
        $this->actingAs($this->superAdmin())->post(route('transmissions-paie.valider', $transmission));

        $autreOrg = Organization::factory()->create();
        $this->actingAs($this->superAdmin($autreOrg))
            ->post(route('transmissions-paie.annuler-validation', $transmission), ['motif' => 'Erreur'])
            ->assertForbidden();
        $this->assertSame(StatutTransmissionPaie::TRANSMISE, $transmission->fresh()->statut);
    }
}
