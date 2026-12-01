<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Enums\TypeContrat;
use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Models\Employe;
use App\Services\Rh\ContratService;
use App\Services\Rh\DocumentContratService;
use App\Services\Rh\ModeleContratService;
use App\Services\Rh\PdgService;
use App\Support\Rh\DroitsContrat;
use App\Support\Rh\ReglesContrat;
use App\Support\Rh\ReponseContrat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StoreContratController extends Controller
{
    use VerifieAccesContrat;

    public function __invoke(Request $request): RedirectResponse
    {
        $this->authorize('create', Contrat::class);

        $orgId = auth()->user()->organization_id;
        abort_if(! $orgId, 403);

        $data = ReglesContrat::sansSalaireNonAutorise($request->validate(ReglesContrat::rules($request, creation: true), ReglesContrat::messages()));
        DroitsContrat::exigerPerimetre(Employe::where('organization_id', $orgId)->find($data['employe_id']));

        // Pas de contrat sans PDG désigné, signataire de tous les contrats (ADR 0048) : le PDF
        // ne pourrait pas être produit, aucun autre salarié n'est pris à sa place.
        app(PdgService::class)->exiger($orgId);
        // Ni modèle actif du type : le PDF ne pourrait pas être produit, la saisie est refusée.
        app(ModeleContratService::class)->exigerActif($orgId, TypeContrat::from($data['type_contrat']), 'type_contrat');

        $primes = array_values($data['primes'] ?? []);
        unset($data['primes']);
        abort_if($primes !== [] && ! DroitsContrat::peutAjouterPrimes(), 403);

        // Contrat et primes en une seule opération : si une prime est refusée, rien n'est enregistré.
        // Règle « un seul contrat actif », sous verrou de l'employé : commune avec l'import RH.
        $contrat = app(ContratService::class)->creerAvecPrimes(ReglesContrat::normaliserConditions($data), $primes, $orgId, auth()->user());

        // PDF produit tout de suite ; un échec n'annule pas le contrat (nouvelle tentative possible).
        $erreur = app(DocumentContratService::class)->genererAutomatiquement($contrat, auth()->user());

        $nombre = count($primes);
        $succes = match (true) {
            $nombre === 0 => 'Contrat créé.',
            $nombre === 1 => 'Contrat créé avec 1 prime validée.',
            default => "Contrat créé avec {$nombre} primes validées.",
        };

        return ReponseContrat::apresEnregistrement($contrat, $succes, $erreur, $this->aAccesContrat(auth()->user(), $contrat));
    }
}
