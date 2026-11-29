<?php

namespace App\Http\Controllers\Rh\MotifsAbsence;

use App\Http\Controllers\Controller;
use App\Models\MotifAbsence;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Paramètres → RH → Motifs d'absence (permission `rh-referentiels.gerer`, comme les fonctions et
 * services RH). Pas de suppression : un motif se désactive, l'historique des absences est conservé.
 */
class IndexMotifAbsenceController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless($request->user()->can('rh-referentiels.gerer'), 403);

        $motifs = MotifAbsence::where('organization_id', $request->user()->organization_id)
            ->withCount('absences')
            ->ordonnes()
            ->get()
            ->map(fn (MotifAbsence $m) => [
                'id' => $m->id,
                'libelle' => $m->libelle,
                'is_active' => $m->is_active,
                'absences_count' => $m->absences_count,
            ]);

        return Inertia::render('MotifsAbsence/Index', ['motifs' => $motifs]);
    }
}
