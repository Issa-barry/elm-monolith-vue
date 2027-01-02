<?php

namespace App\Support\Vehicules;

use App\Enums\ResultatControleCharge;

/**
 * Total d'une mesure (poids ou volume) face à la limite du véhicule (ADR 0084, TRL-012 à TRL-015).
 * Les quantités sont comptées en unités entières (gramme, cent-millième de m³) : aucun arrondi
 * flottant ne fait passer ou refuser un chargement.
 */
final readonly class MesureCharge
{
    public const POIDS = 'poids';

    public const VOLUME = 'volume';

    /** Unités entières par kg et par m³, à la précision des colonnes. */
    public const ECHELLES = [self::POIDS => 1000, self::VOLUME => 100000];

    private const UNITES = [self::POIDS => 'kg', self::VOLUME => 'm³'];

    private const DECIMALES = [self::POIDS => 3, self::VOLUME => 5];

    public function __construct(
        public string $mesure,
        public int $total,
        public ?int $limite,
        public bool $complet,
    ) {}

    public static function enUnites(string $mesure, int|float|string|null $valeur): ?int
    {
        return $valeur === null ? null : (int) round((float) $valeur * self::ECHELLES[$mesure]);
    }

    public function resultat(): ResultatControleCharge
    {
        return match (true) {
            $this->limite === null => ResultatControleCharge::NON_CONTROLE,
            $this->total > $this->limite => ResultatControleCharge::DEPASSEMENT,
            ! $this->complet => ResultatControleCharge::INCOMPLET,
            default => ResultatControleCharge::CONFORME,
        };
    }

    public function valeur(?int $unites): ?float
    {
        return $unites === null ? null : $unites / self::ECHELLES[$this->mesure];
    }

    /** Message de refus : total, limite et dépassement (TRL-014), ou null. */
    public function messageDepassement(string $vehicule): ?string
    {
        if ($this->resultat() !== ResultatControleCharge::DEPASSEMENT) {
            return null;
        }

        $nom = $this->mesure === self::POIDS ? 'La charge' : 'Le volume';
        $prevu = $this->mesure === self::POIDS ? 'une charge utile' : 'un volume utile';

        return "{$nom} du véhicule « {$vehicule} » est de {$this->texte($this->total)} pour {$prevu} de {$this->texte($this->limite)} : dépassement de {$this->texte($this->total - $this->limite)}.";
    }

    /** @return array{resultat: string, label: string, total: float, limite: ?float, depassement: ?float, complet: bool} */
    public function toArray(): array
    {
        $resultat = $this->resultat();

        return [
            'resultat' => $resultat->value,
            'label' => $resultat->label(),
            'total' => $this->valeur($this->total),
            'limite' => $this->valeur($this->limite),
            'depassement' => $resultat === ResultatControleCharge::DEPASSEMENT ? $this->valeur($this->total - $this->limite) : null,
            'complet' => $this->complet,
        ];
    }

    private function texte(int $unites): string
    {
        $texte = number_format($this->valeur($unites), self::DECIMALES[$this->mesure], ',', ' ');

        return rtrim(rtrim($texte, '0'), ',').' '.self::UNITES[$this->mesure];
    }
}
