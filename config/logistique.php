<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Destination affichée obligatoire à la réception par l'API (ADR 0077, lot 3)
    |--------------------------------------------------------------------------
    |
    | Le back-office web exige toujours `destination_attendue_id` à la réception. Dans l'API
    | (PUT …/reception, POST …/valider-reception), les applications mobiles déjà installées ne
    | l'envoient pas : tant que ce réglage vaut false, son absence reste acceptée (les droits du
    | réceptionnaire sur la destination en cours sont de toute façon revérifiés sous verrou). À
    | passer à true une fois la version de l'application qui l'envoie installée par les équipes.
    |
    */

    'reception_api_destination_obligatoire' => (bool) env('LOGISTIQUE_RECEPTION_API_DESTINATION_OBLIGATOIRE', false),

];
