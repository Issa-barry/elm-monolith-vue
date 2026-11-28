<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Enums\Civilite;
use App\Enums\TypeEmploye;
use App\Http\Controllers\Controller;
use App\Models\Employe;
use App\Support\Rh\LiensContactUrgence;
use App\Support\Rh\Nationalites;
use App\Support\Rh\OptionsEmploye;
use Inertia\Inertia;
use Inertia\Response;

class CreateEmployeController extends Controller
{
    public function __invoke(): Response
    {
        $this->authorize('create', Employe::class);

        $orgId = auth()->user()->organization_id;

        return Inertia::render('Employes/Create', [
            'type_employe_options' => TypeEmploye::options(),
            'statut_options' => OptionsEmploye::statutsSaisissables(),
            'sites' => OptionsEmploye::siteOptions($orgId),
            'fonctions' => OptionsEmploye::fonctionOptions($orgId),
            'services' => OptionsEmploye::serviceOptions($orgId),
            'civilite_options' => Civilite::options(),
            'nationalite_options' => Nationalites::options(),
            'lien_contact_options' => LiensContactUrgence::options(),
        ]);
    }
}
