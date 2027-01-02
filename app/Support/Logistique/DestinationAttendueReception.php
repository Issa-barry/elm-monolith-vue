<?php

namespace App\Support\Logistique;

use App\Models\TransfertLogistique;
use App\Services\TransfertLogistiqueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Destination affichée à l'ouverture d'une réception par l'API (ADR 0077, lot 3) : PUT …/reception
 * et POST …/valider-reception partagent cette règle. Obligatoire dès que le réglage
 * `logistique.reception_api_destination_obligatoire` est actif (transition des applications
 * mobiles déjà installées) ; la cohérence avec la destination en cours est contrôlée sous verrou
 * par TransfertLogistiqueService::verifierReceptionnaire().
 */
final class DestinationAttendueReception
{
    public const CHAMP = 'destination_attendue_id';

    /** Code stable de la réponse 422 : l'application relit le transfert avant de réessayer. */
    public const CODE_DESTINATION_CHANGEE = 'transfert_destination_changee';

    /** Trace d'une réception API sans le champ : contrôle avant d'activer le réglage. */
    public const TRACE_ABSENCE = 'Réception API sans destination attendue (application pro non mise à jour)';

    public const MESSAGE_MANQUANTE = 'La destination du transfert n\'a pas été transmise : mettez à jour l\'application, puis rouvrez le transfert avant de réceptionner.';

    public static function obligatoire(): bool
    {
        return (bool) config('logistique.reception_api_destination_obligatoire', false);
    }

    /** @return array<string, list<mixed>> */
    public static function regles(): array
    {
        return [self::CHAMP => [Rule::requiredIf(self::obligatoire()), 'nullable', 'string']];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [self::CHAMP.'.required' => self::MESSAGE_MANQUANTE];
    }

    /**
     * Valide le champ et renvoie la destination attendue. Son absence (réglage inactif) est tracée :
     * avant d'activer le réglage, aucune trace récente ne doit subsister (cf.
     * docs/changement-destination-transfert.md, « Activer le réglage »).
     */
    public static function lire(Request $request, TransfertLogistique $transfert): ?string
    {
        $destinationAttendueId = $request->validate(self::regles(), self::messages())[self::CHAMP] ?? null;

        if ($destinationAttendueId === null) {
            Log::warning(self::TRACE_ABSENCE, [
                'transfert_id' => $transfert->id,
                'user_id' => $request->user()?->id,
                'route' => $request->route()?->getName(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return $destinationAttendueId;
    }

    /** Refus sous verrou (statut, destination, droits) en réponse 422, avec son code s'il y en a un. */
    public static function refus(ValidationException $e): JsonResponse
    {
        $message = implode(' ', $e->errors()['statut'] ?? []);

        $reponse = ['message' => $message];
        if ($message === TransfertLogistiqueService::MESSAGE_DESTINATION_CHANGEE) {
            $reponse['code'] = self::CODE_DESTINATION_CHANGEE;
        } elseif (SaisieEcartsApi::concerne($e)) {
            $reponse['code'] = SaisieEcartsApi::CODE_APPLICATION_A_METTRE_A_JOUR;
        }

        return response()->json($reponse, 422);
    }
}
