<?php

namespace App\Enums;

/**
 * Cycle d'un bon de sortie de stock (ADR 0079, STK-040 à STK-048) :
 * demandée → validée (quantités réservées) → remise (stock sorti, valeur figée) ; annulée avant
 * la remise. Une remise refusée parce que le montant dépasse le plafond de la règle figée ramène
 * la sortie à « demandée » (STK-046).
 */
enum StatutSortieStock: string
{
    case DEMANDEE = 'demandee';
    case VALIDEE = 'validee';
    case REMISE = 'remise';
    case ANNULEE = 'annulee';

    public function label(): string
    {
        return match ($this) {
            self::DEMANDEE => 'Demandée',
            self::VALIDEE => 'Validée',
            self::REMISE => 'Remise',
            self::ANNULEE => 'Annulée',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $s) => ['value' => $s->value, 'label' => $s->label()], self::cases());
    }
}
