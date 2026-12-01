<?php

namespace App\Http\Controllers\Rh\MotifsAbsence;

use App\Http\Controllers\Controller;
use App\Models\MotifAbsence;
use App\Services\Rh\MotifAbsenceService;
use App\Support\Rh\ReglesMotifAbsence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Active ou désactive un motif — jamais de suppression (historique des absences conservé). */
class ToggleMotifAbsenceController extends Controller
{
    public function __construct(private readonly MotifAbsenceService $motifs) {}

    public function __invoke(Request $request, MotifAbsence $motifAbsence): RedirectResponse
    {
        ReglesMotifAbsence::autoriser($request, $motifAbsence);

        $this->motifs->basculer($motifAbsence);

        return back()->with('success', $motifAbsence->is_active ? 'Motif activé.' : 'Motif désactivé.');
    }
}
