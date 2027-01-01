<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Création des transferts de stock (TS)
    |--------------------------------------------------------------------------
    |
    | Fermée par l'ADR 0084, lot 0 : le transfert logistique devient l'unique circuit de transfert
    | entre sites. Les transferts existants se terminent normalement. Volontairement sans variable
    | d'environnement : aucun site ne peut rouvrir la création sans une modification du code. Seuls
    | les tests et les données E2E l'ouvrent, pour contrôler la fin des transferts existants.
    |
    */
    'creation_transferts_stock' => false,

];
