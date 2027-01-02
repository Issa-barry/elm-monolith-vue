<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\Personne;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TransfertStock;
use App\Models\UserAuthIdentity;
use App\Services\Stock\TransfertStockService;
use Illuminate\Database\Seeder;

/**
 * E2E uniquement : appelé par DatabaseSeeder seulement quand APP_ENV=e2e. La création de transferts
 * de stock est fermée (ADR 0084, lot 0) : ces demandes représentent les transferts créés avant la
 * fermeture, que tests/e2e/stock-transferts.spec.ts mène jusqu'à la réception. Deux demandes : un
 * nouvel essai du test en CI en trouve toujours une intacte. Idempotent.
 */
class TransfertsStockE2eSeeder extends Seeder
{
    private const TELEPHONE_ADMIN = '+33758855039';

    private const PRODUIT = 'Rouleau';

    private const DEMANDES = 2;

    public function run(TransfertStockService $service): void
    {
        $org = Organization::where('slug', 'elm')->first();
        $admin = UserAuthIdentity::resoudre(UserAuthIdentity::TYPE_TELEPHONE, Personne::normaliserTelephone(self::TELEPHONE_ADMIN));
        if (! $org || ! $admin || TransfertStock::where('organization_id', $org->id)->exists()) {
            return;
        }

        $sites = Site::where('organization_id', $org->id)->actives()->orderBy('nom')->limit(2)->pluck('id');
        $variante = Produit::where('organization_id', $org->id)->where('nom', 'like', self::PRODUIT.'%')
            ->firstOrFail()->variantePrincipale()->value('id');

        $reglage = config('stock.creation_transferts_stock');
        config(['stock.creation_transferts_stock' => true]);
        try {
            for ($i = 0; $i < self::DEMANDES; $i++) {
                $service->creer($admin, [
                    'site_source_id' => $sites[0],
                    'site_destination_id' => $sites[1],
                    'lignes' => [['variante_id' => $variante, 'quantite' => 1]],
                ]);
            }
        } finally {
            config(['stock.creation_transferts_stock' => $reglage]);
        }
    }
}
