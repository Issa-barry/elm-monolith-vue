<?php

namespace App\Support\Stock\Sorties;

use App\Models\SortieStock;
use Illuminate\Database\Eloquent\Builder;

/**
 * Recherche texte des bons de sortie : numéro, véhicule (immatriculation figée ou actuelle, nom),
 * propriétaire figé, agence bénéficiaire, produit (libellé figé, nom, n° de série). Partagée par la
 * liste des bons et par les imputations issues du stock de la liste des dépenses (ADR 0083), pour
 * qu'une même saisie retrouve les mêmes bons. Regroupée : la recherche ne doit jamais élargir le
 * périmètre.
 */
final class RechercheSorties
{
    /**
     * @param  Builder<SortieStock>  $query  requête sur `sorties_stock`
     */
    public static function appliquer(Builder $query, string $recherche): Builder
    {
        $recherche = trim($recherche);
        if ($recherche === '') {
            return $query;
        }

        $like = '%'.$recherche.'%';

        return $query->where(fn (Builder $q) => $q
            ->where('numero', 'like', $like)
            ->orWhere('vehicule_immatriculation', 'like', $like)
            ->orWhere('proprietaire_nom', 'like', $like)
            ->orWhere('site_beneficiaire_nom', 'like', $like)
            ->orWhereHas('vehicule', fn (Builder $q) => $q->where('immatriculation', 'like', $like)->orWhere('nom_vehicule', 'like', $like))
            ->orWhereHas('lignes', fn (Builder $q) => $q->where('libelle_snapshot', 'like', $like)->orWhere('numero_serie', 'like', $like)
                ->orWhereHas('variante.produit', fn (Builder $q) => $q->where('nom', 'like', $like))));
    }
}
