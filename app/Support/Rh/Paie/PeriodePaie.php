<?php

namespace App\Support\Rh\Paie;

use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Une période de paie (ADR 0073) : un mois entier (rythme mensuel) ou une quinzaine fixe — du 1er au
 * 15, ou du 16 au dernier jour du mois (13 à 16 jours). Jamais un intervalle glissant.
 *
 * Les éléments calculés au mois (primes mensuelles, ponctuelles, en pourcentage, montants saisis
 * chaque mois) sont versés avec la période qui termine le mois : le mois entier ou la 2e quinzaine.
 */
final class PeriodePaie
{
    public const MOIS_ENTIER = 0;

    public const PREMIERE_QUINZAINE = 1;

    public const DEUXIEME_QUINZAINE = 2;

    public const QUINZAINES = [self::MOIS_ENTIER, self::PREMIERE_QUINZAINE, self::DEUXIEME_QUINZAINE];

    private const MOIS = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
        'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        public readonly int $annee,
        public readonly int $mois,
        public readonly int $quinzaine = self::MOIS_ENTIER,
    ) {
        if ($mois < 1 || $mois > 12 || ! in_array($quinzaine, self::QUINZAINES, true)) {
            throw new InvalidArgumentException("Période de paie invalide : {$mois}/{$annee}, quinzaine {$quinzaine}.");
        }
    }

    /** Période qui contient ce jour, pour le rythme donné (quinzaine 0 = mois entier). */
    public static function contenant(Carbon $jour, bool $parQuinzaine): self
    {
        $quinzaine = ! $parQuinzaine ? self::MOIS_ENTIER : ($jour->day <= 15 ? self::PREMIERE_QUINZAINE : self::DEUXIEME_QUINZAINE);

        return new self($jour->year, $jour->month, $quinzaine);
    }

    public function debutMois(): Carbon
    {
        return Carbon::create($this->annee, $this->mois, 1)->startOfDay();
    }

    public function finMois(): Carbon
    {
        return Carbon::create($this->annee, $this->mois, $this->debutMois()->daysInMonth)->startOfDay();
    }

    public function joursMois(): int
    {
        return $this->debutMois()->daysInMonth;
    }

    public function du(): Carbon
    {
        return $this->quinzaine === self::DEUXIEME_QUINZAINE
            ? Carbon::create($this->annee, $this->mois, 16)->startOfDay()
            : $this->debutMois();
    }

    public function au(): Carbon
    {
        return $this->quinzaine === self::PREMIERE_QUINZAINE
            ? Carbon::create($this->annee, $this->mois, 15)->startOfDay()
            : $this->finMois();
    }

    public function jours(): int
    {
        return (int) $this->du()->diffInDays($this->au()) + 1;
    }

    public function estMoisEntier(): bool
    {
        return $this->quinzaine === self::MOIS_ENTIER;
    }

    /** Porte les éléments calculés au mois : le mois entier ou la 2e quinzaine. */
    public function porteLesElementsMensuels(): bool
    {
        return $this->quinzaine !== self::PREMIERE_QUINZAINE;
    }

    /** « 1re quinzaine (1er au 15) », « 2e quinzaine (16 au 31) » ; null pour un mois entier. */
    public function libelleQuinzaine(): ?string
    {
        return match ($this->quinzaine) {
            self::PREMIERE_QUINZAINE => '1re quinzaine (1er au 15)',
            self::DEUXIEME_QUINZAINE => '2e quinzaine (16 au '.$this->joursMois().')',
            default => null,
        };
    }

    public function libelleMois(): string
    {
        return self::MOIS[$this->mois].' '.$this->annee;
    }

    /** « novembre 2026 » ou « décembre 2026, 1re quinzaine (1er au 15) ». */
    public function libelle(): string
    {
        $quinzaine = $this->libelleQuinzaine();

        return $quinzaine === null ? $this->libelleMois() : $this->libelleMois().', '.$quinzaine;
    }

    /** Ordre chronologique (les deux quinzaines d'un mois se suivent). */
    public function rang(): int
    {
        return ($this->annee * 12 + $this->mois - 1) * 3 + $this->quinzaine;
    }
}
