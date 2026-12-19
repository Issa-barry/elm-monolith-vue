<?php

namespace App\Http\Requests\Api\Client;

use App\Support\Periodes\Periode;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filtres de `GET /v1/mobile/sorties-stock/mine` (ADR 0079, STK-067) : pièces remises vers les
 * véhicules du propriétaire du compte. Période sur la date d'intervention, par le moteur commun
 * (ADR 0057, nouvel écran : pas de date de fin seule) ; aucune période par défaut.
 */
class SortiesStockMineRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'vehicule_id' => ['nullable', 'string'],
            ...Periode::regles(Periode::STANDARD),
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return Periode::messages();
    }

    public function periode(): Periode
    {
        return Periode::depuisRequete($this, cles: Periode::STANDARD);
    }

    /** @return array{vehicule_id: ?string, periode: ?string, date_debut: ?string, date_fin: ?string} */
    public function filters(): array
    {
        [$debut, $fin] = $this->periode()->datesIncluses();

        return [
            'vehicule_id' => $this->input('vehicule_id'),
            'periode' => $this->input('periode'),
            'date_debut' => $debut,
            'date_fin' => $fin,
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->input('per_page') ?? 20);
    }
}
