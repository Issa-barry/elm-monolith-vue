<?php

/**
 * Sous-processus de Tests\Feature\Stock\SortiesStockIdempotenceConcurrenceTest : UNE opération de
 * sortie de stock (demande, validation, remise, annulation ou retour) passée par SortieStockService,
 * avec une clé d'idempotence, sur SA propre connexion MySQL (`mysql_testing`), pendant que le
 * processus du test envoie la même opération avec la même clé. Jamais lancé à la main : il écrit dans
 * la base temporaire désignée par DB_TESTING_CONCURRENCY_DATABASE, héritée du test.
 *
 * Arguments : dossier de synchronisation. L'ordre est lu dans {dossier}/ordre.json :
 *  - action (creer|valider|remettre|annuler|retourner), user_id, sortie_id, cle, parametres
 *    (empreinte), donnees (saisie de la demande, date, motif, ligne et quantité du retour) ;
 *  - attente_ms : pause après l'écriture de l'historique de l'opération, transaction ouverte et
 *    verrous tenus (signal « b_effet_ecrit ») ; la pause s'arrête dès que le fichier « a_fini » existe.
 */

use App\Models\AuditLog;
use App\Models\SortieStock;
use App\Models\User;
use App\Services\Stock\SortieStockService;
use App\Support\Paiements\OperationPaiement;
use App\Support\Stock\Sorties\OperationSortieStock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

[, $dossier] = $argv;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config(['database.default' => 'mysql_testing']);

try {
    $ordre = json_decode((string) file_get_contents("{$dossier}/ordre.json"), true, flags: JSON_THROW_ON_ERROR);
    DB::connection()->getPdo();

    $enPause = false;
    AuditLog::created(function () use ($dossier, $ordre, &$enPause) {
        if ($enPause) {
            return;
        }
        $enPause = true;
        file_put_contents("{$dossier}/b_effet_ecrit", '1');
        $limite = microtime(true) + $ordre['attente_ms'] / 1000;
        while (! file_exists("{$dossier}/a_fini") && microtime(true) < $limite) {
            usleep(5000);
        }
    });

    $requete = Request::create('/', 'POST', server: ['HTTP_'.strtoupper(str_replace('-', '_', OperationPaiement::ENTETE)) => $ordre['cle']]);
    $operation = OperationSortieStock::depuisRequete($requete, $ordre['parametres']);
    $user = User::findOrFail($ordre['user_id']);
    $donnees = $ordre['donnees'];
    $service = app(SortieStockService::class);
    $sortie = fn () => SortieStock::findOrFail($ordre['sortie_id']);

    file_put_contents("{$dossier}/b_pret", '1');
    $limite = microtime(true) + 120;
    while (! file_exists("{$dossier}/go") && microtime(true) < $limite) {
        usleep(1000);
    }

    $resultat = match ($ordre['action']) {
        'creer' => $service->creer($user, $donnees, $operation),
        'valider' => $service->valider($sortie(), $user, $operation),
        'remettre' => $service->remettre($sortie(), $user, $donnees['date_remise'], $operation),
        'annuler' => $service->annuler($sortie(), $user, $donnees['motif'], $operation),
        'retourner' => $service->retourner($sortie(), $user, $donnees['ligne_id'], $donnees['quantite'], $donnees['date'], $donnees['motif'], $operation),
    };
    file_put_contents("{$dossier}/b_resultat", (string) $resultat->getKey());
} catch (Throwable $e) {
    file_put_contents("{$dossier}/b_erreur", get_class($e).' : '.$e->getMessage());
} finally {
    file_put_contents("{$dossier}/b_fini", '1');
}
