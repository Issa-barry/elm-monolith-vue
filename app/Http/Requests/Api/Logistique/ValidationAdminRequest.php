<?php

namespace App\Http\Requests\Api\Logistique;

use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ValidationAdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['accord', 'refus', 'invalider'])],
            'motif' => ['nullable', 'required_if:decision,refus', 'string', 'max:1000'],
            // Traitement des surplus retenu à l'accord, par part (identifiant) ; à défaut, celui proposé à la réception.
            'traitements' => ['sometimes', 'array'],
            'traitements.*.traitement' => ['nullable', 'string', Rule::in(array_column(TraitementSurplus::pour(EtapeEcart::RECEPTION_TRANSFERT), 'value'))],
            'traitements.*.commentaire' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'decision.required' => 'La décision est requise.',
            'decision.in' => 'La décision doit être accord, refus ou invalider.',
            'motif.required_if' => 'Le motif est requis en cas de refus.',
        ];
    }
}
