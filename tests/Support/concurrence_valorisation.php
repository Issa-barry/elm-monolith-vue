<?php

/**
 * Sous-processus de Tests\Feature\Stock\ValorisationConcurrenceTest : UN mouvement de stock passé par
 * MouvementStockService::appliquer(), sur SA propre connexion MySQL (`mysql_testing`), pendant qu'un
 * autre mouvement ou une ouverture de valorisation s'exécute dans le processus du test. Jamais lancé
 * à la main : il écrit dans la base de test de concurrence.
 *
 * Arguments : dossier de synchronisation. L'ordre est lu dans {dossier}/ordre.json :
 *  - type (entree|sortie), variante_id, site_id, organization_id, quantite, cout (achat si renseigné) ;
 *  - attente_apres_stock_ms : pause après la mise à jour du stock du site, verrou du site tenu
 *    (signal « b_stock_ecrit ») ; la pause s'arrête dès que le fichier « a_fini » existe ;
 *  - attente_apres_valorisation_ms : pause après la mise à jour de la valorisation, verrou tenu
 *    (signal « b_valorisation_ecrite »).
 */

use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Services\MouvementStockService;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

[, $dossier] = $argv;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config(['database.default' => 'mysql_testing']);

try {
    $ordre = json_decode((string) file_get_contents("{$dossier}/ordre.json"), true, flags: JSON_THROW_ON_ERROR);
    DB::connection()->getPdo();

    $pause = function (int $ms, string $signal) use ($dossier) {
        file_put_contents("{$dossier}/{$signal}", '1');
        $limite = microtime(true) + $ms / 1000;
        while (! file_exists("{$dossier}/a_fini") && microtime(true) < $limite) {
            usleep(5000);
        }
    };

    if (($ordre['attente_apres_stock_ms'] ?? 0) > 0) {
        VarianteStock::updated(fn () => $pause($ordre['attente_apres_stock_ms'], 'b_stock_ecrit'));
    }
    if (($ordre['attente_apres_valorisation_ms'] ?? 0) > 0) {
        VarianteValorisation::updated(fn () => $pause($ordre['attente_apres_valorisation_ms'], 'b_valorisation_ecrite'));
    }

    file_put_contents("{$dossier}/b_pret", '1');
    $limite = microtime(true) + 120;
    while (! file_exists("{$dossier}/go") && microtime(true) < $limite) {
        usleep(1000);
    }

    DB::transaction(fn () => MouvementStockService::appliquer(
        varianteId: $ordre['variante_id'],
        siteId: $ordre['site_id'],
        orgId: $ordre['organization_id'],
        type: $ordre['type'],
        quantite: $ordre['quantite'],
        sourceType: 'concurrence-test',
        sourceId: $ordre['source_id'],
        valorisation: isset($ordre['cout']) ? ContexteValorisation::achat($ordre['cout']) : null,
    ));
} catch (Throwable $e) {
    file_put_contents("{$dossier}/b_erreur", get_class($e).' : '.$e->getMessage());
} finally {
    file_put_contents("{$dossier}/b_fini", '1');
}
