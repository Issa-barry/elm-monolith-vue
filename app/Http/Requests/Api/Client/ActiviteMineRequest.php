<?php

namespace App\Http\Requests\Api\Client;

use App\Services\Client\Operations\OperationsCompte;
use App\Support\Periodes\Periode;
use App\Support\Periodes\PeriodeComptableFiltre;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filtres de `GET /v1/mobile/activite`, la liste unique « Commandes » (ADR 0058).
 * Aucun filtre sur le statut brut : il permettrait à un livreur de déduire le
 * paiement d'une vente par essais successifs. `lien` restreint aux opérations vues
 * à ce titre (client, livreur, propriétaire), côté serveur pour garder des totaux justes.
 *
 * `periode` (périodes rapides, résolues par Periode, jamais par le navigateur)
 * exclut `date_debut`/`date_fin` (Y-m-d ; une date de fin seule reste acceptée,
 * contrat publié avant le standard) : 422 plutôt qu'un choix silencieux entre deux
 * périodes contradictoires (ADR 0057).
 *
 * La période comptable (annee/mois/quinzaine) exclut de même `periode` et
 * `date_debut`/`date_fin`.
 */
class ActiviteMineRequest extends FormRequest
{
    public const PERIODES = [
        'aujourd_hui',
        'hier',
        'cette_semaine',
        'semaine_precedente',
        'ce_mois',
        'mois_precedent',
        'cette_annee',
    ];

    public function rules(): array
    {
        return [
            'type' => ['nullable', Rule::in(['vente', 'logistique'])],
            'lien' => ['nullable', Rule::in([OperationsCompte::LIEN_CLIENT, OperationsCompte::LIEN_LIVREUR, OperationsCompte::LIEN_PROPRIETAIRE])],
            'vehicule_id' => ['nullable', 'string'],
            ...Periode::regles(self::cles(), contratPublie: true),
            ...PeriodeComptableFiltre::regles(['periode', 'date_debut', 'date_fin']),
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return Periode::messages();
    }

    /**
     * Période comptable, période rapide ou dates libres, résolue par le moteur commun. Une période
     * rapide s'arrête à maintenant : aucune opération datée après l'instant de la requête.
     */
    public function periode(): Periode
    {
        $periodeComptable = PeriodeComptableFiltre::depuisRequete($this);

        if ($periodeComptable !== null) {
            return $periodeComptable->enPeriode();
        }

        $periode = Periode::depuisRequete($this, cles: self::cles(), contratPublie: true);

        return $this->input('periode') !== null ? $periode->arreteeA(CarbonImmutable::now()) : $periode;
    }

    public function filters(): array
    {
        $periodeComptable = PeriodeComptableFiltre::depuisRequete($this);
        $periode = $this->periode();
        [, $fin] = $periode->datesIncluses();

        return [
            'type' => $this->input('type'),
            'lien' => $this->input('lien'),
            'vehicule_id' => $this->input('vehicule_id'),
            'periode' => $this->input('periode'),
            'annee' => $periodeComptable?->annee,
            'mois' => $periodeComptable?->mois,
            'quinzaine' => $periodeComptable?->quinzaine,
            'date_debut' => $periode->debut?->toDateString(),
            'date_fin' => $fin,
        ];
    }

    /** @return list<string> */
    private static function cles(): array
    {
        return [...self::PERIODES, Periode::PERSONNALISEE];
    }

    public function perPage(): int
    {
        return (int) ($this->input('per_page') ?? 20);
    }

    public function page(): int
    {
        return (int) ($this->input('page') ?? 1);
    }
}
