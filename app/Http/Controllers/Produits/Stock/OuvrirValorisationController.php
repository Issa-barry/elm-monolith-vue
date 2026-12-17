<?php

namespace App\Http\Controllers\Produits\Stock;

use App\Http\Controllers\Controller;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Services\Stock\ValorisationStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Ouverture déclarée de la valorisation d'une variante (ADR 0079) : fixe le CUMP de la quantité
 * existante, sans aucun mouvement de stock ni écriture comptable. Le serveur recompte les
 * quantités (sites et transit) et refuse si elles diffèrent de celles affichées.
 */
class OuvrirValorisationController extends Controller
{
    public function __invoke(Request $request, Produit $produit, ProduitVariante $variante): RedirectResponse
    {
        $this->authorize('view', $produit);
        // Contrôles explicites : le Gate::before du super administrateur court-circuite la policy.
        abort_unless($request->user()->organization_id === $produit->organization_id, 404);
        abort_unless($variante->produit_id === $produit->id, 404);
        abort_unless($request->user()->can('produits.ouvrir_valorisation'), 403, 'Vous n\'êtes pas autorisé à ouvrir la valorisation du stock.');

        $data = $request->validate([
            'cump' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'motif' => ['required', 'string', 'max:500'],
            'justificatif' => ['required', 'string', 'max:255'],
            'quantite_attendue' => ['required', 'integer'],
        ], [
            'cump.required' => 'Le coût unitaire est obligatoire.',
            'cump.numeric' => 'Le coût unitaire doit être un nombre.',
            'cump.gt' => 'Le coût unitaire doit être supérieur à 0.',
            'cump.max' => 'Le coût unitaire est trop élevé.',
            'motif.required' => 'Le motif est obligatoire.',
            'motif.max' => 'Le motif ne peut pas dépasser 500 caractères.',
            'justificatif.required' => 'Le justificatif est obligatoire (par exemple la référence d\'une facture du fournisseur).',
            'justificatif.max' => 'Le justificatif ne peut pas dépasser 255 caractères.',
            'quantite_attendue.required' => 'Rechargez la fiche pour afficher les quantités avant d\'ouvrir la valorisation.',
        ]);

        ValorisationStockService::ouvrir(
            $variante,
            (string) $data['cump'],
            trim($data['motif']),
            trim($data['justificatif']),
            (int) $data['quantite_attendue'],
            $request->user(),
        );

        return back()->with('success', 'Valorisation ouverte : le stock de cette variante est désormais valorisé au coût moyen.');
    }
}
