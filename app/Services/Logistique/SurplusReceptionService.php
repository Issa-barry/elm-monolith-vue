<?php

namespace App\Services\Logistique;

use App\Enums\StatutTransfert;
use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\Stock\RegularisationEcartsService;
use App\Services\TransfertActiviteService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Surplus de la réception d'un transfert traité dès la réception (ADR 0081, révision du 20/12/2026).
 *
 *  - Le réceptionnaire propose un traitement (TraitementSurplus) : ce n'est qu'une proposition,
 *    aucun mouvement avant l'accord de la réception (REGUL-002).
 *  - À l'accord, manuel ou automatique, la proposition (ou le choix du responsable qui la remplace)
 *    est exécutée par RegularisationEcartsService::decider(), avec les permissions et les sites de
 *    celui qui donne l'accord (REGUL-008). Sans permission, la part reste en attente dans « Écarts à
 *    régulariser » ; un refus (stock du site source insuffisant, REGUL-004) laisse la part en attente
 *    sans empêcher l'accord.
 *  - Un surplus renvoyé au site source reste « Retour en cours » jusqu'à la confirmation de son
 *    arrivée, sans mouvement : le système ne l'avait jamais sorti du site source.
 *  - Tant qu'un surplus n'est pas traité, le transfert n'est pas clôturé (REGUL-007 révisée).
 */
final class SurplusReceptionService
{
    /**
     * Exécute les traitements des surplus en attente après l'accord de la réception.
     *
     * @param  array<string, array{traitement?: ?string, commentaire?: ?string}>  $choix  traitement retenu par le responsable, par part ; à défaut, celui proposé à la réception
     * @return list<string> surplus laissés en attente, avec leur raison
     */
    public static function executerApresAccord(TransfertLogistique $transfert, ?User $executant, array $choix = []): array
    {
        if ($executant === null) {
            return [];
        }

        $restes = [];

        foreach (self::surplusEnAttente($transfert)->get() as $part) {
            $retenu = $choix[$part->id] ?? [];
            $traitement = TraitementSurplus::tryFrom((string) ($retenu['traitement'] ?? '')) ?? $part->traitement_propose;
            if ($traitement === null) {
                continue;
            }

            $decision = $traitement->decision();
            if (! $executant->can('deciderRegularisation', [$transfert, $decision])) {
                $restes[] = "Surplus de {$part->quantite} : « {$traitement->label()} » reste à décider par un utilisateur habilité.";

                continue;
            }

            $commentaire = array_key_exists('commentaire', $retenu)
                ? $retenu['commentaire']
                : $part->traitement_propose_commentaire;

            try {
                RegularisationEcartsService::decider(
                    $transfert,
                    $part->id,
                    $decision,
                    $part->quantiteEnAttente(),
                    $commentaire,
                    null,
                    $executant->id,
                );
            } catch (ValidationException $e) {
                $restes[] = "Surplus de {$part->quantite} laissé en attente : ".collect($e->errors())->flatten()->first();
            }
        }

        return $restes;
    }

    /**
     * Confirme l'arrivée au site source d'un surplus renvoyé : trace seulement, aucun mouvement. La
     * part est alors traitée ; le transfert est clôturé si plus rien ne s'y oppose.
     *
     * @throws ValidationException
     */
    public static function confirmerArrivee(TransfertLogistique $transfert, string $regularisationId, ?string $auteurId): EcartRegularisation
    {
        return DB::transaction(function () use ($transfert, $regularisationId, $auteurId) {
            $transfert = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();

            $decision = EcartRegularisation::whereKey($regularisationId)
                ->where('organization_id', $transfert->organization_id)
                ->where('decision', DecisionRegularisation::RETOUR_SURPLUS->value)
                ->lockForUpdate()
                ->first();

            if ($decision === null || ! RegularisationEcartsService::partsDuTransfert($transfert)->whereKey($decision->ecart_repartition_id)->exists()) {
                throw ValidationException::withMessages(['regularisation' => 'Ce retour de surplus n\'appartient pas à une réception active de ce transfert.']);
            }
            if ($decision->estCompensee()) {
                throw ValidationException::withMessages(['regularisation' => 'Ce retour a été annulé par une compensation.']);
            }
            if ($decision->arrivee_confirmee_at !== null) {
                throw ValidationException::withMessages(['regularisation' => 'L\'arrivée de ce surplus au site source est déjà confirmée.']);
            }

            $decision->update(['arrivee_confirmee_at' => now(), 'arrivee_confirmee_par_id' => $auteurId]);
            $decision->repartition->actualiserStatutRegularisation();

            TransfertActiviteService::log($transfert, 'surplus_arrivee_confirmee', [
                'quantite' => $decision->quantite,
                'produit_variante_id' => $decision->repartition->saisie->produit_variante_id,
            ], $auteurId);

            self::cloturerSiPossible($transfert);

            return $decision->fresh();
        });
    }

    /** Surplus d'une réception active pas encore traités : en attente ou retour en cours. */
    public static function nombreNonTraites(TransfertLogistique $transfert): int
    {
        return RegularisationEcartsService::partsDuTransfert($transfert)
            ->where('est_excedent', true)
            ->whereIn('regularisation_statut', EcartRepartition::STATUTS_NON_TRAITES)
            ->count();
    }

    /**
     * Clôture automatique d'un transfert réceptionné dont les commissions sont entièrement versées
     * et dont aucun surplus n'attend de traitement (REGUL-007 révisée le 20/12/2026).
     */
    public static function cloturerSiPossible(TransfertLogistique $transfert): bool
    {
        $transfert->refresh()->load('commission');

        if ($transfert->statut !== StatutTransfert::RECEPTION
            || $transfert->commission === null
            || ! $transfert->commission->isVersee()
            || self::nombreNonTraites($transfert) > 0) {
            return false;
        }

        $transfert->update(['statut' => StatutTransfert::CLOTURE->value]);
        TransfertActiviteService::log($transfert, 'cloture');

        return true;
    }

    /** @return Builder<EcartRepartition> */
    private static function surplusEnAttente(TransfertLogistique $transfert): Builder
    {
        return RegularisationEcartsService::partsDuTransfert($transfert)
            ->with('saisie')
            ->where('est_excedent', true)
            ->where('regularisation_statut', EcartRepartition::REGULARISATION_EN_ATTENTE);
    }
}
