# Changement de destination d'un transfert

> **Statut** : lots 1 (serveur) et 2 (écran web, cloche) en place, lot 3 (API, mobile) à venir ·
> **Dernière vérification** : 07/12/2026, d'après `ChangementDestinationTransfertService`,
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
- **CHG-DEST-002 — Motif obligatoire.** Texte libre, sans valeur par défaut, 1 000 caractères au plus
  après retrait des espaces de début et de fin ; un motif fait d'espaces est refusé. Contrôlé par la
  requête HTTP **et** par le service.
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
  (ancienne et nouvelle destination avec leurs noms du moment, motif, statut, ancienne et nouvelle
  date d'arrivée prévue), avec son auteur et son heure. Aucune entrée n'est modifiée ni supprimée ;
  plusieurs redirections successives sont permises. Lisible par tout utilisateur qui peut ouvrir la
  fiche (`logistique.read`, même organisation).
- **CHG-DEST-008 — Concurrence.** Changement, effacement de la réception commencée et historique
  sont écrits dans une seule transaction, sous le verrou du transfert. La requête porte la
  destination affichée (`destination_attendue_id`) : si elle a changé entre-temps, le changement est
  refusé (deux redirections simultanées : la seconde échoue).
- **CHG-DEST-009 — Réception concurrente.** La réception relit sous le même verrou la destination
  vue par l'écran (`destination_attendue_id` : obligatoire sur le web, encore facultatif dans l'API
  jusqu'au lot 3) et les droits du réceptionnaire sur la
  destination en cours (`TransfertLogistiqueService::verifierReceptionnaire()`), sur le web comme
  dans l'API (`PUT …/reception`, `POST …/valider-reception`). Une réception ouverte par l'ancienne
  destination avant la redirection est refusée : rien n'entre en stock. L'opération qui obtient le
  verrou en premier aboutit : une réception passée la première rend ensuite la redirection
  impossible ; une redirection passée la première fait refuser ensuite la réception de l'ancienne
  destination. Vérifié sur deux connexions MySQL réelles (base dédiée
  `elm_monolithe_concurrency_test`, tests ignorés si elle est absente).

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
| Administrateurs (`super_admin`, `admin_entreprise`) | « Changement de destination » |

Destinataires d'une agence : utilisateurs actifs rattachés au site avec `logistique.update`, comme
les [écarts de réception](adr/0032-signalement-ecarts-reception-transfert.md). Chacun ne reçoit qu'un
message (nouvelle destination, sinon ancienne, sinon administrateur) ; l'auteur n'en reçoit pas.
Type API : `transfer.destination_changed`.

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
  affiché s'il n'est pas actif), motif obligatoire (compteur sur 1 000), date d'arrivée prévue
  facultative (date du jour du serveur comme minimum ; vide = date conservée). Deuxième étape de
  confirmation explicite, avec l'avertissement : la nouvelle destination devient responsable de la
  réception, l'ancienne perd son droit de réceptionner, chaque changement reste dans l'historique.
- La fenêtre envoie toujours la destination affichée ; un refus du serveur (destination périmée,
  règle métier) la ramène à la saisie, valeurs conservées. Envoi unique, fermeture bloquée pendant
  l'enregistrement.
- Historique de la fiche : ancienne → nouvelle destination, motif, auteur, date et heure, statut au
  moment du changement, date d'arrivée prévue si elle a changé ; l'effacement d'une réception
  commencée a sa propre ligne.

## Après une redirection

- La nouvelle destination voit le transfert dans ses Réceptions et peut le réceptionner.
- L'ancienne destination ne le voit plus dans ses listes ; elle peut encore ouvrir la fiche, par
  exemple depuis la notification.
- Un retour revient toujours au site source.

## Points d'entrée

| Canal | Route |
|---|---|
| Web | `POST /backoffice/logistique/{transfert}/destination` (`logistique.destination.update`) : `destination_attendue_id`, `nouvelle_destination_id`, `motif`, `date_arrivee_prevue` facultative |
| API | aucun point d'entrée de redirection à ce jour (lot 3 si nécessaire) |
