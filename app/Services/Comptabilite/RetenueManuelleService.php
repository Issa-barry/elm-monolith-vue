<?php

namespace App\Services\Comptabilite;

use App\Models\Organization;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\PaieVariable;
use App\Models\User;
use App\Services\PaieCalculService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Retenues saisies à la main sur l'ancien écran Paie (docs/paie.md, PAIE-009).
 *
 * Même verrou sur l'organisation que la reprise et la validation : une retenue ne peut ni être perdue
 * pendant une reprise, ni changer une période pendant ou après sa validation. La période, la ligne et
 * la retenue sont relues sous ce verrou.
 */
class RetenueManuelleService
{
    public const PERIODE_VERROUILLEE = 'La période est verrouillée.';

    public const LIGNE_REMPLACEE = "La paie de ce salarié vient d'être reprise : rechargez la page, puis saisissez de nouveau la retenue.";

    public const RETENUE_DISPARUE = "Cette retenue n'existe plus : rechargez la page.";

    /** Une retenue issue d'une dépense suit la dépense (PaieCalculService::importerDepenses). */
    public const ISSUE_D_UNE_DEPENSE = "Cette retenue vient d'une dépense : corrigez ou dévalidez la dépense, la paie suit.";

    /** Un report suit le solde de la période validée (ReportRetenuesService). */
    public const REPORT = "Cette retenue reporte le solde d'une période validée : elle ne se modifie pas à la main.";

    public function __construct(private readonly PaieCalculService $calcul) {}

    /** @param  array<string, mixed>  $data */
    public function ajouter(PaieLigne $ligne, array $data, User $acteur): void
    {
        $this->sousVerrou($ligne->periode, $acteur, function () use ($ligne, $data) {
            $ligne = PaieLigne::whereKey($ligne->getKey())->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['variable' => self::LIGNE_REMPLACEE]);

            $ligne->variables()->create(['date_origine' => today()->toDateString()] + $data);

            return $ligne;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function modifier(PaieVariable $variable, array $data, User $acteur): void
    {
        $this->sousVerrou($variable->ligne->periode, $acteur, function () use ($variable, $data) {
            $variable = $this->modifiable($variable);
            $variable->update($data);

            return $variable->ligne;
        });
    }

    public function supprimer(PaieVariable $variable, User $acteur): void
    {
        $this->sousVerrou($variable->ligne->periode, $acteur, function () use ($variable) {
            $variable = $this->modifiable($variable);
            $ligne = $variable->ligne;
            $variable->delete();

            return $ligne;
        });
    }

    /** @param  Closure(): PaieLigne  $action */
    private function sousVerrou(PaiePeriode $periode, User $acteur, Closure $action): void
    {
        // Gate::before du super administrateur : l'organisation est vérifiée ici explicitement.
        abort_if($periode->organization_id !== $acteur->organization_id, 403);

        DB::transaction(function () use ($periode, $action) {
            Organization::whereKey($periode->organization_id)->lockForUpdate()->firstOrFail();
            $periode = PaiePeriode::whereKey($periode->getKey())->lockForUpdate()->firstOrFail();

            if ($periode->statut->estVerrouille()) {
                throw ValidationException::withMessages(['statut' => self::PERIODE_VERROUILLEE]);
            }

            $ligne = $action();
            $this->calcul->calculerLigne($ligne->load('variables'));
        });
    }

    /** Relue sous verrou : une reprise conserve son identifiant mais la rattache à une nouvelle ligne. */
    private function modifiable(PaieVariable $variable): PaieVariable
    {
        $variable = PaieVariable::whereKey($variable->getKey())->lockForUpdate()->first()
            ?? throw ValidationException::withMessages(['variable' => self::RETENUE_DISPARUE]);

        if ($variable->depense_id !== null) {
            throw ValidationException::withMessages(['variable' => self::ISSUE_D_UNE_DEPENSE]);
        }
        if ($variable->estUnReport()) {
            throw ValidationException::withMessages(['variable' => self::REPORT]);
        }

        return $variable;
    }
}
