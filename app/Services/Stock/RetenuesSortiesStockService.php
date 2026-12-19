<?php

namespace App\Services\Stock;

use App\Enums\DestinationSortie;
use App\Enums\StatutPeriodePaiement;
use App\Enums\StatutSortieStock;
use App\Enums\TypePeriodePaiement;
use App\Models\PaiementFiche;
use App\Models\PaiementFicheLigne;
use App\Models\PaiementPeriode;
use App\Models\SortieStock;
use App\Models\SortieStockRetour;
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
 * - Un retour enregistré avant la validation de la fiche réduit la retenue (STK-065).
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

        $periodesAnterieuresOuvertes = PaiementPeriode::where('organization_id', $periode->organization_id)
            ->where('type', TypePeriodePaiement::PROPRIETAIRE->value)
            ->whereNotIn('statut', [StatutPeriodePaiement::VALIDEE->value, StatutPeriodePaiement::CLOTUREE->value])
            ->where('id', '!=', $periode->id)
            ->whereDate('date_fin', '<', $periode->date_fin->toDateString())
            ->get(['id', 'date_fin']);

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
            ->reject(fn (SortieStock $s) => $periodesAnterieuresOuvertes->contains(
                fn (PaiementPeriode $p) => $p->date_fin->toDateString() >= $s->date_intervention->toDateString(),
            ))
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
        if (! $sortie->estRemise() || $sortie->imputation !== SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE) {
            return ['statut' => self::STATUT_SANS_RETENUE, 'fiche_reference' => null];
        }
        if ($sortie->comptabilisee_at === null) {
            return ['statut' => self::STATUT_NON_COMPTABILISEE, 'fiche_reference' => null];
        }

        $fiche = PaiementFiche::whereIn('id', PaiementFicheLigne::where('source_type', SortieStock::class)
            ->where('source_id', $sortie->id)
            ->select('fiche_id'))
            ->first(['reference']);

        return $fiche
            ? ['statut' => self::STATUT_RETENUE, 'fiche_reference' => $fiche->reference]
            : ['statut' => self::STATUT_EN_ATTENTE, 'fiche_reference' => null];
    }

    /** Libellé du statut de retenue (null quand la sortie n'est pas retenue sur une fiche). */
    public function libelle(SortieStock $sortie): ?string
    {
        $statut = $this->statut($sortie);

        return match ($statut['statut']) {
            self::STATUT_NON_COMPTABILISEE => 'Non comptabilisée : retenue en attente du paramétrage comptable',
            self::STATUT_EN_ATTENTE => 'En attente de retenue',
            self::STATUT_RETENUE => 'Retenue sur la fiche '.$statut['fiche_reference'],
            default => null,
        };
    }

    /**
     * Sorties de la période portées aussi par une fiche d'une autre période : la validation est
     * refusée plutôt que de retenir deux fois (contrôle sous verrou, STK-062).
     *
     * @return list<string> numéros des bons concernés
     */
    public function enDoublePourPeriode(PaiementPeriode $periode): array
    {
        $ficheIds = $periode->fiches()->pluck('id');
        $ids = PaiementFicheLigne::whereIn('fiche_id', $ficheIds)
            ->where('source_type', SortieStock::class)
            ->pluck('source_id');
        if ($ids->isEmpty()) {
            return [];
        }

        $enDouble = PaiementFicheLigne::where('source_type', SortieStock::class)
            ->whereIn('source_id', $ids)
            ->whereNotIn('fiche_id', $ficheIds)
            ->whereHas('fiche')
            ->pluck('source_id')
            ->unique();

        return SortieStock::whereIn('id', $enDouble)->orderBy('numero')->pluck('numero')->all();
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
