<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Enums\StatutContrat;
use App\Enums\StatutEmploye;
use App\Enums\TypeContrat;
use App\Enums\TypeEmploye;
use App\Http\Controllers\Controller;
use App\Models\AffectationRemuneration;
use App\Models\Employe;
use App\Models\Site;
use App\Models\User;
use App\Services\SiteScopeService;
use App\Support\Rh\EmployePresenter;
use App\Support\Rh\OptionsEmploye;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IndexEmployeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $this->authorize('viewAny', Employe::class);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $filters = $request->only(['statut', 'type_employe', 'type_contrat', 'fonction_rh_id', 'service_rh_id', 'search', 'primes']);
        $filtreSiteIds = $user->voitToutesLesAgences()
            ? array_values(array_filter((array) $request->input('site_ids', [])))
            : [];

        $query = Employe::with(['personne', 'site:id,nom,code', 'fonction:id,libelle', 'service:id,libelle', 'contratActif'])
            ->where('organization_id', $orgId);

        // Périmètre de consultation : ses agences, sauf vision de toutes les agences (ADR 0025).
        app(SiteScopeService::class)->applyToQuery($query, $user);

        if ($filtreSiteIds !== []) {
            $query->whereIn('site_id', $filtreSiteIds);
        }

        if (! empty($filters['fonction_rh_id'])) {
            $query->where('fonction_rh_id', $filters['fonction_rh_id']);
        }

        if (! empty($filters['service_rh_id'])) {
            $query->where('service_rh_id', $filters['service_rh_id']);
        }

        if (! empty($filters['statut'])) {
            $query->where('statut', $filters['statut']);
        }

        if (! empty($filters['type_employe'])) {
            $query->where('type_employe', $filters['type_employe']);
        }

        if (! empty($filters['type_contrat'])) {
            $query->whereHas('contrats', function ($q) use ($filters) {
                $q->where('type_contrat', $filters['type_contrat'])
                    ->where('statut_contrat', StatutContrat::ACTIF->value);
            });
        }

        // Salariés dont une prime attend une validation : même droit que le bandeau de la liste.
        $voitPrimes = $user->can('rh-affectations-remuneration.read');
        if ($voitPrimes && ($filters['primes'] ?? null) === 'a_valider') {
            $query->whereIn('id', AffectationRemuneration::where('organization_id', $orgId)->attendantValidation()->select('employe_id'));
        }

        if (! empty($filters['search'])) {
            $s = $filters['search'];
            $query->where(function ($q) use ($s) {
                $q->where('matricule', $s)
                    ->orWhereHas('personne', function ($q2) use ($s) {
                        $q2->where('nom', 'like', "%{$s}%")
                            ->orWhere('prenom', 'like', "%{$s}%")
                            ->orWhere('telephone', 'like', "%{$s}%")
                            ->orWhere('email', 'like', "%{$s}%");
                    });
            });
        }

        // Modifier / supprimer : agences de rattachement seulement (PerimetreEmploye), même avec la
        // vision de toutes les agences en lecture. Calculé une fois pour toute la liste.
        $sitesEcriture = $user->agitSurToutesLesAgences() ? null : app(SiteScopeService::class)->assignedSiteIds($user);
        $employes = $query->get()
            ->sortBy(['nom', 'prenom'])
            ->map(fn (Employe $e) => [
                ...EmployePresenter::toRow($e),
                'dans_perimetre_ecriture' => $sitesEcriture === null || ($e->site_id !== null && $sitesEcriture->contains($e->site_id)),
            ])
            ->values();

        return Inertia::render('Employes/Index', [
            'employes' => $employes,
            'filters' => [...$filters, 'site_ids' => $filtreSiteIds],
            'sites' => $this->siteFiltreOptions($user, $orgId),
            'statut_options' => StatutEmploye::options(),
            'type_employe_options' => TypeEmploye::options(),
            'type_contrat_options' => TypeContrat::options(),
            'fonction_options' => OptionsEmploye::fonctionFiltreOptions($orgId),
            'service_options' => OptionsEmploye::serviceOptions($orgId),
            // null sans le droit de voir les primes : ni bandeau ni filtre.
            'nb_primes_a_valider' => $voitPrimes ? $this->nombrePrimesAValider($user, $orgId) : null,
        ]);
    }

    /** Agences proposées par le filtre Agence : toutes, ou celles de l'utilisateur. */
    private function siteFiltreOptions(User $user, string $orgId): array
    {
        $sites = $user->voitToutesLesAgences()
            ? Site::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom'])
            : $user->sites()->orderBy('sites.nom')->get(['sites.id', 'sites.nom']);

        return $sites->map(fn (Site $s) => ['id' => $s->id, 'nom' => $s->nom])->values()->all();
    }

    /** Propositions à valider des salariés consultables (ADR 0052). */
    private function nombrePrimesAValider(User $user, string $orgId): int
    {
        return AffectationRemuneration::where('organization_id', $orgId)
            ->attendantValidation()
            ->whereHas('employe', fn ($q) => app(SiteScopeService::class)->applyToQuery($q, $user))
            ->count();
    }
}
