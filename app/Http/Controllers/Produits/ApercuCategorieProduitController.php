<?php

namespace App\Http\Controllers\Produits;

use App\Http\Controllers\Controller;
use App\Models\Produit;
use App\Services\Stock\ApercuDestinationsSortieService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Aperçu, avant enregistrement, de l'effet d'un changement de catégorie d'un produit sur ses
 * destinations de sortie (ADR 0079, STK-014). Lecture seule, réservée à qui peut modifier le
 * produit (STK-015).
 */
class ApercuCategorieProduitController extends Controller
{
    public function __invoke(Request $request, Produit $produit): JsonResponse
    {
        $this->authorize('update', $produit);

        $donnees = $request->validate([
            'categorie_id' => ['nullable', Rule::exists('categories', 'id')->where('organization_id', $produit->organization_id)],
        ], [
            'categorie_id.exists' => 'La catégorie sélectionnée est invalide.',
        ]);

        return response()->json(ApercuDestinationsSortieService::pourProduit($produit, $donnees['categorie_id'] ?? null));
    }
}
