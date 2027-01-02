<?php

namespace App\Support\Produits;

/**
 * Poids et volume d'une unité de stock, emballage compris (ADR 0084, TRL-013) : facultatifs, saisis,
 * jamais déduits d'un autre produit. Une mesure inconnue reste vide, jamais à zéro.
 */
final class MesuresVariante
{
    public const REGLE_POIDS = 'nullable|numeric|decimal:0,3|gt:0|max:999999';

    public const REGLE_VOLUME = 'nullable|numeric|decimal:0,5|gt:0|max:9999';

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'poids_kg.gt' => 'Le poids doit être supérieur à 0. Laissez le champ vide s\'il n\'est pas connu.',
            'volume_m3.gt' => 'Le volume doit être supérieur à 0. Laissez le champ vide s\'il n\'est pas connu.',
        ];
    }
}
