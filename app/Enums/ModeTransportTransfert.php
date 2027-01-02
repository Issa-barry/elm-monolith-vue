<?php

namespace App\Enums;

/** Moyen de transport d'un transfert entre sites (ADR 0084, TRL-007 à TRL-009). */
enum ModeTransportTransfert: string
{
    /** Véhicule de la flotte, avec son équipe : blocage, capacité et commissions s'appliquent. */
    case FLOTTE = 'flotte';

    /** Transporteur ou porteur extérieur : ni capacité, ni rotation, ni carburant, ni commission. */
    case AUTRE = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::FLOTTE => 'Véhicule de la flotte',
            self::AUTRE => 'Autre moyen de transport',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $mode) => ['value' => $mode->value, 'label' => $mode->label()], self::cases());
    }
}
