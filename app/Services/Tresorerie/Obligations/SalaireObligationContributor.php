<?php

namespace App\Services\Tresorerie\Obligations;

use App\Contracts\Rh\SourceDonneesPaie;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Services\Rh\Paie\RythmePaieService;
use App\Support\Rh\Paie\PeriodePaie;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Salaires, sourcés directement sur PaieLigne/PaiePeriode (jamais via PaiementPeriode/PaiementFiche
 * comme livreurs/propriétaires : PeriodeCalculatorService::calculerSalaries() sélectionne les
 * PaieLigne par mois entier, calculer P1 et P2 par ce chemin dupliquerait le salaire).
 *
 * Deux échéances (ADR 0073) :
 * - `salaires_p1` (échéance du 15) : 1re quinzaine d'un mois payé deux fois par mois ;
 * - `salaires` (échéance de fin de mois) : mois entier au rythme mensuel, ou 2e quinzaine.
 * Au rythme mensuel, `salaires_p1` reste à zéro.
 *
 * Tant que la Comptabilité n'a pas repris la transmission RH d'une période (aucune ligne, ADR 0041),
 * le besoin est estimé par les RH (SourceDonneesPaie::estimationVersements : version transmise,
 * sinon calcul du moment), avant retenues. Rien n'est enregistré par la prévision.
 */
class SalaireObligationContributor implements ObligationContributor
{
    private const COLONNE_P1 = 'salaires_p1';

    private const COLONNE_FIN_DE_MOIS = 'salaires';

    public function __construct(
        private readonly SourceDonneesPaie $sourcePaie,
        private readonly RythmePaieService $rythme,
    ) {}

    public function colonnes(): array
    {
        return [self::COLONNE_P1, self::COLONNE_FIN_DE_MOIS];
    }

    public function echeancesParColonne(): array
    {
        return [self::COLONNE_P1 => 'quinzaine_1', self::COLONNE_FIN_DE_MOIS => 'fin_de_mois'];
    }

    public function collecter(string $organizationId, int $annee, int $mois, array &$besoin): void
    {
        foreach ($this->rythme->periodesDuMois($organizationId, $annee, $mois) as $periode) {
            $colonne = self::colonne($periode);
            $lignes = $this->lignesDeLaPeriode($organizationId, $periode);

            if ($lignes === null) {
                $this->sourcePaie->estimationVersements($organizationId, $annee, $mois, $periode->quinzaine)
                    ->each(function (array $estimation) use (&$besoin, $colonne) {
                        ObligationAccumulator::ajouter($besoin, $estimation['site_id'], $colonne, $estimation['montant'], $estimation['montant']);
                    });

                continue;
            }

            $lignes->each(function (PaieLigne $ligne) use (&$besoin, $colonne) {
                ObligationAccumulator::ajouter($besoin, $ligne->employe?->site_id, $colonne, (float) $ligne->reste_a_payer, (float) $ligne->net);
            });
        }
    }

    public function arrieres(string $organizationId, CarbonInterface $debutMois, array &$arrieres): void
    {
        $annee = $debutMois->year;
        $mois = $debutMois->month;

        PaieLigne::where('reste_a_payer', '>', 0)
            ->whereHas('periode', fn ($q) => $q
                ->where('organization_id', $organizationId)
                ->where(fn ($avant) => $avant
                    ->where('annee', '<', $annee)
                    ->orWhere(fn ($meme) => $meme->where('annee', $annee)->where('mois', '<', $mois))))
            ->with('employe:id,site_id')
            ->get(['id', 'employe_id', 'reste_a_payer'])
            ->each(function (PaieLigne $ligne) use (&$arrieres) {
                ObligationAccumulator::ajouterArriere($arrieres, $ligne->employe?->site_id, (float) $ligne->reste_a_payer);
            });
    }

    public function detail(string $organizationId, int $annee, int $mois, ?string $siteId): array
    {
        $detail = [self::COLONNE_P1 => [], self::COLONNE_FIN_DE_MOIS => []];

        foreach ($this->rythme->periodesDuMois($organizationId, $annee, $mois) as $periode) {
            $lignes = $this->lignesDeLaPeriode($organizationId, $periode);

            $detail[self::colonne($periode)] = $lignes === null
                ? $this->sourcePaie->estimationVersements($organizationId, $annee, $mois, $periode->quinzaine)
                    ->filter(fn (array $e) => $e['site_id'] === $siteId && $e['montant'] > 0.0)
                    ->map(fn (array $e) => [
                        'id' => 'estimation-'.$e['employe_id'],
                        'nom' => $e['nom'],
                        'net' => $e['montant'],
                        'deja_paye' => 0.0,
                        'reste_a_payer' => $e['montant'],
                        'statut' => 'estimation',
                    ])
                    ->values()
                    ->all()
                : $lignes
                    ->filter(fn (PaieLigne $l) => $l->employe?->site_id === $siteId && (float) $l->reste_a_payer > 0.0)
                    ->map(fn (PaieLigne $l) => [
                        'id' => $l->id,
                        'nom' => $l->employe?->nom_complet,
                        'net' => (float) $l->net,
                        'deja_paye' => (float) $l->deja_paye,
                        'reste_a_payer' => (float) $l->reste_a_payer,
                        'statut' => $l->statut?->value,
                    ])
                    ->values()
                    ->all();
        }

        return $detail;
    }

    private static function colonne(PeriodePaie $periode): string
    {
        return $periode->quinzaine === PeriodePaie::PREMIERE_QUINZAINE ? self::COLONNE_P1 : self::COLONNE_FIN_DE_MOIS;
    }

    /**
     * Lignes de paie de la période, ou null si la Comptabilité n'a encore rien repris (estimation RH).
     *
     * @return Collection<int, PaieLigne>|null
     */
    private function lignesDeLaPeriode(string $organizationId, PeriodePaie $periode): ?Collection
    {
        $paie = PaiePeriode::where('organization_id', $organizationId)
            ->where('annee', $periode->annee)->where('mois', $periode->mois)->where('quinzaine', $periode->quinzaine)
            ->first();

        $lignes = $paie !== null
            ? PaieLigne::where('paie_periode_id', $paie->id)->with(['employe:id,site_id,personne_id', 'employe.personne'])->get()
            : collect();

        return $lignes->isEmpty() ? null : $lignes;
    }
}
