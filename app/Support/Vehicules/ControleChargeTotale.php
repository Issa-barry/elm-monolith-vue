<?php

namespace App\Support\Vehicules;

use App\Enums\ResultatControleCharge;

/**
 * Contrôle de la charge totale d'un véhicule (ADR 0084, TRL-012 à TRL-017) : poids et volume jugés
 * séparément, et produits dont une mesure nécessaire à une limite du véhicule manque.
 */
final readonly class ControleChargeTotale
{
    /** @param list<array{produit: string, mesures: list<string>}> $manquants */
    public function __construct(
        public string $vehicule,
        public MesureCharge $poids,
        public MesureCharge $volume,
        public array $manquants,
    ) {}

    /** @return list<string> */
    public function messagesDepassement(): array
    {
        return array_values(array_filter([
            $this->poids->messageDepassement($this->vehicule),
            $this->volume->messageDepassement($this->vehicule),
        ]));
    }

    public function estIncomplet(): bool
    {
        return $this->manquants !== [];
    }

    /** Refus du départ quand l'organisation exige les mesures (TRL-016). */
    public function messageMesuresExigees(): string
    {
        return 'Départ impossible : le poids et le volume des produits sont exigés. À compléter dans la fiche produit : '.$this->texteManquants().'.';
    }

    public function texteManquants(): string
    {
        return implode(' ; ', array_map(
            fn (array $m) => '« '.$m['produit'].' » ('.implode(' et ', $m['mesures']).')',
            $this->manquants,
        ));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'vehicule' => $this->vehicule,
            'incomplet' => in_array(ResultatControleCharge::INCOMPLET, [$this->poids->resultat(), $this->volume->resultat()], true),
            'poids' => $this->poids->toArray(),
            'volume' => $this->volume->toArray(),
            'manquants' => $this->manquants,
        ];
    }
}
