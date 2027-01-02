<?php

namespace App\Support\Stock\Ecarts;

/**
 * Conséquence d'une part d'écart, déduite du motif et de l'étape, jamais choisie (ADR 0081,
 * ECLOG-007). Le traitement ne crée lui-même aucun mouvement : le service de l'étape décide.
 */
enum TraitementEcart: string
{
    /** Marchandise physiquement perdue ou inutilisable. */
    case PERTE = 'perte';
    /** Écart expliqué, sans perte physique. */
    case DOCUMENTE = 'documente';
    /** Marchandise physiquement présente dont la place dans le stock reste à décider. */
    case A_REGULARISER = 'a_regulariser';

    public function label(): string
    {
        return match ($this) {
            self::PERTE => 'Perte',
            self::DOCUMENTE => 'Documenté',
            self::A_REGULARISER => 'À régulariser',
        };
    }
}
