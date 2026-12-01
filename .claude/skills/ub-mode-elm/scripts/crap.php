<?php

declare(strict_types=1);

const SEUIL_PAR_DEFAUT = 10.0;
const SORTIE_OK = 0;
const SORTIE_DEPASSEMENT = 1;
const SORTIE_ERREUR = 2;
const SORTIE_RAPPORT_PERIME = 3;
const SORTIE_CLASSE_ABSENTE = 4;

$seuil = SEUIL_PAR_DEFAUT;
$cibles = [];

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--seuil=')) {
        $seuil = (float) substr($argument, strlen('--seuil='));

        continue;
    }

    $cibles[] = $argument;
}

$rapport = array_shift($cibles);

if ($rapport === null || $cibles === [] || ! is_file($rapport)) {
    fwrite(STDERR, "Usage : php crap.php <rapport crap4j.xml> <fichier app/... ou classe>... [--seuil=10]\n");
    exit(SORTIE_ERREUR);
}

$racine = rtrim(str_replace('\\', '/', (string) getcwd()), '/').'/';

$classeDepuisCible = static function (string $cible) use ($racine): ?string {
    if (! str_ends_with($cible, '.php')) {
        return ltrim($cible, '\\');
    }

    $chemin = str_replace('\\', '/', $cible);

    if (str_starts_with(strtolower($chemin), strtolower($racine))) {
        $chemin = substr($chemin, strlen($racine));
    }

    $chemin = preg_replace('#^(\./)?app/#', '', $chemin, 1, $remplacements);

    if ($remplacements === 0) {
        return null;
    }

    return 'App\\'.str_replace('/', '\\', substr($chemin, 0, -strlen('.php')));
};

$classes = [];
$fichiersPlusRecents = [];
$dateRapport = filemtime($rapport);

foreach ($cibles as $cible) {
    $classe = $classeDepuisCible($cible);

    if ($classe === null) {
        fwrite(STDERR, "Ignoré (hors de app/) : {$cible}\n");

        continue;
    }

    $classes[$classe] = true;

    if (is_file($cible) && filemtime($cible) > $dateRapport) {
        $fichiersPlusRecents[] = $cible;
    }
}

$classes = array_keys($classes);

if ($classes === []) {
    fwrite(STDERR, "Aucune classe de app/ dans les fichiers donnés.\n");
    exit(SORTIE_ERREUR);
}

$xml = @simplexml_load_file($rapport);

if ($xml === false || ! isset($xml->methods)) {
    fwrite(STDERR, "Rapport illisible ou au mauvais format (crap4j attendu) : {$rapport}\n");
    exit(SORTIE_ERREUR);
}

$methodes = [];
$classesTrouvees = [];

foreach ($xml->methods->method as $methode) {
    $classe = (string) $methode->className;

    if (! in_array($classe, $classes, true)) {
        continue;
    }

    $classesTrouvees[$classe] = true;
    $methodes[] = [
        'nom' => preg_replace('#^App\\\\#', '', $classe).'::'.$methode->methodName,
        'complexite' => (int) $methode->complexity,
        'couverture' => (float) $methode->coverage,
        'crap' => (float) $methode->crap,
    ];
}

usort($methodes, static fn (array $a, array $b): int => $b['crap'] <=> $a['crap']);

$nombre = static fn (float $valeur): string => str_replace('.', ',', (string) round($valeur, 1));

echo 'Rapport : '.$rapport.' ('.date('d/m/Y H:i', $dateRapport).'), seuil : '.$nombre($seuil)."\n\n";
echo "| Méthode | Complexité | Couverture | CRAP | |\n|---|---|---|---|---|\n";

$auDessus = 0;

foreach ($methodes as $methode) {
    $depasse = $methode['crap'] > $seuil;
    $auDessus += $depasse ? 1 : 0;

    printf(
        "| %s | %d | %s %% | %s | %s |\n",
        $methode['nom'],
        $methode['complexite'],
        $nombre($methode['couverture']),
        $nombre($methode['crap']),
        $depasse ? 'au-dessus du seuil' : 'ok',
    );
}

echo "\n".count($methodes)." méthode(s), {$auDessus} au-dessus du seuil.\n";

$absentes = array_diff($classes, array_keys($classesTrouvees));

foreach ($absentes as $absente) {
    echo "Absente du rapport (aucune méthode mesurée) : {$absente}\n";
}

if ($fichiersPlusRecents !== []) {
    echo "\nRAPPORT PÉRIMÉ : modifié(s) après le rapport, relancer la mesure :\n";

    foreach ($fichiersPlusRecents as $fichier) {
        echo "- {$fichier}\n";
    }

    exit(SORTIE_RAPPORT_PERIME);
}

if ($auDessus > 0) {
    exit(SORTIE_DEPASSEMENT);
}

exit($absentes !== [] ? SORTIE_CLASSE_ABSENTE : SORTIE_OK);
