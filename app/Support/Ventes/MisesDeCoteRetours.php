<?php

namespace App\Support\Ventes;

use App\Models\CommandeVenteRetour;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Marchandise revenue au-delà d'un retour déclaré et mise de côté à la réception, encore à suivre
 * (ADR 0082, section 7, RETREC-024). Elle n'est pas en stock : la fenêtre « Ajuster le stock »
 * avertit qu'elle ne doit pas y être réintégrée par un ajustement manuel. Le site est celui de la
 * vente, où la marchandise est revenue ; le produit, celui de la variante de la ligne de retour.
 * L'avertissement informe seulement : aucune règle ne bloque l'ajustement.
 */
final class MisesDeCoteRetours
{
    /**
     * @param  iterable<int, string>  $produitIds
     * @return list<array{produit_id: string, site_id: string, quantite: int, vente_reference: string|null, retour_date: string}>
     */
    public static function aSuivre(string $organizationId, iterable $produitIds): array
    {
        $ids = collect($produitIds)->filter()->map(fn ($id) => (string) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('commande_vente_retour_lignes as l')
            ->join('commande_vente_retours as r', 'r.id', '=', 'l.commande_vente_retour_id')
            ->join('commandes_ventes as cv', 'cv.id', '=', 'r.commande_vente_id')
            ->join('produit_variantes as pv', 'pv.id', '=', 'l.variante_id')
            ->where('r.organization_id', $organizationId)
            ->where('cv.organization_id', $organizationId)
            ->whereNull('cv.deleted_at')
            ->where('r.suivi_commercial', CommandeVenteRetour::SUIVI_A_SUIVRE)
            ->where('l.quantite_mise_de_cote', '>', 0)
            ->whereIn('pv.produit_id', $ids->all())
            ->orderBy('r.created_at')
            ->get(['pv.produit_id', 'cv.site_id', 'cv.reference', 'r.created_at', 'l.quantite_mise_de_cote'])
            ->map(fn (object $ligne) => [
                'produit_id' => (string) $ligne->produit_id,
                'site_id' => (string) $ligne->site_id,
                'quantite' => (int) $ligne->quantite_mise_de_cote,
                'vente_reference' => $ligne->reference,
                'retour_date' => Carbon::parse($ligne->created_at)->format('d/m/Y'),
            ])
            ->values()
            ->all();
    }
}
