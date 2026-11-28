<?php

namespace App\Support\Rh;

use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\Site;
use App\Models\User;
use App\Services\SiteScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Liste des contrats (écran Contrats) : périmètre d'agences du salarié (consultation, ADR 0025),
 * filtres, lignes affichées avec le droit de mettre à jour le PDF et la colonne Primes, et agences
 * proposées au filtre.
 */
final class ContratListing
{
    /**
     * @param  array{statut_contrat?: ?string, type_contrat?: ?string}  $filters
     * @param  list<string>  $siteIds  agences choisies (vide = tout le périmètre)
     * @return Builder<Contrat>
     */
    public function query(User $user, array $filters, array $siteIds): Builder
    {
        $query = Contrat::with(['employe:id,personne_id,matricule,site_id', 'employe.personne', 'documentCourant'])
            ->where('organization_id', $user->organization_id);

        // Périmètre de consultation : contrats des employés de ses agences (ADR 0025).
        if (! $user->voitToutesLesAgences()) {
            $query->whereHas('employe', fn ($e) => app(SiteScopeService::class)->applyToQuery($e, $user));
        }

        if ($siteIds !== []) {
            $query->whereHas('employe', fn ($e) => $e->whereIn('site_id', $siteIds));
        }

        if (! empty($filters['statut_contrat'])) {
            $query->where('statut_contrat', $filters['statut_contrat']);
        }

        if (! empty($filters['type_contrat'])) {
            $query->where('type_contrat', $filters['type_contrat']);
        }

        return $query;
    }

    /**
     * @param  Collection<int, Contrat>  $contrats
     * @return Collection<int, array<string, mixed>>
     */
    public function lignes(User $user, Collection $contrats): Collection
    {
        // Mettre à jour le PDF (ADR 0048) : permissions et agence de rattachement du salarié, mêmes
        // règles que Rh\Contrats\VerifieAccesContrat — le lien n'est jamais affiché pour rien.
        $peutGenerer = $user->can('rh-contrats.update') && $user->can('rh-remunerations.read');
        $sitesEcriture = $user->agitSurToutesLesAgences() ? null : app(SiteScopeService::class)->assignedSiteIds($user);

        $primes = $user->can('rh-affectations-remuneration.read') ? $this->nombrePrimesParEmploye($user->organization_id, $contrats->pluck('employe_id')->unique()->values()->all()) : null;

        return $contrats
            ->map(fn (Contrat $c) => [
                ...ContratPresenter::toRow($c),
                'peut_generer' => $peutGenerer && $this->dansAgencesEcriture($sitesEcriture, $c),
                // null sans le droit de consulter les primes : la colonne n'est pas affichée.
                'primes_count' => $primes === null ? null : (int) ($primes[$c->employe_id] ?? 0),
            ]);
    }

    /** Agences proposées au filtre : toutes pour qui les voit toutes, sinon ses agences. */
    public function sites(User $user): Collection
    {
        $sites = $user->voitToutesLesAgences()
            ? Site::where('organization_id', $user->organization_id)->orderBy('nom')->get(['id', 'nom'])
            : $user->sites()->orderBy('sites.nom')->get(['sites.id', 'sites.nom']);

        return $sites->map(fn (Site $s) => ['id' => $s->id, 'nom' => $s->nom])->values();
    }

    /** @param  Collection<int, string>|null  $sitesEcriture  null = toutes les agences */
    private function dansAgencesEcriture(?Collection $sitesEcriture, Contrat $c): bool
    {
        return $sitesEcriture === null || ($c->employe?->site_id !== null && $sitesEcriture->contains($c->employe->site_id));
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
