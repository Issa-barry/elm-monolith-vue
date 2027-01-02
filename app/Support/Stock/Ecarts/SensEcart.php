<?php

namespace App\Support\Stock\Ecarts;

/** Sens d'un écart de quantité, toujours calculé par le serveur (ADR 0081, ECLOG-001). */
enum SensEcart: string
{
    case CONFORME = 'conforme';
    case SURPLUS = 'surplus';
    case MANQUANT = 'manquant';

    /** Écart = quantité saisie − quantité de référence. */
    public static function depuis(int $ecart): self
    {
        return match (true) {
            $ecart > 0 => self::SURPLUS,
            $ecart < 0 => self::MANQUANT,
            default => self::CONFORME,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::CONFORME => 'Conforme',
            self::SURPLUS => 'Surplus',
            self::MANQUANT => 'Manquant',
        };
    }
}
