<?php

namespace App\Support\Stock\Ecarts;

/** Étape où un écart de quantité est constaté (ADR 0081). */
enum EtapeEcart: string
{
    case CHARGEMENT_VENTE = 'chargement_vente';
    case CHARGEMENT_TRANSFERT = 'chargement_transfert';
    case RECEPTION_TRANSFERT = 'reception_transfert';
    case RECEPTION_VENTE = 'reception_vente';

    public function label(): string
    {
        return match ($this) {
            self::CHARGEMENT_VENTE => 'Chargement d\'une vente',
            self::CHARGEMENT_TRANSFERT => 'Chargement d\'un transfert',
            self::RECEPTION_TRANSFERT => 'Réception d\'un transfert',
            self::RECEPTION_VENTE => 'Réception d\'une vente',
        };
    }

    public function estChargement(): bool
    {
        return $this === self::CHARGEMENT_VENTE || $this === self::CHARGEMENT_TRANSFERT;
    }
}
