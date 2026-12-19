<?php

namespace App\Services\Stock;

use App\Enums\DestinationSortie;
use App\Enums\StatutSortieStock;
use App\Models\Categorie;
use App\Models\Produit;
use App\Support\Stock\Catalogue\ResolutionDestinationSortie;
use Illuminate\Support\Facades\DB;

/**
 * Aperçu de l'effet d'un changement de catalogue avant son enregistrement (ADR 0079, STK-014) :
 * réglage « Sorties autorisées » ou parent d'une catégorie, catégorie d'un produit. Lecture seule :
 * le serveur applique la règle au moment des opérations (STK-013), l'aperçu n'est qu'informatif.
 *
 * Compte aussi les sorties en cours (demandées ou validées) que le changement rendrait refusées :
 * elles le seraient à leur validation ou à leur remise, et peuvent être annulées.
 */
final class ApercuDestinationsSortieService
{
    /**
     * @return array{avant: array<string, mixed>, apres: array<string, mixed>, change: bool, produits_concernes: int, quantite_en_stock: int, sous_categories_concernees: int, sorties_en_cours: int, transitions: list<array{avant: string, apres: string, produits: int, quantite: int}>}
     */
    public static function pourCategorie(Categorie $categorie, ?string $sortiesProposees, ?string $parentProposeId): array
    {
        $avant = DestinationsSortieService::catalogue($categorie->organization_id);
        $apres = $avant;
        $apres[$categorie->id]['sorties_autorisees'] = $sortiesProposees;
        $apres[$categorie->id]['parent_id'] = $parentProposeId;

        $categoriesChangees = [];
        foreach (array_merge([$categorie->id], self::descendants($categorie->id, $avant)) as $id) {
            $resolutionAvant = DestinationsSortieService::resoudreDansCatalogue($id, $avant);
            $resolutionApres = DestinationsSortieService::resoudreDansCatalogue($id, $apres);
            if ($resolutionAvant->destination !== $resolutionApres->destination) {
                $categoriesChangees[$id] = [$resolutionAvant, $resolutionApres];
            }
        }

        $transitions = [];
        $produitsConcernes = 0;
        $quantite = 0;
        $destinationsApres = [];

        if ($categoriesChangees !== []) {
            $produits = Produit::where('organization_id', $categorie->organization_id)
                ->whereIn('categorie_id', array_keys($categoriesChangees))
                ->whereHas('produitType', fn ($q) => $q->where('gere_stock', true))
                ->get(['id', 'categorie_id', 'qte_stock']);

            foreach ($produits as $produit) {
                [$resolutionAvant, $resolutionApres] = $categoriesChangees[$produit->categorie_id];
                $cle = $resolutionAvant->destination->value.'>'.$resolutionApres->destination->value;
                $transitions[$cle] ??= [
                    'avant' => $resolutionAvant->destination->label(),
                    'apres' => $resolutionApres->destination->label(),
                    'produits' => 0,
                    'quantite' => 0,
                ];
                $transitions[$cle]['produits']++;
                $transitions[$cle]['quantite'] += (int) $produit->qte_stock;
                $produitsConcernes++;
                $destinationsApres[$produit->id] = $resolutionApres->destination;
                $quantite += (int) $produit->qte_stock;
            }
        }

        $resolutionAvant = DestinationsSortieService::resoudreDansCatalogue($categorie->id, $avant);
        $resolutionApres = DestinationsSortieService::resoudreDansCatalogue($categorie->id, $apres);

        return [
            'avant' => $resolutionAvant->toArray(),
            'apres' => $resolutionApres->toArray(),
            'change' => $categoriesChangees !== [],
            'produits_concernes' => $produitsConcernes,
            'quantite_en_stock' => $quantite,
            'sous_categories_concernees' => count(array_diff(array_keys($categoriesChangees), [$categorie->id])),
            'sorties_en_cours' => self::sortiesEnCoursRefusees($categorie->organization_id, $destinationsApres),
            'transitions' => array_values($transitions),
        ];
    }

    /**
     * @return array{avant: array<string, mixed>, apres: array<string, mixed>, change: bool, quantite_en_stock: int, sorties_en_cours: int}
     */
    public static function pourProduit(Produit $produit, ?string $categorieProposeeId): array
    {
        $avant = DestinationsSortieService::resoudrePourProduit($produit);

        $apres = $avant->raison === ResolutionDestinationSortie::RAISON_NON_GERE_EN_STOCK
            ? new ResolutionDestinationSortie(
                $avant->destination,
                $avant->raison,
                $categorieProposeeId,
                $categorieProposeeId ? Categorie::whereKey($categorieProposeeId)->value('nom') : null,
            )
            : DestinationsSortieService::resoudrePourCategorie($categorieProposeeId, $produit->organization_id);

        return [
            'avant' => $avant->toArray(),
            'apres' => $apres->toArray(),
            'change' => $avant->destination !== $apres->destination,
            'quantite_en_stock' => (int) $produit->qte_stock,
            'sorties_en_cours' => $avant->destination !== $apres->destination
                ? self::sortiesEnCoursRefusees($produit->organization_id, [$produit->id => $apres->destination])
                : 0,
        ];
    }

    /**
     * Sorties demandées ou validées dont une ligne porte sur un produit dont la nouvelle destination
     * n'autoriserait plus celle de la sortie.
     *
     * @param  array<string, DestinationSortie>  $destinationsApres  produit => destination après le changement
     */
    private static function sortiesEnCoursRefusees(string $organizationId, array $destinationsApres): int
    {
        if ($destinationsApres === []) {
            return 0;
        }

        return DB::table('sortie_stock_lignes as l')
            ->join('sorties_stock as s', 's.id', '=', 'l.sortie_stock_id')
            ->join('produit_variantes as v', 'v.id', '=', 'l.produit_variante_id')
            ->where('s.organization_id', $organizationId)
            ->whereIn('s.statut', [StatutSortieStock::DEMANDEE->value, StatutSortieStock::VALIDEE->value])
            ->whereIn('v.produit_id', array_keys($destinationsApres))
            ->get(['s.id', 's.destination', 'v.produit_id'])
            ->reject(fn (object $ligne) => $ligne->destination === DestinationSortie::VEHICULE->value
                ? $destinationsApres[$ligne->produit_id]->autoriseVehicule()
                : $destinationsApres[$ligne->produit_id]->autoriseInterne())
            ->pluck('id')
            ->unique()
            ->count();
    }

    /**
     * @param  array<string, array{id: string, nom: string, parent_id: string|null, sorties_autorisees: string|null}>  $catalogue
     * @return list<string>
     */
    private static function descendants(string $categorieId, array $catalogue): array
    {
        $enfants = [];
        foreach ($catalogue as $id => $noeud) {
            $enfants[$noeud['parent_id'] ?? ''][] = $id;
        }

        $resultat = [];
        $aTraiter = $enfants[$categorieId] ?? [];
        while ($aTraiter !== []) {
            $id = array_pop($aTraiter);
            if (in_array($id, $resultat, true) || $id === $categorieId) {
                continue;
            }
            $resultat[] = $id;
            array_push($aTraiter, ...($enfants[$id] ?? []));
        }

        return $resultat;
    }
}
