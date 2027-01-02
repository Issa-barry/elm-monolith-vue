<?php

namespace App\Enums;

/**
 * Réglage « Sorties autorisées » d'une catégorie (ADR 0079, STK-001) : vers quelle destination les
 * produits de la catégorie peuvent sortir du stock par le circuit des sorties. Une catégorie sans
 * réglage hérite de sa catégorie parente ; une racine sans réglage vaut AUCUNE (STK-002).
 */
enum DestinationSortie: string
{
    case VEHICULE = 'vehicule';
    case INTERNE = 'interne';
    case LES_DEUX = 'les_deux';
    case AUCUNE = 'aucune';

    public function label(): string
    {
        return match ($this) {
            self::VEHICULE => 'Véhicule',
            self::INTERNE => 'Usage interne',
            self::LES_DEUX => 'Véhicule et usage interne',
            self::AUCUNE => 'Aucune',
        };
    }

    public function autoriseUneDestination(): bool
    {
        return $this !== self::AUCUNE;
    }

    public function autoriseVehicule(): bool
    {
        return $this === self::VEHICULE || $this === self::LES_DEUX;
    }

    public function autoriseInterne(): bool
    {
        return $this === self::INTERNE || $this === self::LES_DEUX;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $d) => ['value' => $d->value, 'label' => $d->label()], self::cases());
    }
}
