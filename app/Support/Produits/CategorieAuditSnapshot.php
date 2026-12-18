<?php

namespace App\Support\Produits;

use App\Enums\DestinationSortie;
use App\Models\Categorie;

/**
 * Champs d'une catégorie tracés dans son journal d'audit (ADR 0079, STK-011) : le parent et le
 * réglage « Sorties autorisées », qui décident des destinations de sortie de ses produits et de
 * ceux de ses sous-catégories. Libellés lisibles, comme ProduitAuditSnapshot.
 */
final class CategorieAuditSnapshot
{
    public const HERITE = 'Hérite de la catégorie parente';

    /** @return array{parent: string, sorties_autorisees: string} */
    public static function pour(Categorie $categorie): array
    {
        $parent = $categorie->parent_id ? Categorie::withTrashed()->whereKey($categorie->parent_id)->value('nom') : null;

        return [
            'parent' => $parent ?? 'Aucune (catégorie racine)',
            'sorties_autorisees' => $categorie->sorties_autorisees
                ? (DestinationSortie::tryFrom($categorie->sorties_autorisees)?->label() ?? $categorie->sorties_autorisees)
                : self::HERITE,
        ];
    }
}
