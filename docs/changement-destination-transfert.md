# Changement de destination d'un transfert

> **Statut** : lots 1 (serveur), 2 (écran web, cloche) et 3 (API de réception, application pro,
> notification du livreur) en place ·
> **Dernière vérification** : 08/12/2026 (motif choisi dans une liste), d'après
> `ChangementDestinationTransfertService`, `MotifChangementDestination`,
> `tests/Feature/TransfertLogistiqueChangementDestinationTest.php`,
> `tests/Feature/TransfertChangementDestinationConcurrenceTest.php`,
> `tests/Feature/TransfertChangementDestinationEcranTest.php` — cf.
> [ADR 0077](adr/0077-changement-de-destination-d-un-transfert.md)

Un transfert parti de Matoto pour Sonfonia peut être redirigé en route vers Lambanyi. Le transfert
garde sa référence, son site source et ses quantités : seule la destination change, et avec elle le
site qui réceptionnera.

## Quand le changement est possible

`TransfertLogistique::raisonChangementDestinationImpossible()` est la source de vérité unique (Policy,
service, écran).

| Situation | Changement |
|---|---|
| Brouillon | non : la destination se modifie par « Modifier » |
| En chargement, Livraison en cours | **oui** |
| Réceptionné, Clôturé, Annulé, Retourné | non |
| Réception enregistrée puis invalidée | **non, définitivement** |
| Retour partiel déjà enregistré | oui : tout le reliquat part vers la nouvelle destination |

« Déjà réceptionné » se lit sur `premiere_reception_at`, renseignée à la première réception et jamais
effacée par une invalidation (l'invalidation remet le transfert en Livraison en cours et efface la
date d'arrivée réelle : le statut seul ne suffit pas).

## Règles

- **CHG-DEST-001 — Nouvelle destination.** Un site non supprimé de l'organisation, quel que soit son
  statut (actif, inactif, suspendu) : même règle qu'à la création d'un transfert (décision du
  07/12/2026). Il doit être différent du site source (faire revenir la marchandise est un
  [retour](retour-transfert.md)) et de la destination actuelle.
- **CHG-DEST-002 — Motif obligatoire, choisi dans une liste** (depuis le 08/12/2026 ; auparavant
  texte libre). Quatre motifs, sans valeur par défaut (`App\Enums\MotifChangementDestination`) :

  | Code | Libellé | Commentaire |
  |---|---|---|
  | `erreur_destination_initiale` | Erreur de destination initiale | facultatif |
  | `demande_site_destinataire` | Demande du site destinataire | facultatif |
  | `demande_direction` | Demande de la direction | facultatif |
  | `autre` | Autre | **obligatoire** |

  Le commentaire explique la raison du changement : 1 000 caractères au plus après retrait des
  espaces de début et de fin ; fait d'espaces, il est absent (donc refusé pour « Autre »). Un motif
  hors liste (dont un ancien texte libre) est refusé. Contrôlé par la requête HTTP **et** par le
  service.
- **CHG-DEST-003 — Date d'arrivée prévue.** Facultative ; jamais antérieure à aujourd'hui ; absente,
  la date actuelle est conservée. Aucune autre date du transfert n'est modifiée.
- **CHG-DEST-004 — Aucun stock, aucune commission.** Aucun mouvement n'est écrit : la sortie du
  départ reste au site source et la marchandise n'entre en stock qu'à la réception, au site
  destinataire de ce moment-là. La commission est rattachée au site source : rien n'est recalculé,
  qu'elle ait été générée au départ ou qu'elle le soit à la réception.
- **CHG-DEST-005 — Reliquat.** Les retours restent acquis ; la nouvelle destination ne peut
  réceptionner que chargé − retourné (règle de l'[ADR 0029](adr/0029-retour-au-site-source-sur-transfert-logistique.md)).
  Pas de partage d'un transfert entre plusieurs destinations.
- **CHG-DEST-006 — Réception commencée.** Les quantités reçues déjà saisies par l'ancienne
  destination (saisie de l'API avant validation) sont effacées ; l'historique garde ce qui a été
  effacé.
- **CHG-DEST-007 — Historique.** Chaque changement ajoute une activité `destination_changee`
  (ancienne et nouvelle destination avec leurs noms du moment, libellé du motif figé dans `motif`,
  son code dans `motif_code`, `commentaire` ou `null`, statut, ancienne et nouvelle date d'arrivée
  prévue), avec son auteur et son heure. Les changements enregistrés avant le 08/12/2026 gardent
  leur motif en texte libre, sans code ni commentaire. Aucune entrée n'est modifiée ni supprimée ;
  plusieurs redirections successives sont permises. Lisible par tout utilisateur qui peut ouvrir la
  fiche (`logistique.read`, même organisation).
- **CHG-DEST-008 — Concurrence.** Changement, effacement de la réception commencée et historique
  sont écrits dans une seule transaction, sous le verrou du transfert. La requête porte la
  destination affichée (`destination_attendue_id`) : si elle a changé entre-temps, le changement est
  refusé (deux redirections simultanées : la seconde échoue).
- **CHG-DEST-009 — Réception concurrente.** La réception relit sous le même verrou la destination
  vue par l'écran (`destination_attendue_id` : obligatoire sur le web ; dans l'API, obligatoire
  quand le réglage `LOGISTIQUE_RECEPTION_API_DESTINATION_OBLIGATOIRE` est actif, voir « Réception
  par l'API ») et les droits du réceptionnaire sur la
  destination en cours (`TransfertLogistiqueService::verifierReceptionnaire()`), sur le web comme
  dans l'API (`PUT …/reception`, `POST …/valider-reception`). Une réception ouverte par l'ancienne
  destination avant la redirection est refusée : rien n'entre en stock. L'opération qui obtient le
  verrou en premier aboutit : une réception passée la première rend ensuite la redirection
  impossible ; une redirection passée la première fait refuser ensuite la réception de l'ancienne
  destination. Vérifié sur deux connexions MySQL réelles (base temporaire propre au test, créée puis supprimée ;
  tests ignorés sans serveur MySQL, donc en CI).

## Qui peut changer la destination

Permission dédiée `logistique.changer_destination` (Logistique > Chargement / Réception), exigée de
tous les profils : aucun rôle n'en dispense, seul le super administrateur passe. Périmètre : les
utilisateurs rattachés au **site source** ; administrateurs et superviseur sur toutes les agences.
Préréglages : `admin_entreprise` et `manager` (migration `2026_12_07_100200`) ; les autres rôles la
reçoivent depuis « Rôles et permissions ».

## Notifications

Après le commit seulement (une redirection refusée ne notifie rien), dans l'application et en push ;
ni SMS ni e-mail :

| Destinataires | Message |
|---|---|
| Nouvelle destination | « Transfert à réceptionner » |
| Ancienne destination | « Transfert redirigé » (ne lui est plus destiné) |
| Livreurs de l'équipe affectée au transfert, s'ils ont un compte | « Destination de livraison modifiée » (livrer à la nouvelle destination) |
| Administrateurs (`super_admin`, `admin_entreprise`) | « Changement de destination » |

Destinataires d'une agence : utilisateurs actifs rattachés au site avec `logistique.update`, comme
les [écarts de réception](adr/0032-signalement-ecarts-reception-transfert.md). Chacun ne reçoit qu'un
message (nouvelle destination, sinon ancienne, sinon livreur, sinon administrateur) ; l'auteur n'en
reçoit pas. Livreurs : ceux de l'équipe affectée (`equipe_livraison_id`) dont le compte est retrouvé
comme pour « Transfert créé » (`BeneficiaireUserResolver`) ; sans équipe affectée ou sans compte,
aucun livreur n'est notifié. L'application livreur affiche la notification dans sa liste habituelle.
Type API : `transfer.destination_changed`. Chaque message se termine par « Motif : <libellé> »,
suivi de « — <commentaire> » s'il y en a un (150 caractères au plus pour cette partie) ; les données
de la notification portent `motif` (libellé), `motif_code` et `commentaire`.

Cloche du back-office web : section « Transferts redirigés » (5 plus récentes non lues, réservée aux
détenteurs de `logistique.read`). Ouvrir une notification la marque lue, avec les autres
redirections non lues du même transfert, et ouvre la fiche
(`POST /backoffice/logistique/transferts-rediriges/{notification}/ouvrir`) ; la notification d'un
autre utilisateur ou d'un autre type est introuvable (404).

## Écran (fiche du transfert)

- Bouton « Changer la destination » (bureau et menu du téléphone), affiché seulement si la Policy
  l'autorise **et** si le transfert est redirigeable : jamais en brouillon, réceptionné, clôturé,
  annulé, retourné ni après une première réception, super administrateur compris.
- Fenêtre : référence, site d'origine et destination actuelle en lecture seule ; nouvelle
  destination (sites non supprimés de l'organisation hors source et destination actuelle, statut
  affiché s'il n'est pas actif), motif obligatoire dans une liste déroulante (« Choisir un motif »),
  commentaire toujours visible : « Commentaire (facultatif) », ou « Commentaire * » quand « Autre »
  est choisi (compteur sur 1 000), date d'arrivée prévue facultative (date du jour du serveur comme
  minimum ; vide = date conservée).
- Deuxième étape de confirmation explicite (« Continuer ») : elle reprend la nouvelle destination,
  le libellé du motif, le commentaire et la date, avec l'avertissement « Avant de confirmer » : la
  nouvelle destination devient responsable de la réception, l'ancienne perd son droit de
  réceptionner, chaque changement reste dans l'historique. L'avertissement n'apparaît qu'à cette
  étape, jamais pendant la saisie (13/12/2026).
- La fenêtre envoie toujours la destination affichée ; un refus du serveur (destination périmée,
  règle métier) la ramène à la saisie, valeurs conservées. Envoi unique, fermeture bloquée pendant
  l'enregistrement.
- Historique de la fiche : ancienne → nouvelle destination, motif, commentaire s'il existe, auteur,
  date et heure, statut au
  moment du changement, date d'arrivée prévue si elle a changé ; l'effacement d'une réception
  commencée a sa propre ligne.

## Réception par l'API (applications mobiles)

`PUT /api/v1/backoffice/logistique/transferts/{transfert}/reception` et
`POST …/valider-reception` acceptent `destination_attendue_id`, la destination affichée à
l'ouverture de la réception. L'application pro l'envoie dans les deux appels.

- Réglage `LOGISTIQUE_RECEPTION_API_DESTINATION_OBLIGATOIRE` (`config/logistique.php`), **désactivé
  par défaut** : tant qu'il l'est, le champ reste facultatif pour ne pas bloquer les applications
  déjà installées ; les droits du réceptionnaire sur la destination en cours sont relus sous verrou
  dans tous les cas. Une fois activé (après mise à jour des applications), un appel sans le champ
  est refusé (422, `errors.destination_attendue_id`) : « La destination du transfert n'a pas été
  transmise : mettez à jour l'application, puis rouvrez le transfert avant de réceptionner. »
- Destination périmée : 422 avec le message de refus et `code` `transfert_destination_changee` ;
  l'application relit alors le transfert (nouvelle destination affichée, saisie effacée par la
  redirection à refaire). Elle relit aussi le transfert après un 403 (l'utilisateur n'est plus
  réceptionnaire).
- Tant que le réglage est inactif, chaque appel sans le champ écrit dans le journal Laravel un
  avertissement « Réception API sans destination attendue (application pro non mise à jour) »
  (transfert, utilisateur, route, `User-Agent`).

### Activer le réglage

Le réglage n'empêche rien tant qu'il est inactif : une ancienne application continue de
réceptionner sans transmettre la destination affichée (les droits sur la destination en cours restent
contrôlés). Une fois actif, elle ne peut plus réceptionner et reçoit le message « mettez à jour
l'application ». Ordre à suivre, sans raccourci :

1. Publier la version d'`elm-mobile-pro` qui envoie `destination_attendue_id`.
2. Faire mettre à jour les téléphones des équipes qui réceptionnent.
3. Vérifier qu'aucune ancienne version ne réceptionne plus : aucun avertissement « Réception API
   sans destination attendue » dans le journal depuis plusieurs jours de réceptions normales
   (`grep "Réception API sans destination attendue" storage/logs/laravel*.log`) ; pour chaque
   utilisateur encore tracé, faire mettre à jour son téléphone.
4. Passer `LOGISTIQUE_RECEPTION_API_DESTINATION_OBLIGATOIRE=true` dans le `.env` du serveur, puis
   `php artisan config:cache`.
5. Contrôler les premières réceptions par l'application (réceptions validées, aucun refus « mettez à
   jour l'application » inattendu). Retour arrière : repasser le réglage à `false`, puis
   `php artisan config:cache`.

## Après une redirection

- La nouvelle destination voit le transfert dans ses Réceptions et peut le réceptionner.
- L'ancienne destination ne le voit plus dans ses listes ; elle peut encore ouvrir la fiche, par
  exemple depuis la notification.
- Un retour revient toujours au site source.

## Points d'entrée

| Canal | Route |
|---|---|
| Web | `POST /backoffice/logistique/{transfert}/destination` (`logistique.destination.update`) : `destination_attendue_id`, `nouvelle_destination_id`, `motif` (code de la liste), `commentaire` (obligatoire si `motif=autre`), `date_arrivee_prevue` facultative |
| API | aucun point d'entrée de redirection (hors périmètre du lot 3, à décider si le besoin apparaît) ; réception : voir « Réception par l'API » |
