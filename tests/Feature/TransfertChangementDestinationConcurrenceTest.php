<?php

namespace Tests\Feature;

use App\Enums\MotifChangementDestination;
use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Jobs\DispatchPushNotificationsJob;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\Logistique\ChangementDestinationTransfertService;
use App\Services\TransfertLogistiqueService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\Concerns\UtiliseUneBaseDeConcurrenceTemporaire;
use Tests\TestCase;

/**
 * Concurrence RÉELLE sur MySQL (InnoDB, REPEATABLE READ) entre réception et changement de
 * destination (ADR 0077) : deux connexions indépendantes (mysql_testing = utilisateur A,
 * mysql_testing_2 = utilisateur B) sur la base dédiée elm_monolithe_concurrency_test, jamais la base
 * de dev ni le sqlite de la suite ; skip propre si elle est indisponible ou pas migrée.
 *
 * Chaque scénario suit l'ordre réel d'acquisition du verrou du transfert :
 *  1. B ouvre sa transaction et exécute la VRAIE opération qui obtient le verrou, sans valider ;
 *  2. A lance la VRAIE opération concurrente : elle reste bloquée sur le verrou (délai d'attente
 *     réduit à 1 s pour le constater), elle ne passe jamais pendant que B le tient ;
 *  3. A ouvre une transaction et lit le transfert : sa vue cohérente (antérieure à B) est figée ;
 *  4. B valide : son opération aboutit ;
 *  5. A relance son opération dans cette transaction : la lecture verrouillante voit l'état validé
 *     par B (pas la vue figée) et l'opération est refusée.
 * Les résultats sont vérifiés en base : statut, destination, mouvements de stock, historique.
 */
class TransfertChangementDestinationConcurrenceTest extends TestCase
{
    use HasProduitVariante;
    use UtiliseUneBaseDeConcurrenceTemporaire;

    private const A = 'mysql_testing';

    private const B = 'mysql_testing_2';

    private const MOTIF = MotifChangementDestination::DEMANDE_DIRECTION;

    private ?string $defautPrecedent = null;

    private ?string $orgId = null;

    /** @var list<string> organisations créées en plus par les fabriques (VehiculeFactory en crée une) */
    private array $orgsCreees = [];

    private Site $source;

    private Site $sonfonia;

    private Site $lambanyi;

    private Site $kipe;

    private string $varianteId;

    private User $agentSource;

    private User $agentSonfonia;

    private User $agentLambanyi;

    private TransfertLogistique $transfert;

    protected function setUp(): void
    {
        parent::setUp();
        $this->utiliserUneBaseDeConcurrenceTemporaire();

        try {
            DB::connection(self::A)->getPdo();
            DB::connection(self::B)->getPdo();
        } catch (\Throwable) {
            $this->markTestSkipped('Connexions mysql_testing indisponibles (base elm_monolithe_concurrency_test).');
        }
        if (! DB::connection(self::A)->getSchemaBuilder()->hasColumn('transferts_logistiques', 'premiere_reception_at')) {
            $this->markTestSkipped('Base elm_monolithe_concurrency_test non migrée (php artisan migrate --database=mysql_testing).');
        }

        $this->defautPrecedent = config('database.default');
        config(['database.default' => self::A]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Notification::fake();
        Bus::fake([DispatchPushNotificationsJob::class]);
        Organization::created(function (Organization $org) {
            $this->orgsCreees[] = $org->id;
        });

        $this->creerTransfertEnLivraison();
    }

    protected function tearDown(): void
    {
        foreach ([self::A, self::B] as $connexion) {
            while (DB::connection($connexion)->transactionLevel() > 0) {
                DB::connection($connexion)->rollBack();
            }
        }
        foreach (array_unique([...$this->orgsCreees, ...array_filter([$this->orgId])]) as $organizationId) {
            $this->supprimerOrganisation($organizationId);
        }
        if ($this->defautPrecedent !== null) {
            config(['database.default' => $this->defautPrecedent]);
        }
        DB::purge(self::A);
        DB::purge(self::B);

        parent::tearDown();
    }

    // ── Scénarios ─────────────────────────────────────────────────────────────

    public function test_la_reception_obtient_le_verrou_en_premier_puis_la_redirection_est_refusee(): void
    {
        // B (agent de Sonfonia) réceptionne et tient le verrou.
        DB::connection(self::B)->beginTransaction();
        $this->surB(fn () => $this->receptionner($this->agentSonfonia, $this->sonfonia));

        // A (agent source) redirige : bloqué tant que B tient le verrou.
        $this->assertBloqueParLeVerrou(fn () => $this->rediriger($this->lambanyi));

        DB::connection(self::A)->beginTransaction();
        $vu = TransfertLogistique::findOrFail($this->transfert->id);
        $this->assertSame(StatutTransfert::TRANSIT, $vu->statut, 'Vue cohérente de A : la réception de B n\'est pas encore validée.');

        DB::connection(self::B)->commit();

        $refus = $this->refus(fn () => $this->rediriger($this->lambanyi, $vu));
        DB::connection(self::A)->rollBack();

        $this->assertArrayHasKey('statut', $refus);
        $final = $this->transfertEnBase();
        $this->assertSame(StatutTransfert::RECEPTION, $final->statut);
        $this->assertSame($this->sonfonia->id, $final->site_destination_id);
        $this->assertNotNull($final->premiere_reception_at);
        $this->assertSame(1, $this->entrees($this->sonfonia));
        $this->assertSame(0, $this->entrees($this->lambanyi));
        $this->assertSame(30, $this->stock($this->sonfonia));
        $this->assertSame(0, $this->activites('destination_changee'));
    }

    public function test_la_redirection_obtient_le_verrou_en_premier_puis_la_reception_de_l_ancienne_destination_est_refusee(): void
    {
        // B (agent source) redirige vers Lambanyi et tient le verrou.
        DB::connection(self::B)->beginTransaction();
        $this->surB(fn () => $this->rediriger($this->lambanyi));

        // A (agent de Sonfonia, réception ouverte avant la redirection) : bloqué sur le verrou.
        $this->assertBloqueParLeVerrou(fn () => $this->receptionner($this->agentSonfonia, $this->sonfonia));

        DB::connection(self::A)->beginTransaction();
        $vu = TransfertLogistique::findOrFail($this->transfert->id);
        $this->assertSame($this->sonfonia->id, $vu->site_destination_id, 'Vue cohérente de A : la redirection de B n\'est pas encore validée.');

        DB::connection(self::B)->commit();

        // Destination vue par l'écran périmée, puis appel sans destination attendue (anciens
        // clients de l'API) : les deux sont refusés sous le verrou.
        $refusAvecDestination = $this->refus(fn () => $this->receptionner($this->agentSonfonia, $this->sonfonia, $vu));
        $refusSansDestination = $this->refus(fn () => $this->receptionner($this->agentSonfonia, null, $vu));
        DB::connection(self::A)->rollBack();

        $this->assertSame([TransfertLogistiqueService::MESSAGE_DESTINATION_CHANGEE], $refusAvecDestination['statut']);
        $this->assertSame([TransfertLogistiqueService::MESSAGE_DESTINATION_CHANGEE], $refusSansDestination['statut']);

        $final = $this->transfertEnBase();
        $this->assertSame(StatutTransfert::TRANSIT, $final->statut);
        $this->assertSame($this->lambanyi->id, $final->site_destination_id);
        $this->assertNull($final->premiere_reception_at);
        $this->assertNull(TransfertLigne::where('transfert_logistique_id', $this->transfert->id)->value('quantite_recue'));
        $this->assertSame(0, $this->entrees($this->sonfonia));
        $this->assertSame(0, $this->entrees($this->lambanyi));
        $this->assertSame(1, $this->activites('destination_changee'));

        // La nouvelle destination réceptionne ensuite normalement.
        $this->receptionner($this->agentLambanyi, $this->lambanyi);
        $this->assertSame(StatutTransfert::RECEPTION, $this->transfertEnBase()->statut);
        $this->assertSame(1, $this->entrees($this->lambanyi));
        $this->assertSame(30, $this->stock($this->lambanyi));
        $this->assertSame(0, $this->stock($this->sonfonia));
    }

    public function test_deux_redirections_simultanees_une_seule_aboutit(): void
    {
        // B redirige vers Lambanyi et tient le verrou.
        DB::connection(self::B)->beginTransaction();
        $this->surB(fn () => $this->rediriger($this->lambanyi));

        // A, qui voyait aussi Sonfonia, redirige vers Kipé : bloqué sur le verrou.
        $this->assertBloqueParLeVerrou(fn () => $this->rediriger($this->kipe, destinationAttendueId: $this->sonfonia->id));

        DB::connection(self::A)->beginTransaction();
        $vu = TransfertLogistique::findOrFail($this->transfert->id);
        $this->assertSame($this->sonfonia->id, $vu->site_destination_id);

        DB::connection(self::B)->commit();

        $refus = $this->refus(fn () => $this->rediriger($this->kipe, $vu, $this->sonfonia->id));
        DB::connection(self::A)->rollBack();

        $this->assertSame([ChangementDestinationTransfertService::MESSAGE_DESTINATION_CHANGEE], $refus['nouvelle_destination_id']);

        $final = $this->transfertEnBase();
        $this->assertSame($this->lambanyi->id, $final->site_destination_id);
        $this->assertSame(StatutTransfert::TRANSIT, $final->statut);
        $traces = TransfertActivite::where('transfert_logistique_id', $this->transfert->id)->where('action', 'destination_changee')->get();
        $this->assertCount(1, $traces);
        $this->assertSame($this->lambanyi->id, $traces->first()->details['nouvelle_destination_id']);
        // Seule la sortie du départ existe : aucune redirection n'écrit de mouvement.
        $this->assertSame(1, MouvementStock::where('source_type', TransfertLigne::class)
            ->whereIn('source_id', TransfertLigne::where('transfert_logistique_id', $this->transfert->id)->pluck('id'))
            ->count());
    }

    // ── Opérations réelles ────────────────────────────────────────────────────

    private function receptionner(User $receptionnaire, ?Site $destinationVue, ?TransfertLogistique $vu = null): void
    {
        $this->actingAs($receptionnaire);
        $transfert = $vu ?? TransfertLogistique::findOrFail($this->transfert->id);
        $ligneId = TransfertLigne::where('transfert_logistique_id', $transfert->id)->value('id');

        TransfertLogistiqueService::avancerStatut(
            $transfert,
            StatutTransfert::TRANSIT,
            [['id' => $ligneId, 'quantite_recue' => 30, 'ecart_type' => TypeEcartLogistique::CONFORME->value]],
            $destinationVue?->id,
            $receptionnaire,
        );
    }

    private function rediriger(Site $nouvelle, ?TransfertLogistique $vu = null, ?string $destinationAttendueId = null): void
    {
        $this->actingAs($this->agentSource);
        $transfert = $vu ?? TransfertLogistique::findOrFail($this->transfert->id);

        ChangementDestinationTransfertService::changer(
            $transfert,
            $destinationAttendueId ?? $transfert->site_destination_id,
            $nouvelle->id,
            self::MOTIF,
            null,
            null,
            $this->agentSource,
        );
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    /** Exécute l'opération sur la connexion de B (connexion par défaut le temps de l'appel). */
    private function surB(callable $operation): mixed
    {
        config(['database.default' => self::B]);
        try {
            return $operation();
        } finally {
            config(['database.default' => self::A]);
        }
    }

    /**
     * L'opération de A ne doit jamais passer pendant que B tient le verrou : elle attend, puis
     * échoue sur le délai d'attente (réduit à 1 s). La transaction de A est ensuite entièrement
     * annulée, comme le ferait l'application (garde des transactions annulées, ADR 0062).
     */
    private function assertBloqueParLeVerrou(callable $operation): void
    {
        DB::connection(self::A)->statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $operation();
            $this->fail('L\'opération concurrente est passée alors que l\'autre transaction tenait le verrou.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
        } finally {
            while (DB::connection(self::A)->transactionLevel() > 0) {
                DB::connection(self::A)->rollBack();
            }
        }
    }

    /** @return array<string, array<int, string>> */
    private function refus(callable $operation): array
    {
        try {
            $operation();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('L\'opération aurait dû être refusée après la validation de l\'autre transaction.');
    }

    private function transfertEnBase(): TransfertLogistique
    {
        return TransfertLogistique::findOrFail($this->transfert->id);
    }

    private function entrees(Site $site): int
    {
        return MouvementStock::where('source_type', TransfertLigne::class)
            ->whereIn('source_id', TransfertLigne::where('transfert_logistique_id', $this->transfert->id)->pluck('id'))
            ->where('site_id', $site->id)
            ->where('type', 'entree')
            ->whereNull('annule_par_id')
            ->count();
    }

    private function stock(Site $site): int
    {
        return (int) VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $site->id)->value('qte_stock');
    }

    private function activites(string $action): int
    {
        return TransfertActivite::where('transfert_logistique_id', $this->transfert->id)->where('action', $action)->count();
    }

    /** Transfert de 30 parti de Matoto pour Sonfonia (sortie du stock source déjà écrite et validée). */
    private function creerTransfertEnLivraison(): void
    {
        foreach (['logistique.read', 'logistique.update', 'logistique.changer_destination', 'logistique.valider_reception'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);

        $org = Organization::factory()->create();
        $this->orgId = $org->id;

        $site = fn (string $nom) => Site::create(['organization_id' => $org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->source = $site('Matoto');
        $this->sonfonia = $site('Sonfonia');
        $this->lambanyi = $site('Lambanyi');
        $this->kipe = $site('Kipé');

        $this->agentSource = $this->agent($org, $this->source);
        $this->agentSonfonia = $this->agent($org, $this->sonfonia);
        $this->agentLambanyi = $this->agent($org, $this->lambanyi);

        $this->varianteId = $this->makeProduitAvecVariante($org, ['nom' => 'Eau 19L', 'type' => 'fabricable'])->variantePrincipale()->first()->id;
        VarianteStock::create(['organization_id' => $org->id, 'produit_variante_id' => $this->varianteId, 'site_id' => $this->source->id, 'qte_stock' => 100]);

        $vehicule = Vehicule::factory()->create([
            'organization_id' => $org->id, 'livraison_vente' => false, 'livraison_logistique' => true, 'is_active' => true,
        ]);

        $this->actingAs($this->agentSource);
        $transfert = TransfertLogistique::create([
            'organization_id' => $org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->sonfonia->id,
            'vehicule_id' => $vehicule->id,
            'statut' => StatutTransfert::CHARGEMENT,
        ]);
        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->varianteId,
            'quantite_demandee' => 30,
            'quantite_chargee' => 30,
        ]);
        TransfertLogistiqueService::avancerStatut($transfert);

        $this->transfert = $transfert->fresh();
        $this->assertSame(StatutTransfert::TRANSIT, $this->transfert->statut);
        $this->assertSame(70, $this->stock($this->source));
    }

    private function agent(Organization $org, Site $site): User
    {
        $user = User::factory()->create(['organization_id' => $org->id]);
        $user->assignRole('manager');
        $user->givePermissionTo(['logistique.read', 'logistique.update', 'logistique.changer_destination', 'logistique.valider_reception']);
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    /**
     * Lignes de cette organisation seulement (la base est partagée avec les autres tests de
     * concurrence) : lignes et historique du transfert, puis toutes les tables qui portent
     * organization_id, comme VarianteStockConcurrenceTest.
     */
    private function supprimerOrganisation(string $organizationId): void
    {
        $conn = DB::connection(self::A);
        $transferts = $conn->table('transferts_logistiques')->where('organization_id', $organizationId)->pluck('id');
        $lignes = $conn->table('transfert_lignes')->whereIn('transfert_logistique_id', $transferts)->pluck('id');

        $conn->statement('SET FOREIGN_KEY_CHECKS=0');
        $conn->table('mouvements_stock')->where('source_type', TransfertLigne::class)->whereIn('source_id', $lignes)->delete();
        $conn->table('transfert_activites')->whereIn('transfert_logistique_id', $transferts)->delete();
        $conn->table('transfert_lignes')->whereIn('transfert_logistique_id', $transferts)->delete();
        $tables = $conn->select(
            'SELECT TABLE_NAME AS nom FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND COLUMN_NAME = ?',
            [$conn->getDatabaseName(), 'organization_id'],
        );
        foreach ($tables as $table) {
            $conn->table($table->nom)->where('organization_id', $organizationId)->delete();
        }
        $conn->table('organizations')->where('id', $organizationId)->delete();
        $conn->statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
