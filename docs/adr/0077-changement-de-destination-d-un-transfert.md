# ADR 0077 — Changement de destination d'un transfert logistique

- **Date** : 2026-12-07
- **Statut** : accepté le 2026-12-07 (arbitrages M1 à M8 validés par le propriétaire du produit) —
  lot 1 (serveur) livré le 2026-12-07 ; lot 2 (écran web, cloche) livré le 2026-12-07 ; lot 3 (API
  de réception, application pro, notification du livreur) codé le 2026-12-07
- **Périmètre** : `TransfertLogistique` en chargement ou en livraison en cours — cf.
  [changement-destination-transfert.md](../changement-destination-transfert.md)
- **S'appuie sur** : [ADR 0029](0029-retour-au-site-source-sur-transfert-logistique.md) (retour au
  site source), [ADR 0074](0074-saisie-explicite-des-quantites.md) (étape revérifiée sous verrou)

## Contexte

Un transfert part d'un site source vers un site destination. En route, le métier décide parfois de
l'envoyer ailleurs. La destination n'était modifiable qu'en brouillon ; une fois le camion parti, il
fallait réceptionner à tort ou détourner un retour. Le départ sort la quantité chargée du stock
source et la réception entre la quantité reçue au stock destination : entre les deux, la marchandise
n'est dans le stock d'aucun site. La commission d'un transfert est rattachée au site source.

Deux failles existaient : l'invalidation d'une réception remet le transfert en livraison en cours et
efface la date d'arrivée réelle (un transfert déjà réceptionné ressemblait alors à un transfert jamais
arrivé), et les droits du réceptionnaire étaient vérifiés avant le verrou de la transition.

## Décision

1. **Opération métier sur le même transfert** : la référence, le site source, les quantités et les
   commissions sont conservés ; seule la destination change (`ChangementDestinationTransfertService`).
   Nouvelle destination : tout site non supprimé de l'organisation, quel que soit son statut, comme à
   la création d'un transfert (C1, 07/12/2026), différent du site source et de la destination
   actuelle.
2. **Statuts éligibles : en chargement et livraison en cours.** Brouillon : modification existante.
   Refusé une fois réceptionné, clôturé, annulé, retourné, **et après toute réception enregistrée,
   même invalidée (M6)** : nouvelle colonne `premiere_reception_at`, écrite à la première réception,
   jamais effacée ; l'invalidation la complète si elle manquait (date d'arrivée effacée). Source de
   vérité : `TransfertLogistique::raisonChangementDestinationImpossible()`.
3. **Aucun mouvement de stock, aucun recalcul de commission.** La réception finale entre en stock au
   site destinataire du moment.
4. **Retour partiel (M1)** : tout le reliquat (chargé − retourné) part vers la nouvelle destination ;
   pas de partage entre plusieurs sites ; un retour revient toujours au site source.
5. **Réception commencée (M2)** : les quantités reçues saisies par l'ancienne destination sont
   effacées, et l'effacement est tracé (`reception_saisie_effacee`).
6. **Motif obligatoire**, contrôlé par la requête et par le service — choisi dans une liste depuis
   l'amendement du 08/12/2026 (voir « Amendements ») ; texte libre auparavant. **Date d'arrivée
   prévue (M5)** facultative, jamais antérieure à aujourd'hui.
7. **Historique (M7)** : une activité `destination_changee` par changement, dans la même transaction,
   noms des sites figés ; affichée dans l'historique existant de la fiche, sans bloc dédié.
8. **Concurrence** : changement sous le verrou du transfert, refusé si la destination affichée
   (`destination_attendue_id`) a changé ; la réception (web et API) relit sous son verrou la
   destination affichée et les droits du réceptionnaire sur la destination en cours. L'opération qui
   obtient le verrou en premier aboutit ; l'autre est refusée ensuite (réception puis redirection,
   redirection puis réception de l'ancienne destination, deux redirections : une seule aboutit).
   Vérifié sur deux connexions MySQL réelles (`TransfertChangementDestinationConcurrenceTest`).
9. **Permission dédiée `logistique.changer_destination` (M3)**, exigée de tous sauf du super
   administrateur ; site source, ou toutes agences pour administrateurs et superviseur. Préréglages
   `admin_entreprise` et `manager`, accordée aux rôles système existants par migration additive.
10. **Notifications (M4)** dans l'application et en push, après le commit : nouvelle destination,
    ancienne destination, livreurs de l'équipe affectée au transfert qui ont un compte (lot 3),
    administrateurs ; un seul message par personne, jamais l'auteur ; ni SMS ni e-mail.
11. **Visibilité (M8)** : l'ancienne destination perd le transfert dans ses listes et garde l'accès à
    la fiche par lien.

## Alternatives écartées

- **Clôturer et créer un nouveau transfert** : réception fictive au site intermédiaire, deux
  mouvements de stock fictifs, double commission possible.
- **Retour puis nouveau transfert** : la marchandise ne revient pas réellement au site source.
- **Détecter une réception passée par le statut ou l'historique** : l'invalidation efface la date et
  le statut ; l'historique est écrit après la transition et aucun mouvement n'existe quand rien n'est
  reçu.
- **Table dédiée aux redirections** : l'historique du transfert suffit, aucune statistique n'est
  demandée.

## Conséquences

- Migrations non destructives : `2026_12_07_100000` (colonne), `2026_12_07_100100` (reprise : la
  plus ancienne des traces horodatées, à savoir l'historique de réception, les entrées de stock y
  compris annulées et la date de décision ; la date d'arrivée réelle, sans heure, ne sert qu'en
  l'absence de toute trace horodatée (C2, 07/12/2026) ; aucune date inventée), `2026_12_07_100200`
  (permission).
- `TransfertLogistiqueService::avancerStatut()` accepte la destination attendue et le réceptionnaire ;
  les API `PUT …/reception` et `POST …/valider-reception` acceptent `destination_attendue_id`
  facultatif (routes `v1/backoffice`, absentes de l'export OpenAPI `docs/openapi` : contrat exporté
  inchangé).
- Nouvelle notification `DestinationTransfertChangeeNotification`, type API
  `transfer.destination_changed`.
- Lot 2 : bouton et fenêtre sur la fiche (`ChangerDestinationDialog.vue`), historique, section
  « Transferts redirigés » de la cloche (`OuvrirTransfertRedirigeController`) ; la réception web
  exige désormais `destination_attendue_id` (la fenêtre de réception l'envoie depuis la fiche et
  depuis la liste). La liste `Logistique/Index.vue` ne reçoit que cette modification, sans migration
  `trigger-only` : exception A2 documentée dans `docs/developpement/standards.md`.
- Lot 3 (07/12/2026) :
  - `destination_attendue_id` devient obligatoire dans `PUT …/reception` et
    `POST …/valider-reception` quand le réglage `LOGISTIQUE_RECEPTION_API_DESTINATION_OBLIGATOIRE`
    (`config/logistique.php`) est actif ; **désactivé par défaut**, le temps que les applications
    pro installées soient mises à jour (une ancienne version n'envoie pas le champ et serait
    bloquée). Sans le champ, les droits du réceptionnaire sur la destination en cours restent
    relus sous verrou. Règle partagée : `App\Support\Logistique\DestinationAttendueReception`.
    Choisi plutôt qu'un contrôle de version minimale de l'application, qui n'existe pas
    aujourd'hui (l'application ne transmet pas sa version) : pour la réception, l'absence du champ
    signale déjà une ancienne version, et une fois le réglage actif elle bloque la réception de
    cette version seulement. Chaque réception sans le champ est tracée dans le journal ; procédure
    d'activation dans [changement-destination-transfert.md](../changement-destination-transfert.md#activer-le-réglage).
  - Un refus pour destination changée renvoie, en plus du message, `code`
    `transfert_destination_changee` (ajout compatible) : l'application relit alors le transfert.
  - L'application pro (`elm-mobile-pro`, écran de réception) envoie la destination affichée dans
    les deux appels. L'application livreur (`elm-mobile-client`) n'a pas de changement : la
    notification apparaît dans sa liste générique.
  - Livreurs notifiés : ceux de l'équipe affectée (`equipe_livraison_id`) dont le compte est trouvé
    par `BeneficiaireUserResolver`, comme pour « Transfert créé » ; sans équipe ou sans compte,
    personne. Un livreur déjà notifié comme agent d'une destination ne reçoit que ce message-là.
  - Hors périmètre : la redirection depuis l'API ou le mobile (aucun point d'entrée ; à décider si
    le besoin apparaît).

## Amendements

### 08/12/2026 — Motif choisi dans une liste (décision du propriétaire du produit)

- Le motif en texte libre est remplacé par une liste fermée (`App\Enums\MotifChangementDestination`) :
  Erreur de destination initiale, Demande du site destinataire, Demande de la direction, Autre.
  Aucune valeur par défaut.
- Un commentaire, toujours proposé, est **obligatoire pour « Autre »** et facultatif pour les trois
  autres motifs ; 1 000 caractères au plus, espaces de bord retirés. Même modèle que le retour de
  transfert (`MotifRetourTransfert`, ADR 0029).
- Historique `destination_changee` : `motif` garde le **libellé** figé (les anciennes entrées en
  texte libre et l'application pro restent lisibles sans reprise), complété par `motif_code` et
  `commentaire`. Les notifications ajoutent le commentaire au motif.
- Aucune migration : les changements déjà enregistrés gardent leur texte libre. Aucune autre règle
  de l'ADR ne change.
