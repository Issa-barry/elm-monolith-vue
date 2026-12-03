<?php

namespace App\Services;

use App\Enums\StatutDepense;
use App\Enums\StatutLignePaie;
use App\Enums\StatutPeriodePaie;
use App\Enums\TypeVariablePaie;
use App\Models\Depense;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\PaieVariable;
use App\Support\Comptabilite\RepartitionRetenues;
use App\Support\Rh\Paie\PeriodePaie;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Calcul d'une ligne de paie de la Comptabilité (docs/paie.md, ADR 0041).
 *
 * Les gains (salaire de base, primes, indemnités, allocations) et les avantages en nature viennent
 * uniquement de la transmission RH reprise (App\Services\Comptabilite\ReprisePaieService) : ils sont
 * copiés sur la ligne et jamais recalculés ici. Ce service n'ajoute que les retenues propres à la
 * Comptabilité (dépenses validées : avances, retenues…), puis calcule le net et le reste à payer.
 */
class PaieCalculService
{
    /**
     * Période de paie — le mois entier, ou une quinzaine au rythme « deux fois par mois »
     * (ADR 0073) — créée vide (brouillon) si elle n'existe pas encore. Ses lignes n'arrivent que par
     * la reprise de la transmission RH : aucune ligne n'est déduite des contrats.
     */
    public function getOrCreerPeriode(string $orgId, int $mois, int $annee, int $quinzaine = PeriodePaie::MOIS_ENTIER): PaiePeriode
    {
        return PaiePeriode::firstOrCreate(
            ['organization_id' => $orgId, 'mois' => $mois, 'annee' => $annee, 'quinzaine' => $quinzaine],
            ['statut' => StatutPeriodePaie::BROUILLON],
        );
    }

    /**
     * Net d'une ligne : gains transmis par RH (salaire de base, primes) moins les retenues. Les
     * avantages en nature restent hors du brut et du net. Une variable de gain saisie à la main n'est
     * plus reprise : les gains viennent de la transmission RH.
     *
     * Quand le report des retenues est actif (ADR 0075), les totaux de la ligne sont ceux des montants
     * réellement retenus : le reste sera reporté, pas perdu. Le net est le même dans les deux cas. Les
     * retenues elles-mêmes ne sont pas modifiées : leur part retenue est figée à la validation.
     */
    public function calculerLigne(PaieLigne $ligne): void
    {
        $ligne->loadMissing('variables');

        $brut = round((float) $ligne->salaire_base + (float) $ligne->total_primes + (float) $ligne->total_autres_gains, 2);
        $retenues = $this->totauxDesRetenues($ligne, $brut);
        $deductions = round(array_sum($retenues), 2);

        $net = max(0, $brut - $deductions);
        $dejaPaye = (float) $ligne->deja_paye;
        $resteAPayer = max(0, $net - $dejaPaye);

        $statut = match (true) {
            $dejaPaye >= $net && $net > 0 => StatutLignePaie::PAYE,
            $dejaPaye > 0 => StatutLignePaie::PARTIELLEMENT_PAYE,
            default => StatutLignePaie::CALCULE,
        };

        $ligne->update([
            'total_avances' => $retenues[TypeVariablePaie::AVANCE->value],
            'total_retenues' => $retenues[TypeVariablePaie::RETENUE->value],
            'total_absences' => $retenues[TypeVariablePaie::ABSENCE->value],
            'total_autres_deductions' => $retenues[TypeVariablePaie::AUTRE_DEDUCTION->value],
            'brut' => $brut,
            'deductions' => $deductions,
            'net' => $net,
            'reste_a_payer' => $resteAPayer,
            'statut' => $statut,
        ]);
    }

    /** @return array<string, float> total par type de retenue */
    private function totauxDesRetenues(PaieLigne $ligne, float $brut): array
    {
        $totaux = array_fill_keys(TypeVariablePaie::valeursRetenues(), 0.0);
        $variables = $ligne->variables->filter(fn (PaieVariable $v) => $v->type->estDeduction());
        $retenus = config('paie.report_retenues_actif') ? RepartitionRetenues::repartir($variables, $brut) : [];

        foreach ($variables as $variable) {
            $totaux[$variable->type->value] += $retenus[$variable->id] ?? (float) $variable->montant;
        }

        return $totaux;
    }

    public function calculerPeriode(PaiePeriode $periode): void
    {
        $periode->loadMissing('lignes');

        DB::transaction(function () use ($periode) {
            foreach ($periode->lignes as $ligne) {
                $this->importerDepenses($ligne, $periode);
                $ligne->load('variables');
                $this->calculerLigne($ligne);
            }
        });
    }

    /**
     * Reprend en paie les dépenses validées du salarié, si leur type porte une retenue (avance,
     * retenue, absence, autre déduction). Un type sans effet sur la paie (remboursement de frais…) ou
     * un ancien type « prime » / « autre gain » n'est jamais repris : les primes viennent du
     * référentiel RH (docs/paie.md).
     *
     * Période de rattachement : celle de la date de la dépense — le mois, ou la quinzaine au rythme
     * « deux fois par mois » (ADR 0073). Si cette période est déjà validée et que la dépense n'y
     * figure pas (validée après coup), elle est reprise en régularisation dans la première période
     * suivante encore ouverte. Une période validée n'est jamais modifiée.
     */
    public function importerDepenses(PaieLigne $ligne, PaiePeriode $periode): void
    {
        if ($periode->statut instanceof StatutPeriodePaie && $periode->statut->estVerrouille()) {
            return;
        }

        $periodePaie = $periode->periode();
        $debutPeriode = $periodePaie->du();
        $fin = $periodePaie->au();
        $debut = $this->debutDesRegularisations($periode);

        $ligne->variables()->whereNotNull('depense_id')->delete();

        $dejaRetenues = PaieVariable::whereNotNull('depense_id')
            ->whereHas('ligne', fn ($l) => $l->where('employe_id', $ligne->employe_id)
                ->where('paie_periode_id', '!=', $periode->id)
                ->whereHas('periode', fn ($p) => $p->where('organization_id', $periode->organization_id)
                    ->whereIn('statut', self::statutsVerrouilles())))
            ->pluck('depense_id')
            ->flip();

        $depenses = Depense::where('organization_id', $periode->organization_id)
            ->where('beneficiaire_type', 'employe')
            ->where('beneficiaire_id', $ligne->employe_id)
            ->where('statut', StatutDepense::VALIDE->value)
            ->whereBetween('date_depense', [$debut->toDateString(), $fin->toDateString().' 23:59:59'])
            ->with('depenseType')
            ->get();

        foreach ($depenses as $depense) {
            if ($dejaRetenues->has($depense->id)) {
                continue;
            }

            $typePaie = TypeVariablePaie::tryFrom($depense->depenseType?->type_paie ?? '');
            if ($typePaie === null || ! $typePaie->estDeduction()) {
                continue;
            }

            $libelle = $depense->depenseType->libelle ?? 'Dépense';
            if ($depense->commentaire) {
                $libelle .= ' — '.$depense->commentaire;
            }
            if ($depense->date_depense->lt($debutPeriode)) {
                $libelle = mb_substr($libelle, 0, 120).' (régularisation '
                    .$depense->date_depense->format($periodePaie->estMoisEntier() ? 'm/Y' : 'd/m/Y').')';
            }

            $ligne->variables()->create([
                'depense_id' => $depense->id,
                'type' => $typePaie,
                'libelle' => mb_substr($libelle, 0, 150),
                'montant' => (float) $depense->montant,
                'date_origine' => $depense->date_depense->toDateString(),
                'note' => null,
            ]);
        }
    }

    public function recalculerApresPaiement(PaieLigne $ligne): void
    {
        $dejaPaye = (float) $ligne->paiements()->sum('montant');
        $net = (float) $ligne->net;
        $resteAPayer = max(0, $net - $dejaPaye);

        $statut = match (true) {
            $dejaPaye >= $net && $net > 0 => StatutLignePaie::PAYE,
            $dejaPaye > 0 => StatutLignePaie::PARTIELLEMENT_PAYE,
            default => StatutLignePaie::CALCULE,
        };

        $ligne->update([
            'deja_paye' => $dejaPaye,
            'reste_a_payer' => $resteAPayer,
            'statut' => $statut,
        ]);
    }

    /** @return list<string> */
    public static function statutsVerrouilles(): array
    {
        return array_values(array_map(
            fn (StatutPeriodePaie $s) => $s->value,
            array_filter(StatutPeriodePaie::cases(), fn (StatutPeriodePaie $s) => $s->estVerrouille()),
        ));
    }

    /**
     * Premier jour dont une dépense peut encore être reprise dans cette période : la période
     * elle-même, plus les périodes précédentes consécutives déjà validées (leurs dépenses tardives y
     * sont régularisées). Les périodes se suivent quel que soit leur rythme : la 2e quinzaine suit la
     * 1re, et le mois (ou la 1re quinzaine) suit la fin du mois précédent (mois entier ou 2e quinzaine).
     */
    private function debutDesRegularisations(PaiePeriode $periode): Carbon
    {
        $verrouilles = PaiePeriode::where('organization_id', $periode->organization_id)
            ->whereIn('statut', self::statutsVerrouilles())
            ->get(['annee', 'mois', 'quinzaine'])
            ->mapWithKeys(fn (PaiePeriode $p) => [self::cle($p->annee, $p->mois, (int) $p->quinzaine) => true]);

        $courante = $periode->periode();
        $debut = $courante->du();
        while (($precedente = self::precedenteVerrouillee($courante, $verrouilles)) !== null) {
            $debut = $precedente->du();
            $courante = $precedente;
        }

        return $debut;
    }

    /** @param  Collection<string, bool>  $verrouilles */
    private static function precedenteVerrouillee(PeriodePaie $periode, Collection $verrouilles): ?PeriodePaie
    {
        if ($periode->quinzaine === PeriodePaie::DEUXIEME_QUINZAINE) {
            $candidates = [new PeriodePaie($periode->annee, $periode->mois, PeriodePaie::PREMIERE_QUINZAINE)];
        } else {
            $moisPrecedent = $periode->debutMois()->subMonthNoOverflow();
            $candidates = [
                new PeriodePaie($moisPrecedent->year, $moisPrecedent->month, PeriodePaie::MOIS_ENTIER),
                new PeriodePaie($moisPrecedent->year, $moisPrecedent->month, PeriodePaie::DEUXIEME_QUINZAINE),
            ];
        }

        foreach ($candidates as $candidate) {
            if ($verrouilles->has(self::cle($candidate->annee, $candidate->mois, $candidate->quinzaine))) {
                return $candidate;
            }
        }

        return null;
    }

    private static function cle(int $annee, int $mois, int $quinzaine): string
    {
        return sprintf('%04d-%02d-%d', $annee, $mois, $quinzaine);
    }
}
