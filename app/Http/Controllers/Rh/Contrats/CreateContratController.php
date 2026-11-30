<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Enums\StatutContrat;
use App\Enums\StatutEmploye;
use App\Enums\StatutTypeRemuneration;
use App\Enums\TypeContrat;
use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\TypeRemuneration;
use App\Services\Rh\AffectationRemunerationService;
use App\Services\Rh\ModeleContratService;
use App\Services\Rh\Paie\CalendrierPaieService;
use App\Services\Rh\PdgService;
use App\Services\SiteScopeService;
use App\Support\Rh\DroitsContrat;
use App\Support\Rh\OptionsContrat;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CreateContratController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $this->authorize('create', Contrat::class);

        $orgId = auth()->user()->organization_id;

        // Salariés actifs des agences de rattachement. Le contrat actif est signalé dès le choix de
        // l'employé : la création sera refusée tant qu'il n'est pas terminé (ContratService).
        $user = auth()->user();
        $employes = Employe::with(['personne', 'contratActif'])
            ->where('organization_id', $orgId)
            ->where('statut', StatutEmploye::ACTIF->value)
            ->when(! $user->agitSurToutesLesAgences(), fn ($q) => $q->whereIn('site_id', app(SiteScopeService::class)->assignedSiteIds($user)))
            ->get(['id', 'personne_id', 'matricule'])
            ->sortBy('nom')
            ->map(fn ($e) => [
                'value' => $e->id,
                'label' => "{$e->prenom} {$e->nom} ({$e->matricule})",
                'contrat_actif' => $e->contratActif ? [
                    'id' => $e->contratActif->id,
                    'type_contrat_label' => $e->contratActif->type_contrat->label(),
                    'date_debut' => $e->contratActif->date_debut?->format('d/m/Y'),
                ] : null,
            ])->values();

        $pdg = app(PdgService::class)->actuel($orgId);

        return Inertia::render('Contrats/Create', [
            'employes' => $employes,
            'type_contrat_options' => TypeContrat::options(),
            'statut_contrat_options' => StatutContrat::options(),
            'unites_periode_essai' => OptionsContrat::unitesPeriodeEssai(),
            'employe_id_prefill' => $request->query('employe_id'),
            // Signataire repris automatiquement ; sans PDG, la création est refusée (ADR 0048).
            'pdg' => $pdg ? ['nom' => PdgService::nom($pdg), 'qualite' => PdgService::QUALITE] : null,
            'message_pdg_absent' => PdgService::MESSAGE_ABSENT,
            // Type sans modèle actif : signalé dès l'ouverture, création refusée (StoreContratController).
            'modeles_absents' => (object) app(ModeleContratService::class)->messagesTypesSansModele($orgId),
            'primes_contrat' => DroitsContrat::peutAjouterPrimes() ? $this->optionsPrimes($orgId, $employes->pluck('value')->all()) : null,
        ]);
    }

    /**
     * @param  list<string>  $employeIds
     * @return array<string, mixed>
     */
    private function optionsPrimes(string $orgId, array $employeIds): array
    {
        return [
            'premier_jour_modifiable' => app(CalendrierPaieService::class)->premierJourModifiable($orgId)?->toDateString(),
            'par_employe' => (object) app(AffectationRemunerationService::class)->primesOccupeesParEmploye($orgId, $employeIds),
            // Seuls les types actifs sont attribuables (assertTypeAttribuable).
            'types' => TypeRemuneration::where('organization_id', $orgId)
                ->where('statut', StatutTypeRemuneration::ACTIF->value)
                ->orderBy('libelle')
                ->get()
                ->map(fn (TypeRemuneration $t) => [
                    'value' => $t->id,
                    'label' => $t->libelle,
                    'valorise' => $t->categorie->estValorise(),
                    'mode_calcul' => $t->mode_calcul->value,
                    'periodicite' => $t->periodicite->value,
                    'periodicite_label' => $t->periodicite->label(),
                    'nature_montant' => $t->nature_montant->value,
                    'cumul_autorise' => $t->cumul_autorise,
                    'montant_defaut' => $t->montant_defaut !== null ? (float) $t->montant_defaut : null,
                    'taux_defaut' => $t->taux_defaut !== null ? (float) $t->taux_defaut : null,
                ])
                ->values()
                ->all(),
        ];
    }
}
