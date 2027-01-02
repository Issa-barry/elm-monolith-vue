<?php

namespace App\Services\Stock;

use App\Enums\DestinationSortie;
use App\Enums\StatutPeriodePaiement;
use App\Enums\StatutSortieStock;
use App\Enums\TypeLignePaiement;
use App\Enums\TypePeriodePaiement;
use App\Models\PaiementFicheLigne;
use App\Models\PaiementPeriode;
use App\Models\SortieStock;
use App\Models\SortieStockRetour;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * File des retenues des bons de sortie sur les fiches Propriétaire (ADR 0079, lot 4, STK-060 à
 * STK-064).
 *
 * - Une sortie **remise** vers un véhicule, imputée au propriétaire figé à la remise (STK-063), est
 *   retenue sur une fiche de ce propriétaire, et sur une seule (STK-062).
 * - Elle n'entre dans la file qu'une fois **comptabilisée** (STK-071) : sinon la fiche créditerait
 *   l'avance d'un montant jamais débité. La comptabilisation attend le compte de contrepartie
 *   (P-CPT) : tant qu'elle n'existe pas, aucune sortie n'est comptabilisée et la file reste vide.
 * - Elle entre sur la **première période Propriétaire non validée dont la date de fin couvre sa date
 *   d'intervention** (P-PER), sans jamais rouvrir une période validée, et crée la fiche du
 *   propriétaire s'il n'en a pas (P-HF).
 * - Un retour enregistré avant que la retenue soit figée réduit la ligne de la sortie ; un retour
 *   enregistré après (période validée, fiche payée) est compensé sur la fiche suivante par une ligne
 *   « Retour de sortie de stock » positive, qui réduit les déductions (STK-065).
 */
class RetenuesSortiesStockService
{
    public const STATUT_SANS_RETENUE = 'sans_retenue';

    public const STATUT_NON_COMPTABILISEE = 'non_comptabilisee';

    public const STATUT_EN_ATTENTE = 'en_attente';

    public const STATUT_RETENUE = 'retenue';

    /**
     * Sorties à retenir sur les fiches de cette période (vide pour une période d'un autre type ou
     * déjà validée).
     *
     * @return Collection<int, SortieStock>
     */
    public function pourPeriode(PaiementPeriode $periode): Collection
    {
        if ($periode->type !== TypePeriodePaiement::PROPRIETAIRE || $periode->isValidee() || $periode->isCloturee()) {
            return collect();
        }

        $periodesAnterieuresOuvertes = $this->periodesAnterieuresOuvertes($periode);

        return $this->eligibles($periode->organization_id)
            ->whereDate('date_intervention', '<=', $periode->date_fin->toDateString())
            // Déjà portée par une fiche d'une autre période : jamais deux fois (STK-062). Celles de
            // cette période sont reconstruites par le recalcul (fiches ouvertes) ou exclues par
            // lui (fiches figées).
            ->whereNotExists(fn ($q) => $q->from('paiement_fiche_lignes')
                ->join('paiement_fiches', 'paiement_fiches.id', '=', 'paiement_fiche_lignes.fiche_id')
                ->where('paiement_fiche_lignes.source_type', SortieStock::class)
                ->whereColumn('paiement_fiche_lignes.source_id', 'sorties_stock.id')
                ->where('paiement_fiches.periode_id', '!=', $periode->id)
                ->whereNull('paiement_fiches.deleted_at'))
            ->with(['retours:id,sortie_stock_id,montant', 'vehicule:id,site_id'])
            ->orderBy('date_intervention')
            ->orderBy('numero')
            ->get()
            // P-PER : une période ouverte antérieure qui couvre la date d'intervention passe avant.
            ->reject(fn (SortieStock $s) => $this->couverteAvant($periodesAnterieuresOuvertes, $s->date_intervention))
            ->values();
    }

    /**
     * Retours à compenser sur les fiches de cette période (STK-065) : retours d'une sortie dont la
     * retenue est **figée** (période validée ou clôturée, fiche payée ou portant un report) et que
     * cette retenue n'a pas déduits. La ligne figée a déduit les retours enregistrés avant son
     * dernier calcul : les premiers retours, dans l'ordre d'enregistrement, dont la somme égale la
     * valeur de la sortie moins le montant retenu. Les suivants sont compensés, chacun une seule
     * fois, sur la première période non validée dont la date de fin couvre la date du retour.
     *
     * @return Collection<int, SortieStockRetour> retours, sortie chargée
     */
    public function retoursACompenser(PaiementPeriode $periode): Collection
    {
        if ($periode->type !== TypePeriodePaiement::PROPRIETAIRE || $periode->isValidee() || $periode->isCloturee()) {
            return collect();
        }

        $fin = $periode->date_fin->toDateString();
        $sorties = $this->eligibles($periode->organization_id)
            ->whereHas('retours', fn ($q) => $q->whereDate('date', '<=', $fin))
            ->with(['retours' => fn ($q) => $q->orderBy('id'), 'vehicule:id,site_id'])
            ->get();
        if ($sorties->isEmpty()) {
            return collect();
        }

        $retenuesFigees = PaiementFicheLigne::where('source_type', SortieStock::class)
            ->where('type_ligne', TypeLignePaiement::SORTIE_STOCK->value)
            ->whereIn('source_id', $sorties->modelKeys())
            ->whereHas('fiche')
            ->with('fiche.periode')
            ->get()
            ->filter(fn (PaiementFicheLigne $l) => $l->fiche->estFigee() || $l->fiche->periode->isValidee() || $l->fiche->periode->isCloturee())
            ->keyBy('source_id');

        $dejaCompenses = PaiementFicheLigne::where('source_type', SortieStockRetour::class)
            ->whereIn('source_id', $sorties->flatMap->retours->pluck('id'))
            ->whereHas('fiche', fn ($q) => $q->where('periode_id', '!=', $periode->id))
            ->pluck('source_id')
            ->flip();
        $periodesAnterieuresOuvertes = $this->periodesAnterieuresOuvertes($periode);

        return $sorties
            ->filter(fn (SortieStock $s) => $retenuesFigees->has($s->id))
            ->flatMap(fn (SortieStock $s) => $this->retoursNonDeduits($s, (float) $retenuesFigees->get($s->id)->montant)
                ->each(fn (SortieStockRetour $r) => $r->setRelation('sortie', $s)))
            ->reject(fn (SortieStockRetour $r) => $dejaCompenses->has($r->id)
                || $r->date->toDateString() > $fin
                || $this->couverteAvant($periodesAnterieuresOuvertes, $r->date))
            ->values();
    }

    /** Montant retenu : valeur figée à la remise, diminuée des retours (jamais négatif). */
    public function montantRetenu(SortieStock $sortie): float
    {
        return max(0.0, round((float) $sortie->montant - (float) $sortie->retours->sum('montant'), 2));
    }

    /**
     * Empreinte des sorties susceptibles d'entrer sur cette période, pour détecter un recalcul
     * nécessaire (PeriodeCalculatorService::signatureSource).
     *
     * @return array<int, mixed>
     */
    public function empreinte(PaiementPeriode $periode): array
    {
        $sorties = $this->eligibles($periode->organization_id)
            ->whereDate('date_intervention', '<=', $periode->date_fin->toDateString());

        return [
            (clone $sorties)->selectRaw('COUNT(*) as n, SUM(montant) as s, MAX(updated_at) as m')->first()?->toArray(),
            SortieStockRetour::whereIn('sortie_stock_id', (clone $sorties)->select('id'))
                ->selectRaw('COUNT(*) as n, SUM(montant) as s, MAX(created_at) as m')->first()?->toArray(),
            // Une retenue qui se fige (période validée, fiche payée) rend ses retours à compenser.
            PaiementFicheLigne::where('source_type', SortieStock::class)
                ->where('type_ligne', TypeLignePaiement::SORTIE_STOCK->value)
                ->whereIn('source_id', (clone $sorties)->select('id'))
                ->whereHas('fiche', fn ($q) => $q->where('montant_paye', '>', 0)
                    ->orWhere('report_a_deduire', '>', 0)
                    ->orWhereHas('periode', fn ($p) => $p->whereIn('statut', [StatutPeriodePaiement::VALIDEE->value, StatutPeriodePaiement::CLOTUREE->value])))
                ->selectRaw('COUNT(*) as n, SUM(montant) as s')->first()?->toArray(),
        ];
    }

    /**
     * Statut de retenue affiché sur la sortie (STK-064) : sans retenue (usage interne, non remise),
     * non comptabilisée, en attente, ou retenue sur une fiche.
     *
     * @return array{statut: string, fiche_reference: ?string}
     */
    public function statut(SortieStock $sortie): array
    {
        return $this->statuts(collect([$sortie]))[$sortie->id];
    }

    /**
     * Statuts de retenue de plusieurs sorties, en une requête (liste des dépenses, ADR 0083) : même
     * règle que statut(), qui s'en sert.
     *
     * @param  Collection<int, SortieStock>  $sorties
     * @return array<string, array{statut: string, fiche_reference: ?string}> par identifiant de sortie
     */
    public function statuts(Collection $sorties): array
    {
        $aChercher = $sorties->filter(fn (SortieStock $s) => $s->estRemise()
            && $s->imputation === SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE
            && $s->comptabilisee_at !== null);

        $fiches = $aChercher->isEmpty() ? collect() : PaiementFicheLigne::where('source_type', SortieStock::class)
            ->whereIn('source_id', $aChercher->pluck('id'))
            ->whereHas('fiche')
            ->with('fiche:id,reference')
            ->orderBy('id')
            ->get(['id', 'source_id', 'fiche_id'])
            ->unique('source_id')
            ->mapWithKeys(fn (PaiementFicheLigne $l) => [$l->source_id => $l->fiche->reference]);

        return $sorties->mapWithKeys(function (SortieStock $s) use ($fiches) {
            $statut = match (true) {
                ! $s->estRemise() || $s->imputation !== SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE => ['statut' => self::STATUT_SANS_RETENUE, 'fiche_reference' => null],
                $s->comptabilisee_at === null => ['statut' => self::STATUT_NON_COMPTABILISEE, 'fiche_reference' => null],
                $fiches->has($s->id) => ['statut' => self::STATUT_RETENUE, 'fiche_reference' => $fiches[$s->id]],
                default => ['statut' => self::STATUT_EN_ATTENTE, 'fiche_reference' => null],
            };

            return [$s->id => $statut];
        })->all();
    }

    /**
     * Restreint une requête de sorties remises et retenues au propriétaire à un statut de retenue
     * (filtre « Statut d'imputation » de la liste des dépenses, ADR 0083) : même règle que statuts().
     *
     * @param  Builder<SortieStock>  $query
     */
    public function filtrerParStatut(Builder $query, string $statut): Builder
    {
        $surUneFiche = PaiementFicheLigne::where('source_type', SortieStock::class)->whereHas('fiche')->select('source_id');

        return match ($statut) {
            self::STATUT_NON_COMPTABILISEE => $query->whereNull('sorties_stock.comptabilisee_at'),
            self::STATUT_EN_ATTENTE => $query->whereNotNull('sorties_stock.comptabilisee_at')->whereNotIn('sorties_stock.id', $surUneFiche),
            self::STATUT_RETENUE => $query->whereNotNull('sorties_stock.comptabilisee_at')->whereIn('sorties_stock.id', $surUneFiche),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** Libellé du statut de retenue (null quand la sortie n'est pas retenue sur une fiche). */
    public function libelle(SortieStock $sortie): ?string
    {
        return $this->libelleDuStatut($this->statut($sortie));
    }

    /**
     * Libellé d'un statut calculé par statut() ou statuts().
     *
     * @param  array{statut: string, fiche_reference: ?string}  $statut
     */
    public function libelleDuStatut(array $statut): ?string
    {
        return match ($statut['statut']) {
            self::STATUT_NON_COMPTABILISEE => 'Non comptabilisée : retenue en attente du paramétrage comptable',
            self::STATUT_EN_ATTENTE => 'En attente de retenue',
            self::STATUT_RETENUE => 'Retenue sur la fiche '.$statut['fiche_reference'],
            default => null,
        };
    }

    /**
     * Sorties (ou retours de sortie) de la période portés aussi par une fiche d'une autre période :
     * la validation est refusée plutôt que de retenir ou de compenser deux fois (contrôle sous
     * verrou, STK-062, STK-065).
     *
     * @return list<string> numéros des bons concernés
     */
    public function enDoublePourPeriode(PaiementPeriode $periode): array
    {
        $ficheIds = $periode->fiches()->pluck('id');
        $enDouble = fn (string $sourceType) => PaiementFicheLigne::where('source_type', $sourceType)
            ->whereIn('source_id', PaiementFicheLigne::whereIn('fiche_id', $ficheIds)->where('source_type', $sourceType)->select('source_id'))
            ->whereNotIn('fiche_id', $ficheIds)
            ->whereHas('fiche')
            ->pluck('source_id');

        $sortieIds = $enDouble(SortieStock::class)
            ->merge(SortieStockRetour::whereIn('id', $enDouble(SortieStockRetour::class))->pluck('sortie_stock_id'))
            ->unique();
        if ($sortieIds->isEmpty()) {
            return [];
        }

        return SortieStock::whereIn('id', $sortieIds)->orderBy('numero')->pluck('numero')->all();
    }

    /**
     * Retours non déduits par la retenue figée : la retenue a déduit le plus long début de la
     * liste (ordre d'enregistrement) dont la somme ne dépasse pas la valeur de la sortie moins le
     * montant retenu ($montantLigne, négatif).
     *
     * @return Collection<int, SortieStockRetour>
     */
    private function retoursNonDeduits(SortieStock $sortie, float $montantLigne): Collection
    {
        $deduit = round((float) $sortie->montant + $montantLigne, 2);
        $cumul = 0.0;
        $debut = true;

        return $sortie->retours->filter(function (SortieStockRetour $r) use (&$cumul, &$debut, $deduit) {
            if ($debut && $cumul + (float) $r->montant <= $deduit + 0.009) {
                $cumul += (float) $r->montant;

                return false;
            }
            $debut = false;

            return true;
        })->values();
    }

    /** @return Collection<int, PaiementPeriode> périodes Propriétaire non validées qui finissent avant celle-ci */
    private function periodesAnterieuresOuvertes(PaiementPeriode $periode): Collection
    {
        return PaiementPeriode::where('organization_id', $periode->organization_id)
            ->where('type', TypePeriodePaiement::PROPRIETAIRE->value)
            ->whereNotIn('statut', [StatutPeriodePaiement::VALIDEE->value, StatutPeriodePaiement::CLOTUREE->value])
            ->where('id', '!=', $periode->id)
            ->whereDate('date_fin', '<', $periode->date_fin->toDateString())
            ->get(['id', 'date_fin']);
    }

    /** P-PER : une période ouverte antérieure qui couvre la date passe avant. */
    private function couverteAvant(Collection $periodesAnterieuresOuvertes, CarbonInterface $date): bool
    {
        return $periodesAnterieuresOuvertes->contains(
            fn (PaiementPeriode $p) => $p->date_fin->toDateString() >= $date->toDateString(),
        );
    }

    /** @return Builder<SortieStock> */
    private function eligibles(string $organizationId): Builder
    {
        return SortieStock::query()
            ->where('organization_id', $organizationId)
            ->where('statut', StatutSortieStock::REMISE->value)
            ->where('destination', DestinationSortie::VEHICULE->value)
            ->where('imputation', SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE)
            ->whereNotNull('proprietaire_id')
            ->whereNotNull('comptabilisee_at');
    }
}
