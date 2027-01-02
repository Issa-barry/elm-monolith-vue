<?php

namespace App\Services\Logistique;

use App\Models\Parametre;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\Vehicule;
use App\Services\VehiculeCapaciteService;
use App\Support\Vehicules\ControleChargeTotale;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Capacité du véhicule d'un transfert de la flotte, à deux niveaux (ADR 0084, TRL-011 à TRL-018) :
 * plafonds par catégorie, puis charge totale en poids et en volume. Contrôlée à l'affectation du
 * véhicule sur les quantités demandées, puis au départ sur les quantités chargées, à l'identique pour
 * le web, l'API et les applications. Un transport hors flotte n'est jamais contrôlé (TRL-009).
 */
final class ControleChargeTransfertService
{
    public function __construct(private readonly VehiculeCapaciteService $capacites) {}

    /**
     * Affectation ou changement du véhicule. Une mesure manquante n'est pas un refus à cette étape.
     *
     * @param  list<array{produit_id: ?string, variante_id: string, quantite_demandee: int}>  $lignes
     *
     * @throws ValidationException
     */
    public function exigerAffectation(Vehicule $vehicule, array $lignes): void
    {
        $this->capacites->verifier($vehicule, $lignes, 'quantite_demandee', false);

        $depassements = $this->capacites->chargeTotale($vehicule, [array_map(
            fn (array $l) => ['variante_id' => $l['variante_id'], 'quantite' => (int) $l['quantite_demandee']],
            $lignes,
        )])->messagesDepassement();

        if ($depassements !== []) {
            throw ValidationException::withMessages(['lignes' => $depassements]);
        }
    }

    /** Charge prévue avant le départ : quantités chargées saisies, sinon demandées ; null hors flotte. */
    public function controlePrevu(TransfertLogistique $transfert): ?ControleChargeTotale
    {
        $vehicule = $transfert->isTransportModifiable() ? $this->vehicule($transfert) : null;

        return $vehicule === null ? null : $this->capacites->chargeTotale($vehicule, [
            $transfert->lignes->map(fn (TransfertLigne $l) => [
                'variante_id' => $l->variante_id,
                'quantite' => (int) ($l->quantite_chargee ?? $l->quantite_demandee),
            ])->all(),
        ]);
    }

    /** Charge réelle au départ ; null hors flotte. */
    public function controleDepart(TransfertLogistique $transfert): ?ControleChargeTotale
    {
        $vehicule = $this->vehicule($transfert);

        return $vehicule === null ? null : $this->capacites->chargeTotale($vehicule, [
            $transfert->lignes->map(fn (TransfertLigne $l) => ['variante_id' => $l->variante_id, 'quantite' => (int) $l->quantite_chargee])->all(),
        ]);
    }

    /**
     * Refus du départ : plafond par catégorie, charge totale dépassée, ou mesure manquante quand
     * l'organisation les exige (TRL-016).
     *
     * @return list<string>
     */
    public function erreursDepart(TransfertLogistique $transfert): array
    {
        $vehicule = $this->vehicule($transfert);
        $controle = $this->controleDepart($transfert);
        if ($vehicule === null || $controle === null) {
            return [];
        }

        $erreurs = [];
        try {
            $this->capacites->verifier(
                $vehicule,
                $transfert->lignes->map(fn (TransfertLigne $l) => ['produit_id' => $l->variante?->produit_id, 'quantite_chargee' => (int) $l->quantite_chargee])->all(),
                'quantite_chargee',
                false,
            );
        } catch (ValidationException $e) {
            $erreurs = Arr::flatten($e->errors());
        }

        $erreurs = [...$erreurs, ...$controle->messagesDepassement()];

        if ($controle->estIncomplet() && Parametre::isMesuresTransfertExigees($transfert->organization_id)) {
            $erreurs[] = $controle->messageMesuresExigees();
        }

        return $erreurs;
    }

    private function vehicule(TransfertLogistique $transfert): ?Vehicule
    {
        if ($transfert->isHorsFlotte()) {
            return null;
        }

        $transfert->loadMissing('lignes.variante');

        // Relu en entier : les écrans chargent le véhicule sans ses limites.
        return $transfert->vehicule()->first();
    }
}
