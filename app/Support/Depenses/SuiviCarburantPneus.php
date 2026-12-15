<?php

namespace App\Support\Depenses;

/**
 * Types de dépense suivis par Stat-Carburant & Pneus (docs/tableau-de-bord-carburant-pneus.md),
 * désignés par leur **code exact** (`depense_types.code`, unique par organisation et jamais modifié
 * après la création du type) : aucune recherche sur le libellé.
 *
 * Trois sections, chacune formée de rubriques qui ne se mélangent jamais :
 * - `carburant` : carburant des véhicules ;
 * - `groupe` : carburant du groupe électrogène (type Interne, sans véhicule) ;
 * - `pneus` : achats de pneus, et à part les dépenses « Pneumatique », qui ne sont pas assimilées à
 *   un achat de pneu (décision V1 du 02/12/2026).
 *
 * Codes retenus : ceux de la production au 02/12/2026 et ceux du jeu de types par défaut d'une
 * nouvelle organisation (DepenseTypesSeeder : `carburant_vehicule`, `achat_pneu`,
 * `carburant_groupe`). Exclus de la V1 tant que leur sens n'est pas confirmé : `carburant_2`
 * (CARBURANT INTERNE, Interne), `vulganisateur`, `geante`, `touplex`.
 */
final class SuiviCarburantPneus
{
    public const CARBURANT = 'carburant';

    public const GROUPE = 'groupe';

    public const PNEUS = 'pneus';

    /**
     * @var array<string, array{titre: string, par_vehicule: bool, rubriques: list<array{cle: string, libelle: string, codes: list<string>}>}>
     */
    public const SECTIONS = [
        self::CARBURANT => [
            'titre' => 'Carburant véhicules',
            'par_vehicule' => true,
            'rubriques' => [
                ['cle' => 'carburant', 'libelle' => 'Carburant véhicules', 'codes' => ['carburant', 'carburant_vehicule']],
            ],
        ],
        self::GROUPE => [
            'titre' => 'Carburant groupe électrogène',
            'par_vehicule' => false,
            'rubriques' => [
                ['cle' => 'carburant_groupe', 'libelle' => 'Carburant groupe électrogène', 'codes' => ['carburant_groupe']],
            ],
        ],
        self::PNEUS => [
            'titre' => 'Pneumatiques',
            'par_vehicule' => true,
            'rubriques' => [
                ['cle' => 'pneus', 'libelle' => 'Achats de pneus', 'codes' => ['pneus', 'achat_pneu']],
                ['cle' => 'pneumatique', 'libelle' => 'Pneumatique', 'codes' => ['pneumatique']],
            ],
        ],
    ];

    /** @return list<string> */
    public static function sections(): array
    {
        return array_keys(self::SECTIONS);
    }

    /** @return list<string> */
    public static function codes(): array
    {
        $codes = [];
        foreach (self::SECTIONS as $section) {
            foreach ($section['rubriques'] as $rubrique) {
                array_push($codes, ...$rubrique['codes']);
            }
        }

        return $codes;
    }
}
