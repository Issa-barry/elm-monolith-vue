<?php

namespace App\Services\Rh\Paie;

use App\Enums\StatutPeriodePaie;
use App\Models\PaiePeriode;
use App\Models\TransmissionPaie;
use App\Support\Rh\Paie\PeriodePaie;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Périodes figées de la paie d'une organisation (ADR 0039, ADR 0040, ADR 0073) : une période — un
 * mois, ou une quinzaine si l'organisation paie deux fois par mois — est figée dès qu'une version de
 * sa transmission RH a été validée, ou que la Comptabilité a validé sa paie. Rien ne peut plus toucher
 * une période figée : un changement prend effet au plus tôt le lendemain de la dernière période figée.
 *
 * Deux granularités :
 * - **au jour** (premierJourModifiable, exigerModifiable) : ce qui entre dans chaque quinzaine —
 *   contrat, salaire de base, embauche, départ. Une 1re quinzaine figée fige le 1er au 15 ;
 * - **au mois** (premierJourModifiableMensuel, exigerModifiableMensuel) : les éléments calculés au
 *   mois (primes, montants saisis chaque mois), versés avec la période qui termine le mois. Une 1re
 *   quinzaine figée ne les fige pas : ils le sont avec la 2e.
 * Au rythme mensuel, les deux granularités sont identiques (une période = un mois).
 */
class CalendrierPaieService
{
    /** Premier jour qu'une modification RH peut encore toucher ; null si aucune période n'est figée. */
    public function premierJourModifiable(string $organizationId): ?Carbon
    {
        return $this->finDernierePeriodeFigee($organizationId)?->addDay();
    }

    /**
     * Premier jour qu'un élément calculé au mois peut encore toucher : le 1er du mois du premier jour
     * modifiable (une 1re quinzaine figée laisse le mois ouvert pour ces éléments).
     */
    public function premierJourModifiableMensuel(string $organizationId): ?Carbon
    {
        return $this->premierJourModifiable($organizationId)?->startOfMonth();
    }

    public function estFige(string $organizationId, int $annee, int $mois): bool
    {
        $premier = $this->premierJourModifiable($organizationId);

        return $premier !== null && Carbon::create($annee, $mois, 1)->lt($premier);
    }

    /**
     * @param  string  $champ  clé de l'erreur de validation
     */
    public function exigerModifiable(string $organizationId, CarbonInterface $jour, string $champ, string $action): void
    {
        $this->exigerApres($this->premierJourModifiable($organizationId), $jour, $champ, $action);
    }

    /**
     * Même contrôle pour un élément calculé au mois (prime, montant saisi chaque mois).
     *
     * @param  string  $champ  clé de l'erreur de validation
     */
    public function exigerModifiableMensuel(string $organizationId, CarbonInterface $jour, string $champ, string $action): void
    {
        $this->exigerApres($this->premierJourModifiableMensuel($organizationId), $jour, $champ, $action);
    }

    private function exigerApres(?Carbon $premier, CarbonInterface $jour, string $champ, string $action): void
    {
        if ($premier !== null && $jour->copy()->startOfDay()->lt($premier)) {
            throw ValidationException::withMessages([
                $champ => "La paie est figée jusqu'au {$premier->copy()->subDay()->format('d/m/Y')} : {$action} au plus tôt le {$premier->format('d/m/Y')}.",
            ]);
        }
    }

    /** Dernier jour de la dernière période figée (transmission RH validée ou paie validée). */
    private function finDernierePeriodeFigee(string $organizationId): ?Carbon
    {
        $fins = [];

        $transmission = TransmissionPaie::where('organization_id', $organizationId)
            ->whereIn('statut', TransmissionPaie::STATUTS_FIGES)
            ->orderByDesc('annee')->orderByDesc('mois')->orderByDesc('quinzaine')
            ->first(['annee', 'mois', 'quinzaine']);
        if ($transmission !== null) {
            $fins[] = (new PeriodePaie($transmission->annee, $transmission->mois, (int) $transmission->quinzaine))->au();
        }

        $periode = PaiePeriode::where('organization_id', $organizationId)
            ->whereIn('statut', array_map(
                fn (StatutPeriodePaie $s) => $s->value,
                array_filter(StatutPeriodePaie::cases(), fn (StatutPeriodePaie $s) => $s->estVerrouille()),
            ))
            ->orderByDesc('annee')->orderByDesc('mois')->orderByDesc('quinzaine')
            ->first(['annee', 'mois', 'quinzaine']);
        if ($periode !== null) {
            $fins[] = (new PeriodePaie($periode->annee, $periode->mois, (int) $periode->quinzaine))->au();
        }

        if ($fins === []) {
            return null;
        }

        return collect($fins)->sortDesc()->first()->copy()->startOfDay();
    }
}
