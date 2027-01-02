<?php

namespace App\Services\Logistique;

use App\Enums\CommissionGenerationStatut;
use App\Enums\StatutCommission;
use App\Enums\StatutTransfert;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionGenerationAttempt;
use App\Models\EcartRepartition;
use App\Models\TransfertLogistique;
use App\Services\Stock\RegularisationEcartsService;
use App\Services\TransfertActiviteService;
use App\Support\Commission\EligibiliteCommissionTransfert;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Clôture automatique d'un transfert (ADR 0084, TRL-026 à TRL-029) : réception approuvée, aucun écart
 * en attente de traitement et commissions dues entièrement versées. Seul chemin vers « Clôturé » : il
 * n'existe aucune clôture manuelle.
 *
 * Conditions vérifiées à l'approbation, au traitement d'un écart (décision, arrivée d'un surplus,
 * retour) et au paiement d'une commission. `cloture_automatique` réserve la règle aux réceptions
 * approuvées après sa mise en service et aux transferts rouverts par l'annulation d'une
 * régularisation : les anciens transferts ne se clôturent jamais par effet indirect.
 */
final class ClotureTransfertService
{
    /** Clôture le transfert si toutes les conditions sont réunies, relues sous son verrou. */
    public static function cloturerSiPossible(TransfertLogistique $transfert): bool
    {
        $cloture = DB::transaction(function () use ($transfert) {
            $verrouille = TransfertLogistique::whereKey($transfert->getKey())->lockForUpdate()->first();

            if ($verrouille === null || ! self::conditionsReunies($verrouille)) {
                return false;
            }

            $verrouille->update(['statut' => StatutTransfert::CLOTURE->value]);
            TransfertActiviteService::log($verrouille, 'cloture');

            return true;
        });

        if ($cloture) {
            $transfert->refresh();
        }

        return $cloture;
    }

    /**
     * Paiement d'une commission d'un transfert : clôture après la validation du paiement, jamais
     * pendant ses verrous. Un incident de clôture n'annule pas un paiement enregistré.
     */
    public static function apresPaiementCommission(string $transfertId): void
    {
        DB::afterCommit(function () use ($transfertId) {
            try {
                $transfert = TransfertLogistique::whereKey($transfertId)
                    ->where('cloture_automatique', true)
                    ->where('statut', StatutTransfert::RECEPTION->value)
                    ->first();

                if ($transfert !== null) {
                    self::cloturerSiPossible($transfert);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private static function conditionsReunies(TransfertLogistique $transfert): bool
    {
        return $transfert->isReception()
            && $transfert->isValideeAdmin()
            && $transfert->cloture_automatique
            && ! self::aDesEcartsNonTraites($transfert)
            && self::commissionsSoldees($transfert);
    }

    /** TRL-027 : toute part « À régulariser » en attente ou en retour, surplus ou non. */
    private static function aDesEcartsNonTraites(TransfertLogistique $transfert): bool
    {
        return RegularisationEcartsService::partsDuTransfert($transfert)
            ->whereIn('regularisation_statut', EcartRepartition::STATUTS_NON_TRAITES)
            ->exists();
    }

    /**
     * Rien ne reste dû à aucun bénéficiaire. Une commission dont la dernière génération a échoué, même
     * en partie, est encore due : elle bloque la clôture jusqu'à sa régularisation.
     */
    private static function commissionsSoldees(TransfertLogistique $transfert): bool
    {
        if ($transfert->commission !== null && ! $transfert->commission->isVersee()) {
            return false;
        }

        $enveloppes = CommissionEnveloppe::query()
            ->where('source_type', TransfertLogistique::class)
            ->where('source_id', $transfert->id)
            ->with('parts')
            ->get();

        $reste = $enveloppes
            ->reject(fn (CommissionEnveloppe $e) => $e->statut === StatutCommission::ANNULEE)
            ->flatMap(fn (CommissionEnveloppe $e) => $e->parts)
            ->contains(fn ($part) => $part->statut !== StatutCommission::ANNULEE && $part->montant_restant > 0);

        if ($reste) {
            return false;
        }

        $derniere = CommissionGenerationAttempt::query()
            ->where('source_type', TransfertLogistique::class)
            ->where('source_id', $transfert->id)
            ->latest('created_at')
            ->latest('id')
            ->first();

        if ($derniere !== null) {
            return $derniere->statut === CommissionGenerationStatut::SUCCES;
        }

        // Aucune tentative alors que des produits ouvrent droit à commission (déclencheur changé
        // entre le départ et l'approbation) : la commission manque, le transfert reste ouvert.
        return $enveloppes->isNotEmpty() || $transfert->commission !== null || ! self::aDesLignesEligibles($transfert);
    }

    private static function aDesLignesEligibles(TransfertLogistique $transfert): bool
    {
        $transfert->loadMissing('lignes.variante.produit.produitType');

        return EligibiliteCommissionTransfert::repartir($transfert->lignes)['eligibles']->isNotEmpty();
    }
}
