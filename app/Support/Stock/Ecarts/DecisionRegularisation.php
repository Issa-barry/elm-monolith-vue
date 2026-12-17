<?php

namespace App\Support\Stock\Ecarts;

/**
 * Décision prise sur une part « À régulariser » (ADR 0081, REGUL-003, REGUL-009). Le retour au site
 * source après la réception (D18) est la seule décision enregistrée à ce jour ; les décisions de la
 * fiche du transfert s'ajouteront ici.
 */
enum DecisionRegularisation: string
{
    /** Retour au site source après la réception : entrée au site source par la ligne de retour. */
    case RETOUR_SITE_SOURCE = 'retour_site_source';

    public function label(): string
    {
        return match ($this) {
            self::RETOUR_SITE_SOURCE => 'Retour au site source',
        };
    }

    /** Motifs dont une part peut revenir au site source après la réception (D18). */
    public static function motifsRetournables(): array
    {
        return [MotifEcart::RAMENE_SITE_SOURCE, MotifEcart::ERREUR_CHARGEMENT];
    }
}
