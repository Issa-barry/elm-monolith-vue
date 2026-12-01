<?php

namespace App\Support\Rh;

use App\Enums\StatutContrat;
use App\Enums\TypeContrat;
use App\Models\Contrat;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Règles de saisie d'un contrat, communes à la création et à la modification : validation et
 * messages, conditions reprises dans le PDF (période d'essai, motif du CDD) et salaire ignoré sans
 * `rh-remunerations.read`.
 */
final class ReglesContrat
{
    /**
     * L'appartenance de l'employé à l'organisation est contrôlée par ContratService::verrouillerEmploye() (404, comme
     * à la création), pas ici.
     */
    public static function rules(Request $request, bool $creation = false): array
    {
        $isCdd = $request->input('type_contrat') === TypeContrat::CDD->value;
        // Conditions reprises dans le PDF (ADR 0048) : obligatoires à la création ; facultatives en
        // modification pour les contrats antérieurs (le PDF signale alors ce qui manque).
        $requis = $creation ? 'required' : 'nullable';

        return [
            'periode_essai_duree' => [$requis, 'integer', 'min:0', 'max:99'],
            'periode_essai_unite' => [
                Rule::requiredIf(fn () => (int) $request->input('periode_essai_duree') > 0),
                'nullable', Rule::in(array_keys(Contrat::UNITES_PERIODE_ESSAI)),
            ],
            'heures_hebdomadaires' => [$requis, 'numeric', 'gt:0', 'max:168', 'decimal:0,2'],
            'motif_cdd' => [$creation && $isCdd ? 'required' : 'nullable', 'string', 'max:255'],
            'employe_id' => ['required', 'exists:employes,id'],
            'type_contrat' => ['required', Rule::in(TypeContrat::values())],
            'date_debut' => 'required|date',
            'date_fin' => $isCdd
                ? ['required', 'date', 'after_or_equal:date_debut']
                : ['nullable', 'date', 'after_or_equal:date_debut'],
            'salaire_base' => 'nullable|numeric|min:0',
            'statut_contrat' => ['nullable', Rule::in(StatutContrat::values())],
            // Primes ajoutées à la création seulement : ensuite, la fiche du salarié (AFF-006).
            ...($creation ? [
                'primes' => ['nullable', 'array', 'max:20'],
                'primes.*.type_remuneration_id' => ['required', 'string'],
                'primes.*.date_debut' => ['required', 'date_format:Y-m-d'],
                'primes.*.montant' => ['nullable', 'numeric', 'gt:0', 'max:9999999999999'],
                'primes.*.taux' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            ] : []),
        ];
    }

    public static function messages(): array
    {
        return [
            'employe_id.required' => "L'employé est obligatoire.",
            'employe_id.exists' => 'Employé introuvable.',
            'type_contrat.required' => 'Le type de contrat est obligatoire.',
            'type_contrat.in' => 'Type de contrat invalide.',
            'date_debut.required' => 'La date de début est obligatoire.',
            'date_fin.required' => 'La date de fin est obligatoire pour un CDD.',
            'date_fin.after_or_equal' => 'La date de fin doit être égale ou postérieure à la date de début.',
            'salaire_base.numeric' => 'Le salaire doit être un nombre.',
            'salaire_base.min' => 'Le salaire ne peut pas être négatif.',
            'periode_essai_duree.required' => 'Indiquez la durée de la période d’essai (0 s’il n’y en a pas).',
            'periode_essai_duree.integer' => 'La durée de la période d’essai doit être un nombre entier, sans lettres.',
            'periode_essai_duree.min' => 'La durée de la période d’essai ne peut pas être négative.',
            'periode_essai_duree.max' => 'La durée de la période d’essai ne peut pas dépasser 99.',
            'periode_essai_unite.required' => 'Choisissez « Semaines » ou « Mois » pour la période d’essai.',
            'periode_essai_unite.in' => 'Choisissez « Semaines » ou « Mois » pour la période d’essai.',
            'heures_hebdomadaires.required' => 'Indiquez le nombre d’heures de travail par semaine.',
            'heures_hebdomadaires.numeric' => 'Le nombre d’heures doit être un nombre, sans lettres.',
            'heures_hebdomadaires.gt' => 'Le nombre d’heures doit être supérieur à 0.',
            'heures_hebdomadaires.max' => 'Le nombre d’heures par semaine ne peut pas dépasser 168.',
            'heures_hebdomadaires.decimal' => 'Le nombre d’heures accepte au plus deux chiffres après la virgule.',
            'motif_cdd.required' => 'Indiquez le motif du CDD (ex. remplacement d’un salarié absent).',
            'motif_cdd.max' => 'Le motif du CDD est limité à 255 caractères.',
            'primes.*.type_remuneration_id.required' => 'Choisissez la prime, ou retirez cette ligne.',
            'primes.*.date_debut.required' => 'Indiquez la date d’effet de cette prime.',
            'primes.*.date_debut.date_format' => 'La date d’effet de cette prime est invalide.',
            'primes.*.montant.numeric' => 'Le montant doit être un nombre, sans lettres.',
            'primes.*.montant.gt' => 'Le montant doit être supérieur à 0.',
            'primes.*.montant.max' => 'Le montant est trop élevé.',
            'primes.*.taux.numeric' => 'Le taux doit être un nombre, sans lettres.',
            'primes.*.taux.gt' => 'Le taux doit être supérieur à 0.',
            'primes.*.taux.max' => 'Le taux ne peut pas dépasser 100 %.',
        ];
    }

    /** Sans période d'essai (0), l'unité n'a pas de sens : elle est vidée. */
    public static function normaliserConditions(array $data): array
    {
        if (array_key_exists('periode_essai_duree', $data) && in_array($data['periode_essai_duree'], [null, 0, '0'], true)) {
            $data['periode_essai_unite'] = null;
        }
        if (($data['type_contrat'] ?? null) === TypeContrat::CDI->value) {
            $data['motif_cdd'] = null;
        }

        return $data;
    }

    /**
     * Le salaire ne se saisit qu'avec `rh-remunerations.read` : sans cette permission, la valeur
     * envoyée est ignorée (le salaire existant reste intact en modification).
     */
    public static function sansSalaireNonAutorise(array $data): array
    {
        if (! auth()->user()->can('rh-remunerations.read')) {
            unset($data['salaire_base']);
        }

        return $data;
    }
}
