<?php

namespace App\Support\Stock;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Règles communes de la saisie des quantités au chargement et à la réception, pour les ventes et
 * les transferts (ADR 0074) : chaque quantité est saisie (0 est une vraie valeur, jamais une
 * absence) et tout écart a un motif. Ne calcule ni ne modifie aucun stock.
 */
final class SaisieQuantites
{
    public const MESSAGE_ETAPE_CHANGEE = 'Cette étape a déjà été validée ou a changé entre-temps : rien n\'a été enregistré. Actualisez la page.';

    /**
     * Saisie indexée par ligne, refusée si la quantité d'une seule ligne manque : une valeur déjà
     * en base (réception invalidée, brouillon mobile) ne remplace jamais une saisie absente.
     *
     * @param  Collection<int, covariant \Illuminate\Database\Eloquent\Model>  $lignes
     * @param  array<int, array<string, mixed>>  $saisie
     * @param  string  $champ  quantité attendue à cette étape
     * @param  string  $champAutreEtape  sa présence trahit une fenêtre ouverte à une étape dépassée
     * @return Collection<string, array<string, mixed>>
     *
     * @throws ValidationException
     */
    public static function exiger(Collection $lignes, array $saisie, string $champ, string $champAutreEtape, string $messageManquante): Collection
    {
        $parLigne = collect($saisie)->keyBy('id');

        if ($parLigne->contains(fn (array $l) => array_key_exists($champAutreEtape, $l))) {
            self::refuser(self::MESSAGE_ETAPE_CHANGEE);
        }

        if ($lignes->contains(fn ($ligne) => ($parLigne->get($ligne->getKey())[$champ] ?? null) === null)) {
            self::refuser($messageManquante);
        }

        return $parLigne;
    }

    /** @throws ValidationException */
    public static function refuser(string $message): never
    {
        throw ValidationException::withMessages(['statut' => $message]);
    }

    /** Un motif vide ou fait d'espaces n'est pas un motif. */
    public static function motif(?string $motif): ?string
    {
        $motif = trim((string) $motif);

        return $motif === '' ? null : $motif;
    }

    /** Message d'erreur si l'écart n'a pas de motif, null sinon. */
    public static function erreurMotif(string $article, ?int $ecart, ?string $motif): ?string
    {
        if ($ecart === null || $ecart === 0 || self::motif($motif) !== null) {
            return null;
        }

        return "« {$article} » : indiquez le motif de l'écart (".($ecart > 0 ? '+' : '')."{$ecart}).";
    }
}
