<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Enums\StatutContrat;
use App\Enums\TypeContrat;
use App\Http\Controllers\Controller;
use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\Site;
use App\Services\SiteScopeService;
use App\Support\Rh\ContratPresenter;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IndexContratController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $this->authorize('viewAny', Contrat::class);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $filters = $request->only(['statut_contrat', 'type_contrat']);
        $filtreSiteIds = $user->voitToutesLesAgences()
            ? array_values(array_filter((array) $request->input('site_ids', [])))
            : [];

        $query = Contrat::with(['employe:id,personne_id,matricule,site_id', 'employe.personne', 'documentCourant'])
            ->where('organization_id', $orgId);

        // Périmètre de consultation : contrats des employés de ses agences (ADR 0025).
        if (! $user->voitToutesLesAgences()) {
            $query->whereHas('employe', fn ($e) => app(SiteScopeService::class)->applyToQuery($e, $user));
        }

        if ($filtreSiteIds !== []) {
            $query->whereHas('employe', fn ($e) => $e->whereIn('site_id', $filtreSiteIds));
        }

        if (! empty($filters['statut_contrat'])) {
            $query->where('statut_contrat', $filters['statut_contrat']);
        }

        if (! empty($filters['type_contrat'])) {
            $query->where('type_contrat', $filters['type_contrat']);
        }

        // Mettre à jour le PDF (ADR 0048) : permissions et agence de rattachement du salarié, mêmes
        // règles que Rh\Contrats\VerifieAccesContrat — le lien n'est jamais affiché pour rien.
        $peutGenerer = $user->can('rh-contrats.update') && $user->can('rh-remunerations.read');
        $sitesEcriture = $user->agitSurToutesLesAgences() ? null : app(SiteScopeService::class)->assignedSiteIds($user);

        $contrats = $query->orderByDesc('date_debut')->get();
        $primes = $user->can('rh-affectations-remuneration.read') ? $this->nombrePrimesParEmploye($orgId, $contrats->pluck('employe_id')->unique()->values()->all()) : null;

        $contrats = $contrats
            ->map(fn (Contrat $c) => [
                ...ContratPresenter::toRow($c),
                'peut_generer' => $peutGenerer && ($sitesEcriture === null || ($c->employe?->site_id !== null && $sitesEcriture->contains($c->employe->site_id))),
                // null sans le droit de consulter les primes : la colonne n'est pas affichée.
                'primes_count' => $primes === null ? null : (int) ($primes[$c->employe_id] ?? 0),
            ]);

        $sites = $user->voitToutesLesAgences()
            ? Site::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom'])
            : $user->sites()->orderBy('sites.nom')->get(['sites.id', 'sites.nom']);

        return Inertia::render('Contrats/Index', [
            'contrats' => $contrats,
            'filters' => [...$filters, 'site_ids' => $filtreSiteIds],
            'sites' => $sites->map(fn (Site $s) => ['id' => $s->id, 'nom' => $s->nom])->values(),
            'type_contrat_options' => TypeContrat::options(),
            'statut_contrat_options' => StatutContrat::options(),
        ]);
    }

    /**
     * Colonne « Primes » de la liste (docs/primes-avantages.md, AFF-004 ter) : primes retenues
     * dans le contrat PDF (validées, en cours ou à venir), une fois par type — un changement de
     * montant ou un versement mensuel ne compte pas en plus. Une seule requête pour la liste.
     *
     * @param  list<string>  $employeIds
     * @return array<string, int>
     */
    private function nombrePrimesParEmploye(string $orgId, array $employeIds): array
    {
        if ($employeIds === []) {
            return [];
        }

        return AffectationRemuneration::query()
            ->where('organization_id', $orgId)
            ->whereIn('employe_id', $employeIds)
            ->valideesEnCoursOuAVenir()
            ->groupBy('employe_id')
            ->selectRaw('employe_id, COUNT(DISTINCT type_remuneration_id) as nombre')
            ->pluck('nombre', 'employe_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }
}
