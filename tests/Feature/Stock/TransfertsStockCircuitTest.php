<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutReservationStock;
use App\Enums\StatutTransfertStock;
use App\Models\AuditLog;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\Site;
use App\Models\StockReservation;
use App\Models\TransfertStock;
use App\Models\TransfertStockLigne;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Services\MouvementStockMotifService;
use App\Services\ProduitService;
use App\Services\Stock\RapprochementValorisationService;
use App\Services\Stock\TransfertStockService;
use App\Services\Stock\ValorisationStockService;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Socle des transferts de stock entre sites (ADR 0079, lot 5, STK-030 à STK-036) : demande,
 * validation avec réservation, expédition (sortie et transit), réception (écart = perte), clôture
 * « non reçu », annulation, périmètre de site, valorisation et rapprochement, historique, isolation.
 * Le circuit des sorties n'est jamais activé ici : les transferts n'en dépendent pas.
 */
class TransfertsStockCircuitTest extends TestCase
{
    use RefreshDatabase;

    private const TOUTES = [
        'transferts-stock.read', 'transferts-stock.create', 'transferts-stock.update', 'transferts-stock.valider',
        'transferts-stock.expedier', 'transferts-stock.receptionner', 'transferts-stock.annuler', 'transferts-stock.cloturer',
    ];

    private Organization $org;

    private Site $kaloum;

    private Site $matoto;

    private User $responsableKaloum;

    private User $responsableMatoto;

    private Produit $pneu;

    private string $variante;

    private TransfertStockService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-19 10:00:00');

        foreach (self::TOUTES as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'gestionnaire_stock', 'guard_name' => 'web'])->givePermissionTo(self::TOUTES);
        Role::firstOrCreate(['name' => 'lecteur', 'guard_name' => 'web'])->givePermissionTo('transferts-stock.read');

        $this->org = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        $this->kaloum = Site::factory()->for($this->org)->create(['nom' => 'Kaloum']);
        $this->matoto = Site::factory()->for($this->org)->create(['nom' => 'Matoto']);
        $this->responsableKaloum = $this->utilisateur('gestionnaire_stock', $this->kaloum);
        $this->responsableMatoto = $this->utilisateur('gestionnaire_stock', $this->matoto);

        $this->pneu = $this->produit('Pneu 185', 10, 1000);
        $this->variante = $this->pneu->variantePrincipale()->value('id');
        $this->service = app(TransfertStockService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Demande ───────────────────────────────────────────────────────────────

    public function test_demande_numerotee_avec_lignes_et_journal(): void
    {
        $transfert = $this->demande(4);

        $this->assertStringStartsWith('TS-', $transfert->numero);
        $this->assertSame(StatutTransfertStock::DEMANDE, $transfert->statut);
        $ligne = $transfert->lignes()->sole();
        $this->assertSame(4, $ligne->qte_demandee);
        $this->assertSame('Pneu 185', $ligne->libelle_snapshot);
        $this->assertSame(0, StockReservation::count(), 'Une demande ne réserve rien.');
        $this->assertTrue(AuditLog::where('auditable_id', $transfert->id)->exists());
    }

    public function test_demande_refusee_hors_perimetre_du_site_de_depart(): void
    {
        $this->assertErreur('site_source_id', fn () => $this->service->creer($this->responsableMatoto, $this->saisie(2)));
    }

    public function test_demande_refusee_vers_le_meme_site(): void
    {
        $saisie = $this->saisie(2);
        $saisie['site_destination_id'] = $this->kaloum->id;

        $this->assertErreur('site_destination_id', fn () => $this->service->creer($this->responsableKaloum, $saisie));
    }

    public function test_demande_refusee_sans_permission(): void
    {
        $lecteur = $this->utilisateur('lecteur', $this->kaloum);

        $this->assertErreur('permission', fn () => $this->service->creer($lecteur, $this->saisie(2)));
    }

    public function test_demande_refusee_pour_un_produit_d_une_autre_organisation(): void
    {
        $autreOrg = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($autreOrg->id);
        $etranger = $this->produit('Pneu étranger', 0, null, $autreOrg);
        $saisie = $this->saisie(2);
        $saisie['lignes'][0]['variante_id'] = $etranger->variantePrincipale()->value('id');

        $this->assertErreur('lignes.0.variante_id', fn () => $this->service->creer($this->responsableKaloum, $saisie));
    }

    public function test_demande_refusee_pour_un_utilisateur_rattache_a_aucun_site(): void
    {
        $sansSite = $this->utilisateur('gestionnaire_stock', null);

        $this->assertErreur('site_source_id', fn () => $this->service->creer($sansSite, $this->saisie(2)));
        $this->assertSame([], $this->service->sitesEcriture($sansSite));
    }

    public function test_demande_refusee_pour_un_produit_fabrique(): void
    {
        $eau = $this->produit('Pack eau 1,5 L', 50, null);
        $eau->updateQuietly(['produit_type_id' => ProduitType::where('organization_id', $this->org->id)->where('code', 'fabricable')->value('id')]);
        $saisie = $this->saisie(5);
        $saisie['lignes'][0]['variante_id'] = $eau->variantePrincipale()->value('id');

        $this->assertErreur('lignes.0.variante_id', fn () => $this->service->creer($this->responsableKaloum, $saisie));
    }

    public function test_modification_possible_avant_validation_seulement(): void
    {
        $transfert = $this->demande(2);
        $this->service->modifier($transfert, $this->responsableKaloum, $this->saisie(5));
        $this->assertSame(5, $transfert->lignes()->sole()->qte_demandee);

        $this->service->valider($transfert, $this->responsableKaloum);
        $this->assertErreur('transfert', fn () => $this->service->modifier($transfert, $this->responsableKaloum, $this->saisie(3)));
    }

    // ── Validation ────────────────────────────────────────────────────────────

    public function test_validation_reserve_au_site_de_depart(): void
    {
        $transfert = $this->service->valider($this->demande(4), $this->responsableKaloum);

        $this->assertSame(StatutTransfertStock::VALIDE, $transfert->statut);
        $reservation = StockReservation::sole();
        $this->assertSame($this->kaloum->id, $reservation->site_id);
        $this->assertSame(4, (int) $reservation->quantite);
        $this->assertSame(TransfertStockLigne::class, $reservation->source_type);
        $this->assertSame(4, $transfert->lignes()->sole()->qte_validee);
    }

    public function test_validation_refusee_si_le_disponible_manque(): void
    {
        $transfert = $this->demande(11);

        $this->expectException(ValidationException::class);
        $this->service->valider($transfert, $this->responsableKaloum);
    }

    public function test_validation_refusee_au_site_destinataire(): void
    {
        $transfert = $this->demande(2);

        $this->assertErreur('site', fn () => $this->service->valider($transfert, $this->responsableMatoto));
    }

    // ── Expédition ────────────────────────────────────────────────────────────

    public function test_expedition_complete_sort_du_site_et_passe_en_transit(): void
    {
        $transfert = $this->valide(4);
        $ligne = $transfert->lignes()->sole();

        $this->service->expedier($transfert, $this->responsableKaloum, [$ligne->id => 4], '2026-12-19', null);

        $this->assertSame(StatutTransfertStock::EXPEDIE, $transfert->fresh()->statut);
        $this->assertSame(6, $this->stock($this->kaloum));
        $this->assertSame(4, ValorisationStockService::quantiteEnTransit($this->variante, $this->org->id));
        $this->assertSame(StatutReservationStock::CONSOMMEE, StockReservation::sole()->statut);
        $ligne->refresh();
        $this->assertSame(4, $ligne->qte_expediee);
        $this->assertSame('1000.0000', (string) $ligne->valeur_unitaire);
        $this->assertNotNull($ligne->mouvement_sortie_id);

        $valorisation = VarianteValorisation::where('produit_variante_id', $this->variante)->sole();
        $this->assertSame(10, (int) $valorisation->quantite, 'Le transit reste valorisé.');
        $this->assertRapprochementSansEcart();
    }

    public function test_expedition_partielle_exige_un_motif_et_libere_le_reliquat(): void
    {
        $transfert = $this->valide(4);
        $ligne = $transfert->lignes()->sole();

        $this->assertErreur('motif_reliquat', fn () => $this->service->expedier($transfert, $this->responsableKaloum, [$ligne->id => 3], '2026-12-19', ''));

        $this->service->expedier($transfert, $this->responsableKaloum, [$ligne->id => 3], '2026-12-19', 'Un pneu abîmé au chargement');

        $this->assertSame(7, $this->stock($this->kaloum));
        $this->assertSame('Un pneu abîmé au chargement', $transfert->fresh()->motif_reliquat);
        $this->assertSame(0, StockReservation::where('statut', StatutReservationStock::ACTIVE)->count());
        $this->assertSame(3, ValorisationStockService::quantiteEnTransit($this->variante, $this->org->id));
    }

    public function test_expedition_refuse_une_quantite_superieure_a_la_quantite_validee_ou_nulle(): void
    {
        $transfert = $this->valide(4);
        $ligne = $transfert->lignes()->sole();

        $this->assertErreur("quantites.{$ligne->id}", fn () => $this->service->expedier($transfert, $this->responsableKaloum, [$ligne->id => 5], '2026-12-19', null));
        $this->assertErreur('quantites', fn () => $this->service->expedier($transfert, $this->responsableKaloum, [$ligne->id => 0], '2026-12-19', 'Rien'));
        $this->assertSame(StatutTransfertStock::VALIDE, $transfert->fresh()->statut);
    }

    // ── Réception ─────────────────────────────────────────────────────────────

    public function test_reception_complete_par_le_site_destinataire(): void
    {
        $transfert = $this->expedie(4);
        $ligne = $transfert->lignes()->sole();

        $this->service->receptionner($transfert, $this->responsableMatoto, [$ligne->id => 4], [], '2026-12-20');

        $this->assertSame(StatutTransfertStock::RECU, $transfert->fresh()->statut);
        $this->assertSame(4, $this->stock($this->matoto));
        $this->assertSame(0, ValorisationStockService::quantiteEnTransit($this->variante, $this->org->id));
        $this->assertSame(10, (int) VarianteValorisation::where('produit_variante_id', $this->variante)->value('quantite'));
        $this->assertRapprochementSansEcart();
    }

    public function test_reception_refusee_hors_du_site_destinataire(): void
    {
        $transfert = $this->expedie(4);
        $ligne = $transfert->lignes()->sole();

        $this->assertErreur('site', fn () => $this->service->receptionner($transfert, $this->responsableKaloum, [$ligne->id => 4], [], '2026-12-20'));
    }

    public function test_reception_avec_ecart_exige_un_motif_et_constate_la_perte(): void
    {
        $transfert = $this->expedie(4);
        $ligne = $transfert->lignes()->sole();

        $this->assertErreur("motifs.{$ligne->id}", fn () => $this->service->receptionner($transfert, $this->responsableMatoto, [$ligne->id => 3], [], '2026-12-20'));

        $this->service->receptionner($transfert, $this->responsableMatoto, [$ligne->id => 3], [$ligne->id => 'Un pneu volé en route'], '2026-12-20');

        $this->assertSame(3, $this->stock($this->matoto));
        $this->assertSame(0, ValorisationStockService::quantiteEnTransit($this->variante, $this->org->id));
        $valorisation = VarianteValorisation::where('produit_variante_id', $this->variante)->sole();
        $this->assertSame(9, (int) $valorisation->quantite, 'La quantité non reçue sort de la valorisation.');
        $this->assertSame('Un pneu volé en route', $ligne->fresh()->motif_ecart);
        $this->assertRapprochementSansEcart();
    }

    public function test_reception_a_zero_d_une_variante_valorisee_laisse_un_mouvement_de_perte(): void
    {
        $transfert = $this->expedie(2);
        $ligne = $transfert->lignes()->sole();

        $this->service->receptionner($transfert, $this->responsableMatoto, [$ligne->id => 0], [$ligne->id => 'Colis perdu'], '2026-12-20');

        $mouvement = MouvementStock::find($ligne->fresh()->mouvement_entree_id);
        $this->assertNotNull($mouvement);
        $this->assertSame(0, (int) $mouvement->quantite);
        $this->assertSame(8, (int) VarianteValorisation::where('produit_variante_id', $this->variante)->value('quantite'));
    }

    public function test_reception_refusee_avant_la_date_d_expedition(): void
    {
        $transfert = $this->expedie(2);
        $ligne = $transfert->lignes()->sole();

        $this->assertErreur('date_reception', fn () => $this->service->receptionner($transfert, $this->responsableMatoto, [$ligne->id => 2], [], '2026-12-18'));
    }

    // ── Clôture non reçu et annulation ────────────────────────────────────────

    public function test_cloture_non_recu_retire_le_transit_en_perte(): void
    {
        $transfert = $this->expedie(3);

        $this->assertErreur('motif', fn () => $this->service->cloturerNonRecu($transfert, $this->responsableKaloum, '  '));
        $this->service->cloturerNonRecu($transfert, $this->responsableKaloum, 'Camion accidenté, chargement détruit');

        $transfert->refresh();
        $this->assertSame(StatutTransfertStock::NON_RECU, $transfert->statut);
        $this->assertSame(0, ValorisationStockService::quantiteEnTransit($this->variante, $this->org->id));
        $this->assertSame(7, (int) VarianteValorisation::where('produit_variante_id', $this->variante)->value('quantite'));
        $this->assertSame(0, $this->stock($this->matoto));
        $this->assertRapprochementSansEcart();
    }

    public function test_annulation_d_un_transfert_valide_libere_la_reservation(): void
    {
        $transfert = $this->valide(4);

        $this->service->annuler($transfert, $this->responsableKaloum, 'Besoin couvert par un achat');

        $this->assertSame(StatutTransfertStock::ANNULE, $transfert->fresh()->statut);
        $this->assertSame(StatutReservationStock::LIBEREE, StockReservation::sole()->statut);
        $this->assertSame(10, $this->stock($this->kaloum));
    }

    public function test_annulation_refusee_apres_expedition(): void
    {
        $transfert = $this->expedie(2);

        $this->assertErreur('transfert', fn () => $this->service->annuler($transfert, $this->responsableKaloum, 'Trop tard'));
    }

    // ── Historique, actions, isolation ────────────────────────────────────────

    public function test_historique_affiche_le_motif_transfert_de_stock_avec_le_numero(): void
    {
        $transfert = $this->expedie(2);

        $mouvements = MouvementStock::where('source_type', TransfertStockLigne::class)->get();
        MouvementStockMotifService::annoter($mouvements);

        $this->assertSame(MouvementStockMotifService::KEY_TRANSFERT_STOCK, $mouvements->first()->motif_type);
        $this->assertStringContainsString($transfert->numero, $mouvements->first()->motif_label);
    }

    public function test_actions_possibles_selon_le_site_et_l_etape(): void
    {
        $transfert = $this->expedie(2);

        $this->assertTrue($this->service->actionsPossibles($transfert, $this->responsableMatoto)['receptionner']);
        $this->assertFalse($this->service->actionsPossibles($transfert, $this->responsableKaloum)['receptionner']);
        $this->assertTrue($this->service->actionsPossibles($transfert, $this->responsableKaloum)['cloturer']);
        $this->assertFalse($this->service->actionsPossibles($transfert, $this->responsableKaloum)['annuler']);
    }

    public function test_un_utilisateur_d_une_autre_organisation_ne_peut_pas_agir(): void
    {
        $transfert = $this->demande(2);
        $autreOrg = Organization::factory()->create();
        $intrus = $this->utilisateur('gestionnaire_stock', Site::factory()->for($autreOrg)->create(), $autreOrg);

        $this->expectException(ModelNotFoundException::class);
        $this->service->valider($transfert, $intrus);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function utilisateur(string $role, ?Site $site, ?Organization $org = null): User
    {
        $user = User::factory()->create(['organization_id' => ($org ?? $this->org)->id]);
        $user->assignRole($role);
        if ($site) {
            $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);
        }

        return $user;
    }

    private function produit(string $nom, int $stock, ?float $cump, ?Organization $org = null): Produit
    {
        $org ??= $this->org;
        $produit = app(ProduitService::class)->creer([
            'organization_id' => $org->id,
            'nom' => $nom,
            'produit_type_id' => ProduitType::where('organization_id', $org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);
        $variante = $produit->variantePrincipale()->first();
        if ($stock > 0) {
            VarianteStock::create([
                'organization_id' => $org->id,
                'produit_variante_id' => $variante->id,
                'site_id' => $this->kaloum->id,
                'qte_stock' => $stock,
            ]);
        }
        if ($cump !== null) {
            ValorisationStockService::ouvrir($variante, (string) $cump, 'Inventaire initial', 'Inventaire du 01/12', $stock, $this->responsableKaloum);
        }

        return $produit;
    }

    private function saisie(int $quantite): array
    {
        return [
            'site_source_id' => $this->kaloum->id,
            'site_destination_id' => $this->matoto->id,
            'lignes' => [['variante_id' => $this->variante, 'quantite' => $quantite]],
        ];
    }

    private function demande(int $quantite): TransfertStock
    {
        return $this->service->creer($this->responsableKaloum, $this->saisie($quantite));
    }

    private function valide(int $quantite): TransfertStock
    {
        return $this->service->valider($this->demande($quantite), $this->responsableKaloum);
    }

    private function expedie(int $quantite): TransfertStock
    {
        $transfert = $this->valide($quantite);
        $ligne = $transfert->lignes()->sole();

        return $this->service->expedier($transfert, $this->responsableKaloum, [$ligne->id => $quantite], '2026-12-19', null);
    }

    private function stock(Site $site): int
    {
        return (int) VarianteStock::where('produit_variante_id', $this->variante)->where('site_id', $site->id)->value('qte_stock');
    }

    private function assertRapprochementSansEcart(): void
    {
        $this->assertSame([], app(RapprochementValorisationService::class)->rapprocher($this->org->id)->flatMap(fn ($l) => $l['ecarts'])->all());
    }

    private function assertErreur(string $cle, callable $action): void
    {
        try {
            $action();
            $this->fail("Une erreur de validation sur « {$cle} » était attendue.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($cle, $e->errors(), 'Erreurs reçues : '.json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
        }
    }
}
