<?php

namespace App\Http\Requests\Api\Parrain;

use App\Support\Periodes\Periode;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filtres de `GET /v1/mobile/parrain/paiements`. Aucun identifiant de parrain : il vient du compte
 * authentifié. Période (ADR 0057) sur la date du versement : `periode` (période rapide) ou
 * `date_debut`/`date_fin` (Y-m-d, incluses), exclusifs (422 sinon). Une date de fin seule reste
 * acceptée (contrat publié avant le standard).
 */
class PaiementsParrainRequest extends FormRequest
{
    public function rules(): array
    {
        return [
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

    /** @return array{periode: ?string, date_debut: ?string, date_fin: ?string} */
    public function filtres(): array
    {
        $periode = $this->periode()->valeursFiltre();

        return [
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
