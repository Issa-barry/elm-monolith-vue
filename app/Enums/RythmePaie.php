<?php

namespace App\Enums;

use App\Support\Rh\Paie\PeriodePaie;

/** Rythme de paie d'une organisation (ADR 0073) : un mois entier, ou deux quinzaines fixes. */
enum RythmePaie: string
{
    case MENSUEL = 'mensuel';
    case QUINZAINE = 'quinzaine';

    public function label(): string
    {
        return match ($this) {
            self::MENSUEL => 'Mensuel',
            self::QUINZAINE => 'Deux fois par mois',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::MENSUEL => 'Une paie par mois, du 1er au dernier jour du mois.',
            self::QUINZAINE => 'Deux paies par mois : du 1er au 15, puis du 16 au dernier jour du mois.',
        };
    }

    /** @return list<int> quinzaines d'un mois payé à ce rythme */
    public function quinzaines(): array
    {
        return match ($this) {
            self::MENSUEL => [PeriodePaie::MOIS_ENTIER],
            self::QUINZAINE => [PeriodePaie::PREMIERE_QUINZAINE, PeriodePaie::DEUXIEME_QUINZAINE],
        };
    }

    /** @return list<array{value: string, label: string, description: string}> */
    public static function options(): array
    {
        return array_map(fn (self $r) => ['value' => $r->value, 'label' => $r->label(), 'description' => $r->description()], self::cases());
    }
}
