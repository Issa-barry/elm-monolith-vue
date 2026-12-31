<?php

namespace App\Services\Vehicules;

use App\Models\CommandeVente;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\TransfertLogistique;
use App\Support\Stock\Ecarts\EtapeEcart;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Source de blocage d'un véhicule : un surplus de réception non régularisé (ADR 0081, révision du
 * 21/12/2026). Le contrôle avant chargement passe par BlocageChargementVehiculeService, qui assemble
 * cette cause et celle des retours non réceptionnés (ADR 0082) ; ne pas l'appeler seule pour
 * autoriser un chargement. Le blocage suit le surplus : aucun indicateur n'est stocké, le véhicule
 * est libre dès que le dernier est traité.
 *
 * Il ne dépend ni du client, ni du paramètre de contrôle des impayés, ni d'une dérogation, et ne
 * concerne que ce véhicule. Il ne touche ni l'encaissement, ni la facturation, ni les commissions,
 * ni une livraison déjà partie.
 */
final class BlocageSurplusVehiculeService
{
    /** Raison du blocage par surplus, ou null si le véhicule n'en porte aucun. */
    public static function message(string $orgId, string $vehiculeId): ?string
    {
        return self::messagesParVehicule($orgId, [$vehiculeId])->get($vehiculeId);
    }

    /**
     * Raison du blocage par véhicule bloqué, en une seule lecture : les listes de choix l'affichent
     * dès la sélection du véhicule.
     *
     * @param  ?iterable<string>  $vehiculeIds  null : tous ceux de l'organisation
     * @return Collection<string, string>
     */
    public static function messagesParVehicule(string $orgId, ?iterable $vehiculeIds = null): Collection
    {
        return EcartSaisie::query()
            ->where('organization_id', $orgId)
            ->when(
                $vehiculeIds !== null,
                fn (Builder $q) => $q->whereIn('vehicule_id', collect($vehiculeIds)),
                fn (Builder $q) => $q->whereNotNull('vehicule_id'),
            )
            ->whereIn('etape', [EtapeEcart::RECEPTION_TRANSFERT->value, EtapeEcart::RECEPTION_VENTE->value])
            ->where('statut', EcartSaisie::STATUT_ACTIF)
            ->whereHas('repartitions', fn (Builder $q) => $q
                ->where('est_excedent', true)
                ->whereIn('regularisation_statut', EcartRepartition::STATUTS_NON_TRAITES))
            ->with('operation')
            ->orderBy('constate_at')
            ->get()
            ->groupBy('vehicule_id')
            ->map(fn (Collection $saisies) => self::formuler(
                $saisies->pluck('operation')->filter()->unique('id')->values()->toBase(),
            ))
            ->toBase();
    }

    /** @param  Collection<int, TransfertLogistique|CommandeVente>  $operations */
    private static function formuler(Collection $operations): string
    {
        if ($operations->count() === 1) {
            return 'Chargement impossible : ce véhicule possède un surplus provenant '.self::nommer($operations->first())
                .' qui n\'a pas encore été régularisé. Veuillez régulariser cet écart avant de procéder à un nouveau chargement.';
        }

        return 'Chargement impossible : ce véhicule possède des surplus qui n\'ont pas encore été régularisés, provenant '
            .$operations->map(fn (TransfertLogistique|CommandeVente $o) => self::nommer($o))->join(', ', ' et ')
            .'. Veuillez régulariser ces écarts avant de procéder à un nouveau chargement.';
    }

    private static function nommer(TransfertLogistique|CommandeVente $operation): string
    {
        return ($operation instanceof TransfertLogistique ? 'du transfert ' : 'de la vente ').$operation->reference;
    }
}
