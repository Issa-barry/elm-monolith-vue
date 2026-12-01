<?php

namespace App\Support\Rh;

use App\Models\Contrat;

/** Listes de choix des formulaires de création et de modification d'un contrat. */
final class OptionsContrat
{
    /** @return list<array{value: string, label: string}> */
    public static function unitesPeriodeEssai(): array
    {
        return collect(Contrat::UNITES_PERIODE_ESSAI)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values()->all();
    }
}
