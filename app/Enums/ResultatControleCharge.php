<?php

namespace App\Enums;

/** Résultat du contrôle de la charge totale, pour le poids ou pour le volume (ADR 0084, section 4.3). */
enum ResultatControleCharge: string
{
    case CONFORME = 'conforme';
    case INCOMPLET = 'incomplet';
    case DEPASSEMENT = 'depassement';
    /** Aucune limite sur le véhicule : jamais présenté comme conforme. */
    case NON_CONTROLE = 'non_controle';

    public function label(): string
    {
        return match ($this) {
            self::CONFORME => 'Conforme',
            self::INCOMPLET => 'Contrôle incomplet',
            self::DEPASSEMENT => 'Dépassement',
            self::NON_CONTROLE => 'Non contrôlé',
        };
    }
}
