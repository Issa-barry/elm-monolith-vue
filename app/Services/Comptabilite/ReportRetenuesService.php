<?php

namespace App\Services\Comptabilite;

use App\Enums\StatutDepense;
use App\Enums\StatutEmploye;
use App\Enums\StatutPeriodePaie;
use App\Enums\TypeVariablePaie;
use App\Models\Employe;
use App\Models\Organization;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\PaieVariable;
use App\Services\PaieCalculService;
use App\Support\Comptabilite\RepartitionRetenues;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Report du solde des retenues supérieures au salaire (ADR 0075, docs/paie.md PAIE-008).
 *
 * - `figer` : à la validation d'une période, fixe pour chaque retenue la part retenue et le solde à
 *   reporter. Une absence n'est jamais reportée.
 * - `replacer` : place chaque solde dans la première période ouverte postérieure où le salarié a une
 *   ligne de paie, sinon le garde en attente. Le solde est porté par une seule retenue à la fois
 *   (index unique sur `reportee_de_id`) et une période validée n'est jamais modifiée.
 *
 * Les deux s'exécutent sous le verrou de l'organisation, celui de la reprise et de la validation.
 */
class ReportRetenuesService
{
    public function __construct(private readonly PaieCalculService $calcul) {}

    /** Réglage désactivé par défaut : aucun nouveau report tant qu'il n'est pas validé. */
    public static function actif(): bool
    {
        return (bool) config('paie.report_retenues_actif');
    }

    /**
     * Fixe les montants d'une période qui vient d'être validée, à partir du net affiché (aucun
     * recalcul). Un solde déjà suivi reste suivi même si le réglage est désactivé entre-temps.
     *
     * @return array{nb: int, total: float} soldes à reporter
     */
    public function figer(PaiePeriode $periode): array
    {
        $soldes = [];

        foreach (PaieLigne::where('paie_periode_id', $periode->id)->with('variables')->get() as $ligne) {
            $retenues = $ligne->variables->filter(fn (PaieVariable $v) => $v->type->estDeduction());
            $retenus = RepartitionRetenues::repartir($retenues, (float) $ligne->brut - (float) $ligne->net);

            foreach ($retenues as $retenue) {
                $solde = self::solde($retenue, $retenus[$retenue->id]);
                $retenue->update(['montant_retenu' => $retenus[$retenue->id], 'reste_reportable' => $solde]);
                $soldes[] = $solde;
            }
        }

        return ['nb' => count(array_filter($soldes)), 'total' => round(array_sum($soldes), 2)];
    }

    private static function estReportable(PaieVariable $retenue): bool
    {
        return $retenue->type->estDeduction()
            && $retenue->type !== TypeVariablePaie::ABSENCE
            && (self::actif() || $retenue->estUnReport());
    }

    /**
     * Soldes d'une ligne (avec ses variables) : figés si la période est validée, sinon prévus.
     *
     * @return array<string, float> solde à reporter, par identifiant de retenue
     */
    public static function restesAReporter(PaieLigne $ligne, PaiePeriode $periode): array
    {
        $retenues = $ligne->variables->filter(fn (PaieVariable $v) => $v->type->estDeduction());

        if ($periode->statut->estVerrouille()) {
            return $retenues->mapWithKeys(fn (PaieVariable $v) => [$v->id => (float) $v->reste_reportable])->all();
        }

        $retenus = RepartitionRetenues::repartir($retenues, (float) $ligne->brut - (float) $ligne->net);

        return $retenues->mapWithKeys(fn (PaieVariable $v) => [$v->id => self::solde($v, $retenus[$v->id])])->all();
    }

    /**
     * Montants à déduire d'une ligne (avec ses variables), par identifiant de retenue : ceux réellement
     * retenus dès que le report est utilisé, pour ne jamais compter un solde deux fois ; sinon ceux
     * demandés, comme avant.
     *
     * @return array<string, float>
     */
    public static function montantsDeduits(PaieLigne $ligne): array
    {
        $retenues = $ligne->variables->filter(fn (PaieVariable $v) => $v->type->estDeduction());
        $reportUtilise = self::actif()
            || $retenues->contains(fn (PaieVariable $v) => $v->estUnReport() || (float) $v->reste_reportable > 0);

        return $reportUtilise
            ? RepartitionRetenues::repartir($retenues, (float) $ligne->brut - (float) $ligne->net)
            : $retenues->mapWithKeys(fn (PaieVariable $v) => [$v->id => (float) $v->montant])->all();
    }

    private static function solde(PaieVariable $retenue, float $retenu): float
    {
        return self::estReportable($retenue) ? round((float) $retenue->montant - $retenu, 2) : 0.0;
    }

    /** La dépense d'origine figure encore en paie mais n'est plus validée. */
    public static function depenseRetiree(PaieVariable $origine): bool
    {
        return $origine->depense_id !== null && $origine->depense?->statut !== StatutDepense::VALIDE;
    }

    /**
     * Met les reports de ces salariés à jour dans les périodes ouvertes, puis recalcule les lignes
     * touchées. Sans effet si rien n'a changé ou si le réglage est désactivé.
     *
     * @param  iterable<string>  $employeIds
     * @return Collection<int, string> lignes de paie modifiées
     */
    public function replacer(string $organizationId, iterable $employeIds): Collection
    {
        $employeIds = collect($employeIds)->unique()->values();
        if (! self::actif() || $employeIds->isEmpty()) {
            return collect();
        }

        return DB::transaction(function () use ($organizationId, $employeIds) {
            Organization::whereKey($organizationId)->lockForUpdate()->firstOrFail();

            $periodes = PaiePeriode::where('organization_id', $organizationId)->lockForUpdate()->get()->keyBy('id');
            $sources = $this->soldes($periodes, $employeIds);
            $reports = PaieVariable::whereIn('reportee_de_id', $sources->pluck('id'))->with('ligne')->get()->keyBy('reportee_de_id');
            $lignesOuvertes = $this->lignesOuvertes($periodes, $employeIds);
            $suspendus = $this->suspendus($sources);

            $touchees = collect();
            foreach ($sources as $source) {
                $report = $reports->get($source->id);
                if ($report !== null && $this->estVerrouillee($periodes->get($report->ligne->paie_periode_id))) {
                    continue; // Solde déjà repris dans une période validée.
                }

                $cible = $suspendus->has($source->id) ? null : $this->cible($source, $periodes, $lignesOuvertes);
                $touchees = $touchees->merge($this->placer($source, $report, $cible, $periodes));
            }

            return $this->recalculer($touchees->unique()->values());
        });
    }

    /**
     * Retenues des périodes validées dont il reste un solde à reporter.
     *
     * @param  Collection<string, PaiePeriode>  $periodes
     * @param  Collection<int, string>  $employeIds
     * @return Collection<int, PaieVariable>
     */
    private function soldes(Collection $periodes, Collection $employeIds): Collection
    {
        $validees = $periodes->filter(fn (PaiePeriode $p) => $this->estVerrouillee($p))->keys();

        return PaieVariable::where('reste_reportable', '>', 0)
            ->whereHas('ligne', fn ($l) => $l->whereIn('employe_id', $employeIds)->whereIn('paie_periode_id', $validees))
            ->with(['ligne:id,employe_id,paie_periode_id', 'origine.depense', 'depense'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Lignes ouvertes et sans paiement, de la plus ancienne à la plus récente, par salarié.
     *
     * @param  Collection<string, PaiePeriode>  $periodes
     * @param  Collection<int, string>  $employeIds
     * @return Collection<string, Collection<int, PaieLigne>>
     */
    private function lignesOuvertes(Collection $periodes, Collection $employeIds): Collection
    {
        $ouvertes = $periodes->reject(fn (PaiePeriode $p) => $this->estVerrouillee($p))->keys();

        return PaieLigne::whereIn('paie_periode_id', $ouvertes)
            ->whereIn('employe_id', $employeIds)
            ->whereDoesntHave('paiements')
            ->get()
            ->sortBy(fn (PaieLigne $l) => $periodes->get($l->paie_periode_id)->periode()->rang())
            ->groupBy('employe_id');
    }

    /**
     * Soldes gardés sans prélèvement automatique : salarié sorti (traité au cas par cas) ou dépense
     * d'origine qui n'est plus validée.
     *
     * @param  Collection<int, PaieVariable>  $sources
     * @return Collection<string, true>
     */
    private function suspendus(Collection $sources): Collection
    {
        $sortis = Employe::withTrashed()
            ->whereIn('id', $sources->pluck('ligne.employe_id')->unique())
            ->where(fn ($q) => $q->where('statut', StatutEmploye::SORTI->value)->orWhereNotNull('deleted_at'))
            ->pluck('id')
            ->flip();

        return $sources
            ->filter(fn (PaieVariable $s) => $sortis->has($s->ligne->employe_id) || self::depenseRetiree($s->origine ?? $s))
            ->mapWithKeys(fn (PaieVariable $s) => [$s->id => true]);
    }

    /**
     * @param  Collection<string, PaiePeriode>  $periodes
     * @param  Collection<string, Collection<int, PaieLigne>>  $lignesOuvertes
     */
    private function cible(PaieVariable $source, Collection $periodes, Collection $lignesOuvertes): ?PaieLigne
    {
        $rang = $periodes->get($source->ligne->paie_periode_id)->periode()->rang();

        return $lignesOuvertes->get($source->ligne->employe_id, collect())
            ->first(fn (PaieLigne $l) => $periodes->get($l->paie_periode_id)->periode()->rang() > $rang);
    }

    /**
     * Crée, déplace ou retire le report d'un solde.
     *
     * @param  Collection<string, PaiePeriode>  $periodes
     * @return list<string> lignes de paie à recalculer
     */
    private function placer(PaieVariable $source, ?PaieVariable $report, ?PaieLigne $cible, Collection $periodes): array
    {
        $actuelle = $report?->paie_ligne_id;
        if ($actuelle === $cible?->id) {
            return [];
        }

        if ($cible === null) {
            $report->delete();
        } elseif ($report !== null) {
            $report->update(['paie_ligne_id' => $cible->id]);
        } else {
            PaieVariable::create([
                'paie_ligne_id' => $cible->id,
                'reportee_de_id' => $source->id,
                'origine_id' => $source->origine_id ?? $source->id,
                'type' => $source->type,
                'libelle' => $this->libelle($source, $periodes->get($source->ligne->paie_periode_id)),
                'montant' => $source->reste_reportable,
                'date_origine' => $source->date_origine ?? $source->created_at,
            ]);
        }

        return array_values(array_filter([$actuelle, $cible?->id]));
    }

    private function libelle(PaieVariable $source, PaiePeriode $periode): string
    {
        $suffixe = " (report de {$periode->periode()->libelle()})";

        return mb_substr(($source->origine ?? $source)->libelle, 0, 150 - mb_strlen($suffixe)).$suffixe;
    }

    /**
     * @param  Collection<int, string>  $ligneIds
     * @return Collection<int, string>
     */
    private function recalculer(Collection $ligneIds): Collection
    {
        PaieLigne::whereIn('id', $ligneIds)->with('variables')->get()
            ->each(fn (PaieLigne $ligne) => $this->calcul->calculerLigne($ligne));

        return $ligneIds;
    }

    private function estVerrouillee(?PaiePeriode $periode): bool
    {
        return $periode?->statut instanceof StatutPeriodePaie && $periode->statut->estVerrouille();
    }
}
