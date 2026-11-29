<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Enums\StatutContrat;
use App\Enums\TypeContrat;
use App\Http\Controllers\Controller;
use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\Employe;
use App\Services\Rh\DocumentContratService;
use App\Services\SiteScopeService;
use App\Support\Rh\ContratPresenter;
use App\Support\Rh\DroitsContrat;
use App\Support\Rh\OptionsContrat;
use Inertia\Inertia;
use Inertia\Response;

class EditContratController extends Controller
{
    public function __invoke(Contrat $contrat): Response
    {
        $this->authorize('update', $contrat);
        DroitsContrat::exigerPerimetreContrat($contrat);

        $user = auth()->user();
        $orgId = $user->organization_id;

        // Salariés des agences de rattachement, comme à la création : ceux vers qui la
        // modification serait acceptée (DroitsContrat::exigerPerimetre).
        $employes = Employe::with('personne')
            ->where('organization_id', $orgId)
            ->when(! $user->agitSurToutesLesAgences(), fn ($q) => $q->whereIn('site_id', app(SiteScopeService::class)->assignedSiteIds($user)))
            ->get(['id', 'personne_id', 'matricule'])
            ->sortBy('nom')
            ->map(fn ($e) => [
                'value' => $e->id,
                'label' => "{$e->prenom} {$e->nom} ({$e->matricule})",
            ])->values();

        return Inertia::render('Contrats/Edit', [
            'contrat' => ContratPresenter::toRow($contrat),
            'employes' => $employes,
            'type_contrat_options' => TypeContrat::options(),
            'statut_contrat_options' => StatutContrat::options(),
            'unites_periode_essai' => OptionsContrat::unitesPeriodeEssai(),
            // Lecture seule ici : un montant se change sur la fiche du salarié, qui garde
            // l'historique (AFF-006, AFF-007). null sans le droit de voir les primes.
            'primes' => auth()->user()->can('rh-affectations-remuneration.read')
                ? app(DocumentContratService::class)->avantagesDisponibles($contrat)
                    ->map(fn (AffectationRemuneration $a) => app(DocumentContratService::class)->texteAvantage($a))
                    ->values()
                : null,
        ]);
    }
}
