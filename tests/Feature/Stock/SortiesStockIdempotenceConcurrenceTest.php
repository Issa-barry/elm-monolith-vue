<?php

namespace Tests\Feature\Stock;

use App\Enums\CategorieVehicule;
use App\Enums\StatutSortieStock;
use App\Models\AuditLog;
use App\Models\Categorie;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Personne;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\Proprietaire;
use App\Models\RegleValidationRole;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockOperation;
use App\Models\SortieStockRetour;
use App\Models\StockReservation;
use App\Models\TypeVehicule;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\ProduitService;
use App\Services\Stock\ActivationSortiesStockService;
use App\Services\Stock\RetenuesSortiesStockService;
use App\Services\Stock\SortieStockService;
use App\Services\Stock\ValorisationStockService;
use App\Support\Stock\Sorties\OperationSortieStock;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\UtiliseUneBaseDeConcurrenceTemporaire;
use Tests\TestCase;

/**
 * Concurrence RÉELLE de l'idempotence des sorties de stock (ADR 0069, ADR 0079 STK-052) : la même
 * opération, avec la même clé, envoyée deux fois en même temps. L'un des envois passe dans un
 * sous-processus PHP (tests/Support/concurrence_sorties_stock.php) qui garde sa transaction ouverte
 * après avoir produit son effet ; l'autre part dans ce processus pendant ce temps, sur une seconde
 * connexion MySQL. Un seul effet métier, et les deux envois rendent le même résultat.
 *
 * Base : MySQL temporaire propre à la classe (UtiliseUneBaseDeConcurrenceTemporaire), créée, migrée
 * puis supprimée ; jamais une base partagée. Se SKIP si MySQL est injoignable ou si la base ne peut
 * pas être créée. Absent de la CI (aucun serveur MySQL dans le job PHPUnit) : à lancer localement.
 */
class SortiesStockIdempotenceConcurrenceTest extends TestCase
{
    use UtiliseUneBaseDeConcurrenceTemporaire;

    private const CONNECTION = 'mysql_testing';

    private const ATTENTE_MS = 1500;

    private const PERMISSIONS = [
        'sorties-stock.read', 'sorties-stock.create', 'sorties-stock.update', 'sorties-stock.valider',
        'sorties-stock.remettre', 'sorties-stock.annuler', 'sorties-stock.retour', 'sorties-stock.activer',
    ];

    private ?string $dossier = null;

    private ?string $orgId = null;

    private ?string $defautPrecedent = null;

    private Organization $org;

    private Site $site;

    private User $responsable;

    private Produit $pneu;

    private Vehicule $vehicule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->utiliserUneBaseDeConcurrenceTemporaire();

        try {
            DB::connection(self::CONNECTION)->getPdo();
            $migree = DB::connection(self::CONNECTION)->getSchemaBuilder()->hasTable('sortie_stock_operations');
        } catch (\Throwable) {
            $migree = false;
        }
        if (! $migree) {
            $this->markTestSkipped('Base de concurrence temporaire sans la table sortie_stock_operations : migration incomplète.');
        }

        $this->defautPrecedent = config('database.default');
        config(['database.default' => self::CONNECTION]);
        $this->preparer();
    }

    protected function tearDown(): void
    {
        if ($this->orgId !== null) {
            $conn = DB::connection(self::CONNECTION);
            $utilisateurs = $conn->table('users')->where('organization_id', $this->orgId)->pluck('id')->all();
            $tables = $conn->select(
                'SELECT TABLE_NAME AS nom FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND COLUMN_NAME = ?',
                [$conn->getDatabaseName(), 'organization_id'],
            );
            $conn->statement('SET FOREIGN_KEY_CHECKS=0');
            $conn->table('user_sites')->whereIn('user_id', $utilisateurs)->delete();
            $conn->table('model_has_roles')->where('model_type', (new User)->getMorphClass())->whereIn('model_id', $utilisateurs)->delete();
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

    private function preparer(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web'])->givePermissionTo(self::PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        $this->orgId = $this->org->id;
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        RegleValidationRole::provisionnerSortiesStockParDefaut($this->org->id);

        $this->site = Site::factory()->for($this->org)->create(['nom' => 'Kaloum']);
        // Identité et véhicule créés sans les fabriques par défaut, qui créent chacune une organisation
        // annexe que le nettoyage ne retrouverait pas.
        $personne = Personne::factory()->create(['organization_id' => $this->org->id]);
        $this->responsable = User::factory()->create(['organization_id' => $this->org->id, 'personne_id' => $personne->id]);
        $this->responsable->assignRole('super_admin');
        $this->responsable->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $categorie = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Pneus', 'sorties_autorisees' => 'vehicule']);
        $this->pneu = app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => 'Pneu concurrence',
            'produit_type_id' => ProduitType::where('organization_id', $this->org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);
        $this->pneu->updateQuietly(['categorie_id' => $categorie->id]);
        $variante = $this->pneu->variantePrincipale()->first();
        VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $variante->id, 'site_id' => $this->site->id, 'qte_stock' => 10]);
        ValorisationStockService::ouvrir($variante, '1000', 'Inventaire initial', 'Inventaire test', 10, $this->responsable);

        $type = TypeVehicule::create(['organization_id' => $this->org->id, 'nom' => 'Tricycle '.uniqid(), 'is_active' => true]);
        $this->vehicule = (new Vehicule)->forceFill([
            'organization_id' => $this->org->id,
            'nom_vehicule' => 'Tricycle concurrence',
            'immatriculation' => 'RC-'.random_int(100, 999).'-CC',
            'type_vehicule_id' => $type->id,
            'capacite_packs' => $type->capacite_defaut,
            'proprietaire_id' => Proprietaire::factory()->create(['organization_id' => $this->org->id])->id,
            'categorie' => CategorieVehicule::PARTENAIRE,
            'livraison_vente' => true,
            'livraison_logistique' => false,
            'livraison_grossiste' => false,
            'is_active' => true,
        ]);
        $this->vehicule->save();

        app(ActivationSortiesStockService::class)->activer($this->org, $this->responsable);
    }

    private function saisie(): array
    {
        return [
            'site_id' => $this->site->id,
            'destination' => 'vehicule',
            'vehicule_id' => $this->vehicule->id,
            'motif' => 'crevaison_dommage',
            'date_intervention' => now()->toDateString(),
            'observations' => 'Crevaison',
            'lignes' => [['variante_id' => $this->pneu->variantePrincipale()->first()->id, 'quantite' => 3, 'numero_serie' => 'SN-1', 'repere' => 'AV gauche']],
        ];
    }

    private function operation(string $cle, array $parametres): OperationSortieStock
    {
        $requete = Request::create('/', 'POST', server: ['HTTP_IDEMPOTENCY_KEY' => $cle]);

        return OperationSortieStock::depuisRequete($requete, $parametres);
    }

    private function service(): SortieStockService
    {
        return app(SortieStockService::class);
    }

    private function sortieA(string $etat): SortieStock
    {
        $sortie = $this->service()->creer($this->responsable, $this->saisie(), $this->operation('preparation-'.uniqid(), ['p' => uniqid()]));
        if (in_array($etat, ['validee', 'remise'], true)) {
            $sortie = $this->service()->valider($sortie, $this->responsable, $this->operation('preparation-'.uniqid(), ['p' => uniqid()]));
        }
        if ($etat === 'remise') {
            $sortie = $this->service()->remettre($sortie, $this->responsable, now()->toDateString(), $this->operation('preparation-'.uniqid(), ['p' => uniqid()]));
        }

        return $sortie->fresh();
    }

    /**
     * Lance l'envoi B, attend qu'il ait produit son effet (transaction ouverte), exécute l'envoi A
     * avec la même clé, puis attend la fin de B.
     *
     * @return array{a: Model, b: string, attente_a: float}
     */
    private function deuxEnvoisSimultanes(array $ordre, callable $envoiA): array
    {
        $this->dossier = sys_get_temp_dir().'/elm_sorties_'.bin2hex(random_bytes(6));
        mkdir($this->dossier);
        file_put_contents($this->dossier.'/ordre.json', json_encode($ordre + ['user_id' => $this->responsable->id, 'attente_ms' => self::ATTENTE_MS]));

        $commande = sprintf('%s %s %s', escapeshellarg(PHP_BINARY), escapeshellarg(base_path('tests/Support/concurrence_sorties_stock.php')), escapeshellarg($this->dossier));
        $processus = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path());
        $this->assertIsResource($processus);

        $this->attendre('b_pret', 120);
        file_put_contents($this->dossier.'/go', '1');
        $this->attendre('b_effet_ecrit', 60);

        $debut = microtime(true);
        $resultatA = $envoiA();
        $attenteA = microtime(true) - $debut;
        file_put_contents($this->dossier.'/a_fini', '1');

        $this->attendre('b_fini', 60);
        proc_close($processus);
        $this->echouerSiErreurDuSousProcessus();

        return ['a' => $resultatA, 'b' => (string) file_get_contents($this->dossier.'/b_resultat'), 'attente_a' => $attenteA];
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

    private function echouerSiErreurDuSousProcessus(): void
    {
        $fichier = $this->dossier.'/b_erreur';
        if (file_exists($fichier)) {
            $this->fail('Le sous-processus a échoué : '.file_get_contents($fichier));
        }
    }

    /** L'envoi A a bien attendu la fin de l'envoi B : les deux envois se sont chevauchés. */
    private function assertChevauchement(float $attenteA): void
    {
        $this->assertGreaterThan(0.5, $attenteA, 'L’envoi A n’a pas attendu l’envoi B : pas de chevauchement réel.');
    }

    private function journal(string $action): int
    {
        return AuditLog::where('organization_id', $this->org->id)->where('meta->action', $action)->count();
    }

    private function stock(): VarianteStock
    {
        return VarianteStock::where('produit_variante_id', $this->pneu->variantePrincipale()->first()->id)->where('site_id', $this->site->id)->firstOrFail();
    }

    public function test_deux_demandes_simultanees_avec_la_meme_cle_ne_creent_qu_un_bon(): void
    {
        $parametres = ['type' => 'demande_sortie_stock'] + $this->saisie();
        $r = $this->deuxEnvoisSimultanes(
            ['action' => 'creer', 'sortie_id' => null, 'cle' => 'concurrence-demande', 'parametres' => $parametres, 'donnees' => $this->saisie()],
            fn () => $this->service()->creer($this->responsable, $this->saisie(), $this->operation('concurrence-demande', $parametres)),
        );

        $this->assertChevauchement($r['attente_a']);
        $this->assertSame($r['b'], $r['a']->getKey(), 'Les deux envois rendent le même bon.');
        $this->assertSame(1, SortieStock::where('organization_id', $this->org->id)->count());
        $this->assertSame(1, $this->journal('demande'));
    }

    public function test_deux_validations_simultanees_avec_la_meme_cle_ne_reservent_qu_une_fois(): void
    {
        $sortie = $this->sortieA('demandee');
        $parametres = ['type' => 'validation_sortie_stock', 'sortie_stock_id' => $sortie->id];
        $r = $this->deuxEnvoisSimultanes(
            ['action' => 'valider', 'sortie_id' => $sortie->id, 'cle' => 'concurrence-validation', 'parametres' => $parametres, 'donnees' => []],
            fn () => $this->service()->valider($sortie, $this->responsable, $this->operation('concurrence-validation', $parametres)),
        );

        $this->assertChevauchement($r['attente_a']);
        $this->assertSame($r['b'], $r['a']->getKey());
        $this->assertSame(StatutSortieStock::VALIDEE, $sortie->fresh()->statut);
        $this->assertSame(1, StockReservation::where('organization_id', $this->org->id)->where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(3, (int) $this->stock()->qte_reservee);
        $this->assertSame(1, $this->journal('validation'));
        $this->assertSame(1, SortieStockOperation::where('operation_id', 'concurrence-validation')->count());
    }

    public function test_deux_remises_simultanees_avec_la_meme_cle_ne_sortent_le_stock_qu_une_fois(): void
    {
        $sortie = $this->sortieA('validee');
        $date = now()->toDateString();
        $parametres = ['type' => 'remise_sortie_stock', 'sortie_stock_id' => $sortie->id, 'date_remise' => $date];
        $r = $this->deuxEnvoisSimultanes(
            ['action' => 'remettre', 'sortie_id' => $sortie->id, 'cle' => 'concurrence-remise', 'parametres' => $parametres, 'donnees' => ['date_remise' => $date]],
            fn () => $this->service()->remettre($sortie, $this->responsable, $date, $this->operation('concurrence-remise', $parametres)),
        );

        $this->assertChevauchement($r['attente_a']);
        $this->assertSame($r['b'], $r['a']->getKey());
        $this->assertSame(StatutSortieStock::REMISE, $sortie->fresh()->statut);
        $this->assertSame(7, (int) $this->stock()->qte_stock);
        $this->assertSame(0, (int) $this->stock()->qte_reservee);
        $this->assertSame(1, MouvementStock::where('organization_id', $this->org->id)->where('source_type', SortieStockLigne::class)->count());
        $this->assertSame(1, $this->journal('remise'));
        $this->assertSame(3000.0, app(RetenuesSortiesStockService::class)->montantRetenu($sortie->fresh()));
    }

    public function test_deux_annulations_simultanees_avec_la_meme_cle_n_annulent_qu_une_fois(): void
    {
        $sortie = $this->sortieA('validee');
        $parametres = ['type' => 'annulation_sortie_stock', 'sortie_stock_id' => $sortie->id, 'motif' => 'Doublon'];
        $r = $this->deuxEnvoisSimultanes(
            ['action' => 'annuler', 'sortie_id' => $sortie->id, 'cle' => 'concurrence-annulation', 'parametres' => $parametres, 'donnees' => ['motif' => 'Doublon']],
            fn () => $this->service()->annuler($sortie, $this->responsable, 'Doublon', $this->operation('concurrence-annulation', $parametres)),
        );

        $this->assertChevauchement($r['attente_a']);
        $this->assertSame($r['b'], $r['a']->getKey());
        $this->assertSame(StatutSortieStock::ANNULEE, $sortie->fresh()->statut);
        $this->assertSame(0, (int) $this->stock()->qte_reservee);
        $this->assertSame(10, (int) $this->stock()->qte_stock);
        $this->assertSame(1, $this->journal('annulation'));
    }

    public function test_deux_retours_simultanes_avec_la_meme_cle_ne_reintegrent_qu_une_fois(): void
    {
        $sortie = $this->sortieA('remise');
        $ligne = $sortie->lignes()->firstOrFail();
        $date = now()->toDateString();
        $donnees = ['ligne_id' => $ligne->id, 'quantite' => 1, 'date' => $date, 'motif' => 'Pièce non montée'];
        $parametres = ['type' => 'retour_sortie_stock', 'sortie_stock_id' => $sortie->id] + $donnees;
        $r = $this->deuxEnvoisSimultanes(
            ['action' => 'retourner', 'sortie_id' => $sortie->id, 'cle' => 'concurrence-retour', 'parametres' => $parametres, 'donnees' => $donnees],
            fn () => $this->service()->retourner($sortie, $this->responsable, $ligne->id, 1, $date, 'Pièce non montée', $this->operation('concurrence-retour', $parametres)),
        );

        $this->assertChevauchement($r['attente_a']);
        $this->assertSame($r['b'], $r['a']->getKey(), 'Les deux envois rendent le même retour.');
        $this->assertSame(1, SortieStockRetour::where('organization_id', $this->org->id)->count());
        $this->assertSame(8, (int) $this->stock()->qte_stock);
        $this->assertSame(1, $this->journal('retour'));
        $this->assertSame(2000.0, app(RetenuesSortiesStockService::class)->montantRetenu($sortie->fresh()));
    }
}
