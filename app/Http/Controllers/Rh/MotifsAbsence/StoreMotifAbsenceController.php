<?php

namespace App\Http\Controllers\Rh\MotifsAbsence;

use App\Http\Controllers\Controller;
use App\Services\Rh\MotifAbsenceService;
use App\Support\Rh\ReglesMotifAbsence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StoreMotifAbsenceController extends Controller
{
    public function __construct(private readonly MotifAbsenceService $motifs) {}

    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('rh-referentiels.gerer'), 403);
        $orgId = $request->user()->organization_id;
        abort_if(! $orgId, 403);

        $this->motifs->creer(ReglesMotifAbsence::libelle($request), $orgId);

        return back()->with('success', 'Motif créé.');
    }
}
