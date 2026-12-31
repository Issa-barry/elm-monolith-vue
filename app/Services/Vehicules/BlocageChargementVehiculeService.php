<?php

namespace App\Services\Vehicules;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Contrôle unique du véhicule avant tout nouveau chargement (ADR 0081 R12 / ECLOG-014, ADR 0082
 * RETREC-016 et 017) : transfert, vente, précommande, passage en livraison, vente au comptoir,
 * démarrage d'un chargement. Deux causes, chacune avec ses propres règles :
 *  - un surplus de réception non régularisé (BlocageSurplusVehiculeService) ;
 *  - un retour de livraison déclaré mais pas encore réceptionné à l'agence
 *    (BlocageRetourVehiculeService).
 *
 * Le véhicule reste visible et sélectionnable, comme pour les factures impayées ; le serveur refuse
 * et nomme toutes les causes. Aucun indicateur n'est stocké : le véhicule est libre dès que la
 * dernière cause est levée. L'encaissement, la facturation, les commissions et un chargement déjà
 * commencé ne sont pas concernés.
 */
final class BlocageChargementVehiculeService
{
    private const PREFIXE = 'Chargement impossible : ';

    /**
     * Refuse le chargement si le véhicule est bloqué. Sans véhicule : aucun contrôle.
     *
     * @param  string  $champ  clé de l'erreur attendue par l'écran appelant
     *
     * @throws ValidationException
     */
    public static function exigerChargeable(string $orgId, ?string $vehiculeId, string $champ = 'vehicule_id'): void
    {
        $message = $vehiculeId ? self::message($orgId, $vehiculeId) : null;

        if ($message !== null) {
            throw ValidationException::withMessages([$champ => $message]);
        }
    }

    /** Raison du blocage, ou null si le véhicule peut charger. */
    public static function message(string $orgId, string $vehiculeId): ?string
    {
        return self::messagesParVehicule($orgId, [$vehiculeId])->get($vehiculeId);
    }

    /**
     * Raison du blocage par véhicule bloqué : les listes de choix l'affichent dès la sélection.
     *
     * @param  ?iterable<string>  $vehiculeIds  null : tous ceux de l'organisation
     * @return Collection<string, string>
     */
    public static function messagesParVehicule(string $orgId, ?iterable $vehiculeIds = null): Collection
    {
        $ids = $vehiculeIds === null ? null : collect($vehiculeIds)->values();

        $sources = [
            BlocageSurplusVehiculeService::messagesParVehicule($orgId, $ids),
            BlocageRetourVehiculeService::messagesParVehicule($orgId, $ids),
        ];

        return collect($sources)
            ->flatMap(fn (Collection $messages) => $messages->keys())
            ->unique()
            ->mapWithKeys(fn (string $vehiculeId) => [
                $vehiculeId => self::assembler(collect($sources)->map(fn (Collection $m) => $m->get($vehiculeId))->filter()->values()),
            ])
            ->toBase();
    }

    /**
     * Une phrase par cause ; à partir de la deuxième, « De plus, … » au lieu de répéter
     * « Chargement impossible : ».
     *
     * @param  Collection<int, string>  $messages
     */
    private static function assembler(Collection $messages): string
    {
        return $messages
            ->map(fn (string $message, int $i) => $i === 0 || ! str_starts_with($message, self::PREFIXE)
                ? $message
                : 'De plus, '.substr($message, strlen(self::PREFIXE)))
            ->join(' ');
    }
}
