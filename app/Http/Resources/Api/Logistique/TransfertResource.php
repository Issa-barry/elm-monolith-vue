<?php

namespace App\Http\Resources\Api\Logistique;

use App\Enums\StatutTransfert;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Support\Logistique\EcartsTransfertApi;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TransfertLogistique
 */
class TransfertResource extends JsonResource
{
    private bool $avecEcarts = false;

    /**
     * Détail d'un transfert pour les applications (ADR 0081, lot 6) : motifs proposés et, par ligne,
     * référence, plafond et écart validé. Réservé au détail : une liste n'en a pas besoin.
     */
    public function avecEcarts(): static
    {
        $this->avecEcarts = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $lignesLoaded = $this->resource->relationLoaded('lignes');

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'statut' => $this->statut instanceof StatutTransfert ? $this->statut->value : $this->statut,
            'statut_label' => $this->statut_label,
            'statut_color' => $this->statut instanceof StatutTransfert ? $this->statut->color() : 'secondary',

            'site_source' => $this->whenLoaded('siteSource', fn () => [
                'id' => $this->siteSource->id,
                'nom' => $this->siteSource->nom,
            ], fn () => ['id' => $this->site_source_id, 'nom' => '—']),

            'site_destination' => $this->whenLoaded('siteDestination', fn () => [
                'id' => $this->siteDestination->id,
                'nom' => $this->siteDestination->nom,
            ], fn () => ['id' => $this->site_destination_id, 'nom' => '—']),

            'vehicule' => $this->whenLoaded('vehicule', function () {
                return $this->vehicule ? [
                    'id' => $this->vehicule->id,
                    'nom_vehicule' => $this->vehicule->nom_vehicule,
                    'immatriculation' => $this->vehicule->immatriculation,
                ] : null;
            }),

            'equipe' => $this->whenLoaded('equipeLivraison', function () {
                return $this->equipeLivraison ? [
                    'id' => $this->equipeLivraison->id,
                    'nom' => $this->equipeLivraison->nom,
                ] : null;
            }),

            // Moyen de transport et contrôle de la charge totale figé au départ (ADR 0084, lot 2).
            'mode_transport' => $this->mode_transport?->value,
            'transporteur_nom' => $this->transporteur_nom,
            'transporteur_telephone' => $this->transporteur_telephone,
            'transport_reference' => $this->transport_reference,
            'controle_charge' => $this->controle_charge,

            'date_depart_prevue' => $this->date_depart_prevue?->toDateString(),
            'date_depart_reelle' => $this->date_depart_reelle?->toDateString(),
            'date_arrivee_prevue' => $this->date_arrivee_prevue?->toDateString(),
            'date_arrivee_reelle' => $this->date_arrivee_reelle?->toDateString(),

            'notes' => $this->notes,
            'code_confirmation' => $this->code_confirmation,

            'nb_packs_demandes' => $lignesLoaded ? (int) $this->lignes->sum('quantite_demandee') : null,
            'nb_packs_charges' => $lignesLoaded ? (int) $this->lignes->sum('quantite_chargee') : null,
            'nb_packs_recus' => $lignesLoaded ? (int) $this->lignes->sum('quantite_recue') : null,

            'lignes' => $this->whenLoaded('lignes', fn () => $this->avecEcarts
                ? $this->lignesAvecEcarts($request)
                : TransfertLigneResource::collection($this->lignes)),

            'motifs_ecart' => $this->when($this->avecEcarts, fn () => EcartsTransfertApi::motifs()),
            'traitements_surplus' => $this->when($this->avecEcarts, fn () => EcartsTransfertApi::traitementsSurplus()),

            'validation_reception' => $this->validation_reception,
            'validation_motif' => $this->validation_motif,

            'commission' => new CommissionResource($this->whenLoaded('commission')),

            'activites' => $this->whenLoaded('activites', fn () => $this->activites->map(fn ($a) => [
                'id' => $a->id,
                'action' => $a->action,
                'details' => $a->details,
                'user_id' => $a->user_id,
                'created_at' => $a->created_at?->toISOString(),
            ])),

            'created_at' => $this->created_at?->toISOString(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function lignesAvecEcarts(Request $request): array
    {
        $ecarts = EcartsTransfertApi::lignes($this->resource);

        return $this->lignes->map(fn (TransfertLigne $ligne) => [
            ...(new TransfertLigneResource($ligne))->toArray($request),
            'ecarts' => $ecarts[$ligne->id] ?? null,
        ])->values()->all();
    }
}
