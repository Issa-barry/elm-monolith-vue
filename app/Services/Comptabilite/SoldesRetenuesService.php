<?php

namespace App\Services\Comptabilite;

use App\Enums\StatutEmploye;
use App\Enums\TypeVariablePaie;
use App\Models\Employe;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\PaieVariable;
use App\Models\User;
use App\Services\SiteScopeService;
use App\Support\Comptabilite\RepartitionRetenues;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Écran RH → Soldes de retenues (ADR 0075, docs/paie.md PAIE-010), en lecture seule :
 *
 * - les soldes à reporter : la dernière retenue de chaque suite de reports qui n'est pas soldée,
 *   avec sa situation et son historique ;
 * - les excédents non récupérés : la part d'une retenue des périodes validées qui n'a été ni
 *   retenue ni reportée (avant le report, ou tant qu'il est désactivé). Ils sont listés pour un
 *   traitement au cas par cas, jamais prélevés automatiquement.
 */
class SoldesRetenuesService
{
    public const SITUATIONS = [
        'report_en_cours' => 'Report en cours',
        'en_attente' => 'En attente d’une paie ouverte',
        'suspendu_salarie_sorti' => 'Suspendu : salarié sorti',
        'suspendu_depense_retiree' => 'Suspendu : dépense non validée',
        'report_desactive' => 'En attente : report désactivé',
    ];

    private const DATE = 'd/m/Y';

    public function __construct(private readonly SiteScopeService $siteScope) {}

    /**
     * @param  array{recherche?: ?string, situation?: ?string}  $filtres
     * @param  list<string>  $siteIds
     * @return list<array<string, mixed>>
     */
    public function soldes(User $user, array $filtres, array $siteIds): array
    {
        $periodes = $this->periodes($user);
        $derniers = PaieVariable::query()
            ->whereIn('type', self::typesReportables())
            ->where(fn ($q) => $q->where('reste_reportable', '>', 0)->orWhereNotNull('reportee_de_id'))
            ->whereNotIn('id', PaieVariable::whereNotNull('reportee_de_id')->select('reportee_de_id'))
            ->whereHas('ligne', fn ($l) => $l->whereIn('paie_periode_id', $periodes->keys())
                ->whereHas('employe', fn ($e) => $this->filtrerSalaries($e, $user, $filtres, $siteIds)))
            ->with(['ligne.employe' => fn ($e) => $e->withTrashed()->with(['personne', 'site']), 'origine.depense', 'depense'])
            ->get();

        $suites = $this->suites($derniers);
        $situation = (string) ($filtres['situation'] ?? '');

        return $derniers
            ->map(fn (PaieVariable $v) => $this->solde($v, $periodes, $suites->get($v->origine_id ?? $v->id, collect())))
            ->filter()
            ->filter(fn (array $s) => $situation === '' || $s['situation'] === $situation)
            ->sortBy([['salarie', 'asc'], ['rang', 'asc']])
            ->values()
            ->all();
    }

    /**
     * @param  array{recherche?: ?string}  $filtres
     * @param  list<string>  $siteIds
     * @return list<array<string, mixed>>
     */
    public function excedents(User $user, array $filtres, array $siteIds): array
    {
        $periodes = $this->periodes($user)->filter(fn (PaiePeriode $p) => $p->statut->estVerrouille());
        $lignes = PaieLigne::whereIn('paie_periode_id', $periodes->keys())
            ->whereHas('variables', fn ($v) => $v->whereIn('type', self::typesReportables()))
            ->whereHas('employe', fn ($e) => $this->filtrerSalaries($e, $user, $filtres, $siteIds))
            ->with(['variables', 'employe' => fn ($e) => $e->withTrashed()->with(['personne', 'site'])])
            ->get();

        return $lignes
            ->flatMap(fn (PaieLigne $l) => $this->excedentsDeLaLigne($l, $periodes->get($l->paie_periode_id)))
            ->sortBy([['rang', 'desc'], ['salarie', 'asc']])
            ->values()
            ->all();
    }

    /** @return list<array{value: string, label: string}> */
    public static function optionsSituation(): array
    {
        return collect(self::SITUATIONS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values()->all();
    }

    /** @return list<string> retenues qui peuvent laisser un solde : jamais une absence */
    private static function typesReportables(): array
    {
        return array_values(array_diff(TypeVariablePaie::valeursRetenues(), [TypeVariablePaie::ABSENCE->value]));
    }

    /** @return Collection<string, PaiePeriode> */
    private function periodes(User $user): Collection
    {
        return PaiePeriode::where('organization_id', $user->organization_id)->get()->keyBy('id');
    }

    /**
     * Salariés de l'organisation dans le périmètre d'agences de l'utilisateur (ADR 0025), puis
     * filtres Agence et Salarié.
     *
     * @param  array{recherche?: ?string}  $filtres
     * @param  list<string>  $siteIds
     */
    private function filtrerSalaries(Builder $employes, User $user, array $filtres, array $siteIds): Builder
    {
        $employes->withTrashed()->where('organization_id', $user->organization_id);
        $this->siteScope->applyToQuery($employes, $user);

        if ($siteIds !== []) {
            $employes->whereIn('site_id', $siteIds);
        }

        $recherche = trim((string) ($filtres['recherche'] ?? ''));
        if ($recherche !== '') {
            $employes->where(fn ($q) => $q->where('matricule', $recherche)
                ->orWhereHas('personne', fn ($p) => $p->where('nom', 'like', "%{$recherche}%")->orWhere('prenom', 'like', "%{$recherche}%")));
        }

        return $employes;
    }

    /**
     * Toutes les retenues de chaque suite (la retenue d'origine et ses reports), par origine.
     *
     * @param  Collection<int, PaieVariable>  $derniers
     * @return Collection<string, Collection<int, PaieVariable>>
     */
    private function suites(Collection $derniers): Collection
    {
        $origines = $derniers->map(fn (PaieVariable $v) => $v->origine_id ?? $v->id)->unique()->values();

        return PaieVariable::whereIn('id', $origines)->orWhereIn('origine_id', $origines)
            ->with('ligne:id,paie_periode_id')
            ->get()
            ->groupBy(fn (PaieVariable $v) => $v->origine_id ?? $v->id);
    }

    /**
     * @param  Collection<string, PaiePeriode>  $periodes
     * @param  Collection<int, PaieVariable>  $suite
     * @return array<string, mixed>|null null si la retenue est soldée
     */
    private function solde(PaieVariable $dernier, Collection $periodes, Collection $suite): ?array
    {
        $periode = $periodes->get($dernier->ligne->paie_periode_id);
        $validee = $periode->statut->estVerrouille();
        if ($validee ? (float) $dernier->reste_reportable <= 0 : ! $dernier->estUnReport()) {
            return null;
        }

        $origine = $dernier->origine ?? $dernier;
        $employe = $dernier->ligne->employe;
        $situation = $validee ? $this->situationEnAttente($dernier, $employe) : 'report_en_cours';

        return [
            'id' => $dernier->id,
            ...$this->salarie($employe),
            'libelle' => $origine->libelle,
            'type_label' => $origine->type->label(),
            'date_origine' => ($origine->date_origine ?? $origine->created_at)?->format(self::DATE),
            'montant_initial' => (float) $origine->montant,
            'recupere' => round($suite->sum(fn (PaieVariable $v) => $this->estValidee($v, $periodes) ? (float) $v->montant_retenu : 0.0), 2),
            'solde' => $validee ? (float) $dernier->reste_reportable : (float) $dernier->montant,
            'situation' => $situation,
            'situation_label' => self::SITUATIONS[$situation],
            'periode_label' => $periode->periode()->libelle(),
            'rang' => $periode->periode()->rang(),
            'historique' => $this->historique($suite, $periodes),
        ];
    }

    private function situationEnAttente(PaieVariable $dernier, ?Employe $employe): string
    {
        return match (true) {
            $employe === null || $employe->trashed() || $employe->statut === StatutEmploye::SORTI => 'suspendu_salarie_sorti',
            ReportRetenuesService::depenseRetiree($dernier->origine ?? $dernier) => 'suspendu_depense_retiree',
            ! ReportRetenuesService::actif() => 'report_desactive',
            default => 'en_attente',
        };
    }

    /**
     * @param  Collection<int, PaieVariable>  $suite
     * @param  Collection<string, PaiePeriode>  $periodes
     * @return list<array<string, mixed>>
     */
    private function historique(Collection $suite, Collection $periodes): array
    {
        return $suite
            ->map(function (PaieVariable $v) use ($periodes) {
                $periode = $periodes->get($v->ligne->paie_periode_id);
                $validee = $periode->statut->estVerrouille();

                return [
                    'periode_label' => $periode->periode()->libelle(),
                    'rang' => $periode->periode()->rang(),
                    'validee' => $validee,
                    'demande' => (float) $v->montant,
                    'retenu' => $validee ? (float) $v->montant_retenu : null,
                    'reste' => $validee ? (float) $v->reste_reportable : null,
                ];
            })
            ->sortBy('rang')
            ->values()
            ->all();
    }

    /** @param  Collection<string, PaiePeriode>  $periodes */
    private function estValidee(PaieVariable $v, Collection $periodes): bool
    {
        return (bool) $periodes->get($v->ligne->paie_periode_id)?->statut->estVerrouille();
    }

    /** @return list<array<string, mixed>> */
    private function excedentsDeLaLigne(PaieLigne $ligne, PaiePeriode $periode): array
    {
        $retenues = $ligne->variables->filter(fn (PaieVariable $v) => $v->type->estDeduction());
        // Avant le report, la part retenue n'était pas enregistrée : même répartition qu'à la validation.
        $calcules = RepartitionRetenues::repartir($retenues, (float) $ligne->brut - (float) $ligne->net);
        $lignes = [];

        foreach ($retenues->whereIn('type', array_map(fn (string $t) => TypeVariablePaie::from($t), self::typesReportables())) as $retenue) {
            $retenu = $retenue->montant_retenu !== null ? (float) $retenue->montant_retenu : $calcules[$retenue->id];
            $excedent = round((float) $retenue->montant - $retenu - (float) $retenue->reste_reportable, 2);
            if ($excedent <= 0) {
                continue;
            }

            $lignes[] = [
                'id' => $retenue->id,
                ...$this->salarie($ligne->employe),
                'periode_label' => $periode->periode()->libelle(),
                'rang' => $periode->periode()->rang(),
                'libelle' => $retenue->libelle,
                'type_label' => $retenue->type->label(),
                'demande' => (float) $retenue->montant,
                'retenu' => $retenu,
                'excedent' => $excedent,
            ];
        }

        return $lignes;
    }

    /** @return array{employe_id: ?string, salarie: string, matricule: ?string, agence: ?string, salarie_sorti: bool} */
    private function salarie(?Employe $employe): array
    {
        return [
            'employe_id' => $employe?->id,
            'salarie' => $employe?->nom_complet ?: 'Salarié supprimé',
            'matricule' => $employe?->matricule,
            'agence' => $employe?->site?->nom,
            'salarie_sorti' => $employe === null || $employe->trashed() || $employe->statut === StatutEmploye::SORTI,
        ];
    }
}
