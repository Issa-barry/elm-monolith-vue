<?php

namespace App\Services\Rh\Paie;

use App\Enums\StatutPeriodePaie;
use App\Models\PaieLigne;
use App\Models\PaiePeriode;
use App\Models\TransmissionPaie;
use App\Models\TransmissionPaieLigne;
use App\Support\Periodes\Periode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;

/**
 * Blocs Primes et Paie de Stat-RH, lot R2 (docs/tableau-de-bord-rh.md, décisions du 29/11/2026).
 * Strictement consultatif : il lit la paie sans rien écrire et ne crée aucune règle de paie.
 *
 * - **Mois de paie** : la paie est mensuelle ; on compte chaque mois qui recoupe la période du
 *   tableau de bord, jusqu'au mois en cours (jamais de mois à venir). « Toutes les périodes » part
 *   du premier mois qui a une transmission RH ou une période de paie.
 * - **Primes** (permission `rh-transmissions-paie.read`) : version validée par les RH du mois
 *   (DonneesPaieRhService::transmissionCourante) ; à défaut, pour un mois encore ouvert, calcul du
 *   moment à partir des données RH (CalculElementsPaieService), marqué provisoire — la règle de la
 *   prévision de trésorerie. Un mois ouvert = à partir du premier jour modifiable de la paie
 *   (CalendrierPaieService), seulement le mois en cours si aucun mois n'a encore été figé. Un mois
 *   figé sans version validée ne donne rien.
 * - **Paie** (permission `rh-paie.read`) : lignes des périodes validées par la Comptabilité
 *   (Validé RH, payée, clôturée). Payé = paiements enregistrés (jamais la colonne `reste_a_payer`,
 *   qui peut être en retard) ; reste = net − payé, jamais négatif.
 * - **Agence** : celle enregistrée dans la paie du mois (ligne de la version, ou du calcul pour un
 *   mois provisoire) : un salarié muté ensuite ne déplace pas ses montants. Période de paie
 *   antérieure aux transmissions RH (sans version reprise) : agence actuelle du salarié, seule
 *   connue.
 */
class TableauDeBordPaieService
{
    private const MOIS = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
        'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];

    private const PERIODES_VALIDEES = [StatutPeriodePaie::VALIDE_RH, StatutPeriodePaie::PAYE, StatutPeriodePaie::CLOTURE];

    public function __construct(
        private readonly DonneesPaieRhService $donnees,
        private readonly CalculElementsPaieService $calcul,
        private readonly CalendrierPaieService $calendrier,
        private readonly RythmePaieService $rythme,
    ) {}

    /**
     * Mois de paie qui recoupent la période, du plus ancien au plus récent, jusqu'au mois en cours.
     *
     * @return list<array{annee: int, mois: int}>
     */
    public function moisDeLaPeriode(string $organizationId, Periode $periode, CarbonImmutable $maintenant): array
    {
        $courant = self::rang((int) $maintenant->year, (int) $maintenant->month);
        $fin = $periode->fin !== null ? min($courant, self::rang((int) $periode->fin->year, (int) $periode->fin->month)) : $courant;
        $debut = $periode->debut !== null
            ? self::rang((int) $periode->debut->year, (int) $periode->debut->month)
            : ($this->premierMoisConnu($organizationId) ?? $courant);

        $mois = [];
        for ($rang = $debut; $rang <= $fin; $rang++) {
            $mois[] = ['annee' => intdiv($rang, 12), 'mois' => $rang % 12 + 1];
        }

        return $mois;
    }

    /**
     * Primes et avantages des mois : versions validées par les RH, sinon calcul provisoire.
     *
     * @param  list<array{annee: int, mois: int}>  $mois
     * @param  Closure(?string): bool  $agenceRetenue  agence de la ligne dans le périmètre et le filtre
     * @return array<string, mixed>
     */
    public function primes(string $organizationId, array $mois, Closure $agenceRetenue, CarbonImmutable $maintenant): array
    {
        $courant = self::rang((int) $maintenant->year, (int) $maintenant->month);
        $premierModifiable = $this->calendrier->premierJourModifiable($organizationId);

        $etats = [];
        $lignes = collect();
        foreach ($mois as $m) {
            // Une période par mois, ou deux quinzaines au rythme « deux fois par mois » (ADR 0073) :
            // les primes du mois sont dans la 2e, le salaire dans les deux.
            $statuts = [];
            $duMois = collect();
            foreach ($this->rythme->periodesDuMois($organizationId, $m['annee'], $m['mois']) as $periode) {
                $transmission = $this->donnees->transmissionCourante($organizationId, $m['annee'], $m['mois'], $periode->quinzaine);
                $ouverte = $premierModifiable !== null
                    ? $periode->au()->gte($premierModifiable)
                    : self::rang($m['annee'], $m['mois']) >= $courant;
                if ($transmission !== null) {
                    $statuts[] = 'valide';
                    $duMois = $duMois->concat($this->lignesTransmission($transmission));
                } elseif ($ouverte) {
                    $statuts[] = 'provisoire';
                    $duMois = $duMois->concat($this->calcul->calculer($organizationId, $m['annee'], $m['mois'], $periode->quinzaine)['lignes']);
                } else {
                    $statuts[] = 'aucune';
                }
            }
            $statut = in_array('provisoire', $statuts, true) ? 'provisoire' : (in_array('valide', $statuts, true) ? 'valide' : 'aucune');

            $etats[] = [...$m, 'libelle' => self::libelleMois($m['annee'], $m['mois']), 'statut' => $statut];
            $lignes = $lignes->concat($duMois->filter(fn (array $l) => $agenceRetenue($l['site_id'])));
        }

        $verse = $lignes->where('versement', TransmissionPaieLigne::VERSEMENT_VERSE);
        $affectations = $lignes->where('origine', TransmissionPaieLigne::ORIGINE_AFFECTATION);

        return [
            'mois' => $etats,
            'primes' => self::somme($affectations->where('versement', TransmissionPaieLigne::VERSEMENT_VERSE)),
            'avantages' => self::somme($affectations->where('versement', TransmissionPaieLigne::VERSEMENT_VALORISE)),
            'total_verse' => self::somme($verse),
            'beneficiaires' => $affectations->pluck('employe_id')->unique()->count(),
            'salaries' => $lignes->pluck('employe_id')->unique()->count(),
            'par_type' => $affectations
                ->groupBy(fn (array $l) => $l['type_remuneration_id'] ?? 'code:'.$l['code'])
                ->map(fn (Collection $parType, string $cle) => [
                    'cle' => $cle,
                    'libelle' => (string) $parType->last()['libelle'],
                    'code' => $parType->last()['code'],
                    'versement' => $parType->last()['versement'],
                    'beneficiaires' => $parType->pluck('employe_id')->unique()->count(),
                    'montant' => self::somme($parType),
                ])
                ->sortBy([['montant', 'desc'], ['libelle', 'asc']])
                ->values()
                ->all(),
        ];
    }

    /**
     * Paie validée par la Comptabilité sur les mois : masse salariale, primes, payé, reste à payer.
     *
     * @param  list<array{annee: int, mois: int}>  $mois
     * @param  Closure(?string): bool  $agenceRetenue
     * @return array<string, mixed>
     */
    public function paie(string $organizationId, array $mois, Closure $agenceRetenue): array
    {
        $rangs = array_map(fn (array $m) => self::rang($m['annee'], $m['mois']), $mois);
        $periodes = $rangs === [] ? collect() : PaiePeriode::where('organization_id', $organizationId)
            ->whereIn('statut', array_map(fn (StatutPeriodePaie $s) => $s->value, self::PERIODES_VALIDEES))
            ->whereBetween('annee', [intdiv(min($rangs), 12), intdiv(max($rangs), 12)])
            ->get(['id', 'annee', 'mois', 'transmission_paie_id'])
            ->filter(fn (PaiePeriode $p) => in_array(self::rang($p->annee, $p->mois), $rangs, true))
            ->sortBy(fn (PaiePeriode $p) => self::rang($p->annee, $p->mois))
            ->values();

        // Agence enregistrée dans la version reprise : [transmission][salarié] => agence.
        $agencesFigees = TransmissionPaieLigne::whereIn('transmission_paie_id', $periodes->pluck('transmission_paie_id')->filter()->all())
            ->get(['transmission_paie_id', 'employe_id', 'site_id'])
            ->groupBy('transmission_paie_id')
            ->map(fn (Collection $l) => $l->pluck('site_id', 'employe_id'));
        $periodesParId = $periodes->keyBy('id');

        $lignes = PaieLigne::whereIn('paie_periode_id', $periodes->pluck('id')->all())
            ->with('employe:id,site_id')
            ->withSum('paiements', 'montant')
            ->get(['id', 'paie_periode_id', 'employe_id', 'brut', 'net', 'total_primes'])
            ->filter(function (PaieLigne $l) use ($agencesFigees, $periodesParId, $agenceRetenue) {
                $figees = $agencesFigees->get($periodesParId[$l->paie_periode_id]->transmission_paie_id);

                return $agenceRetenue($figees !== null ? $figees->get($l->employe_id) : $l->employe?->site_id);
            });

        $reste = fn (PaieLigne $l) => max(0.0, (float) $l->net - (float) $l->paiements_sum_montant);

        return [
            // Un mois payé en deux quinzaines n'apparaît qu'une fois (ADR 0073).
            'mois' => $periodes->map(fn (PaiePeriode $p) => self::libelleMois($p->annee, $p->mois))->unique()->values()->all(),
            'masse_salariale' => round((float) $lignes->sum(fn (PaieLigne $l) => (float) $l->brut), 2),
            'primes' => round((float) $lignes->sum(fn (PaieLigne $l) => (float) $l->total_primes), 2),
            'net' => round((float) $lignes->sum(fn (PaieLigne $l) => (float) $l->net), 2),
            'paye' => round((float) $lignes->sum(fn (PaieLigne $l) => (float) $l->paiements_sum_montant), 2),
            'reste' => round((float) $lignes->sum($reste), 2),
            'salaries' => $lignes->pluck('employe_id')->unique()->count(),
            'salaries_a_payer' => $lignes->filter(fn (PaieLigne $l) => $reste($l) > 0)->pluck('employe_id')->unique()->count(),
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function lignesTransmission(TransmissionPaie $transmission): Collection
    {
        return TransmissionPaieLigne::where('transmission_paie_id', $transmission->id)
            ->get(['employe_id', 'site_id', 'origine', 'versement', 'type_remuneration_id', 'code', 'libelle', 'montant'])
            ->map(fn (TransmissionPaieLigne $l) => [...$l->only(['employe_id', 'site_id', 'origine', 'versement', 'type_remuneration_id', 'code', 'libelle']), 'montant' => (float) $l->montant]);
    }

    /** Premier mois qui a une transmission RH ou une période de paie ; null si aucun. */
    private function premierMoisConnu(string $organizationId): ?int
    {
        $rangs = collect([
            TransmissionPaie::where('organization_id', $organizationId)->orderBy('annee')->orderBy('mois')->first(['annee', 'mois']),
            PaiePeriode::where('organization_id', $organizationId)->orderBy('annee')->orderBy('mois')->first(['annee', 'mois']),
        ])->filter()->map(fn ($p) => self::rang((int) $p->annee, (int) $p->mois));

        return $rangs->isEmpty() ? null : $rangs->min();
    }

    /** @param  Collection<int, array<string, mixed>>  $lignes */
    private static function somme(Collection $lignes): float
    {
        return round((float) $lignes->sum(fn (array $l) => (float) $l['montant']), 2);
    }

    private static function rang(int $annee, int $mois): int
    {
        return $annee * 12 + $mois - 1;
    }

    private static function libelleMois(int $annee, int $mois): string
    {
        return self::MOIS[$mois].' '.$annee;
    }
}
