<?php

namespace App\Support\Stock\Catalogue;

use App\Enums\DestinationSortie;

/**
 * Destination de sortie résolue pour un produit (ADR 0079, STK-002), avec la catégorie qui la
 * fixe : celle du produit, ou le parent dont elle est héritée. Ces informations sont celles qu'une
 * ligne de sortie figera à la remise (STK-012).
 */
final readonly class ResolutionDestinationSortie
{
    public const RAISON_REGLAGE = 'reglage';

    public const RAISON_SANS_CATEGORIE = 'sans_categorie';

    public const RAISON_SANS_REGLAGE = 'sans_reglage';

    public const RAISON_NON_GERE_EN_STOCK = 'non_gere_en_stock';

    public function __construct(
        public DestinationSortie $destination,
        public string $raison,
        public ?string $categorieId = null,
        public ?string $categorieNom = null,
        public ?string $categorieSourceId = null,
        public ?string $categorieSourceNom = null,
    ) {}

    public function heritee(): bool
    {
        return $this->categorieSourceId !== null && $this->categorieSourceId !== $this->categorieId;
    }

    public function explication(): string
    {
        return match ($this->raison) {
            self::RAISON_NON_GERE_EN_STOCK => 'produit non géré en stock',
            self::RAISON_SANS_CATEGORIE => 'produit sans catégorie',
            self::RAISON_SANS_REGLAGE => 'aucun réglage dans la catégorie ni ses parents',
            default => $this->heritee()
                ? "hérité de « {$this->categorieSourceNom} »"
                : "réglé sur « {$this->categorieSourceNom} »",
        };
    }

    /** @return array{destination: string, destination_label: string, raison: string, explication: string, categorie_id: string|null, categorie_nom: string|null, categorie_source_id: string|null, categorie_source_nom: string|null, heritee: bool} */
    public function toArray(): array
    {
        return [
            'destination' => $this->destination->value,
            'destination_label' => $this->destination->label(),
            'raison' => $this->raison,
            'explication' => $this->explication(),
            'categorie_id' => $this->categorieId,
            'categorie_nom' => $this->categorieNom,
            'categorie_source_id' => $this->categorieSourceId,
            'categorie_source_nom' => $this->categorieSourceNom,
            'heritee' => $this->heritee(),
        ];
    }
}
