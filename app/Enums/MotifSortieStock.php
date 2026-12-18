<?php

namespace App\Enums;

/**
 * Motifs d'une sortie de stock (ADR 0079, P-MOT validé le 18/12/2026). « Autre » exige une
 * précision. Le motif est enregistré à la demande et ne change plus après la remise.
 */
enum MotifSortieStock: string
{
    case REMPLACEMENT_USURE = 'remplacement_usure';
    case CREVAISON_DOMMAGE = 'crevaison_dommage';
    case EQUIPEMENT_INITIAL = 'equipement_initial';
    case AUTRE = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::REMPLACEMENT_USURE => 'Remplacement (usure)',
            self::CREVAISON_DOMMAGE => 'Crevaison ou dommage',
            self::EQUIPEMENT_INITIAL => 'Équipement initial',
            self::AUTRE => 'Autre',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $m) => $m->value, self::cases());
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $m) => ['value' => $m->value, 'label' => $m->label()], self::cases());
    }
}
