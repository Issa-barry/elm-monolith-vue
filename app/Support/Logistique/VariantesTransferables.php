<?php

namespace App\Support\Logistique;

use App\Enums\ProduitStatut;
use App\Models\ProduitVariante;
use App\Models\VarianteStock;
use App\Support\Commission\EligibiliteCommissionTransfert;

/**
 * Produits proposés par le formulaire de transfert (ADR 0084, TRL-002) : toute variante active d'un
 * produit actif géré en stock, fabriqué ou non, avec son disponible par site et ses mesures. Un
 * service n'est jamais proposé, et le serveur le refuse de toute façon (CreationTransfertService).
 */
final class VariantesTransferables
{
    /**
     * @param  list<string>  $dejaChoisies  variantes du transfert modifié, gardées même devenues inactives
     * @return list<array<string, mixed>>
     */
    public static function pour(string $orgId, array $dejaChoisies = []): array
    {
        $variantes = ProduitVariante::with(['produit.produitType', 'valeurs.option'])
            ->where('organization_id', $orgId)
            ->whereHas('produit.produitType', fn ($q) => $q->where('gere_stock', true))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('is_active', true)->whereHas('produit', fn ($p) => $p->where('statut', ProduitStatut::ACTIF)))
                ->orWhereIn('id', $dejaChoisies))
            ->get();

        $stocks = VarianteStock::whereIn('produit_variante_id', $variantes->pluck('id'))
            ->get(['produit_variante_id', 'site_id', 'qte_stock', 'qte_reservee'])
            ->groupBy('produit_variante_id');

        return $variantes
            ->map(fn (ProduitVariante $v) => [
                'id' => $v->id,
                'produit_id' => $v->produit_id,
                'nom' => $v->designation,
                'sku' => $v->sku,
                'categorie_id' => $v->produit->categorie_id,
                'fabricable' => EligibiliteCommissionTransfert::produitEligible($v->produit),
                'poids_kg' => $v->poids_kg,
                'volume_m3' => $v->volume_m3,
                // Absent pour un site = 0 disponible, jamais le stock d'un autre site.
                'stocks_par_site' => $stocks->get($v->id, collect())
                    ->mapWithKeys(fn (VarianteStock $s) => [(string) $s->site_id => (int) $s->qte_stock - (int) $s->qte_reservee])
                    ->all(),
            ])
            ->sortBy('nom', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
