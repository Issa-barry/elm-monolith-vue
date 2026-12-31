<?php

namespace App\Services\Vehicules;

use App\Models\CommandeVenteRetour;
use Illuminate\Support\Collection;

/**
 * Source de blocage d'un véhicule : un retour de livraison déclaré mais pas encore réceptionné à
 * l'agence (ADR 0082, RETREC-016). Le véhicule retenu est celui de la vente du retour. Le suivi
 * commercial ne bloque jamais. Lue par BlocageChargementVehiculeService, qui assemble les causes.
 */
final class BlocageRetourVehiculeService
{
    /**
     * Raison du blocage par véhicule bloqué, en une seule lecture.
     *
     * @param  ?iterable<string>  $vehiculeIds  null : tous ceux de l'organisation
     * @return Collection<string, string>
     */
    public static function messagesParVehicule(string $orgId, ?iterable $vehiculeIds = null): Collection
    {
        return CommandeVenteRetour::query()
            ->join('commandes_ventes as cv', 'cv.id', '=', 'commande_vente_retours.commande_vente_id')
            ->where('commande_vente_retours.organization_id', $orgId)
            ->where('commande_vente_retours.statut_reception', CommandeVenteRetour::RECEPTION_EN_ATTENTE)
            ->when(
                $vehiculeIds !== null,
                fn ($q) => $q->whereIn('cv.vehicule_id', collect($vehiculeIds)),
                fn ($q) => $q->whereNotNull('cv.vehicule_id'),
            )
            ->orderBy('commande_vente_retours.created_at')
            ->get(['cv.vehicule_id', 'cv.reference'])
            ->groupBy('vehicule_id')
            ->map(fn (Collection $retours) => self::formuler($retours->pluck('reference')->unique()->values()))
            ->toBase();
    }

    /** @param  Collection<int, string>  $references */
    private static function formuler(Collection $references): string
    {
        if ($references->count() === 1) {
            return 'Chargement impossible : ce véhicule a un retour de la vente '.$references->first()
                .' qui n\'a pas encore été réceptionné à l\'agence. Faites réceptionner ce retour avant de procéder à un nouveau chargement.';
        }

        return 'Chargement impossible : ce véhicule a des retours qui n\'ont pas encore été réceptionnés à l\'agence, provenant des ventes '
            .$references->join(', ', ' et ')
            .'. Faites réceptionner ces retours avant de procéder à un nouveau chargement.';
    }
}
