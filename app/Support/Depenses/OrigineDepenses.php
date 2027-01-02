<?php

namespace App\Support\Depenses;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Paramètres `origine` et `statut_imputation` de la liste, de l'export et de l'impression des
 * dépenses (ADR 0083, DEPIMP-001) : mêmes règles et mêmes messages aux trois endroits. Une valeur
 * inconnue est refusée avec un message, jamais remplacée en silence.
 */
final class OrigineDepenses
{
    /** Valide la requête et renvoie l'origine : `saisies` quand elle est absente. */
    public static function depuisRequeteValidee(Request $request): string
    {
        $request->validate([
            'origine' => ['nullable', 'string', Rule::in(ListeConsolideeDepenses::ORIGINES)],
            // Le statut d'imputation ne concerne que les sorties de stock : avec les dépenses saisies
            // seules, il est refusé avec un message plutôt qu'ignoré en silence.
            'statut_imputation' => [
                'nullable', 'string', Rule::in(ImputationsStockListing::STATUTS_IMPUTATION),
                'prohibited_unless:origine,'.ListeConsolideeDepenses::STOCK.','.ListeConsolideeDepenses::TOUTES,
            ],
        ], [
            'origine.in' => 'Origine inconnue : choisissez Dépenses saisies, Issues du stock ou Toutes.',
            'statut_imputation.in' => "Statut d'imputation inconnu.",
            'statut_imputation.prohibited_unless' => "Le statut d'imputation ne concerne que les sorties de stock : choisissez l'origine Issues du stock ou Toutes.",
        ]);

        return (string) ($request->input('origine') ?: ListeConsolideeDepenses::SAISIES);
    }
}
