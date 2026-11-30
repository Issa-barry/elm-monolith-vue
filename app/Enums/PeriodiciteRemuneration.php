<?php

namespace App\Enums;

enum PeriodiciteRemuneration: string
{
    case MENSUELLE = 'mensuelle';
    case PONCTUELLE = 'ponctuelle';
    /**
     * Versée à chaque quinzaine de paie, du 1er au 15 puis du 16 au dernier jour du mois (ADR 0073).
     * Montant fixe seulement ; réservée aux organisations payées deux fois par mois.
     */
    case QUINZAINE = 'quinzaine';

    public function label(): string
    {
        return match ($this) {
            self::MENSUELLE => 'Mensuelle',
            self::PONCTUELLE => 'Ponctuelle',
            self::QUINZAINE => 'Tous les 2 semaines',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $p) => ['value' => $p->value, 'label' => $p->label()], self::cases());
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
