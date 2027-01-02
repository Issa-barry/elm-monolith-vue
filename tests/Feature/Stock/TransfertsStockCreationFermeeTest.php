<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutTransfertStock;
use App\Models\ProduitType;
use App\Models\TransfertStock;
use App\Models\User;
use App\Models\VarianteStock;
use App\Services\ProduitService;
use App\Services\Stock\TransfertStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\Concerns\PrepareTransfertsStock;
use Tests\TestCase;

/**
 * Création des transferts de stock fermée (ADR 0084, lot 0, TRS-014) : refus pour tous les rôles,
 * super administrateur compris, alors que les transferts existants se consultent, se terminent ou
 * s'annulent normalement.
 */
class TransfertsStockCreationFermeeTest extends TestCase
{
    use PrepareTransfertsStock;
    use RefreshDatabase;

    private User $gestionnaire;

    private string $variante;

    protected function setUp(): void
    {
        parent::setUp();
        $reglageLivre = config('stock.creation_transferts_stock');
        $this->assertFalse($reglageLivre, 'La création est livrée fermée.');
        $this->preparerTransferts();

        $this->gestionnaire = $this->utilisateur('gestionnaire_stock', $this->kaloum);
        $produit = app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => 'Pneu 185',
            'produit_type_id' => ProduitType::where('organization_id', $this->org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);
        $this->variante = $produit->variantePrincipale()->value('id');
        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->variante,
            'site_id' => $this->kaloum->id,
            'qte_stock' => 10,
        ]);
    }

    public function test_creation_refusee_avec_la_permission(): void
    {
        $this->fermer();

        $this->assertCreationRefusee($this->gestionnaire);
    }

    public function test_creation_refusee_au_super_administrateur(): void
    {
        $this->fermer();
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web'])->givePermissionTo(self::TOUTES);
        $superAdmin = $this->utilisateur('super_admin', $this->kaloum);
        $this->assertTrue($superAdmin->isSuperAdmin());

        $this->assertCreationRefusee($superAdmin);
    }

    public function test_le_service_refuse_aussi_la_creation(): void
    {
        $this->fermer();

        try {
            app(TransfertStockService::class)->creer($this->gestionnaire, $this->saisie());
            $this->fail('La création devait être refusée.');
        } catch (ValidationException $e) {
            $this->assertSame([TransfertStockService::MESSAGE_CREATION_FERMEE], $e->errors()['permission']);
        }
        $this->assertSame(0, TransfertStock::count());
    }

    public function test_un_transfert_existant_se_modifie_et_se_termine(): void
    {
        $transfert = $this->transfertExistant();
        $url = "/backoffice/stock/transferts/{$transfert->id}";

        $this->actingAs($this->gestionnaire)->get('/backoffice/stock/transferts')->assertOk();
        $this->actingAs($this->gestionnaire)->get("{$url}/edit")->assertOk();
        $this->actingAs($this->gestionnaire)->put($url, $this->saisie(3))->assertSessionHasNoErrors();
        $this->actingAs($this->gestionnaire)->patch("{$url}/valider")->assertSessionHasNoErrors();
        $ligne = $transfert->lignes()->sole();
        $this->actingAs($this->gestionnaire)
            ->patch("{$url}/expedier", ['date_expedition' => '2026-12-19', 'quantites' => [$ligne->id => 3]])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->utilisateur('gestionnaire_stock', $this->matoto))
            ->patch("{$url}/receptionner", ['date_reception' => '2026-12-19', 'quantites' => [$ligne->id => 3]])
            ->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfertStock::RECU, $transfert->fresh()->statut);
        $this->assertSame(3, (int) VarianteStock::where('site_id', $this->matoto->id)->value('qte_stock'));
    }

    public function test_un_transfert_valide_s_annule_et_libere_ses_reservations(): void
    {
        $transfert = $this->transfertExistant();
        $url = "/backoffice/stock/transferts/{$transfert->id}";
        $this->actingAs($this->gestionnaire)->patch("{$url}/valider")->assertSessionHasNoErrors();
        $this->assertSame(2, $this->reserve());

        $this->actingAs($this->gestionnaire)->patch("{$url}/annuler", ['motif' => 'Circuit retiré'])->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfertStock::ANNULE, $transfert->fresh()->statut);
        $this->assertSame(0, $this->reserve());
    }

    private function assertCreationRefusee(User $user): void
    {
        $this->actingAs($user)->get('/backoffice/stock/transferts/create')->assertForbidden();
        $this->actingAs($user)
            ->post('/backoffice/stock/transferts', $this->saisie())
            ->assertSessionHasErrors(['permission' => TransfertStockService::MESSAGE_CREATION_FERMEE]);
        $this->assertSame(0, TransfertStock::count());
    }

    /** Transfert créé avant la fermeture. */
    private function transfertExistant(): TransfertStock
    {
        $transfert = app(TransfertStockService::class)->creer($this->gestionnaire, $this->saisie());
        $this->fermer();

        return $transfert;
    }

    private function fermer(): void
    {
        config(['stock.creation_transferts_stock' => false]);
    }

    private function reserve(): int
    {
        return (int) VarianteStock::where('site_id', $this->kaloum->id)->value('qte_reservee');
    }

    private function saisie(int $quantite = 2): array
    {
        return [
            'site_source_id' => $this->kaloum->id,
            'site_destination_id' => $this->matoto->id,
            'lignes' => [['variante_id' => $this->variante, 'quantite' => $quantite]],
        ];
    }
}
