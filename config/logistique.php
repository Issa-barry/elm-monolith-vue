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

    /*
    |--------------------------------------------------------------------------
    | Contrôle strict des écarts envoyés par l'API (ADR 0081, lot 6)
    |--------------------------------------------------------------------------
    |
    | Les applications mises à jour envoient la répartition `ecarts[]` avec la validation du départ
    | et de la réception, et seulement des quantités aux enregistrements intermédiaires. Tant que ce
    | réglage vaut false, l'ancien format (type d'écart choisi, motif en texte libre) reste accepté
    | et chaque usage est tracé dans le journal de l'application. À passer à true seulement quand
    | plus aucune trace récente n'apparaît (docs/ecarts-logistiques.md, « Activer le contrôle
    | strict ») : un écart sans répartition est alors refusé avec le code application_a_mettre_a_jour.
    |
    */

    'ecarts_api_stricts' => (bool) env('LOGISTIQUE_ECARTS_API_STRICTS', false),

];
