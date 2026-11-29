<?php

namespace App\Http\Controllers\Rh\MotifsAbsence;

use App\Http\Controllers\Controller;
use App\Models\MotifAbsence;
use App\Services\Rh\MotifAbsenceService;
use App\Support\Rh\ReglesMotifAbsence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class UpdateMotifAbsenceController extends Controller
{
    public function __construct(private readonly MotifAbsenceService $motifs) {}

    public function __invoke(Request $request, MotifAbsence $motifAbsence): RedirectResponse
    {
        ReglesMotifAbsence::autoriser($request, $motifAbsence);

        $this->motifs->renommer($motifAbsence, ReglesMotifAbsence::libelle($request));

        return back()->with('success', 'Motif mis à jour.');
    }
}
