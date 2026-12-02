<?php

namespace App\Support\Comptabilite;

use App\Enums\TypeVariablePaie;
use App\Models\PaieVariable;
use Illuminate\Support\Collection;

/**
 * Part réellement retenue de chaque retenue d'une ligne de paie (ADR 0075) : d'abord les absences de
 * la période, puis les retenues les plus anciennes, sans jamais dépasser le montant disponible.
 */
final class RepartitionRetenues
{
    /**
     * @param  Collection<int, PaieVariable>  $retenues
     * @return array<string, float> montant retenu, par identifiant de retenue
     */
    public static function repartir(Collection $retenues, float $disponible): array
    {
        $disponible = max(0.0, round($disponible, 2));
        $montants = [];

        foreach ($retenues->sortBy(self::rang(...))->values() as $retenue) {
            $montants[$retenue->id] = min((float) $retenue->montant, $disponible);
            $disponible = round($disponible - $montants[$retenue->id], 2);
        }

        return $montants;
    }

    /** Ordre stable, même quand une retenue issue d'une dépense est recréée avec un autre identifiant. */
    private static function rang(PaieVariable $retenue): string
    {
        return implode('|', [
            $retenue->type === TypeVariablePaie::ABSENCE ? '0' : '1',
            ($retenue->date_origine ?? $retenue->created_at)?->toDateString() ?? '',
            $retenue->depense_id ?? $retenue->origine_id ?? $retenue->id,
        ]);
    }
}
