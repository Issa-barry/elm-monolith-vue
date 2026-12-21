<?php

namespace Tests\Feature\Stock;

use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Services\MouvementStockService;
use App\Services\Stock\RapprochementValorisationService;
use App\Services\Stock\ValorisationStockService;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\HasProduitVariante;
use Tests\Concerns\UtiliseUneBaseDeConcurrenceTemporaire;
use Tests\TestCase;

/**
 * Concurrence RÉELLE de la valorisation au CUMP (ADR 0079, STK-026) : deux connexions MySQL
 * distinctes, l'une dans ce processus, l'autre dans un sous-processus PHP
 * (tests/Support/concurrence_valorisation.php), sur la base `elm_monolithe_concurrency_test`.
 *
 * - Deux réceptions simultanées de la même variante sur deux sites ne calculent pas le CUMP sur la
 *   même base : la seconde attend la première.
 * - Une ouverture de valorisation pendant un mouvement en cours (stock du site déjà modifié, pas
 *   encore validé) : le mouvement est valorisé après l'ouverture, sans écart au rapprochement.
 *
 * Se SKIP si la base n'est pas disponible ou pas migrée (php artisan migrate --database=mysql_testing).
 * Seules les lignes de l'organisation créée par le test sont supprimées à la fin.
 */
class ValorisationConcurrenceTest extends TestCase
{
    use HasProduitVariante;
    use UtiliseUneBaseDeConcurrenceTemporaire;

    private const CONNECTION = 'mysql_testing';

    private ?string $dossier = null;

    private ?string $orgId = null;

    private ?string $defautPrecedent = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->utiliserUneBaseDeConcurrenceTemporaire();

        try {
            DB::connection(self::CONNECTION)->getPdo();
            $migree = DB::connection(self::CONNECTION)->getSchemaBuilder()->hasTable('variante_valorisations');
        } catch (\Throwable) {
            $migree = false;
        }
        if (! $migree) {
            $this->markTestSkipped('Base mysql_testing indisponible ou non migrée (php artisan migrate --database=mysql_testing).');
        }

        $this->defautPrecedent = config('database.default');
        config(['database.default' => self::CONNECTION]);
    }

    protected function tearDown(): void
    {
        if ($this->orgId !== null) {
            $conn = DB::connection(self::CONNECTION);
            $tables = $conn->select(
                'SELECT TABLE_NAME AS nom FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND COLUMN_NAME = ?',
                [$conn->getDatabaseName(), 'organization_id'],
            );
            $conn->statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ($tables as $table) {
                $conn->table($table->nom)->where('organization_id', $this->orgId)->delete();
            }
            $conn->table('organizations')->where('id', $this->orgId)->delete();
            $conn->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        if ($this->dossier && is_dir($this->dossier)) {
            foreach (glob($this->dossier.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->dossier);
        }

        if ($this->defautPrecedent !== null) {
            config(['database.default' => $this->defautPrecedent]);
        }
        DB::purge(self::CONNECTION);

        parent::tearDown();
    }

    /**
     * @return array{org: Organization, site1: Site, site2: Site, varianteId: string, user: User}
     */
    private function donnees(): array
    {
        $org = Organization::factory()->create();
        $this->orgId = $org->id;
        $site = fn (string $nom) => Site::create(['organization_id' => $org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
        $produit = $this->makeProduitAvecVariante($org, ['nom' => 'Pneu concurrence', 'type' => 'materiel']);

        return [
            'org' => $org,
            'site1' => $site('Dépôt'),
            'site2' => $site('Agence'),
            'varianteId' => $produit->variantePrincipale()->first()->id,
            'user' => User::factory()->create(['organization_id' => $org->id]),
        ];
    }

    /**
     * Lance le mouvement B dans un sous-processus, attend qu'il soit prêt, puis donne le départ.
     *
     * @return resource
     */
    private function lancerB(array $ordre)
    {
        $this->dossier = sys_get_temp_dir().'/elm_valorisation_'.bin2hex(random_bytes(6));
        mkdir($this->dossier);
        file_put_contents($this->dossier.'/ordre.json', json_encode($ordre));

        $commande = sprintf(
            '%s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(base_path('tests/Support/concurrence_valorisation.php')),
            escapeshellarg($this->dossier),
        );
        $processus = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path());
        $this->assertIsResource($processus);

        $this->attendre('b_pret', 120);
        file_put_contents($this->dossier.'/go', '1');

        return $processus;
    }

    private function attendre(string $fichier, int $secondes): void
    {
        $limite = microtime(true) + $secondes;
        while (! file_exists($this->dossier.'/'.$fichier) && microtime(true) < $limite) {
            $this->echouerSiErreurDuSousProcessus();
            usleep(5000);
        }
        $this->assertFileExists($this->dossier.'/'.$fichier, "Signal « {$fichier} » jamais reçu.");
    }

    private function terminerB($processus): void
    {
        $this->attendre('b_fini', 60);
        proc_close($processus);
        $this->echouerSiErreurDuSousProcessus();
    }

    private function echouerSiErreurDuSousProcessus(): void
    {
        $fichier = $this->dossier.'/b_erreur';
        if (file_exists($fichier)) {
            $this->fail('Le sous-processus a échoué : '.file_get_contents($fichier));
        }
    }

    private function assertSansEcart(string $orgId): void
    {
        foreach (app(RapprochementValorisationService::class)->rapprocher($orgId) as $ligne) {
            $this->assertSame([], $ligne['ecarts'], implode(' ; ', $ligne['ecarts']));
        }
    }

    public function test_deux_receptions_simultanees_sur_deux_sites_ne_partagent_pas_la_meme_base_de_cump(): void
    {
        ['org' => $org, 'site1' => $site1, 'site2' => $site2, 'varianteId' => $varianteId, 'user' => $user] = $this->donnees();
        // Lignes de stock déjà présentes : aucune insertion concurrente ne sérialise les deux
        // transactions, seul le verrou de la valorisation est mis à l'épreuve.
        foreach ([$site1, $site2] as $site) {
            VarianteStock::create(['organization_id' => $org->id, 'produit_variante_id' => $varianteId, 'site_id' => $site->id, 'qte_stock' => 0]);
        }
        ValorisationStockService::ouvrir(ProduitVariante::findOrFail($varianteId), '1', 'Ouverture test', 'Test', 0, $user);

        // B reçoit 10 à 600 dans l'agence et garde la valorisation verrouillée 1,5 s.
        $b = $this->lancerB([
            'type' => 'entree', 'variante_id' => $varianteId, 'site_id' => $site2->id, 'organization_id' => $org->id,
            'quantite' => 10, 'cout' => 600, 'source_id' => (string) Str::ulid(), 'attente_apres_valorisation_ms' => 1500,
        ]);
        $this->attendre('b_valorisation_ecrite', 60);

        // A reçoit 10 à 500 au dépôt pendant ce temps : il doit attendre B, puis partir de son état.
        DB::transaction(fn () => MouvementStockService::appliquer(
            varianteId: $varianteId, siteId: $site1->id, orgId: $org->id, type: 'entree', quantite: 10,
            sourceType: 'concurrence-test', sourceId: (string) Str::ulid(), valorisation: ContexteValorisation::achat(500),
        ));
        file_put_contents($this->dossier.'/a_fini', '1');
        $this->terminerB($b);

        $valorisation = VarianteValorisation::where('produit_variante_id', $varianteId)->firstOrFail();
        $this->assertSame(20, $valorisation->quantite);
        $this->assertEqualsWithDelta(11_000, (float) $valorisation->valeur, 0.001);
        $this->assertEqualsWithDelta(550, (float) $valorisation->cump, 0.0001);
        $this->assertSame(2, MouvementStock::where('produit_variante_id', $varianteId)->whereNotNull('nature_valorisation')->count());
        $this->assertSansEcart($org->id);
    }

    public function test_une_ouverture_pendant_un_mouvement_en_cours_le_valorise_sans_ecart(): void
    {
        ['org' => $org, 'site1' => $site1, 'varianteId' => $varianteId, 'user' => $user] = $this->donnees();
        VarianteStock::create(['organization_id' => $org->id, 'produit_variante_id' => $varianteId, 'site_id' => $site1->id, 'qte_stock' => 12]);

        // B sort 2 : stock du site écrit (non validé), puis attend la fin de l'ouverture.
        $b = $this->lancerB([
            'type' => 'sortie', 'variante_id' => $varianteId, 'site_id' => $site1->id, 'organization_id' => $org->id,
            'quantite' => 2, 'source_id' => (string) Str::ulid(), 'attente_apres_stock_ms' => 5000,
        ]);
        $this->attendre('b_stock_ecrit', 60);

        // A ouvre la valorisation sur les 12 validés.
        ValorisationStockService::ouvrir(ProduitVariante::findOrFail($varianteId), '1000', 'Ouverture test', 'Test', 12, $user);
        file_put_contents($this->dossier.'/a_fini', '1');
        $this->terminerB($b);

        $valorisation = VarianteValorisation::where('produit_variante_id', $varianteId)->firstOrFail();
        $this->assertSame(10, $valorisation->quantite);
        $this->assertEqualsWithDelta(10_000, (float) $valorisation->valeur, 0.001);
        $this->assertSame(10, (int) VarianteStock::where('produit_variante_id', $varianteId)->value('qte_stock'));
        $sortie = MouvementStock::where('produit_variante_id', $varianteId)->firstOrFail();
        $this->assertSame(-2, $sortie->valorisation_quantite);
        $this->assertSansEcart($org->id);
    }
}
