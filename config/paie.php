<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Paie par quinzaine (ADR 0073)
    |--------------------------------------------------------------------------
    |
    | Le rythme « Deux fois par mois » (du 1er au 15, du 16 à la fin du mois) ne peut être activé
    | qu'une fois toute la chaîne prête : transmission RH (lot 1) ET reprise, validation et paiement
    | par la Comptabilité (lot 2). Tant que ce réglage vaut false, le serveur refuse de l'activer.
    |
    */

    'quinzaines_disponibles' => (bool) env('PAIE_QUINZAINES_DISPONIBLES', false),

    /*
    |--------------------------------------------------------------------------
    | Report des retenues supérieures au salaire (ADR 0075)
    |--------------------------------------------------------------------------
    |
    | Tant que ce réglage vaut false, aucun nouveau solde n'est reporté : le net reste calculé comme
    | avant. À n'activer qu'après vérification des plafonds légaux de retenue sur salaire (Code du
    | travail guinéen, art. 212.3 et 243.1 à 243.3) et validation explicite.
    |
    */

    'report_retenues_actif' => (bool) env('PAIE_REPORT_RETENUES_ACTIF', false),

];
