<?php

namespace App\Enums;

/**
 * Nature de valorisation d'un mouvement de stock (ADR 0079, STK-022) : elle dit à quelle valeur
 * unitaire le mouvement change la valeur valorisée de l'organisation.
 */
enum NatureValorisation: string
{
    /** Entrée d'une réception d'achat, au coût de la ligne de réception (STK-021). */
    case ACHAT = 'achat';

    /** Retour d'une marchandise sortie (vente, transfert), à la valeur unitaire de sa sortie. */
    case RETOUR = 'retour';

    /** Contre-mouvement, à la valeur unitaire du mouvement qu'il annule. */
    case ANNULATION = 'annulation';

    /** Départ ou réception d'un transfert : au CUMP pour la traçabilité, sans effet sauf perte. */
    case TRANSFERT = 'transfert';

    /** Tout autre mouvement (vente, point de vente, ajustement…), au CUMP du moment. */
    case STANDARD = 'standard';

    public function label(): string
    {
        return match ($this) {
            self::ACHAT => 'Achat',
            self::RETOUR => 'Retour',
            self::ANNULATION => 'Annulation',
            self::TRANSFERT => 'Transfert',
            self::STANDARD => 'Coût moyen',
        };
    }
}
