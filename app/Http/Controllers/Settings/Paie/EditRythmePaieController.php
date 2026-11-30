<?php

namespace App\Http\Controllers\Settings\Paie;

use App\Enums\RythmePaie;
use App\Http\Controllers\Controller;
use App\Services\Rh\Paie\RythmePaieService;
use App\Support\Rh\Paie\PeriodePaie;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Paramètres → RH → Rythme de paie : mensuel ou deux fois par mois, pour toute l'organisation (ADR 0073). */
class EditRythmePaieController extends Controller
{
    public function __invoke(Request $request, RythmePaieService $service): Response
    {
        $user = $request->user();
        abort_unless($user->organization_id && $user->can(RythmePaieService::PERMISSION), 403);

        $orgId = $user->organization_id;
        $applicable = $service->premierMoisApplicable($orgId);
        $moisEnCours = now();

        return Inertia::render('settings/RythmePaie', [
            'rythme_actuel' => $service->rythmeDuMois($orgId, $moisEnCours->year, $moisEnCours->month)->value,
            'rythme_applicable' => $service->rythmeDuMois($orgId, $applicable->year, $applicable->month)->value,
            'applicable_du' => $applicable->toDateString(),
            'applicable_du_libelle' => ucfirst((new PeriodePaie($applicable->year, $applicable->month))->libelleMois()),
            'options' => RythmePaie::options(),
            'historique' => $service->historique($orgId),
            // Tant que la Comptabilité ne paie pas encore par quinzaine, le serveur refuse ce rythme.
            'quinzaines_disponibles' => (bool) config('paie.quinzaines_disponibles'),
        ]);
    }
}
