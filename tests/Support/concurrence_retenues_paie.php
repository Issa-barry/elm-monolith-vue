<?php

/**
 * Sous-processus de Tests\Feature\Comptabilite\RetenuesPaieConcurrenceTest (ADR 0075, PAIE-009) :
 * UNE opération de paie sur SA propre connexion MySQL, déclenchée au même instant que les autres
 * (fichier « go »). Jamais lancé à la main : il écrit dans la base `mysql_testing`.
 *
 * Arguments : dossier de synchronisation, nom du processus. L'ordre est lu dans {nom}_ordre.json.
 */

use App\Enums\StatutDepense;
use App\Models\Depense;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\PaieVariable;
use App\Models\User;
use App\Services\Comptabilite\ReprisePaieService;
use App\Services\Comptabilite\RetenueManuelleService;
use App\Services\Comptabilite\ValidationPeriodePaieService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

[, $dossier, $nom] = $argv;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config([
    'database.default' => 'mysql_testing',
    'paie.quinzaines_disponibles' => true,
    'paie.report_retenues_actif' => true,
]);

try {
    $ordre = json_decode((string) file_get_contents("{$dossier}/{$nom}_ordre.json"), true, flags: JSON_THROW_ON_ERROR);
    $acteur = User::findOrFail($ordre['user_id']);
    Auth::guard('web')->setUser($acteur);

    // Objets lus AVANT le départ, comme une page déjà ouverte : seul l'état relu sous verrou compte.
    $periode = isset($ordre['periode_id']) ? PaiePeriode::findOrFail($ordre['periode_id']) : null;
    $ligne = isset($ordre['ligne_id']) ? PaieLigne::with('periode')->findOrFail($ordre['ligne_id']) : null;
    $depense = isset($ordre['depense_id']) ? Depense::findOrFail($ordre['depense_id']) : null;

    // Allonge l'écriture d'une retenue ou d'une période, contrôles déjà faits : sans verrou, l'autre
    // processus passerait entre le contrôle et l'écriture.
    PaieVariable::creating(fn () => usleep($ordre['delai_ms'] * 1000));
    PaiePeriode::updating(fn () => usleep($ordre['delai_ms'] * 1000));

    file_put_contents("{$dossier}/{$nom}_pret", '1');
    $limite = microtime(true) + 180;
    while (! file_exists("{$dossier}/go") && microtime(true) < $limite) {
        usleep(1000);
    }
    usleep($ordre['retard_ms'] * 1000);

    $debut = microtime(true);
    $refus = null;
    try {
        match ($ordre['action']) {
            'ajouter' => app(RetenueManuelleService::class)->ajouter($ligne, $ordre['retenue'], $acteur),
            'valider' => app(ValidationPeriodePaieService::class)->valider($periode, $acteur),
            'reprendre' => app(ReprisePaieService::class)->reprendre($periode, $ordre['transmission_id'], $acteur),
            'valider_depense' => DB::transaction(fn () => $depense->update(['statut' => StatutDepense::VALIDE])),
        };
    } catch (ValidationException $e) {
        $refus = collect($e->errors())->flatten()->first();
    } catch (InvalidArgumentException $e) {
        $refus = $e->getMessage();
    }

    $resultat = ['refus' => $refus, 'exception' => null, 'debut' => $debut, 'fin' => microtime(true)];
} catch (Throwable $e) {
    $resultat = ['refus' => null, 'exception' => $e::class.' : '.$e->getMessage()];
}

file_put_contents("{$dossier}/{$nom}_fini", json_encode($resultat, JSON_UNESCAPED_UNICODE));
