<?php

namespace App\Http\Resources\Api\Client;

use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Services\Stock\RetenuesSortiesStockService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pièce remise vers un véhicule du propriétaire (ADR 0079, STK-067). Le statut de retenue est dit
 * en termes du propriétaire : une sortie pas encore comptabilisée (paramétrage comptable en
 * attente, P-CPT) est, pour lui, simplement à retenir sur une prochaine fiche.
 *
 * @mixin SortieStock
 */
class SortieStockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $retenue = app(RetenuesSortiesStockService::class)->statut($this->resource);
        $vehicule = $this->vehicule;

        return [
            'id' => $this->id,
            'numero' => $this->numero,
            'date_intervention' => $this->date_intervention?->toDateString(),
            'motif' => $this->libelleMotif(),
            'vehicule' => [
                'id' => $this->vehicule_id,
                'nom_vehicule' => $vehicule?->nom_vehicule,
                'immatriculation' => $this->vehicule_immatriculation,
            ],
            'lignes' => $this->lignes->map(fn (SortieStockLigne $l) => [
                'produit' => $l->libelle_snapshot,
                'quantite' => (int) $l->quantite,
                'quantite_retournee' => (int) $l->qte_retournee,
                'valeur_unitaire' => (float) $l->valeur_unitaire,
                'montant' => (float) $l->montant,
            ])->values(),
            'montant' => (float) $this->montant,
            'montant_retours' => round((float) $this->retours->sum('montant'), 2),
            'montant_retenu' => app(RetenuesSortiesStockService::class)->montantRetenu($this->resource),
            'retenue' => [
                'statut' => $retenue['statut'] === RetenuesSortiesStockService::STATUT_RETENUE ? 'retenue' : 'a_retenir',
                'label' => $retenue['statut'] === RetenuesSortiesStockService::STATUT_RETENUE
                    ? 'Retenue sur la fiche '.$retenue['fiche_reference']
                    : 'À retenir sur une prochaine fiche',
                'fiche_reference' => $retenue['fiche_reference'],
            ],
        ];
    }
}
