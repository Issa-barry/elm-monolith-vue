<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\RythmePaie;
use App\Enums\StatutDepense;
use App\Enums\StatutPeriodePaie;
use App\Enums\TypeVariablePaie;
use App\Models\AuditLog;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Employe;
use App\Models\PaiePeriode;
use App\Models\PaieRythme;
use App\Models\PaieVariable;
use App\Models\Site;
use App\Models\TransmissionPaie;
use App\Services\Comptabilite\ReprisePaieService;
use App\Services\Comptabilite\RetenueManuelleService;
use App\Services\PaieCalculService;
use App\Services\Rh\Paie\TransmissionPaieService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\UtiliseUneBaseDeConcurrenceTemporaire;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\Feature\Concerns\HasPaieSalaries;
use Tests\TestCase;

/**
 * Preuve de concurrence RÉELLE des retenues de paie (ADR 0075, PAIE-008 et PAIE-009 ; même méthode
 * que PaiementSalaireConcurrenceTest) : opérations simultanées, chacune dans son propre processus PHP
 * et sur sa propre connexion MySQL. SQLite ignore lockForUpdate().
 *
 * Base dédiée `elm_monolithe_concurrency_test` (connexion mysql_testing), jamais la base de dev.
 * Se SKIP si elle n'est pas disponible ou pas migrée (php artisan migrate --database=mysql_testing).
 */
class RetenuesPaieConcurrenceTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasPaieSalaries;
    use UtiliseUneBaseDeConcurrenceTemporaire;

    private const CONNECTION = 'mysql_testing';

    private const DELAI_MS = 1500;

    /** Le second départ a lieu pendant l'écriture du premier. */
    private const RETARD_MS = 500;

    private const ATTENTE_S = 180;

    private ?string $dossier = null;

    private ?string $defaut = null;

    private Employe $salarie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->utiliserUneBaseDeConcurrenceTemporaire();

        if (! $this->baseDisponible()) {
            $this->markTestSkipped('Base mysql_testing indisponible ou non migrée (php artisan migrate --database=mysql_testing).');
        }

        $this->defaut = config('database.default');
        config([
            'database.default' => self::CONNECTION,
            'paie.quinzaines_disponibles' => true,
            'paie.report_retenues_actif' => true,
        ]);
        Carbon::setTestNow('2027-02-05 09:00:00');

        $this->initOrgAndUser(['rh-paie.update', 'rh-paie.validate']);
        PaieRythme::create(['organization_id' => $this->org->id, 'rythme' => RythmePaie::QUINZAINE->value, 'applicable_du' => '2026-12-01']);
        $this->salarie = $this->creerSalarie(Site::where('organization_id', $this->org->id)->firstOrFail(), 3_000_000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if (isset($this->org)) {
            $this->supprimerOrganisation($this->org->id);
        }
        if ($this->dossier && is_dir($this->dossier)) {
            array_map('unlink', glob($this->dossier.'/*') ?: []);
            @rmdir($this->dossier);
        }
        if ($this->defaut !== null) {
            config(['database.default' => $this->defaut]);
        }
        DB::purge(self::CONNECTION);

        parent::tearDown();
    }

    private function baseDisponible(): bool
    {
        try {
            return Schema::connection(self::CONNECTION)->hasColumn('paie_variables', 'reportee_de_id');
        } catch (\Throwable) {
            return false;
        }
    }

    private function supprimerOrganisation(string $organizationId): void
    {
        $connexion = DB::connection(self::CONNECTION);
        $tables = $connexion->select(
            'SELECT TABLE_NAME AS nom FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND COLUMN_NAME = ?',
            [$connexion->getDatabaseName(), 'organization_id'],
        );

        $connexion->statement('SET FOREIGN_KEY_CHECKS=0');
        $periodes = $connexion->table('paie_periodes')->where('organization_id', $organizationId)->pluck('id');
        $lignes = $connexion->table('paie_lignes')->whereIn('paie_periode_id', $periodes)->pluck('id');
        $connexion->table('paie_variables')->whereIn('paie_ligne_id', $lignes)->delete();
        $connexion->table('paie_lignes')->whereIn('id', $lignes)->delete();
        foreach ($tables as $table) {
            $connexion->table($table->nom)->where('organization_id', $organizationId)->delete();
        }
        $connexion->table('organizations')->where('id', $organizationId)->delete();
        $connexion->statement('SET FOREIGN_KEY_CHECKS=1');
    }

    // ── Données ───────────────────────────────────────────────────────────────

    private function transmettre(int $quinzaine, ?string $motif = null): TransmissionPaie
    {
        $acteur = $this->acteurPaie($this->org);
        $rh = app(TransmissionPaieService::class);

        return $rh->valider($rh->preparer($acteur, 2026, 12, $motif, $quinzaine), $acteur);
    }

    private function periode(int $quinzaine): PaiePeriode
    {
        return app(PaieCalculService::class)->getOrCreerPeriode($this->org->id, 12, 2026, $quinzaine);
    }

    private function reprise(int $quinzaine): PaiePeriode
    {
        return app(ReprisePaieService::class)
            ->reprendre($this->periode($quinzaine), $this->transmettre($quinzaine)->id, $this->acteurPaie($this->org))
            ->fresh();
    }

    private function depense(float $montant, StatutDepense $statut): Depense
    {
        $type = DepenseType::factory()->employe()->create([
            'organization_id' => $this->org->id, 'libelle' => 'Avance', 'type_paie' => TypeVariablePaie::AVANCE->value,
        ]);

        return Depense::factory()->create([
            'organization_id' => $this->org->id, 'user_id' => $this->user->id, 'depense_type_id' => $type->id,
            'beneficiaire_type' => 'employe', 'beneficiaire_id' => $this->salarie->id, 'montant' => $montant,
            'date_depense' => '2026-12-05', 'statut' => $statut->value,
        ]);
    }

    /** @return array<string, mixed> */
    private function ajout(PaiePeriode $periode, float $montant): array
    {
        return [
            'action' => 'ajouter',
            'ligne_id' => $this->ligneDe($periode, $this->salarie)->id,
            'retenue' => ['type' => 'retenue', 'libelle' => 'Matériel', 'montant' => $montant],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $ordres  le premier part en tête, les autres pendant son écriture
     * @return list<array{refus: ?string, exception: ?string, debut: float, fin: float}>
     */
    private function enMemeTemps(array $ordres): array
    {
        $this->dossier = sys_get_temp_dir().'/elm_concurrence_retenues_'.bin2hex(random_bytes(6));
        mkdir($this->dossier);
        $acteur = $this->acteurPaie($this->org);

        $processus = [];
        foreach ($ordres as $i => $ordre) {
            file_put_contents("{$this->dossier}/p{$i}_ordre.json", json_encode([
                ...$ordre, 'user_id' => $acteur->id, 'delai_ms' => self::DELAI_MS, 'retard_ms' => $i * self::RETARD_MS,
            ]));
            $processus[$i] = proc_open(
                [PHP_BINARY, base_path('tests/Support/concurrence_retenues_paie.php'), $this->dossier, "p{$i}"],
                [1 => ['file', "{$this->dossier}/p{$i}_sortie", 'w'], 2 => ['file', "{$this->dossier}/p{$i}_erreurs", 'w']],
                $tubes,
                base_path(),
            );
            $this->assertIsResource($processus[$i], 'Impossible de lancer le sous-processus de concurrence.');
        }

        try {
            foreach (array_keys($ordres) as $i) {
                $this->attendre($i, 'pret', "Démarrage trop lent du processus {$i} : machine chargée, relancer.");
            }
            file_put_contents($this->dossier.'/go', '1');

            $resultats = [];
            foreach (array_keys($ordres) as $i) {
                $this->attendre($i, 'fini', "L'opération {$i} n'a pas répondu : blocage réel à analyser.");
                $resultats[$i] = json_decode((string) file_get_contents("{$this->dossier}/p{$i}_fini"), true);
                $this->assertNull($resultats[$i]['exception'], "Processus {$i} : ".$resultats[$i]['exception']);
            }
        } finally {
            array_map('proc_close', $processus);
        }

        $this->assertLessThan(min(array_column($resultats, 'fin')), max(array_column($resultats, 'debut')), 'Les opérations ne se sont pas chevauchées.');

        return $resultats;
    }

    private function attendre(int $processus, string $etape, string $messageEchec): void
    {
        $limite = microtime(true) + self::ATTENTE_S;
        while (! file_exists("{$this->dossier}/p{$processus}_{$etape}") && microtime(true) < $limite) {
            // Un processus qui échoue avant le départ écrit directement son résultat.
            if ($etape === 'pret' && file_exists("{$this->dossier}/p{$processus}_fini")) {
                $this->fail((string) file_get_contents("{$this->dossier}/p{$processus}_fini"));
            }
            usleep(20000);
        }

        $this->assertFileExists("{$this->dossier}/p{$processus}_{$etape}", $messageEchec.' '
            .@file_get_contents("{$this->dossier}/p{$processus}_erreurs").@file_get_contents("{$this->dossier}/p{$processus}_sortie"));
    }

    // ── Preuves ───────────────────────────────────────────────────────────────

    public function test_la_validation_attend_une_retenue_en_cours_et_fige_son_solde(): void
    {
        $p1 = $this->reprise(1);

        $resultats = $this->enMemeTemps([
            $this->ajout($p1, 2_000_000),
            ['action' => 'valider', 'periode_id' => $p1->id],
        ]);

        // Sans verrou, la période serait validée avant l'écriture : retenue non figée, solde perdu.
        $this->assertSame([null, null], array_column($resultats, 'refus'));
        $this->assertSame(StatutPeriodePaie::VALIDE_RH, $p1->fresh()->statut);
        $retenue = PaieVariable::where('paie_ligne_id', $this->ligneDe($p1, $this->salarie)->id)->sole();
        $this->assertSame([1_500_000.0, 500_000.0], [(float) $retenue->montant_retenu, (float) $retenue->reste_reportable]);
        $this->assertSame(0.0, (float) $this->ligneDe($p1, $this->salarie)->net);
    }

    public function test_une_retenue_saisie_pendant_une_reprise_est_refusee_jamais_perdue(): void
    {
        $this->depense(100_000, StatutDepense::VALIDE);
        $p1 = $this->reprise(1);
        $version = $this->transmettre(1, 'Correction');

        // La reprise écrit (lentement) la retenue issue de la dépense quand la saisie arrive.
        $resultats = $this->enMemeTemps([
            ['action' => 'reprendre', 'periode_id' => $p1->id, 'transmission_id' => $version->id],
            $this->ajout($p1, 200_000),
        ]);

        $this->assertSame([null, RetenueManuelleService::LIGNE_REMPLACEE], array_column($resultats, 'refus'));
        $this->assertSame(1_400_000.0, (float) $this->ligneDe($p1, $this->salarie)->net);
    }

    public function test_une_retenue_enregistree_pendant_que_la_reprise_attend_est_conservee(): void
    {
        $p1 = $this->reprise(1);
        $version = $this->transmettre(1, 'Correction');

        $resultats = $this->enMemeTemps([
            $this->ajout($p1, 200_000),
            ['action' => 'reprendre', 'periode_id' => $p1->id, 'transmission_id' => $version->id],
        ]);

        $this->assertSame([null, null], array_column($resultats, 'refus'));
        $ligne = $this->ligneDe($p1, $this->salarie);
        $this->assertSame(1, $ligne->variables()->where('libelle', 'Matériel')->count());
        $this->assertSame(1_300_000.0, (float) $ligne->net);
    }

    public function test_une_depense_et_une_validation_simultanees_ne_perdent_ni_ne_doublent_rien(): void
    {
        $avance = $this->depense(2_000_000, StatutDepense::SOUMIS);
        $p1 = $this->reprise(1);
        $p2 = $this->reprise(2);

        $resultats = $this->enMemeTemps([
            ['action' => 'valider_depense', 'depense_id' => $avance->id],
            ['action' => 'valider', 'periode_id' => $p1->id],
        ]);

        $this->assertSame([null, null], array_column($resultats, 'refus'));
        $this->assertSame(1, PaieVariable::where('depense_id', $avance->id)->count());
        $this->assertSame(
            [0.0, 1_000_000.0],
            [(float) $this->ligneDe($p1, $this->salarie)->net, (float) $this->ligneDe($p2, $this->salarie)->net],
        );
    }

    public function test_deux_validations_de_la_meme_quinzaine_ne_recuperent_qu_une_fois(): void
    {
        $avance = $this->depense(2_000_000, StatutDepense::VALIDE);
        $p1 = $this->reprise(1);
        $p2 = $this->reprise(2);

        $resultats = $this->enMemeTemps([
            ['action' => 'valider', 'periode_id' => $p1->id],
            ['action' => 'valider', 'periode_id' => $p1->id],
        ]);

        $this->assertNull($resultats[0]['refus']);
        $this->assertStringContainsString('ne peut pas être validée', (string) $resultats[1]['refus']);
        $source = PaieVariable::where('depense_id', $avance->id)->sole();
        $this->assertSame([1_500_000.0, 500_000.0], [(float) $source->montant_retenu, (float) $source->reste_reportable]);
        $this->assertSame(500_000.0, (float) PaieVariable::where('reportee_de_id', $source->id)->sole()->montant);
        $this->assertSame(1_000_000.0, (float) $this->ligneDe($p2, $this->salarie)->net);
        $this->assertSame(1, AuditLog::where('auditable_id', $p1->id)->where('event_code', 'validated')->count());
    }

    public function test_validations_simultanees_la_premiere_quinzaine_d_abord(): void
    {
        // La 2e attend, puis valide avec le report : tout est récupéré, une seule fois.
        $this->validerLesDeuxQuinzaines([1, 2], reports: 1, retenu: 2_000_000.0, enAttente: 0.0);
    }

    public function test_validations_simultanees_la_deuxieme_quinzaine_d_abord(): void
    {
        // La 2e est déjà validée, donc jamais modifiée : le solde attend la période suivante.
        $this->validerLesDeuxQuinzaines([2, 1], reports: 0, retenu: 1_500_000.0, enAttente: 500_000.0);
    }

    /** @param  array{int, int}  $ordre  quinzaines, dans l'ordre de départ */
    private function validerLesDeuxQuinzaines(array $ordre, int $reports, float $retenu, float $enAttente): void
    {
        $avance = $this->depense(2_000_000, StatutDepense::VALIDE);
        $periodes = [1 => $this->reprise(1), 2 => $this->reprise(2)];

        $resultats = $this->enMemeTemps(array_map(
            fn (int $quinzaine) => ['action' => 'valider', 'periode_id' => $periodes[$quinzaine]->id],
            $ordre,
        ));

        $this->assertSame([null, null], array_column($resultats, 'refus'));
        $source = PaieVariable::where('depense_id', $avance->id)->sole();
        $suite = PaieVariable::where('reportee_de_id', $source->id)->get();
        $this->assertCount($reports, $suite);
        $this->assertSame($retenu, (float) $source->montant_retenu + (float) $suite->sum('montant_retenu'));
        $this->assertSame($enAttente, $suite->isEmpty() ? (float) $source->reste_reportable : (float) $suite->sum('reste_reportable'));
        $this->assertSame(3_000_000.0 - $retenu, array_sum(array_map(
            fn (PaiePeriode $p) => (float) $this->ligneDe($p, $this->salarie)->net,
            $periodes,
        )), 'Le net ne baisse que du montant récupéré.');
    }

    public function test_valider_la_premiere_quinzaine_et_reprendre_la_deuxieme_ne_cree_qu_un_report(): void
    {
        $avance = $this->depense(2_000_000, StatutDepense::VALIDE);
        $p1 = $this->reprise(1);
        $p2 = $this->periode(2);
        $version = $this->transmettre(2);

        $resultats = $this->enMemeTemps([
            ['action' => 'valider', 'periode_id' => $p1->id],
            ['action' => 'reprendre', 'periode_id' => $p2->id, 'transmission_id' => $version->id],
        ]);

        $this->assertSame([null, null], array_column($resultats, 'refus'));
        $source = PaieVariable::where('depense_id', $avance->id)->sole();
        $this->assertSame(1, PaieVariable::where('reportee_de_id', $source->id)->count());
        $this->assertSame(1_000_000.0, (float) $this->ligneDe($p2, $this->salarie)->net);
    }
}
