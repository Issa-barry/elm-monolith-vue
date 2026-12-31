<?php

namespace App\Http\Controllers\Ventes;

use App\Http\Controllers\Controller;
use App\Models\CommandeVente;
use App\Services\Ventes\ReceptionRetourVenteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ReceptionnerRetourCommandeVenteController extends Controller
{
    /**
     * Réceptionner à l'agence un retour de livraison déclaré (ADR 0082) : répartition de la quantité
     * déclarée, entrée en stock de la seule part saine, déblocage du véhicule au dernier retour en
     * attente. Les règles sont dans ReceptionRetourVenteService.
     */
    public function __invoke(Request $request, CommandeVente $commande_vente, string $retour): RedirectResponse
    {
        $this->authorize('receptionnerRetour', $commande_vente);

        $quantite = ['nullable', 'integer', 'min:0'];
        $data = $request->validate([
            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.id' => ['required', 'string'],
            'lignes.*.quantite_recue_saine' => $quantite,
            'lignes.*.quantite_cassee' => $quantite,
            'lignes.*.quantite_perdue' => $quantite,
            'lignes.*.quantite_restee_client' => $quantite,
            'lignes.*.quantite_refus_annule' => $quantite,
            'lignes.*.quantite_autre' => $quantite,
            'lignes.*.justification_autre' => ['nullable', 'string', 'max:500'],
            'lignes.*.quantite_mise_de_cote' => $quantite,
            'commentaire' => ['nullable', 'string', 'max:500'],
        ], [
            'lignes.required' => 'Répartissez la quantité déclarée de chaque produit.',
            'lignes.*.*.integer' => 'Les quantités doivent être des nombres entiers.',
            'lignes.*.*.min' => 'Les quantités ne peuvent pas être négatives.',
        ]);

        try {
            $reception = ReceptionRetourVenteService::receptionner(
                $commande_vente,
                $retour,
                $data['lignes'],
                $data['commentaire'] ?? null,
                $request->user(),
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $entree = (int) $reception->lignes->sum('quantite_recue_saine');

        return back()->with('success', $entree > 0
            ? "Retour réceptionné : {$entree} entré(s) en stock."
            : 'Retour réceptionné : aucune quantité saine, rien n\'entre en stock.');
    }
}
