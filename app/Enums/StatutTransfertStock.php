<?php

namespace App\Enums;

/**
 * Cycle d'un transfert de stock entre sites (ADR 0079, STK-030 à STK-033) :
 * demandé → validé (quantités réservées au site source) → expédié (sorti du site source, en
 * transit) → reçu (une seule réception, qui clôt) ; un transfert expédié jamais reçu se clôt
 * « non reçu » ; annulé avant l'expédition.
 */
enum StatutTransfertStock: string
{
    case DEMANDE = 'demande';
    case VALIDE = 'valide';
    case EXPEDIE = 'expedie';
    case RECU = 'recu';
    case NON_RECU = 'non_recu';
    case ANNULE = 'annule';

    public function label(): string
    {
        return match ($this) {
            self::DEMANDE => 'Demandé',
            self::VALIDE => 'Validé',
            self::EXPEDIE => 'En transit',
            self::RECU => 'Reçu',
            self::NON_RECU => 'Clos non reçu',
            self::ANNULE => 'Annulé',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $s) => ['value' => $s->value, 'label' => $s->label()], self::cases());
    }
}
