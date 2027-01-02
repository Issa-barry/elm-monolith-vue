<?php

namespace App\Services;

use App\Enums\AuditEvent;
use App\Enums\EvenementComptable;
use App\Enums\StatutCommission;
use App\Enums\StatutDepense;
use App\Enums\StatutFichePaiement;
use App\Enums\StatutPeriodePaiement;
use App\Enums\StatutPieceComptable;
use App\Enums\TypePeriodePaiement;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionLogistiquePart;
use App\Models\Depense;
use App\Models\PaiementFiche;
use App\Models\PaiementFicheLigne;
use App\Models\PaiementFichePaiement;
use App\Models\PaiementPeriode;
use App\Models\PieceComptable;
use App\Models\User;
use App\Services\Comptabilite\EcritureComptableService;
use App\Services\Comptabilite\FicheComptabilisationService;
use App\Services\Stock\RetenuesSortiesStockService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Seul point de passage CALCULEE → VALIDEE d'une période de paiement (manuel ou automatique)
 * et de sa réouverture VALIDEE → CALCULEE. Le contrôleur n'a plus de logique propre : la
 * validation automatique applique ainsi exactement les mêmes contrôles et les mêmes effets
 * (activation des commissions, comptabilisation) que le bouton « Valider la période de paiement ».
 */
class PeriodeValidationService
{
    /** Types dont les commissions sont validées part par part (validated_at). */
    public const TYPES_AUTOMATIQUES = [
        TypePeriodePaiement::LIVREUR,
        TypePeriodePaiement::PROPRIETAIRE,
        TypePeriodePaiement::SITE,
        TypePeriodePaiement::CONSULTANT,
        TypePeriodePaiement::PARRAIN,
    ];

    private const EVENEMENTS_FICHE_VALIDEE = [
        EvenementComptable::FICHE_LIVREUR_VALIDEE,
        EvenementComptable::FICHE_PROPRIETAIRE_VALIDEE,
        EvenementComptable::FICHE_SITE_VALIDEE,
        EvenementComptable::FICHE_CONSULTANT_VALIDEE,
        EvenementComptable::FICHE_PARRAIN_VALIDEE,
    ];

    public function __construct(
        private readonly FicheComptabilisationService $ficheComptabilisation,
        private readonly EcritureComptableService $ecritures,
    ) {}

    /**
     * Valide la période si toutes les règles métier sont satisfaites.
     *
     * @return ?string message d'erreur métier, null si la période a été validée
     */
    public function valider(PaiementPeriode $periode, ?User $user, bool $automatique = false): ?string
    {
        if (! $periode->peutEtreValidee()) {
            return 'Seule une période calculée peut être validée.';
        }

        // Combine toujours vente + logistique (jamais un choix) : une période
        // LIVREUR/PROPRIETAIRE peut porter les deux natures de commission, et aucune des
        // deux ne doit jamais être ignorée. Sans effet sur une période SALARIE
        // (partsPourPeriode y est structurellement toujours vide, aucune fiche salarié
        // ne référence CommissionEnveloppePart).
        $n = CommissionAdjustmentService::nombrePartsNonValidees($periode);
        if ($n > 0) {
            return "{$n} commission".($n > 1 ? 's' : '').' non validée'.($n > 1 ? 's' : '').". Passez par l'écran d'ajustement avant de valider la période.";
        }

        $resumeLogistique = CommissionAdjustmentService::resumeEcartsLogistique($periode);
        $resumeVente = CommissionAdjustmentService::resumeEcarts($periode);
        $parVehicule = [...$resumeLogistique['par_vehicule'], ...$resumeVente['par_vehicule']];
        if (! empty($parVehicule)) {
            $ecart = round($resumeLogistique['ecart'] + $resumeVente['ecart'], 2);
            $abs = number_format(abs($ecart), 0, ',', ' ');
            $n = count($parVehicule);
            $sens = $ecart < 0 ? "il reste {$abs} GNF à redistribuer" : "le montant ajusté dépasse de {$abs} GNF le montant théorique";

            return "Impossible de valider : {$sens} sur {$n} véhicule(s). La somme des montants ajustés doit toujours égaler la somme des montants théoriques, véhicule par véhicule sur l'ensemble de la période. Passez par l'écran d'ajustement.";
        }

        // Tout ou rien : une période ne passe jamais « Validée » sans que ses commissions soient
        // activées. Le 17/10/2026, une requête interrompue en pleine activation avait laissé
        // PAY-202610-P1-LIV validée avec 2 258 commissions encore « À valider ».
        $validee = DB::transaction(fn () => $this->validerSousVerrou($periode, $user, $automatique));

        if (is_array($validee)) {
            return 'Impossible de valider : le(s) bon(s) de sortie '.implode(', ', $validee).' figure(nt) déjà sur une autre fiche. Recalculez la période.';
        }

        if (! $validee) {
            return 'Seule une période calculée peut être validée.';
        }

        // Comptabilité générale : engagement de la dette envers chaque bénéficiaire,
        // en aval — ne doit jamais faire échouer la validation métier (mode shadow,
        // cf. règle #26 de la spec). Une pièce déjà comptabilisée (idempotence) ou un
        // mapping non configuré ne bloque pas la validation de la période.
        foreach ($periode->fiches as $fiche) {
            try {
                $this->ficheComptabilisation->comptabiliserFicheValidee($fiche);
            } catch (\Throwable $e) {
                Log::error('Comptabilisation fiche validée échouée', [
                    'fiche_id' => $fiche->id,
                    'periode_id' => $periode->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return null;
    }

    /**
     * Passage à « Validée », sous verrou, dans la transaction de valider().
     *
     * @return bool|list<string> faux si la période n'est plus calculée ; numéros des bons de sortie
     *                           déjà portés par une autre fiche
     */
    private function validerSousVerrou(PaiementPeriode $periode, ?User $user, bool $automatique): bool|array
    {
        // Verrou + relecture : deux validations simultanées (clic et validation automatique,
        // ou deux onglets) ne valident et n'auditent la période qu'une seule fois.
        $etatActuel = PaiementPeriode::whereKey($periode->id)->lockForUpdate()->first(['id', 'statut'])?->statut;
        if ($etatActuel !== StatutPeriodePaiement::CALCULEE) {
            return false;
        }

        // Un bon de sortie n'est retenu que sur une seule fiche (ADR 0079, STK-062), relu sous verrou.
        $enDouble = app(RetenuesSortiesStockService::class)->enDoublePourPeriode($periode);
        if ($enDouble !== []) {
            return $enDouble;
        }

        $periode->update([
            'statut' => StatutPeriodePaiement::VALIDEE->value,
            'validated_by' => $user?->id,
            'validated_at' => now(),
        ]);

        $this->reporterNetsNegatifs($periode);

        // Seul moment où les commissions encore CREEE de cette période deviennent
        // payables — cf. CommissionAdjustmentService::activerCommissionsCreees().
        $nbCommissionsActivees = CommissionAdjustmentService::activerCommissionsCreees($periode)
            + CommissionAdjustmentService::activerCommissionsLogistiqueCreees($periode);

        app(AuditLogService::class)->record($periode, AuditEvent::VALIDATED, $user, null, null, [
            'module' => 'periodes_paiement',
            'site_id' => $periode->site_id,
            'automatique' => $automatique,
            'description' => $automatique
                ? "Période {$periode->reference} validée automatiquement : toutes ses commissions sont validées ({$nbCommissionsActivees} commission(s) activée(s))"
                : "Période {$periode->reference} validée ({$nbCommissionsActivees} commission(s) de vente activée(s))",
        ]);

        return true;
    }

    /**
     * Net négatif (ADR 0079, STK-066, P-NEG validé le 18/12/2026) : une fiche dont les déductions
     * dépassent les gains ne doit rien, et l'excédent est reporté sur la prochaine fiche du
     * bénéficiaire (ligne « Report de déduction »), comme pour une fiche complémentaire (ADR 0010).
     * Posé à la validation de la période et non au calcul : tant que la période est ouverte, la
     * fiche reste recalculable (une dépense annulée en sort). Une fiche déjà figée (paiement reçu
     * ou report déjà posé) n'est pas touchée. La paie des salariés suit son propre circuit.
     */
    private function reporterNetsNegatifs(PaiementPeriode $periode): void
    {
        if (! in_array($periode->type, self::TYPES_AUTOMATIQUES, true)) {
            return;
        }

        $periode->fiches()->get()
            ->reject(fn (PaiementFiche $fiche) => $fiche->estFigee())
            ->each(function (PaiementFiche $fiche) {
                $excedent = round((float) $fiche->total_deductions - (float) $fiche->montant_brut, 2);
                if ($excedent > 0.009) {
                    $fiche->update(['report_a_deduire' => $excedent, 'statut' => StatutFichePaiement::PAYE->value]);
                }
            });
    }

    /**
     * Validation automatique dès que toutes les commissions de la période sont validées
     * (même contrôles que valider()). Ignorée pour une période sans aucune commission : ne
     * jamais valider « par défaut » une période qui ne porte que des dépenses. Attribuée à
     * l'utilisateur courant s'il a le droit de valider la période, sinon au système.
     */
    public function validerSiComplete(PaiementPeriode $periode): bool
    {
        $courant = auth()->user();
        $user = $courant instanceof User && $courant->can('gererValidation', $periode) ? $courant : null;

        if (! in_array($periode->type, self::TYPES_AUTOMATIQUES, true) || ! $periode->isCalculee()) {
            return false;
        }

        if (! CommissionAdjustmentService::periodeADesCommissions($periode)) {
            return false;
        }

        return $this->valider($periode, $user, automatique: true) === null;
    }

    /**
     * Réouverture automatique d'une période validée dont les fiches ne reflètent plus les
     * commissions : une commission datée dans ses bornes n'est sur aucune fiche (arrivée après
     * la validation), ou une fiche non figée porte une commission annulée/supprimée depuis
     * (retour de livraison, annulation de commande).
     * Possible même si la période a déjà reçu des paiements (ADR 0010, point 4) : le recalcul
     * ne touche jamais une fiche figée, et une commission arrivée ensuite va sur une fiche
     * complémentaire. Une ligne annulée sur une fiche figée ne justifie donc pas de réouverture,
     * puisque le recalcul ne pourrait pas la retirer.
     * Le recalcul se fait dans la même transaction que la réouverture : seules les fiches dont le
     * contenu change ont leur pièce contrepassée (sinon la revalidation engagerait la dette une
     * seconde fois) ; une fiche inchangée garde sa pièce (incident du 12/11/2026). La période est
     * ensuite revalidée automatiquement si toutes ses commissions sont validées.
     */
    public function rouvrirSiDesynchronisee(PaiementPeriode $periode, bool $strict = false): bool
    {
        if (! $periode->isValidee() || ! in_array($periode->type, self::TYPES_AUTOMATIQUES, true)) {
            return false;
        }

        $horsFiches = app(PeriodeCalculatorService::class)->commissionsHorsFiches($periode);
        $depensesHorsFiches = app(PeriodeCalculatorService::class)->depensesHorsFiches($periode);
        $obsoletes = $this->lignesObsoletes($periode);
        if ($horsFiches['nombre'] === 0 && $depensesHorsFiches === 0 && $obsoletes === 0) {
            return false;
        }

        $motif = match (true) {
            $horsFiches['nombre'] > 0 => "{$horsFiches['nombre']} commission(s) arrivée(s) après la validation",
            $depensesHorsFiches > 0 => "{$depensesHorsFiches} dépense(s) validée(s) après la validation",
            default => "{$obsoletes} commission(s) ou dépense(s) annulée(s) après la validation (retour, annulation de commande, dépense dévalidée)",
        };

        try {
            DB::transaction(function () use ($periode, $motif) {
                $periode->update([
                    'statut' => StatutPeriodePaiement::CALCULEE->value,
                    'validated_by' => null,
                    'validated_at' => null,
                    // Force le recalcul (needsRecalcul) pour intégrer les nouvelles commissions.
                    'calcul_hash' => null,
                ]);

                app(AuditLogService::class)->record($periode, AuditEvent::STATUS_CHANGED, null, null, null, [
                    'module' => 'periodes_paiement',
                    'site_id' => $periode->site_id,
                    'statut_avant' => StatutPeriodePaiement::VALIDEE->value,
                    'statut_apres' => StatutPeriodePaiement::CALCULEE->value,
                    'description' => "Période {$periode->reference} rouverte automatiquement : {$motif}",
                ]);

                app(PeriodeCalculatorService::class)->recalculerFiches($periode, "Réouverture de la période {$periode->reference}");
            });
        } catch (\Throwable $e) {
            // Une contrepassation impossible laisse la période validée (et la commission
            // signalée) plutôt que de risquer une dette comptabilisée deux fois.
            $periode->refresh();
            Log::error('Réouverture automatique de période échouée', [
                'periode_id' => $periode->id,
                'error' => $e->getMessage(),
            ]);

            // Mode strict (PARRAIN-023, recalcul rétroactif) : l'appelant a déjà remplacé des
            // commissions dans la même transaction — l'échec doit tout annuler, jamais laisser
            // une fiche validée sur des montants périmés.
            if ($strict) {
                throw $e;
            }

            return false;
        }

        $this->validerSiComplete($periode->refresh());

        return true;
    }

    /**
     * La période validée ne reflète-t-elle plus ses commissions (commission hors fiche, ou fiche
     * non figée portant une commission annulée/supprimée) ?
     */
    public function estDesynchronisee(PaiementPeriode $periode): bool
    {
        if (! $periode->isValidee()) {
            return false;
        }

        return app(PeriodeCalculatorService::class)->commissionsHorsFiches($periode)['nombre'] > 0
            || app(PeriodeCalculatorService::class)->depensesHorsFiches($periode) > 0
            || $this->lignesObsoletes($periode) > 0;
    }

    /**
     * Lignes de fiche non figée dont la source a été annulée ou supprimée depuis le calcul
     * (retour de livraison, annulation de commande, dépense dévalidée ou supprimée) : la fiche
     * porterait un montant périmé.
     */
    private function lignesObsoletes(PaiementPeriode $periode): int
    {
        $ficheIds = $periode->fiches()->get()
            ->reject(fn (PaiementFiche $f) => $f->estFigee())
            ->pluck('id');

        $lignes = PaiementFicheLigne::whereIn('fiche_id', $ficheIds)
            ->whereIn('source_type', [CommissionEnveloppePart::class, CommissionLogistiquePart::class, Depense::class])
            ->get(['source_type', 'source_id']);

        $obsoletes = 0;
        foreach ($lignes->groupBy('source_type') as $type => $groupe) {
            $actives = $type::whereIn('id', $groupe->pluck('source_id'))
                ->when(
                    $type === Depense::class,
                    fn ($q) => $q->where('statut', StatutDepense::VALIDE->value),
                    fn ($q) => $q->where('statut', '!=', StatutCommission::ANNULEE->value),
                )
                ->pluck('id')
                ->flip();
            $obsoletes += $groupe->reject(fn (PaiementFicheLigne $l) => $actives->has($l->source_id))->count();
        }

        return $obsoletes;
    }

    public function aDesPaiements(PaiementPeriode $periode): bool
    {
        return (float) $periode->fiches()->sum('montant_paye') > 0.009
            || PaiementFichePaiement::whereIn('fiche_id', $periode->fiches()->select('id'))->exists();
    }

    /**
     * Contrepasse les pièces « fiche validée » encore actives des fiches que le recalcul remplace
     * (PeriodeCalculatorService::recalculerFiches) : la dette d'une fiche supprimée ne doit jamais
     * rester engagée, ni l'être deux fois après la revalidation.
     *
     * @param  Collection<int, string>  $ficheIds
     */
    public function contrepasserPiecesFiches(PaiementPeriode $periode, Collection $ficheIds, string $motif): void
    {
        $pieces = PieceComptable::query()
            ->where('organization_id', $periode->organization_id)
            ->where('source_type', (new PaiementFiche)->getMorphClass())
            ->whereIn('source_id', $ficheIds)
            ->whereIn('type_evenement', array_map(fn (EvenementComptable $e) => $e->value, self::EVENEMENTS_FICHE_VALIDEE))
            ->where('statut', StatutPieceComptable::VALIDEE->value)
            ->whereNotExists(fn ($q) => $q->from('compta_pieces as extournes')
                ->whereColumn('extournes.piece_origine_id', 'compta_pieces.id'))
            ->get();

        foreach ($pieces as $piece) {
            $this->ecritures->contrepasser($piece, $motif);
        }
    }
}
