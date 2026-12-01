<?php

namespace App\Http\Controllers\Settings\Paie;

use App\Enums\RythmePaie;
use App\Http\Controllers\Controller;
use App\Services\Rh\Paie\RythmePaieService;
use App\Support\Rh\Paie\PeriodePaie;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Change le rythme de paie de l'organisation, à partir du premier mois non figé (ADR 0073). */
class UpdateRythmePaieController extends Controller
{
    public function __invoke(Request $request, RythmePaieService $service): RedirectResponse
    {
        abort_unless($request->user()->can(RythmePaieService::PERMISSION), 403);

        $data = $request->validate(
            ['rythme' => ['required', Rule::enum(RythmePaie::class)]],
            ['rythme.required' => 'Choisissez un rythme de paie.'],
        );

        $entree = $service->definir($request->user(), RythmePaie::from($data['rythme']));
        $mois = (new PeriodePaie($entree->applicable_du->year, $entree->applicable_du->month))->libelleMois();

        return back()->with('success', "Rythme de paie « {$entree->rythme->label()} » à partir de {$mois}.");
    }
}
