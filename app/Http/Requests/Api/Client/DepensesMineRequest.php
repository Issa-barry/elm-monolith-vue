<?php

namespace App\Http\Requests\Api\Client;

use App\Enums\StatutDepense;
use App\Support\Periodes\Periode;
use App\Support\Periodes\PeriodeComptableFiltre;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filtres de `GET /v1/mobile/depenses/mine` — liste consolidée (tous véhicules
 * accessibles + dépenses rattachées directement au livreur) contrairement à
 * `GET /v1/mobile/vehicules/{id}/frais` (un seul véhicule). Pas de raccourci "period" ici (contrairement au dashboard) :
 * cet endpoint est une liste paginée, pas un calcul de solde, une période par
 * défaut implicite ferait disparaître des dépenses sans que l'appelant l'ait
 * demandé. Trois façons de borner `date_depense`, qui s'excluent : la période comptable
 * (annee/mois/quinzaine), une période rapide (`periode`, mêmes clés que l'accueil, `tout` = sans
 * borne) ou date_debut/date_fin (Y-m-d ; une date de fin seule reste acceptée, contrat publié avant
 * le standard). Toutes résolues par Periode (ADR 0057).
 */
class DepensesMineRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'vehicule_id' => ['nullable', 'string'],
            'depense_type_id' => ['nullable', 'string'],
            'statut' => ['nullable', Rule::in(StatutDepense::values())],
            ...Periode::regles(Periode::STANDARD, contratPublie: true),
            ...PeriodeComptableFiltre::regles(['periode', 'date_debut', 'date_fin']),
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return Periode::messages();
    }

    /** Période comptable, période rapide ou dates libres, résolue par le moteur commun. */
    public function periode(): Periode
    {
        return PeriodeComptableFiltre::depuisRequete($this)?->enPeriode()
            ?? Periode::depuisRequete($this, cles: Periode::STANDARD, contratPublie: true);
    }

    public function filters(): array
    {
        $periodeComptable = PeriodeComptableFiltre::depuisRequete($this);
        [$debut, $fin] = $this->periode()->datesIncluses();

        return [
            'vehicule_id' => $this->input('vehicule_id'),
            'depense_type_id' => $this->input('depense_type_id'),
            'statut' => $this->input('statut'),
            'periode' => $this->input('periode'),
            'annee' => $periodeComptable?->annee,
            'mois' => $periodeComptable?->mois,
            'quinzaine' => $periodeComptable?->quinzaine,
            'date_debut' => $debut,
            'date_fin' => $fin,
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->input('per_page') ?? 20);
    }
}
