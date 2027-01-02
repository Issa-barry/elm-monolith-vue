<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\StatutLignePaie;
use App\Enums\StatutPeriodePaie;
use App\Features\ModuleFeature;
use App\Models\CompteTresorerie;
use App\Models\Employe;
use App\Models\PaieLigne;
use App\Models\PaiePaiement;
use App\Models\PaiePeriode;
use App\Models\PieceComptable;
use App\Models\Site;
use App\Models\User;
use App\Services\Tresorerie\TresorerieDisponibiliteService;
use App\Support\Paiements\OperationPaiement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Tests\Concerns\UtiliseUneBaseDeConcurrenceTemporaire;
use Tests\Feature\Concerns\AmorceNumerotationComptable;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasCaissesDediees;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\Feature\Concerns\HasPaieSalaries;
use Tests\TestCase;

/**
 * Preuve de concurrence RÉELLE des paiements de salaire (ADR 0073, lot 2 ; même méthode que
 * PaiementFicheConcurrenceTest, ADR 0069) : requêtes simultanées, chacune dans son propre processus
 * PHP et sur sa propre connexion MySQL. SQLite ignore lockForUpdate() : seule une vraie base montre
 * que les verrous départagent les envois (double clic, nouvelle tentative, deux comptables).
 *
 * Base dédiée `elm_monolithe_concurrency_test` (connexion mysql_testing), jamais la base de dev.
 * Se SKIP si elle n'est pas disponible ou pas migrée (php artisan migrate --database=mysql_testing).
 */
class PaiementSalaireConcurrenceTest extends TestCase
{
    use AmorceNumerotationComptable, HasAdminSetup, HasCaissesDediees, HasOrgAndUser, HasPaieSalaries;
    use UtiliseUneBaseDeConcurrenceTemporaire;

    private const CONNECTION = 'mysql_testing';

    private const DELAI_MS = 1500;

    private const ATTENTE_DEMARRAGE_S = 180;

    private const ATTENTE_REPONSE_S = 90;

    private ?string $dossier = null;

    private ?string $defaut = null;

    private Site $agence;

    private CompteTresorerie $orange;

    protected function setUp(): void
    {
        parent::setUp();
        $this->utiliserUneBaseDeConcurrenceTemporaire();

        if (! $this->baseDisponible()) {
            $this->markTestSkipped(
                'Connexion mysql_testing indisponible ou base non migrée — vérifier qu\'un serveur MySQL local '.
                'tourne et que elm_monolithe_concurrency_test est migrée (php artisan migrate --database=mysql_testing).'
            );
        }

        $this->defaut = config('database.default');
        config(['database.default' => self::CONNECTION]);

        $this->initOrgAndUser(['comptabilite.read', 'comptabilite.payer']);
        Feature::for($this->org)->activate(ModuleFeature::COMPTABILITE);
        $this->agence = $this->user->sites()->wherePivot('is_default', true)->firstOrFail();
        $this->orange = $this->creerSupportAgence($this->agence->id, 'mobile_money', '561100', 'orange_money');
        $this->amorcerNumerotation($this->org->id);
        Feature::for($this->org)->loadAll();
    }

    protected function tearDown(): void
    {
        if (isset($this->org)) {
            $this->supprimerOrganisation($this->org->id);
        }

        if ($this->dossier && is_dir($this->dossier)) {
            foreach (glob($this->dossier.'/*') ?: [] as $fichier) {
                @unlink($fichier);
            }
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
            return Schema::connection(self::CONNECTION)->hasTable('paie_paiements_annules');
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
        $connexion->table('paie_paiements')->whereIn('paie_ligne_id', $lignes)->delete();
        $connexion->table('paie_lignes')->whereIn('id', $lignes)->delete();
        foreach ($tables as $table) {
            $connexion->table($table->nom)->where('organization_id', $organizationId)->delete();
        }
        $connexion->table('organizations')->where('id', $organizationId)->delete();
        $connexion->statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** Ligne de paie validée d'une quinzaine (données posées directement : seul le paiement est éprouvé). */
    private function ligne(Employe $employe, int $quinzaine, float $net): PaieLigne
    {
        $periode = PaiePeriode::firstOrCreate(
            ['organization_id' => $this->org->id, 'annee' => 2026, 'mois' => 12, 'quinzaine' => $quinzaine],
            ['statut' => StatutPeriodePaie::VALIDE_RH],
        );

        return PaieLigne::create([
            'paie_periode_id' => $periode->id,
            'employe_id' => $employe->id,
            'salaire_base' => $net,
            'brut' => $net,
            'net' => $net,
            'reste_a_payer' => $net,
            'statut' => StatutLignePaie::CALCULE,
        ]);
    }

    private function autrePayeur(): User
    {
        return $this->creerUtilisateurNonAdmin($this->agence, ['comptabilite.read', 'comptabilite.payer'], 'Fatou', 'Payeuse');
    }

    private function surLigne(User $payeur, PaieLigne $ligne, string $cle, float $montant): array
    {
        return [
            'user_id' => $payeur->id,
            'uri' => route('comptabilite.salaires.payer', $ligne, false),
            'entetes' => [OperationPaiement::ENTETE => $cle],
            'corps' => [
                'montant' => $montant,
                'mode_paiement' => 'mobile_money',
                'compte_tresorerie_id' => $this->orange->id,
                'reference_paiement' => 'OM-CONC',
                'date_paiement' => now()->toDateString(),
            ],
        ];
    }

    private function global(User $payeur, Employe $employe, string $cle, float $montant): array
    {
        return [
            'user_id' => $payeur->id,
            'uri' => route('comptabilite.salaires.employe.paiements', $employe->id, false),
            'entetes' => [OperationPaiement::ENTETE => $cle],
            'corps' => [
                'montant' => $montant,
                'mode_paiement' => 'mobile_money',
                'compte_tresorerie_id' => $this->orange->id,
                'reference_paiement' => 'OM-GLOBAL',
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $ordres
     * @return list<array<string, mixed>>
     */
    private function enMemeTemps(array $ordres): array
    {
        $this->dossier = sys_get_temp_dir().'/elm_concurrence_salaire_'.bin2hex(random_bytes(6));
        mkdir($this->dossier);

        $processus = [];
        foreach ($ordres as $i => $ordre) {
            file_put_contents("{$this->dossier}/p{$i}_ordre.json", json_encode([...$ordre, 'delai_ms' => self::DELAI_MS]));
            $commande = sprintf(
                '%s %s %s %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg(base_path('tests/Support/concurrence_paiement_salaire.php')),
                escapeshellarg($this->dossier),
                escapeshellarg("p{$i}"),
            );
            $processus[$i] = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path());
            $this->assertIsResource($processus[$i], 'Impossible de lancer le sous-processus de concurrence.');
        }

        try {
            foreach (array_keys($ordres) as $i) {
                $this->attendre("{$this->dossier}/p{$i}_pret", self::ATTENTE_DEMARRAGE_S,
                    "DÉMARRAGE (pas une erreur fonctionnelle) : le processus {$i} n'a pas fini d'amorcer le framework. Machine trop chargée : relancer.");
            }

            file_put_contents($this->dossier.'/go', '1');

            $resultats = [];
            foreach (array_keys($ordres) as $i) {
                $this->attendre("{$this->dossier}/p{$i}_fini", self::ATTENTE_REPONSE_S,
                    "FONCTIONNEL : la requête {$i} n'a pas répondu après le départ commun : blocage réel à analyser.");
                $resultats[$i] = json_decode((string) file_get_contents("{$this->dossier}/p{$i}_fini"), true);
                $this->assertNull($resultats[$i]['exception'] ?? null, "Processus {$i} : ".json_encode($resultats[$i], JSON_UNESCAPED_UNICODE));
            }
        } finally {
            foreach ($processus as $p) {
                proc_close($p);
            }
        }

        $this->assertLessThan(min(array_column($resultats, 'fin')), max(array_column($resultats, 'debut')), 'Les requêtes ne se sont pas chevauchées.');

        return $resultats;
    }

    private function attendre(string $fichier, int $secondes, string $messageEchec): void
    {
        $limite = microtime(true) + $secondes;
        while (! file_exists($fichier) && microtime(true) < $limite) {
            usleep(20000);
        }

        $this->assertFileExists($fichier, $messageEchec);
    }

    private function solde(): float
    {
        return app(TresorerieDisponibiliteService::class)->soldePourSupport($this->orange->fresh(), now());
    }

    /** Une écriture comptable par paiement, et jamais plus que le net. */
    private function assertTraceUnique(PaieLigne $ligne): void
    {
        $paiements = PaiePaiement::where('paie_ligne_id', $ligne->id)->pluck('id');
        $this->assertSame($paiements->count(), PieceComptable::whereIn('source_id', $paiements)->count(), 'Une écriture comptable par paiement.');
        $this->assertLessThanOrEqual((float) $ligne->net, (float) PaiePaiement::where('paie_ligne_id', $ligne->id)->sum('montant'), 'Jamais plus que le net.');
    }

    public function test_meme_cle_deux_envois_simultanes_d_un_paiement_partiel(): void
    {
        $this->alimenterCaisse($this->orange, 5_000_000);
        $ligne = $this->ligne($this->creerSalarie($this->agence), 1, 1_500_000);
        $cle = (string) Str::uuid();

        $resultats = $this->enMemeTemps([
            $this->surLigne($this->user, $ligne, $cle, 500_000),
            $this->surLigne($this->user, $ligne, $cle, 500_000),
        ]);

        // L'un enregistre, l'autre attend le verrou puis rend ce paiement : deux succès, un paiement.
        foreach ($resultats as $i => $r) {
            $this->assertSame([], $r['erreurs'], "Envoi {$i}");
            $this->assertSame('Paiement enregistré.', $r['succes'], "Envoi {$i}");
        }
        $this->assertSame(1, PaiePaiement::where('paie_ligne_id', $ligne->id)->count());
        $this->assertTraceUnique($ligne);
        $this->assertSame(4_500_000.0, $this->solde());
    }

    public function test_deux_comptables_simultanes_ne_depassent_jamais_le_net(): void
    {
        $this->alimenterCaisse($this->orange, 5_000_000);
        $ligne = $this->ligne($this->creerSalarie($this->agence), 1, 1_500_000);

        $resultats = $this->enMemeTemps([
            $this->surLigne($this->user, $ligne, (string) Str::uuid(), 1_000_000),
            $this->surLigne($this->autrePayeur(), $ligne, (string) Str::uuid(), 1_000_000),
        ]);

        // Sans verrou, chacun aurait vu 1 500 000 restants : 2 000 000 versés pour 1 500 000 dus.
        $this->assertSame(1, PaiePaiement::where('paie_ligne_id', $ligne->id)->count());
        $this->assertCount(1, array_filter($resultats, fn (array $r) => isset($r['erreurs']['montant'])));
        $this->assertTraceUnique($ligne);
        $this->assertSame(4_000_000.0, $this->solde());
    }

    public function test_meme_paiement_global_envoye_deux_fois_en_meme_temps(): void
    {
        $this->alimenterCaisse($this->orange, 5_000_000);
        $employe = $this->creerSalarie($this->agence);
        $p1 = $this->ligne($employe, 1, 1_500_000);
        $p2 = $this->ligne($employe, 2, 2_000_000);
        $cle = (string) Str::uuid();

        $resultats = $this->enMemeTemps([
            $this->global($this->user, $employe, $cle, 2_000_000),
            $this->global($this->user, $employe, $cle, 2_000_000),
        ]);

        foreach ($resultats as $i => $r) {
            $this->assertSame([], $r['erreurs'], "Envoi {$i}");
        }
        // Une seule répartition : 1re quinzaine soldée, 500 000 sur la 2e.
        $this->assertSame(2, PaiePaiement::whereIn('paie_ligne_id', [$p1->id, $p2->id])->count());
        $this->assertSame(1_500_000.0, (float) PaiePaiement::where('paie_ligne_id', $p1->id)->sum('montant'));
        $this->assertSame(500_000.0, (float) PaiePaiement::where('paie_ligne_id', $p2->id)->sum('montant'));
        $this->assertTraceUnique($p1);
        $this->assertTraceUnique($p2);
        $this->assertSame(3_000_000.0, $this->solde());
    }
}
