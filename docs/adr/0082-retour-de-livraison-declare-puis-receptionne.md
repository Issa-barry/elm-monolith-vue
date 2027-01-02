# ADR 0082 — Retour de livraison : déclaration, puis réception physique à l'agence

- **Date** : 2026-12-25
- **Statut** : **accepté, lots 1 à 5 faits** (serveur et blocage du véhicule le 26/12/2026, écrans
  web le 31/12/2026, poussés sur dev le 31/12/2026 ; documentation et cahier de recette, puis
  avertissement à l'ajustement de stock, le 31/12/2026 ; non déployés : recette Formation à faire,
  lots 1 à 3 à livrer ensemble) — version 3 validée sur le plan métier par le propriétaire du
  produit le 26/12/2026 (avertissement à l'ajustement de stock retenu, section 7, lot 5). Historique :
  arbitrages validés par le propriétaire du
  produit le 25/12/2026 (version 1), complétés le même jour (version 2 : super administrateur,
  activation générale, reprise de l'historique, suivi commercial, refus annulé par le client,
  écarts entre déclaré et reçu) puis le 26/12/2026 (version 3 : rétablissement dans un ADR
  distinct avec la permission `ventes.retablir_retour`, excédent mis de côté, clôture non bloquée
  par le suivi commercial, deux catégories client distinctes). Aucun code écrit ; le développement
  suit le découpage en lots.
- **Périmètre** : retour de livraison des ventes standard avant encaissement, précommandes
  comprises — cf. [retour-commande.md](../retour-commande.md)
- **Remplacera en partie, une fois codé** :
  [ADR 0003](0003-retour-de-livraison-avant-encaissement.md) (réintégration du stock à
  l'enregistrement du retour ; « pas de double validation »)
- **Complète** : [ADR 0081](0081-ecarts-de-quantites-logistiques.md) (ECLOG-014 : blocage du
  véhicule, étendu à une seconde cause), [ADR 0019](0019-precommande-vente-avec-acompte-et-reservation.md)
  (retour d'une précommande)
- **S'appuie sur, sans le modifier** : [ADR 0043](0043-regularisation-vente-apres-encaissement.md)
  (régularisation après encaissement, baisse seulement — section 7)
- **Hors périmètre** : [ADR 0075](0075-report-des-retenues-de-paie.md) (aucune retenue sur le
  livreur), Stat-Écarts, écran de liste des retours et des suivis, **rétablissement de la quantité
  refusée** (ADR distinct, section 6)

## Contexte

Recette Formation du 25/12/2026, vente VTE-251226-001 (véhicule AI3462) : 5 packs chargés, le
livreur annonce par téléphone qu'il revient avec 1 pack refusé par le client. Un agent de l'agence
enregistre le retour. Le système, conformément à l'ADR 0003, a dans la même transaction :

- ramené la quantité livrée à 4 et recalculé la facture (91 250 → 73 000 GNF) ;
- réajusté la commission et posté la pièce comptable `vente_retour` ;
- **créé une entrée de stock de 1 pack au site de la vente** (`MouvementStockService::reintegrerRetour()`).

Le pack était peut-être encore dans le camion. Aucune étape ne constate son arrivée : le stock de
l'agence augmente sur une simple déclaration, et le véhicule repart aussitôt pour une nouvelle
vente. [retour-commande.md](../retour-commande.md) le prévoyait : « Pas de double validation
(déclaration puis validation) […] Une étape de validation séparée pourrait être ajoutée plus tard
si l'organisation le demande. » Le propriétaire du produit le demande : **déclarer un retour ne
signifie pas que la marchandise est revenue en stock.**

Ce mécanisme est distinct du **surplus refusé par le client** de l'ADR 0081 (section 12,
ECLOG-013) :

| | Surplus refusé (ADR 0081) | Retour de livraison (ADR 0082) |
|---|---|---|
| Ventes concernées | à réception explicite (distribution client, Grossiste livré) | standard, sans réception explicite, et précommandes |
| La marchandise est-elle sortie du stock ? | non : le chargement n'a sorti que le chargé | oui : sortie au chargement |
| Effet de la confirmation d'arrivée | aucun mouvement (le réintégrer créerait un stock fictif) | entrée de la seule quantité saine reçue |
| Point commun | le véhicule est bloqué jusqu'à l'arrivée | idem |

Les deux mécanismes partagent le contrôle du véhicule ; chacun garde ses règles de stock et de
régularisation.

## Décision

Le retour se fait en deux étapes : la **déclaration** (ce que le client a refusé, effets
commerciaux) puis la **réception** (ce qui est réellement revenu à l'agence, effet sur le stock).
Les écarts commerciaux constatés à la réception restent suivis après la fin de la partie
logistique.

### 1. États et transitions

Deux états distincts portés par chaque retour :

**Réception** (`commande_vente_retours.statut_reception`) :

```
                déclarer                       réceptionner
(aucun) ───────────────────▶ en_attente_reception ───────────────▶ receptionne
```

**Suivi commercial** (`commande_vente_retours.suivi_commercial`), indépendant de la réception et
de la clôture de la commande :

```
(aucun)                      réception sans quantité à suivre
a_suivre ──────────────────▶ traite        (procédure commerciale de l'ADR distinct, section 6)
```

- Un retour naît **en attente de réception** ; il passe **réceptionné** une seule fois, de façon
  définitive. Pas d'autre état, pas de retour en arrière, **pas d'annulation libre de la
  déclaration** (RETREC-020).
- À la réception, le suivi commercial passe **à suivre** dès qu'une ligne porte une quantité
  « restée chez le client », « refus annulé par le client » ou « revenue en plus, mise de côté »
  (section 7) ; sinon il reste vide. Il reste visible sur la fiche, y compris après la clôture de
  la commande, jusqu'à son traitement.
- Une vente peut avoir plusieurs retours partiels successifs : chacun se réceptionne et se suit
  séparément.
- La régularisation après encaissement (`nature = regularisation`, ADR 0043) n'est pas concernée :
  elle reste immédiate et naît `receptionne`, sans suivi commercial.
- Statut de la commande inchangé par la réception : un retour partiel laisse la commande en
  `livraison_en_cours` (puis `livree` au premier encaissement) ; un retour total la passe en
  `retournee` **dès la déclaration**, et la réception reste possible sur une commande `retournee`.

### 2. Déclaration du retour (RETREC-001 à 004)

- **RETREC-001** — La déclaration garde les conditions actuelles (`raisonRetourImpossible()`,
  `raisonCommissionsNonRegularisables()`) : livraison en cours, avant tout encaissement hors
  acompte, quantité ≤ chargé − déjà retourné, commission encore régularisable. Elle peut être saisie
  par un agent sur la foi d'un appel du livreur.
- **RETREC-002** — Effets commerciaux **à la déclaration**, inchangés : quantité livrée = chargée −
  déclarée ; facture recalculée (annulée si retour total) ; commission régénérée ou annulée
  (`CommissionTriggerService::onRetourEnregistre()`, même garde-fou qu'aujourd'hui : refus si une
  part a déjà fait l'objet d'une décision humaine, a été versée ou figure sur une fiche payée ou
  clôturée) ; pièce `vente_retour` (débit 701, crédit 411) ; précommande : statut de la facture
  recalculé, trop-perçu éventuel.
- **RETREC-003** — **Aucun mouvement de stock à la déclaration.** La marchandise déclarée n'est ni
  en stock, ni disponible, ni réservable tant qu'elle n'est pas réceptionnée.
- **RETREC-004** — L'encaissement reste possible pendant l'attente de réception, sur le montant
  recalculé. Le premier encaissement ferme, comme aujourd'hui, la fenêtre des nouvelles
  déclarations, pas celle de la réception.

### 3. Réception physique (RETREC-005 à 011)

- **RETREC-005** — Action **« Réceptionner le retour »** sur la fiche de la vente, pour un retour en
  attente. Pour chaque ligne du retour, l'agent répartit **toute** la quantité déclarée :

  | Catégorie | Sens | Stock | Suivi commercial |
  |---|---|---|---|
  | Saine, acceptée | revenue à l'agence en bon état | **entrée au site de la vente** | — |
  | Cassée pendant le trajet | revenue, mais inutilisable | aucun mouvement | — (trace) |
  | Perdue pendant le trajet | jamais revenue | aucun mouvement | — (trace) |
  | Restée chez le client | jamais revenue ; le client ne l'a pas rendue, sans l'avoir acceptée (litige, oubli au déchargement…) | aucun mouvement | **à suivre** |
  | Refus annulé par le client | jamais revenue ; le client avait refusé, puis a accepté de la conserver | aucun mouvement | **à suivre** (rétablissement, section 6) |
  | Autre | justification obligatoire | aucun mouvement | — (trace) |

  Somme des catégories = quantité déclarée, exactement. Toutes ≥ 0. La quantité physiquement reçue
  est saine + cassée. Contrairement à l'ADR 0081 (un seul motif par ligne, D8 révisée), une ligne
  peut porter plusieurs catégories : demande explicite du propriétaire du produit. « Restée chez
  le client » et « Refus annulé par le client » restent **deux catégories distinctes** dans les
  données, la trace, les statistiques futures et les procédures commerciales (décision du
  26/12/2026).
- **RETREC-006** — **Seule la quantité saine et acceptée entre en stock**, par une ENTRÉE distincte
  de la sortie du chargement, source = ligne de retour, valorisée à la valeur unitaire de la sortie
  du chargement (ADR 0079, STK-022 b — `ContexteValorisation::retour`), datée de la réception.
  Jamais d'entrée pour une quantité seulement déclarée. Les autres catégories ne créent aucun
  mouvement : la marchandise est déjà sortie au chargement.
- **RETREC-007** — Une répartition supérieure à la quantité déclarée est **refusée**. La marchandise
  revenue au-delà de la déclaration suit la section 7.
- **RETREC-008** — **Aucune hausse de facture** à la réception, quelle que soit la répartition. La
  facture, la commission et la comptabilité restent celles de la déclaration.
- **RETREC-009** — **Réception à zéro** permise (aucune quantité saine) : elle clôt la partie
  logistique comme une autre réception. Le livreur (chauffeur de l'équipe du véhicule, figé à la
  déclaration) figure dans la trace. Aucune dette ni retenue automatique sur le livreur
  (ADR 0075, hors périmètre).
- **RETREC-010** — Les quantités cassées, perdues et « autre » sont conservées sur la ligne du
  retour, dans le journal d'activité et dans le journal d'audit (RETREC-015). Elles n'alimentent
  pas Stat-Écarts dans cet ADR.
- **RETREC-011** — La réception se fait sous verrou de la commande et du retour, relit l'état
  (`en_attente_reception`) et refuse une seconde réception ; l'entrée de stock reste idempotente
  par ligne de retour (comportement actuel de `reintegrerRetour`). Commentaire général facultatif.

### 4. Permission et séparation des tâches (RETREC-012 à 015)

- **RETREC-012** — Nouvelle permission **`ventes.receptionner_retour`** (« Ventes — réceptionner un
  retour de livraison »), domaine Ventes > Cycle de vente, indépendante de
  `ventes.enregistrer_retour` et de `ventes.update`. Préréglée par migration sur
  **`admin_entreprise` seul** ; délégable ensuite dans Rôles. Sans ce préréglage, le premier retour
  déclaré bloquerait un véhicule que personne ne pourrait débloquer.
- **RETREC-013** — **Le déclarant ne réceptionne pas son propre retour**
  (`commande_vente_retours.created_by`). Le super administrateur garde ses droits habituels (il
  détient la permission par le `Gate::before`) et peut réceptionner les retours des autres, mais la
  séparation s'applique à lui : contrôle dans le service, pas seulement dans la Policy (même
  principe qu'ACH-004, « aucun passe-droit »).
- **RETREC-014** — **Dérogation par organisation** : paramètre « Autoriser le déclarant d'un retour
  à le réceptionner » (Paramètres → Ventes, clé `ventes_retour_reception_par_declarant`), une case à
  cocher, **désactivée par défaut**, isolée par `organization_id`, modifiable avec
  `parametres.update` **et** `ventes.receptionner_retour` (même schéma que la confirmation de
  l'annulation exceptionnelle). Aucune dérogation liée à un rôle.
- **RETREC-015** — **Traçabilité** : journal d'activité de la vente « retour déclaré »
  (`retour_enregistre` / `retournee`, inchangés) puis `retour_receptionne`, avec, par ligne, les
  quantités déclarée, saine, cassée, perdue, restée chez le client, refus annulé, autre, la
  justification, le livreur figé, l'auteur et la date. Chaque réception écrit aussi un `AuditLog`
  (événement dédié) avec ces quantités. Une réception faite par le déclarant grâce à la dérogation
  porte `derogation_meme_auteur = true` sur le retour, dans le détail et dans l'audit.

### 5. Blocage du véhicule (RETREC-016 à 018)

- **RETREC-016** — Un véhicule portant un retour de livraison **en attente de réception** ne prépare
  aucun nouveau chargement : mêmes points de contrôle, même comportement et mêmes exclusions
  qu'ECLOG-014 (création et modification d'un transfert, d'une vente, d'une précommande, passage
  d'une précommande en livraison, vente au comptoir, démarrage d'un chargement ; véhicule visible
  et sélectionnable, raison affichée, bouton désactivé, refus serveur ; un chargement déjà commencé
  part ; encaissement, facturation et commissions non concernés). Le véhicule retenu est celui de
  la vente au moment de la déclaration.
- **RETREC-017** — **Service commun** : `BlocageSurplusVehiculeService` devient un contrôle de
  véhicule à deux sources (surplus de l'ADR 0081, retours de l'ADR 0082) qui assemble les raisons.
  Chaque source garde sa requête et ses règles. Exemple : « Chargement impossible : ce véhicule a
  un retour de la vente VTE-… qui n'a pas encore été réceptionné à l'agence. Faites réceptionner ce
  retour avant de procéder à un nouveau chargement. » Plusieurs causes : toutes sont nommées.
- **RETREC-018** — **Déblocage** automatique quand le dernier retour en attente du véhicule est
  réceptionné, quelle que soit la répartition. **Le suivi commercial ne bloque jamais le
  véhicule**, ni la clôture de la commande (RETREC-023) : un litige client n'immobilise ni un
  camion ni une commande.

### 6. Refus annulé par le client et suivi commercial (RETREC-019 à 021)

- **RETREC-019** — Le suivi **à suivre** est visible sur la fiche de la vente (retour, quantités
  concernées, catégorie, livreur, date) et reste à l'état « À suivre commercialement » jusqu'à son
  traitement, **que la commande soit clôturée ou non**. Il est conservé indéfiniment ; une liste dédiée viendra plus tard (hors premier lot,
  pas de nouvel écran ici).
- **RETREC-020** — **Pas d'annulation libre d'une déclaration.** La facture, la commission et la
  comptabilité ont déjà été ajustées ; défaire la déclaration les modifierait sans contrôle. Le
  client qui accepte finalement la marchandise se constate **à la réception**, catégorie « Refus
  annulé par le client » : aucune entrée de stock (la marchandise est chez le client, déjà sortie au
  chargement), aucune hausse automatique, suivi « à suivre ».
- **RETREC-021** — **Procédure commerciale de rétablissement — ADR distinct, après l'ADR 0082**
  (décision du 26/12/2026). Elle touche la facturation, la comptabilité, les commissions et le
  cashback : elle s'étudie et se code séparément. L'outil existant ne la couvre pas : la
  régularisation après encaissement (ADR 0043) **refuse toute hausse** (« la régularisation ne peut
  que diminuer la quantité vendue », `RegularisationVenteService::normaliserCorrections()`).
  Permission dédiée **`ventes.retablir_retour`**, jamais celle de la régularisation après
  encaissement (objectif différent) ; opération contrôlée, justifiée et tracée. Orientation
  transmise à l'ADR distinct : une action « Rétablir la quantité refusée », avec motif et même
  confirmation que l'annulation exceptionnelle :
  - quantité rétablie ≤ quantités « restée chez le client » + « refus annulé » non encore
    traitées ;
  - quantité livrée et facture remontées ; si la facture était payée, elle redevient
    partiellement payée avec un reste dû ;
  - pièce comptable inverse de `vente_retour` (débit 411, crédit 701) ;
  - commission régénérée si elle est encore régularisable, sinon refus (même garde-fou que le
    retour) ; refus si du cashback a été généré (comme l'ADR 0043) ;
  - **aucun mouvement de stock** ;
  - suivi passé « traité », avec la référence de l'opération.

  Une seconde issue, « Classer le suivi sans rétablissement » (geste commercial, perte acceptée),
  avec motif et auteur, laisserait la facture inchangée.

  Points à trancher par l'ADR distinct : un rétablissement sur une commande **déjà clôturée** ne
  rouvre pas sa clôture (RETREC-023) — la facture remontée devient un reste dû, suivi comme tout
  impayé (encaissements, contrôle des impayés) ; traitement de l'excédent mis de côté (section 7)
  pour les ventes que l'ADR 0043 ne couvre pas.

### 7. Marchandise revenue au-delà de la déclaration (RETREC-022)

La réception ne peut pas dépasser la déclaration (RETREC-007). La correction dépend du moment :

| Moment | Correction | Stock |
|---|---|---|
| Avant tout encaissement hors acompte | déclarer un **retour complémentaire** pour l'excédent, puis réceptionner les deux | entrée à la réception de chacun |
| Après encaissement, vente éligible à l'ADR 0043 | **régularisation après encaissement** (baisse de la quantité vendue), permission `ventes.regulariser_apres_encaissement` (super administrateur par défaut), code de confirmation, motif | **entrée immédiate** à la régularisation : la marchandise est alors physiquement présente |
| Après encaissement, vente non éligible | **mise à l'écart** tracée, en attente d'une procédure financière adaptée (décision du 26/12/2026) | **aucun mouvement** |

**Capacités de l'ADR 0043 vérifiées dans le code** (`RegularisationVenteService`) : baisse de
quantité seulement, vente livrée ou clôturée par un véhicule, sans réception explicite, avec au
moins un encaissement ; refusée sur une précommande, une vente retournée ou annulée, une vente qui
a généré du cashback, une vente ramenée à zéro ; recalcule la facture, les encaissements excédents
(« jamais reçu » ou « à rembourser »), les commissions (paiements déjà faits conservés, écarts
suivis) et poste `vente_retour` ; réintègre le stock immédiatement. Elle ne traite ni une hausse,
ni une précommande.

**Mise à l'écart** (vente encaissée que l'ADR 0043 refuse : précommande, vente avec cashback) :

- La fenêtre de réception propose, par ligne, « Revenue en plus de la déclaration, mise de côté ».
  Le serveur n'accepte ce champ que dans ce cas ; sinon il refuse en nommant la correction à faire
  (« Déclarez un retour complémentaire » avant encaissement, « Utilisez la régularisation après
  encaissement » si la vente y est éligible).
- La quantité est enregistrée sur la ligne du retour (`quantite_mise_de_cote`), au journal
  d'activité et au journal d'audit ; le suivi commercial passe « à suivre ».
- **Aucun mouvement de stock** : la marchandise n'est ni en stock, ni disponible, ni réservable.
  L'écran demande de la **mettre physiquement de côté, identifiée par la référence de la vente et
  du retour** ; la fiche de la vente affiche « N mis de côté — en attente de traitement ».
- Un ajustement manuel de stock ne doit pas servir à la réintégrer. Le système ne peut pas
  l'empêcher (l'ajustement ne connaît pas la vente) : la règle est procédurale, rendue vérifiable
  par la trace, et rappelée par un **avertissement** (RETREC-024).
- **RETREC-024** (décision du 26/12/2026) — La fenêtre « Ajuster le stock »
  (`Produits/partials/AjusterStockModal.vue`, `AjusterStockProduitController`) affiche un
  avertissement quand le produit choisi a, au site de l'ajustement, une quantité mise de côté
  encore à suivre : « Marchandise mise de côté à la suite d'un retour (vente VTE-…, retour du …) :
  elle ne doit pas être réintégrée par un ajustement manuel. » Les références de la vente et du
  retour sont citées quand elles sont connues. L'avertissement informe seulement : il ne bloque
  aucun ajustement et ne crée aucune réservation. Lot 5, livrable après le socle sans le
  retarder.
- Son traitement viendra avec une évolution de l'ADR 0043 ou avec l'ADR distinct de
  rétablissement.

### 8. Clôture de la vente (RETREC-023)

- La facture « Payée » est la clôture financière ; elle n'attend ni la réception ni le suivi.
- **Retour logistique** : la commande ne passe **« Clôturée »** que si aucun de ses retours n'est
  **en attente de réception**. Condition ajoutée à `CommandeVente::cloturerSiComplete()`, seule
  fonction qui clôt une vente, à côté des conditions existantes (statut « Livrée » ou
  « Facturation », facture payée, aucun trop-perçu, commissions prêtes). La réception rappelle
  `cloturerSiComplete()` ; l'ouverture de la fiche le fait déjà.
- **Suivi commercial** : il **ne bloque pas** la clôture (décision du 26/12/2026). La commande se
  clôture dès que la réception est faite et les autres conditions réunies, même si le suivi reste
  « À suivre commercialement ». Le suivi reste visible sur la fiche après la clôture ; son
  traitement ultérieur ne rouvre pas la clôture.

### 9. Synthèse par cas

Vente standard livrée par véhicule, 10 packs déclarés retournés, facture déjà recalculée à la
déclaration.

| Cas | Retour (réception / suivi) | Commande | Stock | Facture et commission | Véhicule | Conservé pour le suivi |
|---|---|---|---|---|---|---|
| 1. Tout revient sain (10) | réceptionné / — | inchangée ; clôturable | +10 | inchangées | débloqué | trace de réception |
| 2. 8 saines, 2 cassées | réceptionné / — | inchangée ; clôturable | +8 | inchangées | débloqué | 2 cassées, livreur, auteurs |
| 3. 7 saines, 3 perdues | réceptionné / — | inchangée ; clôturable | +7 | inchangées | débloqué | 3 perdues, livreur, auteurs |
| 4. 6 saines, 4 restées chez le client | réceptionné / à suivre | inchangée ; clôturable | +6 | inchangées (pas de hausse) | débloqué | 4 restées chez le client, livreur, date ; visible après clôture |
| 5. 0 saine, 10 refus annulé | réceptionné / à suivre | inchangée ; clôturable | aucun | inchangées ; rétablissement par l'ADR distinct | débloqué | 10 refus annulé ; visible après clôture |
| 6. Réception à zéro, 10 perdues | réceptionné / — | inchangée ; clôturable | aucun | inchangées | débloqué | 10 perdues, livreur |
| 7. 9 saines, 1 autre (justifiée) | réceptionné / — | inchangée ; clôturable | +9 | inchangées | débloqué | 1 « autre » + justification |
| 8. 12 revenues, avant encaissement | 1er retour réceptionné (10) ; retour complémentaire de 2 déclaré puis réceptionné | facture baissée de 2 de plus à la déclaration complémentaire | +10 puis +2 | baissées à chaque déclaration | bloqué jusqu'à la dernière réception | deux retours tracés |
| 9. 12 revenues, après encaissement, éligible ADR 0043 | réceptionné (10) ; régularisation de 2 | inchangée (ADR 0043 ne change pas le statut) | +10 puis +2 immédiat | baissées par la régularisation, commissions et encaissements selon l'ADR 0043 | débloqué à la réception | régularisation tracée (`regularisations_ventes`) |
| 10. 12 revenues, après encaissement, non éligible (précommande, cashback) | réceptionné (10) / à suivre | inchangée ; clôturable | +10 ; les 2 mis de côté : aucun | inchangées | débloqué | 2 mis de côté, identifiés par la vente et le retour |
| 11. Retour total déclaré, tout revient sain | réceptionné / — | « Retournée » dès la déclaration | +10 à la réception | facture annulée à la déclaration | bloqué puis débloqué | trace de réception |

### 10. Écrans

- **Fenêtre de déclaration** (`Ventes/partials/RetourDialog.vue`) : titre et texte disent
  « Déclarer un retour » et annoncent que la marchandise entrera en stock à sa réception à
  l'agence ; message de succès « Retour déclaré — facture recalculée ; marchandise à réceptionner
  à l'agence ».
- **Fiche de la vente** : retours en attente avec la quantité déclarée et « Réceptionner le
  retour » (`v-if` sur la permission, A3) ; retour réceptionné : quantités par catégorie, auteurs,
  dates ; mention « À suivre commercialement » avec les quantités concernées, affichée aussi sur
  une commande clôturée. Aucune nouvelle carte
  (A9) : l'information s'ajoute à l'affichage existant des retours de livraison.
- **Fenêtre de réception** : une ligne par produit ; déclarée, puis saine, cassée, perdue, restée
  chez le client, refus annulé, autre ; justification obligatoire dès qu'« Autre » > 0 ; reste à
  répartir affiché ; « Revenue en plus, mise de côté » seulement dans le cas de la section 7, avec
  la consigne de mise à l'écart. Astérisques et `required` conditionnels (A13) ; bouton désactivé tant que la
  répartition n'est pas exacte, ce qui manque affiché à côté (A14) ; chargement et boutons
  verrouillés pendant l'envoi (A12).
- **Paramètres → Ventes** : la case de dérogation (A10).

### 11. Applications mobiles

Aucune application ne déclare ni ne réceptionne un retour de vente (back-office seulement).
L'application pro reçoit déjà, par véhicule, la raison du blocage (`blocage_surplus` dans
`GET /api/v1/backoffice/logistique/ressources`) : le champ garde son nom pour les applications
publiées et porte désormais toutes les raisons ; aucun changement d'écran. L'application livreur
affiche déjà le refus du serveur au démarrage d'un chargement. Une déclaration par le livreur
depuis son application est un chantier distinct.

### 12. Données, migrations et activation

**Activation** : la règle s'applique à toutes les organisations au déploiement, sans réglage
d'activation.

Migrations additives, non destructives :

- `commande_vente_retours` : `statut_reception` (`en_attente_reception` | `receptionne`),
  `receptionne_par_id`, `receptionne_at`, `livreur_id` (chauffeur de l'équipe du véhicule, figé à
  la déclaration, nullable ; aujourd'hui la fiche lit l'équipe actuelle du véhicule, qui peut
  changer), `commentaire_reception`, `derogation_meme_auteur` (booléen, faux par défaut),
  `suivi_commercial` (`a_suivre` | `traite`, nullable).
- `commande_vente_retour_lignes` : `quantite_recue_saine`, `quantite_cassee`, `quantite_perdue`,
  `quantite_restee_client`, `quantite_refus_annule`, `quantite_autre`, `quantite_mise_de_cote`
  (entiers, nuls tant que le retour attend), `justification_autre`.
- Index (`organization_id`, `statut_reception`) pour le contrôle du véhicule ; index sur
  `suivi_commercial` pour la future liste. Noms vérifiés sous MySQL (≤ 64 caractères).
- Permission `ventes.receptionner_retour` créée et accordée à `admin_entreprise` (migration de
  données, comme `2026_12_18_100000_backfill_logistique_regularisation_ecarts_permissions`).
- Paramètre de dérogation : aucune ligne créée, valeur par défaut fausse à la lecture.

**Reprise de l'historique** (même migration, une seule requête par table) : tout retour existant,
retour de livraison comme régularisation, a déjà réintégré son stock →

- `statut_reception = receptionne`, `receptionne_at = created_at`,
  `receptionne_par_id = created_by`, `suivi_commercial` vide, `derogation_meme_auteur` faux ;
- saine = quantité retournée, autres catégories à 0, `livreur_id` vide (non reconstitué) ;
- **aucun** mouvement de stock créé ou supprimé, **aucune** facture, commission, pièce comptable
  ou statut de commande modifié ;
- par construction, **aucun véhicule bloqué** par un ancien retour.

Contrôle après déploiement : compter les retours `en_attente_reception` (attendu : 0 tant
qu'aucun nouveau retour n'a été déclaré) et comparer le nombre d'entrées de stock « Retour
livraison » avant et après (identique).

### 13. Autres règles touchées

- **Annulation exceptionnelle** : toujours refusée dès qu'un retour existe (inchangé).
- **Régularisation après encaissement (ADR 0043)** : inchangée, immédiate ; utilisée pour
  l'excédent revenu après encaissement (section 7).
- **Purge des transactions de formation** (`PurgeTransactionsCommand`) : supprime les nouvelles
  colonnes avec les retours (aucune table nouvelle).
- **Stat-Véhicules** (`TableauDeBordVehiculesService`, « avec retour ») et quantités vendues
  (`quantite_livree`) : inchangés, ils lisent la déclaration. Stat-Stock et la valorisation voient
  l'entrée à la date de réception.
- **Statuts et indicateurs** (vérifiés le 26/12/2026) : aucun nouveau statut de commande. Une
  vente dont un retour attend reste « Livraison en cours », « Livrée » ou « Retournée » et compte
  comme aujourd'hui dans les rotations de véhicules (`RotationsVehicule::VENTES_PARTIES` traite
  ces statuts comme « Clôturée »). Une fois clôturée, elle entre comme toute vente dans le
  compteur « clôturées » de la liste des ventes (`ListeVentes`) et apparaît « Terminée » dans
  l'espace client. Le suivi commercial n'entre dans aucun indicateur tant que la liste dédiée
  n'existe pas.
- **Comptabilité** : seule la pièce `vente_retour` existe, à la déclaration (inchangée) ; aucune
  écriture de stock n'est tenue en comptabilité générale. `comptabilite:auditer` et
  `comptabilite:rattraper --type=retour` inchangés.
- **Cashback** : inchangé (calculé au paiement, sur la vente après déclaration).

## Découpage en lots

| Lot | Contenu | Vérifications |
|---|---|---|
| 0 | Cet ADR ; ligne dans l'[index](README.md) | relecture, validation |
| 1 — Serveur | migrations et reprise (§ 12), permission et préréglage, paramètre de dérogation, déclaration sans mouvement, service de réception (catégories, contrôles, séparation, suivi commercial, trace, `AuditLog`), conditions de clôture, purge | PHPUnit : déclaration sans entrée ; les 11 cas de la section 9 (sauf 10) ; autre sans justification, dépassement, double réception refusés ; séparation et dérogation, super administrateur compris ; clôture ; précommande ; reprise de l'historique sans mouvement ni blocage ; isolation entre organisations ; concurrence ; Pint ; vérification MySQL |
| 2 — Véhicule | contrôle commun à deux sources, messages combinés, tous les points d'entrée d'ECLOG-014, champ `blocage_surplus` de l'API | PHPUnit (sur le modèle de `BlocageSurplusVehiculeTest`), OpenAPI si la description change |
| 3 — Écrans web | fenêtre de déclaration, retours et suivi sur la fiche, fenêtre de réception, case Paramètres → Ventes | Vitest (bouton désactivé, astérisques, reste à répartir), `lint:standards`, typecheck, ESLint, Prettier ; Playwright du parcours retour |
| 4 — Documentation et recette | [retour-commande.md](../retour-commande.md), [ecarts-logistiques.md](../ecarts-logistiques.md) (ECLOG-014), [encaissements.md](../encaissements.md), [precommandes.md](../precommandes.md), [regularisation-vente.md](../regularisation-vente.md) (usage section 7) ; statut de l'ADR 0003 ; cahier de recette ; recette Formation | scénarios ci-dessous |
| 5 — Avertissement à l'ajustement | RETREC-024 : quantités mises de côté à suivre par produit et site, transmises à la fenêtre « Ajuster le stock », message avec les références | PHPUnit (données transmises, isolation entre organisations), Vitest (message affiché ou absent), `lint:standards` ; livrable après les lots 1 à 4 |
| Plus tard | ADR distinct : rétablissement (`ventes.retablir_retour`), classement du suivi, traitement de l'excédent mis de côté ; liste des retours en attente et des suivis | — |

Les lots 1 et 2 se livrent ensemble : sans le blocage du véhicule, un retour en attente ne
protège rien. Déploiement : prévenir les agences que tout retour déclaré devra être réceptionné par
un administrateur d'entreprise (ou un rôle délégué), sinon le véhicule reste bloqué.

## Critères d'acceptation

1. Déclarer un retour ne crée aucun mouvement de stock ; la facture, la commission et la pièce
   `vente_retour` sont ajustées immédiatement.
2. Le véhicule de la vente est refusé par le serveur pour tout nouveau chargement tant qu'un retour
   est en attente de réception ; la raison nomme la vente ; les autres véhicules restent libres.
3. L'encaissement d'une vente dont un retour attend est accepté.
4. La réception exige une répartition exacte de la quantité déclarée ; un dépassement ou « Autre »
   sans justification est refusé par le serveur.
5. Seule la quantité saine crée une entrée de stock, au site de la vente, à la valeur de la sortie
   du chargement ; aucune autre catégorie ne crée de mouvement.
6. La réception ne change ni la facture, ni la commission, ni la comptabilité.
7. Sans la dérogation, le déclarant (super administrateur compris) ne peut pas réceptionner ; avec
   la dérogation, il le peut et la trace l'indique.
8. Le véhicule se débloque au dernier retour réceptionné, quelle que soit la répartition ; un suivi
   commercial ouvert ne le bloque pas.
9. Une quantité « restée chez le client », « refus annulé » ou mise de côté laisse le retour « À
   suivre commercialement », visible sur la fiche avant et après la clôture ; le suivi ne bloque ni
   le véhicule ni la clôture.
10. Une vente payée dont un retour attend reste « Livrée » ; elle se clôture après la réception si
    les autres conditions sont remplies.
11. La quantité mise de côté n'est acceptée que pour une vente encaissée non éligible à
    l'ADR 0043, sans mouvement de stock ; sinon le serveur nomme la correction à faire. Après le
    lot 5, la fenêtre « Ajuster le stock » du produit et du site affiche l'avertissement avec les
    références, sans bloquer l'ajustement.
12. Les retours enregistrés avant le déploiement apparaissent « Réceptionné », sans suivi, sans
    aucun nouveau mouvement de stock, sans changement de facture ni de commission, et ne bloquent
    aucun véhicule.
13. Les quantités cassées, perdues, « autre » et mises de côté sont lisibles sur le retour, au journal d'activité
    et au journal d'audit.
14. Aucun accès entre organisations (déclaration, réception, blocage, paramètre, suivi).

## Scénarios de recette

Rédigés pour un testeur, à reporter dans le cahier de recette.

| ID | Scénario | Résultat attendu |
|---|---|---|
| RET-01 | Agent A : vente avec véhicule, chargement de 5, pendant la livraison « Déclarer un retour » de 1, motif « Quantité non acceptée par le client » | Facture recalculée ; message « marchandise à réceptionner » ; stock du site inchangé ; retour « En attente de réception » sur la fiche |
| RET-02 | Après RET-01 : nouvelle vente, puis nouveau transfert, avec le même véhicule | Véhicule sélectionnable, message rouge citant la vente, bouton désactivé ; aucune création |
| RET-03 | Après RET-01 : encaisser le solde | Encaissement accepté ; vente « Livrée », facture « Payée », pas « Clôturée » |
| RET-04 | Agent A (déclarant) veut réceptionner le retour | Bouton absent ou refus : le déclarant ne réceptionne pas son retour |
| RET-05 | Agent B (permission de réception) : 1 saine | Stock du site +1 « Retour livraison » ; facture inchangée ; véhicule libre |
| RET-06 | Retour déclaré de 10 ; réception 6 saines, 2 cassées, 1 perdue, 1 restée chez le client ; encaisser, commissions versées | Stock +6 seulement ; quantités visibles sur la fiche et au journal ; « À suivre commercialement » ; véhicule libre ; vente « Clôturée », mention du suivi toujours visible |
| RET-07 | Réception à 0 : 3 perdues | Aucun mouvement ; retour réceptionné ; véhicule libre ; livreur indiqué dans la trace |
| RET-08 | Réception avec « Autre » sans justification, puis total réparti ≠ déclaré | Bouton désactivé, ce qui manque affiché ; refus serveur si forcé |
| RET-09 | Paramètres → Ventes : cocher la dérogation ; Agent A réceptionne son retour | Réception acceptée ; trace « réceptionné par le déclarant (dérogation) » |
| RET-10 | Super administrateur déclare un retour puis veut le réceptionner (dérogation décochée) | Refus ; un autre utilisateur habilité réceptionne |
| RET-11 | Deux retours sur deux ventes du même véhicule ; réceptionner le premier | Véhicule toujours bloqué, message citant la seconde vente ; libre après la seconde réception |
| RET-12 | Retour total déclaré | Commande « Retournée », facture annulée, véhicule bloqué ; réception possible, puis véhicule libre |
| RET-13 | Le client accepte finalement les 2 packs déclarés : réception avec 2 « refus annulé par le client » | Aucun mouvement ; facture inchangée ; « À suivre commercialement » ; véhicule libre |
| RET-14 | Avant encaissement, 3 packs reviennent pour 2 déclarés : déclarer un retour complémentaire de 1, réceptionner les deux | Facture baissée de 1 de plus ; stock +3 en tout ; véhicule libre après la seconde réception |
| RET-15 | Après encaissement, 1 pack de plus que déclaré : réceptionner le déclaré, puis régularisation après encaissement de 1 | Stock +1 à la régularisation ; facture et encaissement selon la régularisation |
| RET-16 | Précommande avec acompte : déclarer un retour, puis réceptionner | Trop-perçu affiché dès la déclaration ; stock seulement à la réception |
| RET-17 | Précommande soldée et encaissée : 1 pack revient en plus de la déclaration ; le saisir en « mis de côté » | Aucun mouvement ; consigne de mise à l'écart ; « 1 mis de côté » sur la fiche ; sur une vente ordinaire non encaissée, le champ est refusé avec « Déclarez un retour complémentaire » |
| RET-17b | Après RET-17 (lot 5) : Produits, « Ajuster le stock » du même produit au même site | Avertissement « Marchandise mise de côté à la suite d'un retour » avec la vente et le retour ; l'ajustement reste possible |
| RET-18 | Application pro : nouveau transfert avec le véhicule de RET-01 | Raison affichée sous le véhicule, création refusée |
| RET-19 | Ouvrir une vente retournée avant le déploiement ; choisir son véhicule pour une nouvelle vente | Retour « Réceptionné », stock et facture inchangés ; aucun blocage |

## Conséquences

- Le stock de l'agence ne reflète plus une simple déclaration ; la marchandise en attente reste
  hors stock jusqu'à son constat.
- Un retour oublié immobilise le véhicule : la réception devient une tâche quotidienne de l'agence.
- Les pertes en route et les quantités restées chez le client deviennent mesurables (aujourd'hui
  invisibles, la déclaration valait réception).
- Tant que l'ADR distinct n'est pas codé, un suivi « à suivre » ne peut pas être traité : il
  reste ouvert, visible sur la fiche, sans bloquer la commande ni le véhicule.
- La marchandise mise de côté reste hors stock jusqu'à une procédure financière adaptée ; sa
  bonne conservation à l'agence relève d'une consigne, pas d'un contrôle du système.
- Les retours non réceptionnés et les suivis ne sont pas listés au niveau de l'organisation (liste
  prévue plus tard).

## Alternatives écartées

- **Tout à la réception (facture, commission, stock)** : le client paierait une marchandise refusée
  tant qu'elle n'est pas revenue, et l'encaissement fermerait la fenêtre du retour.
- **Annulation libre de la déclaration** : modifierait facture, commission et comptabilité sans
  contrôle ni trace commerciale.
- **Hausse automatique de facture à la réception** (« restée chez le client », « refus annulé ») :
  un agent modifierait une facture parfois déjà encaissée.
- **Réception bloquée tant que l'écart financier n'est pas décidé** : immobiliserait le véhicule
  pour un litige commercial, sans issue pour les ventes que l'ADR 0043 ne couvre pas.
- **Clôture bloquée par un suivi commercial ouvert** (version 2) : sans outil de traitement, les
  commandes concernées resteraient « Livrées » indéfiniment et fausseraient les indicateurs.
- **Ajustement manuel du stock pour l'excédent revenu** : contournerait le contrôle physique que
  cet ADR instaure.
- **Rétablissement dans un lot 5 de l'ADR 0082** : mêlerait la sécurisation du stock et une
  évolution financière (facture, comptabilité, commissions, cashback).
- **Réutiliser le journal des écarts de l'ADR 0081** (`ecarts_saisies`, un motif par ligne) : les
  catégories, le sens du stock et la confirmation diffèrent ; seule la vérification du véhicule est
  partagée.
- **Permission accordée à aucun rôle** : véhicules bloqués sans personne pour les libérer au
  déploiement.
- **Dérogation par rôle** : contraire à la règle « aucune dispense liée à un rôle ».

## Arbitrages

Tous les arbitrages sont tranchés (25 et 26/12/2026). Le dernier point ouvert (ajustement manuel
pendant une mise à l'écart) est résolu par l'avertissement RETREC-024, en lot 5.
