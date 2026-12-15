<?php

namespace App\Support\Depenses;

use App\Models\Parametre;
use Carbon\CarbonImmutable;

/**
 * Règle des commandes entre deux ravitaillements (DEPCARB-009, docs/depenses-carburant-commande.md) :
 * **seule source** de l'activation, du seuil et de la date d'entrée en vigueur du contrôle, lue par
 * le contrôle serveur de la saisie (FrequenceCarburantService) et par la carte « Anomalies de
 * ravitaillement » de Stat-Carburant & Pneus (docs/anomalies-ravitaillement.md). Le réglage est fait
 * dans Paramètres → Dépenses, par organisation.
 */
final class RegleRavitaillement
{
    /** Contrôle de saisie actif pour l'organisation (défaut : actif). */
    public static function actif(string $orgId): bool
    {
        return Parametre::isDepensesControleFrequenceCarburantActif($orgId);
    }

    /** Nombre de commandes à réaliser après un plein avant le plein suivant (défaut : 3). */
    public static function seuil(string $orgId): int
    {
        return Parametre::getDepensesCommandesEntrePleins($orgId);
    }

    /**
     * Date réelle de la dernière activation du contrôle serveur (pas la date de création du
     * paramètre) ; null quand il est désactivé : aucune anomalie ne peut alors être « avérée ».
     */
    public static function controleEnVigueurDepuis(string $orgId): ?CarbonImmutable
    {
        $depuis = Parametre::getDepensesControleFrequenceCarburantDepuis($orgId);

        return $depuis === null ? null : CarbonImmutable::instance($depuis);
    }
}
