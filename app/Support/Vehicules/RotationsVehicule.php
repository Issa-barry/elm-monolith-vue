<?php

namespace App\Support\Vehicules;

use App\Enums\StatutCommandeVente;
use App\Enums\StatutTransfert;
use App\Support\Periodes\Periode;
use Illuminate\Database\Query\Builder;

/**
 * Définition unique d'une **rotation** (départ chargé d'un véhicule), partagée par Stat-Véhicules
 * (docs/tableau-de-bord-vehicules.md) et la fréquence de ravitaillement de Stat-Carburant & Pneus
 * (docs/tableau-de-bord-carburant-pneus.md) :
 *
 * - **vente** avec un véhicule, partie (statuts de VENTES_PARTIES), datée du chargement validé
 *   (`chargement_valide_at`), ou de sa validation (`validated_at`) pour une vente au comptoir partie
 *   en livraison dès sa création ; ventes non parties, annulées ou annulées pour erreur de saisie
 *   exclues ;
 * - **transfert** avec un véhicule, au départ réel (`date_depart_reelle`, au jour près), hors annulés.
 *
 * Chaque vente ou transfert est une rotation : aucun regroupement de départs proches.
 */
final class RotationsVehicule
{
    /** Une vente à ces statuts est partie chargée (rotation). */
    public const VENTES_PARTIES = [
        StatutCommandeVente::LIVRAISON_EN_COURS,
        StatutCommandeVente::LIVREE,
        StatutCommandeVente::FACTURATION,
        StatutCommandeVente::CLOTUREE,
        StatutCommandeVente::RETOURNEE,
    ];

    /** @return list<string> */
    public static function statutsVentesParties(): array
    {
        return array_map(fn (StatutCommandeVente $s) => $s->value, self::VENTES_PARTIES);
    }

    /** Date de départ d'une vente : chargement validé, sinon validation (vente au comptoir). */
    public static function departVente(string $alias = 'cv'): string
    {
        return "COALESCE({$alias}.chargement_valide_at, {$alias}.validated_at)";
    }

    /** Ventes parties avec un véhicule, non supprimées (sans période). */
    public static function ventesParties(Builder $query, string $alias = 'cv'): Builder
    {
        return $query
            ->whereNull("{$alias}.deleted_at")
            ->whereNotNull("{$alias}.vehicule_id")
            ->whereIn("{$alias}.statut", self::statutsVentesParties());
    }

    /**
     * Ventes parties dans la période : chargement validé dans la période, ou, sans chargement validé,
     * validation dans la période. Deux conditions plutôt qu'un COALESCE : chaque colonne garde son index.
     */
    public static function ventesPartiesDans(Builder $query, Periode $periode, string $alias = 'cv'): Builder
    {
        return self::ventesParties($query, $alias)
            ->where(fn ($q) => $q
                ->where(fn ($a) => $periode->appliquer($a->whereNotNull("{$alias}.chargement_valide_at"), "{$alias}.chargement_valide_at"))
                ->orWhere(fn ($b) => $periode->appliquer($b->whereNull("{$alias}.chargement_valide_at")->whereNotNull("{$alias}.validated_at"), "{$alias}.validated_at")));
    }

    /** Transferts partis avec un véhicule (départ réel daté, hors annulés), non supprimés (sans période). */
    public static function transfertsPartis(Builder $query, string $alias = 't'): Builder
    {
        return $query
            ->whereNull("{$alias}.deleted_at")
            ->whereNotNull("{$alias}.vehicule_id")
            ->whereNotNull("{$alias}.date_depart_reelle")
            ->where("{$alias}.statut", '!=', StatutTransfert::ANNULE->value);
    }

    /** Transferts partis dans la période (départ réel, colonne de type date). */
    public static function transfertsPartisDans(Builder $query, Periode $periode, string $alias = 't'): Builder
    {
        return $periode->appliquer(self::transfertsPartis($query, $alias), "{$alias}.date_depart_reelle", true);
    }
}
