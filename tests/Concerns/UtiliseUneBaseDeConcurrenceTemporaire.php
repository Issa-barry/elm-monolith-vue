<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Base MySQL TEMPORAIRE et propre à la classe de test, pour les tests de concurrence réelle
 * (connexions `mysql_testing` et `mysql_testing_2`, sous-processus PHP compris).
 *
 * Au premier test de la classe : création d'une base `elm_concurrence_tmp_<hasard>`, migration,
 * puis les deux connexions et la variable DB_TESTING_CONCURRENCY_DATABASE (héritée par les
 * sous-processus) la désignent. À la fin de la classe, ou à l'arrêt de PHP si la classe est
 * interrompue, la base est supprimée : organisations, rôles, permissions et toutes les autres lignes
 * créées par les tests disparaissent avec elle. Seule une base portant ce nom généré est supprimée.
 *
 * Aucune base partagée n'est jamais utilisée, quelle que soit la configuration. Le test est ignoré
 * (SKIP) si MySQL est injoignable ou si le compte n'a pas le droit de créer une base ; une migration
 * qui échoue fait échouer le test.
 */
trait UtiliseUneBaseDeConcurrenceTemporaire
{
    private static ?string $baseDeConcurrence = null;

    /** @var array{dsn: string, utilisateur: string, mot_de_passe: string}|null */
    private static ?array $accesServeurDeConcurrence = null;

    private static string|false|null $variablePrecedente = null;

    protected function utiliserUneBaseDeConcurrenceTemporaire(): void
    {
        if (self::$baseDeConcurrence === null) {
            $connexion = config('database.connections.mysql_testing');
            $acces = [
                'dsn' => sprintf('mysql:host=%s;port=%s', $connexion['host'], $connexion['port']),
                'utilisateur' => (string) $connexion['username'],
                'mot_de_passe' => (string) $connexion['password'],
            ];
            $nom = 'elm_concurrence_tmp_'.bin2hex(random_bytes(6));

            try {
                $serveur = new PDO($acces['dsn'], $acces['utilisateur'], $acces['mot_de_passe'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $serveur->exec("CREATE DATABASE `{$nom}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } catch (\Throwable $e) {
                $this->markTestSkipped('Base MySQL de concurrence temporaire impossible à créer (serveur injoignable ou droit CREATE DATABASE absent) : '.$e->getMessage());
            }

            self::$baseDeConcurrence = $nom;
            self::$accesServeurDeConcurrence = $acces;
            self::$variablePrecedente = getenv('DB_TESTING_CONCURRENCY_DATABASE');
            register_shutdown_function([self::class, 'supprimerLaBaseDeConcurrence']);

            $this->pointerLaBaseDeConcurrence();
            Artisan::call('migrate', ['--database' => 'mysql_testing', '--force' => true]);

            return;
        }

        $this->pointerLaBaseDeConcurrence();
    }

    private function pointerLaBaseDeConcurrence(): void
    {
        $nom = self::$baseDeConcurrence;
        config([
            'database.connections.mysql_testing.database' => $nom,
            'database.connections.mysql_testing_2.database' => $nom,
        ]);
        putenv("DB_TESTING_CONCURRENCY_DATABASE={$nom}");
        $_ENV['DB_TESTING_CONCURRENCY_DATABASE'] = $_SERVER['DB_TESTING_CONCURRENCY_DATABASE'] = $nom;
        DB::purge('mysql_testing');
        DB::purge('mysql_testing_2');
    }

    public static function tearDownAfterClass(): void
    {
        self::supprimerLaBaseDeConcurrence();
        parent::tearDownAfterClass();
    }

    public static function supprimerLaBaseDeConcurrence(): void
    {
        $nom = self::$baseDeConcurrence;
        $acces = self::$accesServeurDeConcurrence;
        self::$baseDeConcurrence = null;
        self::$accesServeurDeConcurrence = null;
        if ($nom === null || $acces === null || preg_match('/^elm_concurrence_tmp_[0-9a-f]{12}$/', $nom) !== 1) {
            return;
        }

        (new PDO($acces['dsn'], $acces['utilisateur'], $acces['mot_de_passe'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))
            ->exec("DROP DATABASE IF EXISTS `{$nom}`");

        if (self::$variablePrecedente === false || self::$variablePrecedente === null) {
            putenv('DB_TESTING_CONCURRENCY_DATABASE');
            unset($_ENV['DB_TESTING_CONCURRENCY_DATABASE'], $_SERVER['DB_TESTING_CONCURRENCY_DATABASE']);
        } else {
            putenv('DB_TESTING_CONCURRENCY_DATABASE='.self::$variablePrecedente);
            $_ENV['DB_TESTING_CONCURRENCY_DATABASE'] = $_SERVER['DB_TESTING_CONCURRENCY_DATABASE'] = self::$variablePrecedente;
        }
    }
}
