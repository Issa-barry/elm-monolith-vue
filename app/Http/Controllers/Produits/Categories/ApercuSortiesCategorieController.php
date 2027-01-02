<?php

namespace App\Http\Controllers\Produits\Categories;

use App\Enums\DestinationSortie;
use App\Http\Controllers\Controller;
use App\Models\Categorie;
use App\Services\Stock\ApercuDestinationsSortieService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Aperçu, avant enregistrement, de l'effet d'un changement de réglage « Sorties autorisées » ou de
 * parent d'une catégorie (ADR 0079, STK-014). Lecture seule, réservée à qui peut modifier la
 * catégorie (STK-015).
 */
class ApercuSortiesCategorieController extends Controller
{
    public function __invoke(Request $request, Categorie $categorie): JsonResponse
    {
        $this->authorize('update', $categorie);

        $interdits = array_merge([$categorie->id], $categorie->descendantIds());

        $donnees = $request->validate([
            'sorties_autorisees' => ['nullable', Rule::in(DestinationSortie::values())],
            'parent_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where('organization_id', $categorie->organization_id),
                Rule::notIn($interdits),
            ],
        ], [
            'sorties_autorisees.in' => 'Le réglage des sorties autorisées est invalide.',
            'parent_id.exists' => 'La catégorie parente sélectionnée est invalide.',
            'parent_id.not_in' => 'Une catégorie ne peut pas être son propre parent ni un de ses descendants.',
        ]);

        return response()->json(ApercuDestinationsSortieService::pourCategorie(
            $categorie,
            $donnees['sorties_autorisees'] ?? null,
            $donnees['parent_id'] ?? null,
        ));
    }
}
