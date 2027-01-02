<?php

namespace App\Services\Logistique;

use App\Models\CommissionEnveloppe;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\CommissionTriggerService;
use App\Services\TransfertActiviteService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accord d'une réception, commun au web et à l'API (ADR 0084, TRL-024 à TRL-029) : accord, commission,
 * trace, traitement des surplus et clôture éventuelle dans une seule transaction, sous le verrou du
 * transfert. Un accord n'est jamais enregistré sans que sa génération ait laissé une trace
 * (incident TRF-271026-016).
 */
final class ApprobationReceptionService
{
    public const MESSAGE_PAS_EN_RECEPTION = 'Seule une réception enregistrée, dont le transfert n\'est pas clôturé, peut être approuvée ou refusée. Actualisez la page.';

    /**
     * @param  array<string, array{traitement?: ?string, commentaire?: ?string}>  $traitements  traitement des surplus retenu, par part
     * @param  string  $action  action inscrite à l'historique (web et API ont la leur)
     * @return list<string> surplus laissés en attente, avec leur raison
     *
     * @throws ValidationException si le transfert n'est plus en réception
     */
    public static function approuver(TransfertLogistique $transfert, User $approbateur, array $traitements, string $action): array
    {
        $restes = DB::transaction(function () use ($transfert, $approbateur, $traitements, $action) {
            $verrouille = TransfertLogistique::whereKey($transfert->getKey())->lockForUpdate()->firstOrFail();

            if (! $verrouille->isReception()) {
                throw ValidationException::withMessages(['decision' => self::MESSAGE_PAS_EN_RECEPTION]);
            }

            $verrouille->update([
                // TRL-029 : une réception déjà approuvée avant la mise en service le reste.
                'cloture_automatique' => $verrouille->cloture_automatique || ! $verrouille->isValideeAdmin(),
                'validation_reception' => 'accord',
                'validated_by' => $approbateur->id,
                'validated_at' => now(),
                'validation_motif' => null,
            ]);

            // Déclencheur configurable (cf. CommissionTriggerService) : ne génère que sous
            // RECEPTION_EFFECTUEE ; sous CHARGEMENT_VALIDE, la commission existe depuis le départ.
            CommissionTriggerService::onTransfertReceptionEffectuee($verrouille);

            $enveloppe = CommissionEnveloppe::where('source_type', TransfertLogistique::class)
                ->where('source_id', $verrouille->id)
                ->first();

            TransfertActiviteService::log($verrouille, $action, $enveloppe ? [
                'commission_enveloppe_id' => $enveloppe->id,
                'montant_total' => $enveloppe->montant_total,
            ] : [], $approbateur->id);

            // Même action : les traitements de surplus sont exécutés après l'accord (REGUL-002).
            $restes = SurplusReceptionService::executerApresAccord($verrouille, $approbateur, $traitements);

            ClotureTransfertService::cloturerSiPossible($verrouille);

            return $restes;
        });

        $transfert->refresh();

        return $restes;
    }
}
