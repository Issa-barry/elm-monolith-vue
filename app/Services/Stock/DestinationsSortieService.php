<?php

namespace App\Services\Stock;

use App\Enums\DestinationSortie;
use App\Enums\MotifAjustementStock;
use App\Models\Categorie;
use App\Models\Produit;
use App\Support\Stock\Catalogue\ResolutionDestinationSortie;
use Illuminate\Validation\ValidationException;

/**
 * Destinations de sortie du catalogue (ADR 0079, STK-001 à STK-005) : le réglage « Sorties
 * autorisées » est porté par les catégories, jamais par le produit ni par son type.
 *
 * Résolution (STK-002) : la catégorie du produit, puis ses parents, jusqu'au premier réglage
 * renseigné. Produit sans catégorie, chaîne sans réglage ou produit non géré en stock : AUCUNE.
 *
 * Lecture verrouillante (STK-013, pour les étapes des sorties du lot 3) : $verrouiller relit le
 * produit puis chaque catégorie de la chaîne sous verrou. À appeler APRÈS le verrou de la ligne de
 * stock du site (VarianteStock::lockOuCreer), pour garder l'ordre site → produit de STK-026.
 */
final class DestinationsSortieService
{
    /** Garde-fou contre une chaîne de parents bouclée (interdite par la validation). */
    private const PROFONDEUR_MAX = 50;

    /** Motifs d'inventaire seuls permis en diminution quand la catégorie autorise une sortie (STK-003). */
    public const MOTIFS_DIMINUTION_INVENTAIRE = [
        MotifAjustementStock::PERTE,
        MotifAjustementStock::CASSE,
        MotifAjustementStock::CORRECTION_STOCK,
    ];

    public static function resoudrePourProduit(Produit $produit, bool $verrouiller = false): ResolutionDestinationSortie
    {
        if ($verrouiller) {
            $produit = Produit::whereKey($produit->id)->lockForUpdate()->firstOrFail();
        }

        $produit->loadMissing('produitType');

        if (! $produit->produitType?->gere_stock) {
            return new ResolutionDestinationSortie(
                DestinationSortie::AUCUNE,
                ResolutionDestinationSortie::RAISON_NON_GERE_EN_STOCK,
                $produit->categorie_id,
                $produit->categorie_id ? Categorie::whereKey($produit->categorie_id)->value('nom') : null,
            );
        }

        return self::resoudrePourCategorie($produit->categorie_id, $produit->organization_id, $verrouiller);
    }

    public static function resoudrePourCategorie(?string $categorieId, string $organizationId, bool $verrouiller = false): ResolutionDestinationSortie
    {
        return self::resoudre($categorieId, function (string $id) use ($organizationId, $verrouiller): ?array {
            $requete = Categorie::where('organization_id', $organizationId)->whereKey($id);
            if ($verrouiller) {
                $requete->lockForUpdate();
            }
            $categorie = $requete->first(['id', 'nom', 'parent_id', 'sorties_autorisees']);

            return $categorie ? self::noeud($categorie) : null;
        });
    }

    /**
     * Même résolution sur un catalogue chargé en mémoire (cf. catalogue()), pour les listes et
     * l'aperçu d'un changement (STK-014) sans une requête par produit.
     *
     * @param  array<string, array{id: string, nom: string, parent_id: string|null, sorties_autorisees: string|null}>  $catalogue
     */
    public static function resoudreDansCatalogue(?string $categorieId, array $catalogue): ResolutionDestinationSortie
    {
        return self::resoudre($categorieId, fn (string $id): ?array => $catalogue[$id] ?? null);
    }

    /**
     * Catégories de l'organisation (hors supprimées), indexées par identifiant.
     *
     * @return array<string, array{id: string, nom: string, parent_id: string|null, sorties_autorisees: string|null}>
     */
    public static function catalogue(string $organizationId): array
    {
        return Categorie::where('organization_id', $organizationId)
            ->get(['id', 'nom', 'parent_id', 'sorties_autorisees'])
            ->mapWithKeys(fn (Categorie $c) => [$c->id => self::noeud($c)])
            ->all();
    }

    /**
     * Indicateur des écrans d'ajustement : vrai seulement si le circuit des sorties est activé pour
     * l'organisation et que la catégorie du produit autorise une destination (STK-003).
     * $circuitActive évite de relire l'activation pour chaque ligne d'une liste.
     */
    public static function diminutionInventaireSeulement(Produit $produit, ?bool $circuitActive = null): bool
    {
        $circuitActive ??= ActivationSortiesStockService::estActive($produit->organization_id);

        return $circuitActive && self::resoudrePourProduit($produit)->destination->autoriseUneDestination();
    }

    /**
     * STK-003 : un produit dont la catégorie autorise une destination ne se diminue par ajustement
     * que pour un motif d'inventaire (perte, casse, correction de stock). Les augmentations ne sont
     * pas concernées. Sans effet tant que le circuit des sorties n’est pas activé pour
     * l’organisation (ActivationSortiesStockService) : les ajustements gardent alors tous leurs motifs.
     *
     * @throws ValidationException
     */
    public static function controlerMotifAjustement(Produit $produit, string $type, MotifAjustementStock $motif): void
    {
        if ($type !== 'sortie' || in_array($motif, self::MOTIFS_DIMINUTION_INVENTAIRE, true)) {
            return;
        }

        if (! ActivationSortiesStockService::estActive($produit->organization_id)) {
            return;
        }

        $resolution = self::resoudrePourProduit($produit);
        if (! $resolution->destination->autoriseUneDestination()) {
            return;
        }

        throw ValidationException::withMessages([
            'motif_type' => "« {$produit->nom} » est rangé dans la catégorie « {$resolution->categorieNom} », qui autorise "
                ."les sorties ({$resolution->destination->label()}, {$resolution->explication()}) : une diminution par "
                .'ajustement n’est possible que pour perte, casse ou correction de stock.',
        ]);
    }

    /**
     * @param  callable(string): (array{id: string, nom: string, parent_id: string|null, sorties_autorisees: string|null}|null)  $lire
     */
    private static function resoudre(?string $categorieId, callable $lire): ResolutionDestinationSortie
    {
        $premiere = null;
        $vues = [];
        $id = $categorieId;

        while ($id !== null && ! isset($vues[$id]) && count($vues) < self::PROFONDEUR_MAX) {
            $vues[$id] = true;
            $categorie = $lire($id);
            if ($categorie === null) {
                break;
            }
            $premiere ??= $categorie;

            $destination = $categorie['sorties_autorisees'] !== null
                ? DestinationSortie::tryFrom($categorie['sorties_autorisees'])
                : null;
            if ($destination !== null) {
                return new ResolutionDestinationSortie(
                    $destination,
                    ResolutionDestinationSortie::RAISON_REGLAGE,
                    $premiere['id'],
                    $premiere['nom'],
                    $categorie['id'],
                    $categorie['nom'],
                );
            }

            $id = $categorie['parent_id'];
        }

        return new ResolutionDestinationSortie(
            DestinationSortie::AUCUNE,
            $premiere === null ? ResolutionDestinationSortie::RAISON_SANS_CATEGORIE : ResolutionDestinationSortie::RAISON_SANS_REGLAGE,
            $premiere['id'] ?? null,
            $premiere['nom'] ?? null,
        );
    }

    /** @return array{id: string, nom: string, parent_id: string|null, sorties_autorisees: string|null} */
    private static function noeud(Categorie $categorie): array
    {
        return [
            'id' => $categorie->id,
            'nom' => $categorie->nom,
            'parent_id' => $categorie->parent_id,
            'sorties_autorisees' => $categorie->sorties_autorisees,
        ];
    }
}
