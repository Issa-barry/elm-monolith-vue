<?php

namespace App\Support\Commission;

use App\Models\Produit;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use Illuminate\Support\Collection;

/**
 * Éligibilité d'une ligne de transfert logistique à la commission (ADR 0078) : seuls les produits
 * de type Fabricable ouvrent droit à commission, pour tous les bénéficiaires (propriétaire, équipe
 * de livraison, site, consultant). Les autres lignes sont exclues avant tout calcul, même face à
 * une règle de barème globale, et tracées dans la tentative de génération. Un transport hors flotte
 * n'ouvre droit à aucune commission, pour aucun bénéficiaire (ADR 0084, section 6) : toutes ses lignes
 * sont exclues. Les ventes ne passent jamais par ici.
 */
final class EligibiliteCommissionTransfert
{
    public const TYPE_PRODUIT_ELIGIBLE = 'fabricable';

    public const MOTIF_EXCLUSION = 'produit non Fabricable';

    public const MOTIF_HORS_FLOTTE = 'transport hors flotte';

    public static function produitEligible(?Produit $produit): bool
    {
        return $produit?->produitType?->code === self::TYPE_PRODUIT_ELIGIBLE;
    }

    /** Au moins un produit Fabricable, quel que soit le transport (ADR 0084, TRL-024). */
    public static function contientProduitEligible(TransfertLogistique $transfert): bool
    {
        $transfert->loadMissing('lignes.variante.produit.produitType');

        return $transfert->lignes->contains(fn (TransfertLigne $ligne) => self::produitEligible($ligne->variante?->produit));
    }

    /** Une commission est attendue : transport de la flotte et au moins un produit Fabricable. */
    public static function commissionAttendue(TransfertLogistique $transfert): bool
    {
        return ! $transfert->isHorsFlotte() && self::contientProduitEligible($transfert);
    }

    /** @return array{eligibles: Collection<int, TransfertLigne>, exclues: Collection<int, TransfertLigne>} */
    public static function repartir(TransfertLogistique $transfert): array
    {
        $transfert->loadMissing('lignes.variante.produit.produitType');
        $lignes = $transfert->lignes;

        if ($transfert->isHorsFlotte()) {
            return ['eligibles' => $lignes->take(0)->values(), 'exclues' => $lignes->values()];
        }

        [$eligibles, $exclues] = $lignes->partition(
            fn (TransfertLigne $ligne) => self::produitEligible($ligne->variante?->produit)
        );

        return ['eligibles' => $eligibles->values(), 'exclues' => $exclues->values()];
    }

    /**
     * Trace d'une ligne exclue, enregistrée dans commission_generation_attempts.detail_erreur
     * (clé `lignes_exclues`).
     *
     * @return array{transfert_ligne_id: string, variante_id: ?string, produit_id: ?string, produit: ?string, type_produit: ?string, quantite: ?int, motif: string}
     */
    public static function trace(TransfertLigne $ligne, string $champQuantite, string $motif = self::MOTIF_EXCLUSION): array
    {
        $produit = $ligne->variante?->produit;
        $quantite = $ligne->{$champQuantite};

        return [
            'transfert_ligne_id' => $ligne->id,
            'variante_id' => $ligne->variante_id,
            'produit_id' => $produit?->id,
            'produit' => $produit?->nom,
            'type_produit' => $produit?->produitType?->code,
            'quantite' => $quantite === null ? null : (int) $quantite,
            'motif' => $motif,
        ];
    }

    /**
     * Produits d'une saisie de transfert (lignes avec produit_id) qui ouvrent droit à commission :
     * le contrôle de partage Livreur à la création ne porte que sur eux.
     *
     * @param  array<int, array<string, mixed>>  $lignes
     * @return array<int, array<string, mixed>>
     */
    public static function lignesSaisiesEligibles(array $lignes, string $produitKey = 'produit_id'): array
    {
        $produitIds = collect($lignes)->pluck($produitKey)->filter()->unique()->values()->all();
        $eligibles = Produit::whereIn('id', $produitIds)
            ->whereHas('produitType', fn ($q) => $q->where('code', self::TYPE_PRODUIT_ELIGIBLE))
            ->pluck('id')
            ->all();

        return array_values(array_filter(
            $lignes,
            fn (array $ligne) => in_array($ligne[$produitKey] ?? null, $eligibles, true),
        ));
    }
}
