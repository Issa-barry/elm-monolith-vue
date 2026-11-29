<?php

namespace App\Support\Rh;

use App\Models\MotifAbsence;
use Illuminate\Http\Request;

/**
 * Motifs d'absence (Paramètres → RH, docs/rh-absences.md) : accès à un motif existant et saisie du
 * libellé, communs à la création, au renommage et à l'activation.
 */
final class ReglesMotifAbsence
{
    public static function autoriser(Request $request, MotifAbsence $motif): void
    {
        abort_unless($request->user()->can('rh-referentiels.gerer'), 403);
        // Contrôle explicite : le Gate::before du super administrateur ne vérifie pas l'organisation.
        abort_if($motif->organization_id !== $request->user()->organization_id, 403);
    }

    public static function libelle(Request $request): string
    {
        return $request->validate(
            ['libelle' => ['required', 'string', 'max:100']],
            ['libelle.required' => 'Le libellé est obligatoire.', 'libelle.max' => 'Le libellé ne doit pas dépasser 100 caractères.'],
        )['libelle'];
    }
}
