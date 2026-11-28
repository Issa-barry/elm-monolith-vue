<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Enums\StatutContrat;
use App\Enums\TypeContrat;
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
use Illuminate\Support\Facades\DB;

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

        // CDI => date_fin null
        if ($data['type_contrat'] === TypeContrat::CDI->value) {
            $data['date_fin'] = null;
        }

        // Statut non envoyé : le statut actuel est conservé (la colonne n'accepte pas null).
        if (($data['statut_contrat'] ?? null) === null) {
            unset($data['statut_contrat']);
        }

        $contrats = app(ContratService::class);

        DB::transaction(function () use ($contrat, $data, $orgId, $contrats) {
            $employe = $contrats->verrouillerEmploye($data['employe_id'], $orgId);

            $statutFinal = $data['statut_contrat'] ?? $contrat->statut_contrat->value;
            if ($statutFinal === StatutContrat::ACTIF->value) {
                $contrats->assertAucunAutreContratActif($employe->id, $contrat->id);
                // Réactiver un contrat d'un salarié sorti équivaudrait à une réembauche non définie.
                if ($contrat->statut_contrat !== StatutContrat::ACTIF) {
                    $contrats->assertPasSorti($employe);
                }
            }
            // Un contrat terminé sans date de fin n'a pas de période connue (ignoré comme dans la paie).
            if ($statutFinal === StatutContrat::ACTIF->value || ($data['date_fin'] ?? null) !== null) {
                $contrats->assertPasDeChevauchement($employe->id, $data['date_debut'], $data['date_fin'] ?? null, $contrat->id);
            }

            $contrat->update($data);
        });

        // PDF remis à jour tout de suite. Après une version signée, une nouvelle version (à faire
        // signer) n'est préparée que si une clause du contrat a réellement changé.
        $erreur = $contrat->statut_contrat === StatutContrat::ACTIF
            ? app(DocumentContratService::class)->genererAutomatiquement($contrat, auth()->user(), apresSignature: $contrat->wasChanged(DocumentContratService::CHAMPS_CONTRACTUELS))
            : null;

        return ReponseContrat::apresEnregistrement($contrat, 'Contrat mis à jour.', $erreur, $this->aAccesContrat(auth()->user(), $contrat));
    }
}
