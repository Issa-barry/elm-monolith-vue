<?php

namespace App\Support\Stock\Valorisation;

use App\Models\MouvementStock;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Services\Stock\ValorisationStockService;

/**
 * Données de valorisation (ADR 0079) affichées sur la fiche produit et dans l'historique des
 * mouvements. Partagées par ShowProduitController et HistoriqueProduitController.
 */
final class PresentationValorisation
{
    /**
     * Valeur d'un mouvement ; tout est null pour un mouvement non valorisé (variante non ouverte,
     * mouvement antérieur à l'ouverture).
     *
     * @return array{valorisation_nature: string|null, valeur_unitaire: float|null, valeur_totale: float|null, valorisation_quantite: int|null, valorisation_valeur: float|null}
     */
    public static function mouvement(MouvementStock $mouvement): array
    {
        return [
            'valorisation_nature' => $mouvement->nature_valorisation?->label(),
            'valeur_unitaire' => $mouvement->valeur_unitaire !== null ? (float) $mouvement->valeur_unitaire : null,
            'valeur_totale' => $mouvement->valeur_totale !== null ? (float) $mouvement->valeur_totale : null,
            'valorisation_quantite' => $mouvement->valorisation_quantite,
            'valorisation_valeur' => $mouvement->valorisation_valeur !== null ? (float) $mouvement->valorisation_valeur : null,
        ];
    }

    /**
     * Valorisation de chaque variante d'un produit qui gère du stock. Une variante non ouverte
     * expose ses quantités constatées (sites et transit), affichées avant une ouverture et
     * renvoyées par le formulaire pour être recomptées par le serveur.
     *
     * @return list<array<string, mixed>>
     */
    public static function variantes(Produit $produit): array
    {
        if (! $produit->produitType?->gere_stock) {
            return [];
        }

        $varianteIds = $produit->variantes->pluck('id')->all();
        $resumes = ValorisationStockService::resumePourVariantes($varianteIds, $produit->organization_id);

        return $produit->variantes
            ->map(function (ProduitVariante $variante) use ($resumes, $produit) {
                $resume = $resumes->get($variante->id);

                return [
                    'variante_id' => $variante->id,
                    'variante_libelle' => $variante->libelle,
                    'ouverte' => $resume !== null,
                    'valorisation' => $resume,
                    'etat' => $resume === null
                        ? ValorisationStockService::etatQuantites($variante->id, $produit->organization_id)
                        : null,
                ];
            })
            ->values()
            ->all();
    }
}
