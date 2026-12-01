<?php

namespace Tests\Unit;

use App\Models\CommandeVenteLigne;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\User;
use App\Models\VarianteStock;
use App\Services\MouvementStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Couvre le point d'entrée unique de mutation du stock (correctif du 23/08/2026 : suppression
 * du clamp silencieux `max(0, $stockAvant + $delta)`). Règle invariante testée ici :
 * stock_apres = stock_avant + delta, TOUJOURS — une sortie qui dépasse le disponible est soit
 * refusée en entier (aucun mouvement créé, stock inchangé), soit appliquée en entier (stock
 * autorisé à devenir négatif) — jamais un clamp partiel qui rendrait le mouvement enregistré
 * incohérent avec le solde réel.
 */
class MouvementStockServiceTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $site;

    private User $user;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->site = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Site Test',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $this->user = User::factory()->create(['organization_id' => $this->org->id]);
        $produit = $this->makeProduitAvecVariante($this->org, ['nom' => 'Produit Test']);
        $this->varianteId = $produit->variantePrincipale()->first()->id;
    }

    private function seedStock(int $qte): void
    {
        VarianteStock::updateOrCreate(
            ['produit_variante_id' => $this->varianteId, 'site_id' => $this->site->id],
            ['organization_id' => $this->org->id, 'qte_stock' => $qte],
        );
    }

    public function test_sortie_dans_la_limite_du_stock_est_appliquee_entierement(): void
    {
        $this->seedStock(100);

        $mouvement = MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            type: 'sortie',
            quantite: 100,
            userId: $this->user->id,
        );

        $this->assertSame(100, $mouvement->stock_avant);
        $this->assertSame(0, $mouvement->stock_apres);
        $this->assertSame(0, VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $this->site->id)->value('qte_stock'));
    }

    public function test_sortie_superieure_au_stock_est_refusee_par_defaut(): void
    {
        $this->seedStock(3);

        try {
            MouvementStockService::appliquer(
                varianteId: $this->varianteId,
                siteId: $this->site->id,
                orgId: $this->org->id,
                type: 'sortie',
                quantite: 5,
                userId: $this->user->id,
            );
            $this->fail('Une ValidationException était attendue.');
        } catch (ValidationException $e) {
            // attendu
        }

        // Refusée EN ENTIER : aucun mouvement créé, stock strictement inchangé — jamais un
        // clamp qui appliquerait une partie du delta (cf. bug audit du 23/08/2026).
        $this->assertSame(3, VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $this->site->id)->value('qte_stock'));
        $this->assertSame(0, MouvementStock::where('produit_variante_id', $this->varianteId)->count());
    }

    public function test_sortie_superieure_au_stock_est_appliquee_entierement_si_allow_negative(): void
    {
        $this->seedStock(3);

        $mouvement = MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            type: 'sortie',
            quantite: 5,
            userId: $this->user->id,
            allowNegative: true,
        );

        // La quantité DEMANDÉE est appliquée en entier, jamais réduite silencieusement.
        $this->assertSame(5, $mouvement->quantite);
        $this->assertSame(3, $mouvement->stock_avant);
        $this->assertSame(-2, $mouvement->stock_apres);
        $this->assertSame(-2, VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $this->site->id)->value('qte_stock'));
    }

    public function test_entree_sur_stock_negatif_reste_mathematiquement_correcte(): void
    {
        $this->seedStock(-250);

        // Un réapprovisionnement (réception achat/production/transfert) ne doit jamais
        // artificiellement remettre le stock à 0 avant d'appliquer l'entrée.
        $mouvement = MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            type: 'entree',
            quantite: 1000,
            userId: $this->user->id,
        );

        $this->assertSame(-250, $mouvement->stock_avant);
        $this->assertSame(750, $mouvement->stock_apres);
        $this->assertSame(750, VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $this->site->id)->value('qte_stock'));
    }

    /**
     * Invariant central du correctif : stock_apres = stock_avant + delta, quel que soit le
     * signe du résultat — jamais borné à 0. Garde-fou explicite contre le retour du clamp.
     *
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    public static function stockAvantDeltaProvider(): array
    {
        return [
            'positif vers positif' => [100, -30, 70],
            'positif vers zero exact' => [50, -50, 0],
            'positif vers negatif' => [3, -5, -2],
            'zero vers negatif' => [0, -20, -20],
            'negatif vers plus negatif' => [-10, -15, -25],
            'negatif vers positif (reapprovisionnement)' => [-250, 1000, 750],
        ];
    }

    #[DataProvider('stockAvantDeltaProvider')]
    public function test_stock_apres_est_toujours_stock_avant_plus_delta(int $stockAvant, int $delta, int $stockApresAttendu): void
    {
        $this->seedStock($stockAvant);

        $mouvement = MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            type: $delta >= 0 ? 'entree' : 'sortie',
            quantite: abs($delta),
            userId: $this->user->id,
            allowNegative: true,
        );

        $this->assertSame($stockAvant, $mouvement->stock_avant);
        $this->assertSame($stockApresAttendu, $mouvement->stock_apres);
        $this->assertSame($stockAvant + $delta, $mouvement->stock_apres);
    }

    /**
     * `date` (date métier de l'opération) est optionnel côté service — tous les appelants
     * automatiques existants (vente, transfert, réception) ne le renseignent jamais et doivent
     * continuer à fonctionner sans changement : le service retombe sur la date du jour.
     */
    public function test_appliquer_sans_date_utilise_la_date_du_jour(): void
    {
        $this->seedStock(10);

        $mouvement = MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            type: 'entree',
            quantite: 5,
            userId: $this->user->id,
        );

        $this->assertSame(now()->toDateString(), $mouvement->date->toDateString());
    }

    /**
     * L'ajustement manuel (seul appelant à exposer ce choix à l'utilisateur, cf.
     * AjusterStockProduitController) peut fournir une date métier explicite, distincte
     * d'aujourd'hui — persistée telle quelle, sans jamais affecter stock_avant/stock_apres.
     */
    public function test_appliquer_avec_date_explicite_la_persiste_telle_quelle(): void
    {
        $this->seedStock(10);
        $hier = now()->subDay()->toDateString();

        $mouvement = MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            type: 'entree',
            quantite: 5,
            userId: $this->user->id,
            date: $hier,
        );

        $this->assertSame($hier, $mouvement->date->toDateString());
        $this->assertSame(10, $mouvement->stock_avant);
        $this->assertSame(15, $mouvement->stock_apres);
    }

    /**
     * Correctif du 25/08/2026 : mouvements_stock.created_by est passé de cascadeOnDelete() à
     * nullOnDelete() — supprimer un compte utilisateur ne doit plus effacer son historique de
     * mouvements de stock (contraire au principe d'immuabilité du journal, cf. docblock de
     * classe). User::delete() est un hard delete (pas de SoftDeletes sur ce modèle) : la
     * contrainte FK s'applique donc réellement à chaque suppression de compte.
     */
    public function test_supprimer_un_utilisateur_conserve_lhistorique_des_mouvements_de_stock(): void
    {
        $this->seedStock(100);

        $mouvement = MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            type: 'sortie',
            quantite: 10,
            userId: $this->user->id,
        );

        $this->user->delete();

        $this->assertDatabaseHas('mouvements_stock', [
            'id' => $mouvement->id,
            'created_by' => null,
        ]);
    }

    // ── Annulation d'un mouvement (correctif du 30/11/2026) ───────────────────

    private function sortir(int $quantite, string $sourceId): MouvementStock
    {
        MouvementStockService::sortirStock(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            quantite: $quantite,
            sourceType: CommandeVenteLigne::class,
            sourceId: $sourceId,
            userId: $this->user->id,
            allowNegative: true,
        );

        return MouvementStock::where('source_id', $sourceId)->where('type', 'sortie')->firstOrFail();
    }

    private function annulerSortie(string $sourceId): void
    {
        MouvementStockService::annulerSortieStock(CommandeVenteLigne::class, $sourceId, $this->site->id);
    }

    /** Appelle directement la méthode privée commune à toutes les annulations. */
    private function annulerMouvement(MouvementStock $mouvement): void
    {
        (new ReflectionMethod(MouvementStockService::class, 'annulerMouvement'))->invoke(null, $mouvement);
    }

    private function stock(): int
    {
        return (int) VarianteStock::where('produit_variante_id', $this->varianteId)
            ->where('site_id', $this->site->id)
            ->value('qte_stock');
    }

    private function assertContreMouvementExact(MouvementStock $origine, int $stockAvant, int $stockApres): void
    {
        $contre = $origine->fresh()->annulePar;

        $this->assertNotNull($contre);
        $this->assertNotSame($origine->type, $contre->type);
        $this->assertSame($origine->quantite, $contre->quantite);
        $this->assertSame($stockAvant, $contre->stock_avant);
        $this->assertSame($stockApres, $contre->stock_apres);
        $this->assertSame(
            $contre->type === 'entree' ? $contre->quantite : -$contre->quantite,
            $contre->stock_apres - $contre->stock_avant,
        );
        $this->assertSame($stockApres, $this->stock());
    }

    /**
     * Stock juste avant l'annulation, quantité de la sortie annulée, stock attendu ensuite.
     *
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    public static function annulationSortieProvider(): array
    {
        return [
            'negatif reste negatif (-5 + 3)' => [-5, 3, -2],
            'negatif vers zero exact' => [-3, 3, 0],
            'negatif vers positif' => [-5, 8, 3],
            'stock nul' => [0, 3, 3],
            'stock positif' => [10, 3, 13],
        ];
    }

    #[DataProvider('annulationSortieProvider')]
    public function test_annuler_une_sortie_rend_exactement_la_quantite(int $stockAvant, int $quantite, int $attendu): void
    {
        $this->seedStock($stockAvant + $quantite);
        $sourceId = (string) Str::ulid();
        $sortie = $this->sortir($quantite, $sourceId);
        $this->assertSame($stockAvant, $this->stock());

        $this->annulerSortie($sourceId);

        $this->assertContreMouvementExact($sortie, $stockAvant, $attendu);
    }

    /**
     * Stock juste avant l'annulation, quantité de l'entrée annulée, stock attendu ensuite.
     *
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    public static function annulationEntreeProvider(): array
    {
        return [
            'stock positif suffisant' => [10, 3, 7],
            'stock positif vers zero exact' => [3, 3, 0],
            'stock positif insuffisant' => [2, 3, -1],
            'stock nul' => [0, 3, -3],
            'stock negatif' => [-5, 3, -8],
        ];
    }

    #[DataProvider('annulationEntreeProvider')]
    public function test_annuler_une_entree_retire_exactement_la_quantite(int $stockAvant, int $quantite, int $attendu): void
    {
        $this->seedStock($stockAvant - $quantite);
        $entree = MouvementStockService::appliquer(
            varianteId: $this->varianteId,
            siteId: $this->site->id,
            orgId: $this->org->id,
            type: 'entree',
            quantite: $quantite,
            sourceType: TransfertLigne::class,
            sourceId: (string) Str::ulid(),
            userId: $this->user->id,
        );
        $this->assertSame($stockAvant, $this->stock());

        $this->annulerMouvement($entree);

        $this->assertContreMouvementExact($entree, $stockAvant, $attendu);
    }

    public function test_annulations_successives_sur_stock_negatif_reviennent_au_stock_initial(): void
    {
        $this->seedStock(1);
        $sources = [(string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()];
        $sorties = [
            $this->sortir(4, $sources[0]),
            $this->sortir(3, $sources[1]),
            $this->sortir(2, $sources[2]),
        ];
        $this->assertSame(-8, $this->stock());

        $this->annulerSortie($sources[0]);
        $this->assertContreMouvementExact($sorties[0], -8, -4);
        $this->annulerSortie($sources[1]);
        $this->assertContreMouvementExact($sorties[1], -4, -1);
        $this->annulerSortie($sources[2]);
        $this->assertContreMouvementExact($sorties[2], -1, 1);

        $this->assertSame(1, (int) Produit::where('organization_id', $this->org->id)->value('qte_stock'));
    }

    public function test_annuler_deux_fois_la_meme_sortie_ne_change_le_stock_quune_fois(): void
    {
        $this->seedStock(-2);
        $sourceId = (string) Str::ulid();
        $sortie = $this->sortir(3, $sourceId);

        $this->annulerSortie($sourceId);
        $this->annulerSortie($sourceId);

        $this->assertContreMouvementExact($sortie, -5, -2);
        $this->assertSame(2, MouvementStock::where('source_id', $sourceId)->count());
    }

    /**
     * Le mouvement a été lu avant qu'une autre requête ne l'annule : son annule_par_id en mémoire
     * est encore null. Il est relu sous le verrou, et la seconde annulation ne fait rien.
     */
    public function test_annuler_un_mouvement_lu_avant_son_annulation_ne_fait_rien(): void
    {
        $this->seedStock(13);
        $sourceId = (string) Str::ulid();
        $perime = $this->sortir(3, $sourceId);

        $this->annulerSortie($sourceId);
        $this->assertNull($perime->annule_par_id);
        $this->annulerMouvement($perime);

        $this->assertSame(13, $this->stock());
        $this->assertSame(2, MouvementStock::where('source_id', $sourceId)->count());
    }
}
