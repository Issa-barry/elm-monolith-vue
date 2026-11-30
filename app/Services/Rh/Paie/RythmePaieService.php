<?php

namespace App\Services\Rh\Paie;

use App\Enums\AuditEvent;
use App\Enums\PeriodiciteRemuneration;
use App\Enums\RythmePaie;
use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutPeriodePaie;
use App\Enums\StatutTransmissionPaie;
use App\Models\AffectationRemuneration;
use App\Models\Organization;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\PaieRythme;
use App\Models\TransmissionPaie;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Rh\Paie\PeriodePaie;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rythme de paie de l'organisation (ADR 0073) : mensuel (par défaut) ou deux fois par mois — du 1er
 * au 15, puis du 16 au dernier jour du mois. Il vaut pour toute l'organisation, jamais salarié par
 * salarié.
 *
 * Un changement prend effet au premier mois non figé de la paie, jamais un mois passé : les mois
 * déjà figés et les mois passés gardent leur rythme et ne sont jamais recalculés. Il est refusé tant
 * qu'une préparation RH (brouillon) ou une paie de la Comptabilité est en cours sur ces mois.
 * Droit : `parametres.update`, vérifié ici.
 */
class RythmePaieService
{
    public const PERMISSION = 'parametres.update';

    private const MODULE_AUDIT = 'rh_rythme_paie';

    /** Statuts de transmission sans effet sur un changement de rythme (versions conservées, inactives). */
    private const STATUTS_INACTIFS = [StatutTransmissionPaie::ABANDONNEE, StatutTransmissionPaie::VALIDATION_ANNULEE];

    public function __construct(
        private readonly CalendrierPaieService $calendrier,
        private readonly AuditLogService $audit,
    ) {}

    public function rythmeDuMois(string $organizationId, int $annee, int $mois): RythmePaie
    {
        $entree = PaieRythme::where('organization_id', $organizationId)
            ->whereDate('applicable_du', '<=', Carbon::create($annee, $mois, 1)->toDateString())
            ->orderByDesc('applicable_du')
            ->first(['rythme']);

        return $entree?->rythme ?? RythmePaie::MENSUEL;
    }

    /** @return list<PeriodePaie> périodes de paie du mois, dans l'ordre */
    public function periodesDuMois(string $organizationId, int $annee, int $mois): array
    {
        return array_map(
            fn (int $quinzaine) => new PeriodePaie($annee, $mois, $quinzaine),
            $this->rythmeDuMois($organizationId, $annee, $mois)->quinzaines(),
        );
    }

    /** La période demandée correspond-elle au rythme de paie de son mois ? */
    public function exigerPeriodeConforme(string $organizationId, PeriodePaie $periode): void
    {
        $rythme = $this->rythmeDuMois($organizationId, $periode->annee, $periode->mois);
        if (in_array($periode->quinzaine, $rythme->quinzaines(), true)) {
            return;
        }

        throw ValidationException::withMessages([
            'quinzaine' => $rythme === RythmePaie::QUINZAINE
                ? "La paie de {$periode->libelleMois()} se fait deux fois par mois : préparez la 1re ou la 2e quinzaine."
                : "La paie de {$periode->libelleMois()} est mensuelle : préparez le mois entier.",
        ]);
    }

    /**
     * Premier mois auquel un changement de rythme s'appliquerait : le premier mois non figé, et au
     * plus tôt le mois en cours.
     */
    public function premierMoisApplicable(string $organizationId): Carbon
    {
        $premier = $this->calendrier->premierJourModifiable($organizationId);
        if ($premier !== null && $premier->day !== 1) {
            // Une 1re quinzaine figée : le mois est entamé, le changement vaut pour le mois suivant.
            $premier = $premier->copy()->addMonthNoOverflow()->startOfMonth();
        }
        $moisEnCours = now()->startOfMonth()->startOfDay();

        return $premier !== null && $premier->gt($moisEnCours) ? $premier : $moisEnCours;
    }

    /**
     * Vrai si l'organisation paie deux fois par mois, ou l'a déjà programmé : son dernier choix de
     * rythme (actuel ou à venir) est « Deux fois par mois ». Condition pour créer une prime « Tous
     * les 2 semaines » (ADR 0073, lot 3).
     */
    public function paieParQuinzaineActuelleOuPrevue(string $organizationId): bool
    {
        $dernier = PaieRythme::where('organization_id', $organizationId)
            ->orderByDesc('applicable_du')
            ->first(['rythme']);

        return $dernier?->rythme === RythmePaie::QUINZAINE;
    }

    /**
     * Une prime « Tous les 2 semaines » ne s'attribue que sur des mois payés deux fois par mois : le
     * mois de son début l'est, et aucun retour au rythme mensuel n'est programmé ensuite.
     */
    public function exigerPaieParQuinzaineDepuis(string $organizationId, Carbon $debut, string $champ = 'date_debut'): void
    {
        $periode = new PeriodePaie($debut->year, $debut->month);
        if ($this->rythmeDuMois($organizationId, $debut->year, $debut->month) !== RythmePaie::QUINZAINE) {
            throw ValidationException::withMessages([
                $champ => "Prime « Tous les 2 semaines » : la paie de {$periode->libelleMois()} est mensuelle. Elle ne peut prendre effet qu'à partir d'un mois payé deux fois par mois (Paramètres → RH → Rythme de paie).",
            ]);
        }

        $retourMensuel = PaieRythme::where('organization_id', $organizationId)
            ->whereDate('applicable_du', '>', $debut->toDateString())
            ->where('rythme', RythmePaie::MENSUEL->value)
            ->exists();
        if ($retourMensuel) {
            throw ValidationException::withMessages([
                $champ => 'Prime « Tous les 2 semaines » : un retour à la paie mensuelle est programmé. Elle ne peut pas être versée sur ces mois.',
            ]);
        }
    }

    /** @return list<array{rythme: string, rythme_label: string, applicable_du: string, defini_par: ?string, defini_le: ?string}> */
    public function historique(string $organizationId): array
    {
        return PaieRythme::where('organization_id', $organizationId)
            ->with('auteur.personne')
            ->orderByDesc('applicable_du')
            ->get()
            ->map(fn (PaieRythme $r) => [
                'rythme' => $r->rythme->value,
                'rythme_label' => $r->rythme->label(),
                'applicable_du' => $r->applicable_du->toDateString(),
                'defini_par' => $r->auteur?->name,
                'defini_le' => $r->updated_at?->format('d/m/Y H:i'),
            ])
            ->all();
    }

    public function definir(User $acteur, RythmePaie $rythme): PaieRythme
    {
        $organizationId = $acteur->organization_id;
        if (! $organizationId || ! $acteur->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n\'avez pas le droit de modifier le rythme de paie.');
        }
        if ($rythme === RythmePaie::QUINZAINE && ! config('paie.quinzaines_disponibles')) {
            throw ValidationException::withMessages([
                'rythme' => 'Le rythme « Deux fois par mois » n\'est pas encore disponible : la Comptabilité ne peut pas encore reprendre ni payer une paie par quinzaine.',
            ]);
        }

        return DB::transaction(function () use ($acteur, $organizationId, $rythme) {
            // Même verrou que la transmission RH et la reprise : aucune préparation ne démarre pendant le changement.
            Organization::whereKey($organizationId)->lockForUpdate()->firstOrFail();

            $du = $this->premierMoisApplicable($organizationId);
            $actuel = $this->rythmeDuMois($organizationId, $du->year, $du->month);
            if ($actuel === $rythme) {
                throw ValidationException::withMessages([
                    'rythme' => "La paie est déjà au rythme « {$rythme->label()} » à partir de ".(new PeriodePaie($du->year, $du->month))->libelleMois().'.',
                ]);
            }

            $this->exigerAucuneTransmissionEnCours($organizationId, $du);
            if ($rythme === RythmePaie::MENSUEL) {
                $this->exigerAucunePrimeParQuinzaine($organizationId, $du);
            }
            $periodesVides = $this->periodesComptablesVides($organizationId, $du);

            // Entrées postérieures : elles ne concernent que des mois non figés, le nouveau choix les remplace.
            $remplacees = PaieRythme::where('organization_id', $organizationId)
                ->whereDate('applicable_du', '>', $du->toDateString())
                ->get();
            $remplacees->each->delete();
            $periodesVides->each->delete();

            $entree = PaieRythme::where('organization_id', $organizationId)
                ->whereDate('applicable_du', $du->toDateString())
                ->first()
                ?? new PaieRythme(['organization_id' => $organizationId, 'applicable_du' => $du->toDateString()]);
            $creation = ! $entree->exists;
            $entree->fill(['rythme' => $rythme->value, 'defini_par' => $acteur->id])->save();

            $libelleMois = (new PeriodePaie($du->year, $du->month))->libelleMois();
            $this->audit->record($entree, $creation ? AuditEvent::CREATED : AuditEvent::UPDATED, $acteur,
                ['rythme' => $actuel->value],
                [
                    'rythme' => $rythme->value,
                    'applicable_du' => $du->toDateString(),
                    'periodes_vides_supprimees' => $periodesVides->count(),
                    'choix_ulterieurs_remplaces' => $remplacees->count(),
                ],
                [
                    'module' => self::MODULE_AUDIT,
                    'description' => "Rythme de paie « {$rythme->label()} » à partir de {$libelleMois} (auparavant « {$actuel->label()} »)",
                ],
            );

            return $entree;
        });
    }

    /** Une préparation RH en cours (brouillon) sur un mois concerné bloque le changement. */
    private function exigerAucuneTransmissionEnCours(string $organizationId, Carbon $du): void
    {
        $enCours = $this->aPartirDu(TransmissionPaie::where('organization_id', $organizationId), $du)
            ->whereNotIn('statut', array_map(fn (StatutTransmissionPaie $s) => $s->value, self::STATUTS_INACTIFS))
            ->orderBy('annee')->orderBy('mois')->orderBy('quinzaine')
            ->first();

        if ($enCours !== null) {
            throw ValidationException::withMessages([
                'rythme' => "La paie de {$enCours->libellePeriode()} est en préparation côté RH (version {$enCours->version}, {$enCours->statut->label()}) : abandonnez ce brouillon avant de changer de rythme.",
            ]);
        }
    }

    /**
     * Retour au rythme mensuel : refusé tant qu'une prime « Tous les 2 semaines » (validée ou à
     * valider) est versée à partir de ce mois — elle n'aurait plus de quinzaine où être payée.
     */
    private function exigerAucunePrimeParQuinzaine(string $organizationId, Carbon $du): void
    {
        $nb = AffectationRemuneration::where('organization_id', $organizationId)
            ->whereIn('statut', StatutAffectationRemuneration::occupantLaPeriode())
            ->whereHas('type', fn ($q) => $q->where('periodicite', PeriodiciteRemuneration::QUINZAINE->value))
            ->where(fn ($q) => $q->whereNull('date_fin')->orWhereDate('date_fin', '>=', $du->toDateString()))
            ->count();

        if ($nb > 0) {
            throw ValidationException::withMessages([
                'rythme' => "{$nb} prime(s) « Tous les 2 semaines » sont encore versées à partir de ".(new PeriodePaie($du->year, $du->month))->libelleMois().' : mettez-y fin (ou annulez-les) avant de revenir à la paie mensuelle.',
            ]);
        }
    }

    /**
     * Périodes de la Comptabilité sur les mois concernés : seules des périodes vides (brouillon créé à
     * la consultation, sans ligne ni note) sont acceptées ; elles seront supprimées.
     *
     * @return Collection<int, PaiePeriode>
     */
    private function periodesComptablesVides(string $organizationId, Carbon $du)
    {
        $periodes = $this->aPartirDu(PaiePeriode::where('organization_id', $organizationId), $du)->get();

        $entamee = $periodes->first(fn (PaiePeriode $p) => $p->statut !== StatutPeriodePaie::BROUILLON
            || filled($p->notes)
            || $p->transmission_paie_id !== null
            || PaieLigne::where('paie_periode_id', $p->id)->exists());
        if ($entamee !== null) {
            throw ValidationException::withMessages([
                'rythme' => "La Comptabilité a déjà commencé la paie de {$entamee->labelPeriode()} : le rythme ne peut plus changer à partir de ce mois.",
            ]);
        }

        return $periodes;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function aPartirDu(Builder $query, Carbon $du): Builder
    {
        return $query->where(fn ($q) => $q->where('annee', '>', $du->year)
            ->orWhere(fn ($q2) => $q2->where('annee', $du->year)->where('mois', '>=', $du->month)));
    }
}
