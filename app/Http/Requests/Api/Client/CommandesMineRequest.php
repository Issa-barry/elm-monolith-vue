<?php

namespace App\Http\Requests\Api\Client;

use App\Enums\StatutCommandeVente;
use App\Support\Periodes\Periode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filtres de `GET /v1/mobile/commandes/mine`. Période (ADR 0057) : `periode` (période rapide) ou
 * `date_debut`/`date_fin` (Y-m-d, incluses), exclusifs (422 sinon), sur la date de validation. Une
 * date de fin seule reste acceptée (contrat publié avant le standard).
 */
class CommandesMineRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'statut' => ['nullable', Rule::in(array_column(StatutCommandeVente::cases(), 'value'))],
            ...Periode::regles(Periode::STANDARD, contratPublie: true),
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
        return Periode::depuisRequete($this, cles: Periode::STANDARD, contratPublie: true);
    }

    public function filters(): array
    {
        $periode = $this->periode()->valeursFiltre();

        return [
            'statut' => $this->input('statut'),
            'periode' => $periode['periode'],
            'date_debut' => $periode['date_debut'],
            'date_fin' => $periode['date_fin'],
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->input('per_page') ?? 20);
    }
}
