<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Enums\StatutEmploye;
use App\Http\Controllers\Controller;
use App\Models\Absence;
use App\Models\AffectationRemuneration;
use App\Models\Employe;
use App\Models\User;
use App\Services\Rh\AbsenceService;
use App\Services\Rh\AffectationRemunerationService;
use App\Services\Rh\DepartEmployeService;
use App\Services\Rh\PdgService;
use App\Services\Rh\RemunerationMensuelleService;
use App\Support\Rh\AbsencePresenter;
use App\Support\Rh\AffectationRemunerationPresenter;
use App\Support\Rh\EmployePresenter;
use App\Support\Rh\PerimetreEmploye;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fiche employé en lecture seule : identité, fonction/site actuels, contrat + historique,
 * historique d'affectation, compte applicatif et profil d'accès CLAIREMENT séparés de la
 * fonction RH (jamais la même notion) — aucune commission n'intervient plus ici (la
 * commission est désormais attribuée directement au site, jamais à un employé/gérant).
 */
class ShowEmployeController extends Controller
{
    public function __invoke(Employe $employe): Response
    {
        $this->authorize('view', $employe);
        abort_unless(PerimetreEmploye::peutConsulter(auth()->user(), $employe), 403);

        $employe->load(['personne.user.roles']);
        $pdgActuel = app(PdgService::class)->actuel($employe->organization_id);

        return Inertia::render('Employes/Show', [
            'employe' => array_merge(EmployePresenter::toDetail($employe), [
                'compte' => $this->compteInfo($employe),
                // Bouton « Enregistrer / Annuler le départ » : affiché seulement si le serveur l'accepterait.
                'peut_gerer_depart' => DepartEmployeService::peutGerer(auth()->user(), $employe),
                // Modifier : permission + agence de rattachement (PerimetreEmploye).
                'dans_perimetre_ecriture' => PerimetreEmploye::peutModifier(auth()->user(), $employe),
                // PDG de l'organisation (ADR 0048) : signataire des contrats de travail.
                'est_pdg' => $pdgActuel?->id === $employe->id,
                'pdg_actuel' => $pdgActuel ? PdgService::nom($pdgActuel) : null,
                'peut_designer_pdg' => $employe->statut === StatutEmploye::ACTIF && PdgService::peutDesigner(auth()->user(), $employe),
            ]),
            'primes' => $this->primes($employe),
            'primes_options' => $this->primesOptions($employe),
            'remuneration' => $this->remuneration($employe),
            ...$this->absences($employe),
        ]);
    }

    /**
     * Bloc « Absences » de la fiche (docs/rh-absences.md) : toutes les absences du salarié, annulées
     * comprises, seulement avec `rh-absences.read` — sinon null, jamais envoyé. L'agence est déjà
     * contrôlée par __invoke() (PerimetreEmploye::peutConsulter).
     *
     * @return array{absences: list<array<string, mixed>>|null, absences_options: array<string, mixed>|null}
     */
    private function absences(Employe $employe): array
    {
        $user = auth()->user();
        if (! $user->can('rh-absences.read')) {
            return ['absences' => null, 'absences_options' => null];
        }

        $presenter = new AbsencePresenter($user);
        $peutSaisir = AbsenceService::peutSaisirPour($user, $employe);

        return [
            'absences' => Absence::where('employe_id', $employe->id)
                ->with(AbsencePresenter::RELATIONS)
                ->orderByDesc('date_debut')
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (Absence $a) => $presenter->ligne($a))
                ->values()
                ->all(),
            'absences_options' => [
                'peut_saisir' => $peutSaisir,
                'motifs' => $peutSaisir || $user->can('rh-absences.update') ? AbsencePresenter::motifsSaisissables($employe->organization_id) : [],
            ],
        ];
    }

    /**
     * Rémunération mensuelle totale (AFF-016) : salaire de base + primes, donc seulement avec les deux
     * droits de lecture (`rh-remunerations.read` et la lecture des primes) — sinon null, jamais envoyé.
     *
     * @return array<string, mixed>|null
     */
    private function remuneration(Employe $employe): ?array
    {
        $user = auth()->user();
        if (! $user->can('rh-remunerations.read') || ! $this->peutVoirPrimes($employe, $user)) {
            return null;
        }

        return app(RemunerationMensuelleService::class)->calculer($employe);
    }

    /**
     * Primes et avantages du salarié, annulées comprises (seul écran qui les montre) : seulement
     * avec `rh-affectations-remuneration.read` et pour un salarié d'une agence consultable — sinon
     * null, jamais envoyé au navigateur.
     *
     * @return list<array<string, mixed>>|null
     */
    private function primes(Employe $employe): ?array
    {
        $user = auth()->user();
        if (! $this->peutVoirPrimes($employe, $user)) {
            return null;
        }

        $affectations = AffectationRemuneration::where('employe_id', $employe->id)
            ->with(AffectationRemunerationPresenter::RELATIONS)
            ->orderByDesc('date_debut')
            ->get();

        return (new AffectationRemunerationPresenter($user))->liste($affectations);
    }

    /** @return array<string, mixed>|null */
    private function primesOptions(Employe $employe): ?array
    {
        $user = auth()->user();

        return $this->peutVoirPrimes($employe, $user) ? (new AffectationRemunerationPresenter($user))->optionsFiche($employe) : null;
    }

    private function peutVoirPrimes(Employe $employe, User $user): bool
    {
        return $user->can('rh-affectations-remuneration.read') && AffectationRemunerationService::peutConsulter($employe, $user);
    }

    /**
     * null = aucun compte applicatif rattaché (cas normal : un employé n'a jamais besoin d'un
     * compte pour exister côté RH, cf. mission §"jamais un compte utilisateur requis") — la vue
     * affiche alors explicitement « Aucun compte », jamais une section vide silencieuse.
     */
    private function compteInfo(Employe $employe): ?array
    {
        $user = $employe->personne?->user;
        if ($user === null) {
            return null;
        }

        $role = $user->roles->first();
        $pending = $user->isPendingValidation();

        return [
            'id' => $user->id,
            'email' => $user->email,
            // Profil d'accès (rôle Spatie) — toujours affiché séparément de la fonction RH,
            // jamais fusionné : deux notions distinctes (cf. mission).
            'role_label' => $role ? ($role->label ?? $role->name) : null,
            'statut' => $pending ? 'pending_validation' : ($user->is_active ? 'actif' : 'inactif'),
            'statut_label' => $pending ? 'En attente de validation' : ($user->is_active ? 'Actif' : 'Inactif'),
        ];
    }
}
