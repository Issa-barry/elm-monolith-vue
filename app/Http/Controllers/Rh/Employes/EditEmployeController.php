<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Enums\Civilite;
use App\Enums\StatutEmploye;
use App\Enums\TypeEmploye;
use App\Http\Controllers\Controller;
use App\Models\Employe;
use App\Support\Rh\EmployePresenter;
use App\Support\Rh\LiensContactUrgence;
use App\Support\Rh\Nationalites;
use App\Support\Rh\OptionsEmploye;
use App\Support\Rh\PerimetreEmploye;
use Inertia\Inertia;
use Inertia\Response;

class EditEmployeController extends Controller
{
    public function __invoke(Employe $employe): Response
    {
        $this->authorize('update', $employe);
        abort_unless(PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);

        $orgId = auth()->user()->organization_id;

        return Inertia::render('Employes/Edit', [
            'employe' => EmployePresenter::toDetail($employe),
            'type_employe_options' => TypeEmploye::options(),
            // Un salarié sorti garde son statut (lecture seule) : seul « Annuler le départ » le rétablit.
            'statut_options' => $employe->statut === StatutEmploye::SORTI ? StatutEmploye::options() : OptionsEmploye::statutsSaisissables(),
            'sites' => OptionsEmploye::siteOptions($orgId),
            'fonctions' => OptionsEmploye::fonctionOptions($orgId),
            'services' => OptionsEmploye::serviceOptions($orgId, $employe->service_rh_id),
            'civilite_options' => Civilite::options(),
            'nationalite_options' => Nationalites::options($employe->personne?->nationalite),
            'lien_contact_options' => LiensContactUrgence::options(),
        ]);
    }
}
