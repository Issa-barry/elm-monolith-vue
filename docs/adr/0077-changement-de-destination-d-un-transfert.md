# ADR 0077 — Changement de destination d'un transfert logistique

- **Date** : 2026-12-07
- **Statut** : accepté le 2026-12-07 (arbitrages M1 à M8 validés par le propriétaire du produit) —
  lot 1 (serveur) livré le 2026-12-07 ; lot 2 (écran web, cloche) codé le 2026-12-07 ; lot 3 (API,
  mobile) à venir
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
6. **Motif obligatoire**, texte libre, 1 000 caractères au plus, espaces de bord retirés, contrôlé par
   la requête et par le service. **Date d'arrivée prévue (M5)** facultative, jamais antérieure à
   aujourd'hui.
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
    ancienne destination, administrateurs ; ni SMS ni e-mail.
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
- Lot 3 : redirection depuis l'API, `destination_attendue_id` obligatoire dans l'API après une
  transition maîtrisée, notification du livreur.
