<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Enums\StatutContrat;
use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Models\Employe;
use App\Services\Rh\ContratService;
use App\Services\Rh\DocumentContratService;
use App\Support\Rh\DroitsContrat;
use App\Support\Rh\ReglesContrat;
use App\Support\Rh\ReponseContrat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class UpdateContratController extends Controller
{
    use VerifieAccesContrat;

    public function __invoke(Request $request, Contrat $contrat): RedirectResponse
    {
        $this->authorize('update', $contrat);
        DroitsContrat::exigerPerimetre($contrat->employe);

        // Organisation du contrat, pas celle de l'acteur : le Gate::before du super administrateur
        // laisse passer la Policy, l'employé cible doit rester dans l'organisation du contrat.
        $orgId = $contrat->organization_id;

        $data = ReglesContrat::normaliserConditions(ReglesContrat::sansSalaireNonAutorise($request->validate(ReglesContrat::rules($request), ReglesContrat::messages())));
        DroitsContrat::exigerPerimetre(Employe::where('organization_id', $orgId)->find($data['employe_id']));

        // Contrat actif unique, salarié sorti et chevauchement : mêmes règles qu'à la création,
        // sous verrou de l'employé (ContratService).
        app(ContratService::class)->modifier($contrat, $data, $orgId);

        // PDF remis à jour tout de suite. Après une version signée, une nouvelle version (à faire
        // signer) n'est préparée que si une clause du contrat a réellement changé.
        $erreur = $contrat->statut_contrat === StatutContrat::ACTIF
            ? app(DocumentContratService::class)->genererAutomatiquement($contrat, auth()->user(), apresSignature: $contrat->wasChanged(DocumentContratService::CHAMPS_CONTRACTUELS))
            : null;

        return ReponseContrat::apresEnregistrement($contrat, 'Contrat mis à jour.', $erreur, $this->aAccesContrat(auth()->user(), $contrat));
    }
}
