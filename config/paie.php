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

];
