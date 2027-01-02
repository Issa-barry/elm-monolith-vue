# ADR 0081 — Écarts de quantités logistiques : qualification, motifs, journal et régularisation

- **Date** : 2026-12-15
- **Statut** : **accepté, en partie codé** — décisions D1 à D18 validées par le propriétaire du
  produit le 15/12/2026. Codé le 15/12/2026, non déployé : qualification, plafonds, journal,
  remplacement et annulation, excédent par l'API, retour après réception (D18), écrans sans type
  modifiable. Sortie des pertes au chargement et leur annulation (section 8) codées le
  18/12/2026. Décisions de régularisation, compensation, blocage de l'invalidation (REGUL-006,
  tranché le 18/12/2026 : aussi après un retour régularisé) et permissions codés le 18/12/2026.
  Fenêtre de saisie commune aux quatre étapes (répartition entre motifs, excédent sur le web) codée
  le 18/12/2026. Applications mobiles (motifs fournis par le serveur, répartition, excédent) et
  contrôle strict de l'API codés le 19/12/2026 : réglage désactivé par défaut, à activer après
  vérification de l'usage réel (cf. « Activer le contrôle strict » dans
  [ecarts-logistiques.md](../ecarts-logistiques.md)). Les ADR et documents existants ne sont
  modifiés qu'avec le lot de code qui change le comportement qu'ils décrivent. **D2 révisée le
  17/12/2026** par le propriétaire du produit : la réception d'une vente n'est plus plafonnée au
  chargé (section 3). **D8 et ECLOG-005 révisées le 20/12/2026** par le propriétaire du produit :
  un seul motif par ligne, sans commentaire par ligne ni commentaire obligatoire pour « Autre », et
  un commentaire général facultatif par opération (section 4) ; codé sur le web, les deux
  applications et le serveur. **Surplus décidé à la réception, révision du 20/12/2026** par le
  propriétaire du produit (section 12) : ECLOG-010 et ECLOG-013 révisées, REGUL-007 révisée pour
  les surplus, REGUL-002 conservée ; codé sur le serveur, le web et l'application pro (réception),
  non déployé. **Révision du 21/12/2026** : un surplus non régularisé bloque le véhicule, jamais
  l'encaissement (R10 remplacée par R12). **Révision du 31/12/2026** : le chargement d'un transfert
  est refusé quand toutes les quantités chargées sont à zéro, sans annulation automatique
  (ECLOG-015) ; zéro reste permis ligne par ligne. **Révision du 02/01/2027**
  ([ADR 0084](0084-circuit-unique-de-transfert-entre-sites.md), lot 1) : toute part à régulariser en
  attente bloque la clôture (REGUL-007) ; une compensation ramène un transfert clôturé à
  « Réceptionné » et contrôle la valeur du stock (REGUL-005).
- **Périmètre** : chargement et réception des ventes (distribution, Grossiste livré) et des
  transferts logistiques — cf. [ecarts-logistiques.md](../ecarts-logistiques.md)
- **Remplacera en partie, une fois codé** :
  [ADR 0029](0029-retour-au-site-source-sur-transfert-logistique.md) (A1, surplus permis ; A2,
  invalidation toujours permise ; retour après réception selon D18),
  [ADR 0032](0032-signalement-ecarts-reception-transfert.md) (point 2, casse comptée comme reçue),
  [ADR 0074](0074-saisie-explicite-des-quantites.md) (SAISIE-003, type d'écart prérempli et
  modifiable)
- **Complète** : [ADR 0019](0019-precommande-vente-avec-acompte-et-reservation.md) (R15, quantité
  préparée), [ADR 0077](0077-changement-de-destination-d-un-transfert.md) (verrou de réception)
- **Coordination** : [ADR 0079](0079-moteur-commun-de-stock-et-sorties.md) (proposé), section 11

## Contexte

Quatre fenêtres saisissent des quantités avec un écart : chargement d'une vente, réception d'une
vente, chargement d'un transfert, réception d'un transfert. Les règles de saisie sont déjà communes
(ADR 0074, `App\Support\Stock\SaisieQuantites`). L'audit du 15/12/2026 a relevé :

- le **type d'écart** est choisi par l'utilisateur et jamais comparé aux quantités ; il mélange le
  sens (Conforme, Surplus, Manquant) et la cause (Casse, Perte) ;
- un **surplus à la réception d'une vente** est facturé et commissionné sans être sorti du stock
  (540 chargés, 560 acceptés : facture et commission sur 560, stock diminué de 540) ;
- un **surplus à la réception d'un transfert** entre en stock à destination sans sortie
  correspondante à la source ;
- une **casse déclarée sans écart** (ADR 0032) entre en stock à destination comme marchandise saine ;
- une **casse constatée au chargement** reste dans le stock disponible du site source ;
- le motif est un texte libre, un seul par ligne ; une réception invalidée **écrase** le type et le
  motif de la précédente ;
- aucun mécanisme ne relie à son transfert la correction d'une marchandise trouvée en trop ou
  restée au site source ;
- après la réception, un retour au site source (ADR 0029) porte sur chargé − reçu − retourné, donc
  aussi sur la marchandise cassée : il la remettrait en stock au site source comme marchandise saine.

## Décision

### 1. Sens de l'écart calculé par le serveur

Écart = quantité saisie − quantité de référence ; 0 → **Conforme**, > 0 → **Surplus**,
< 0 → **Manquant**. Références : quantité demandée (chargement), chargée − revenue au site source
(réception d'un transfert, ADR 0029), chargée (réception d'une vente). Le sens envoyé par un client
est ignoré. Les valeurs historiques `casse` et `perte` restent lisibles, plus jamais écrites.

### 2. Quantité reçue = marchandise en bon état (D1)

À la réception, la quantité saisie ne compte que la marchandise saine. Une casse ou une perte est un
manquant qualifié par son motif ; elle n'entre jamais dans le stock à destination.

### 3. Plafonds (D2, D3, D5)

| Étape | Plafond de la quantité saisie |
|---|---|
| Chargement d'une précommande | quantité préparée (R15, inchangé) |
| Réception d'une vente | aucun (D2 révisée le 17/12/2026) |
| Réception d'un transfert | quantité chargée − quantité revenue au site source |

Au-delà, l'excédent physique d'un transfert se déclare à part (section 6).

**D2 révisée le 17/12/2026.** La décision du 15/12/2026 plafonnait la réception d'une vente au
chargé. Cas réel : 500 chargés, 600 présents chez le client, qui les veut tous ; le plafond
empêchait de constater la vente réelle. Désormais :

- la quantité acceptée peut dépasser le chargé net des retours ; le sens reste calculé (Surplus) ;
- le surplus est qualifié par un motif, comme tout écart : Erreur de chargement (chargé plus que
  déclaré), Erreur de comptage ou Autre ;
- la facture et la commission portent sur la quantité acceptée (règle existante des ventes à
  réception explicite) ;
- le surplus **sort du stock du site de la commande à la validation de la réception**, dans sa
  transaction, rattaché à la ligne de vente comme la sortie du chargement : une marchandise vendue
  n'est jamais laissée en stock, aucune entrée ni stock fictif n'est créé, et l'annulation
  exceptionnelle contre-passe les deux sorties ensemble ;
- la sortie suit le même contrôle de disponibilité et la même politique de vente sans stock qu'au
  chargement : sans stock disponible suffisant, la réception est refusée et le stock se corrige
  d'abord par un ajustement d'inventaire.

La réception d'un transfert reste plafonnée (D3, inchangée).

### 4. Motifs et commentaire général (D4, D8 révisée, D15, ECLOG-005 révisée)

- Les motifs sont une liste définie dans le code, filtrée selon l'étape et le sens.
- **Un seul motif choisi par ligne (D8 révisée le 20/12/2026)** : il couvre toute la valeur absolue
  de l'écart à qualifier. Ni « Ajouter un motif », ni répartition manuelle. Le serveur refuse
  systématiquement plusieurs motifs choisis sur une ligne (`ecarts` accepte au plus un élément ;
  message « Un seul motif par ligne »), y compris venant d'une ancienne application ou d'un client
  modifié. Le contrat garde la liste `ecarts[]` pour rester compatible.
- **Parts posées par le serveur** : elles ne comptent pas comme motif choisi et s'ajoutent au motif
  de la ligne. Précommande : la part « demandée − préparée » est créée avec le motif **Non préparé
  (précommande)**, non modifiable ; l'utilisateur qualifie le reste (préparé − chargé) d'un seul
  motif. Réception d'un transfert : l'excédent déclaré à part crée la part **Excédent constaté**
  (section 6). Aucune des parts « Non préparé » n'est une perte physique.
- **Aucun commentaire par ligne (ECLOG-005 révisée le 20/12/2026)** : le motif suffit, « Autre »
  compris. Un commentaire encore envoyé par une ancienne application sur un motif est accepté et
  conservé sur sa part.
- **Commentaire général** : un seul champ facultatif par opération (chargement ou réception), en bas
  de la fenêtre, après les lignes ; 500 caractères au plus. Il est enregistré dans la trace
  d'activité de l'étape (`details.commentaire` du journal de la vente ou du transfert), absent s'il
  est vide, et ne remplace jamais la qualification : motif, quantité, produit et étape restent sur
  chaque part. Le commentaire d'un excédent reste distinct, sur la part de l'excédent.
- **Historique** : les répartitions et commentaires enregistrés avant le 20/12/2026 ne sont ni
  modifiés ni supprimés, et restent affichés tels quels.

### 5. Traitement déduit du motif et de l'étape

| Traitement | Signification | Effet sur le stock |
|---|---|---|
| **Perte** | marchandise physiquement perdue ou inutilisable | au chargement : sortie au site source ; à la réception : aucun mouvement (déjà sortie au départ) |
| **Documenté** | écart expliqué, sans perte physique | aucun mouvement |
| **À régulariser** | marchandise physiquement présente dont la place dans le stock reste à décider | aucun mouvement avant la décision (section 6) |

L'utilisateur ne choisit jamais le traitement. La correspondance motif × étape × traitement est
dans [ecarts-logistiques.md](../ecarts-logistiques.md).

### 6. Régularisation rattachée au transfert (D6, D10, D13, D14, D16)

- Concerne les parts « À régulariser » d'un transfert : excédent constaté, erreur de chargement
  (marchandise restée au site source), et marchandise ramenée au site source après la réception
  (D18).
- Un excédent reste **hors stock** jusqu'à la décision (D16) : il ne touche ni le stock physique,
  ni le disponible, ni les réservations, ni le PDV.
- Possible **seulement après l'accord** de la réception (manuel ou automatique).
- Décisions, chacune atomique, justifiée et rattachée à la part d'écart :

| Décision | Mouvements |
|---|---|
| Excédent — provenance du site source confirmée | sortie au site source + entrée à destination |
| Excédent — provenance inconnue (permission distincte, commentaire obligatoire) | entrée à destination |
| Erreur de chargement — retrouvé au site source | entrée au site source |
| Classer sans suite (commentaire obligatoire) | aucun |

- **Retour après la réception (D18)** : il reste possible, mais seulement sur les parts « Erreur de
  chargement » ou « Ramené au site source » encore en attente, et il vaut décision de
  régularisation, tracée au journal. Une marchandise déclarée cassée, perdue ou dont l'écart est
  seulement documenté ne revient jamais en stock par un retour. Le retour pendant la livraison
  (TRANSIT) ne change pas.
- Une même quantité n'est jamais régularisée deux fois : la quantité d'une décision, retour compris,
  ne dépasse pas la quantité de la part encore en attente, relue sous le verrou du transfert (déjà
  pris par la réception, le retour et l'invalidation) ; chaque mouvement a pour origine sa décision
  (index unique des mouvements).
- Une décision n'est jamais modifiée : on l'**annule par compensation** (contre-mouvements,
  décision d'annulation tracée), puis une nouvelle décision peut être prise. Toute correction
  ultérieure passe par une compensation.
- Une réception dont une décision avec mouvement n'est pas compensée **ne peut pas être
  invalidée**.
- Une régularisation ne génère ni ne modifie aucune commission.

### 7. Journal des écarts

Trois tables ; aucune ligne n'est supprimée ni réécrite (seuls les champs d'annulation sont
renseignés, une fois) :

- `ecarts_saisies` : une ligne par ligne d'opération, étape et passage (quantités, sens, auteur,
  équipe, véhicule, sites) ; statut actif, remplacé (réception invalidée) ou annulé (annulation
  exceptionnelle) ;
- `ecarts_repartitions` : une ligne par motif (quantité, commentaire, traitement, mouvement de
  perte éventuel, statut de régularisation) ;
- `ecarts_regularisations` : une ligne par décision, compensations comprises.

Le journal est écrit à la **validation** de l'étape, dans sa transaction, sur le web comme par
l'API. Les colonnes actuelles des lignes (`type_ecart`, `ecart_type`, `type_ecart_reception`,
motifs) restent remplies avec le sens calculé et un résumé des motifs, pour les écrans, les
notifications, Stat-Écarts et l'API existants.

### 8. Annulation exceptionnelle d'une vente (D11)

Les sorties « perte » du chargement sont annulées avec les autres sorties de la commande, dans la
même transaction ; les saisies passent au statut annulé. L'annulation d'un mouvement est
idempotente (`annule_par_id`) : aucune double réintégration.

### 9. Permissions

- Déclarer un écart : les contrôles actuels de l'étape, inchangés (policies de vente et de
  transfert, site de l'utilisateur).
- Consulter : droit de lecture actuel de l'opération.
- Trois permissions nouvelles et indépendantes, sans permission implicite ni dispense de rôle :
  `logistique.regulariser_ecarts`, `logistique.regulariser_ecarts_sans_provenance`,
  `logistique.annuler_regularisation`. L'utilisateur doit en plus couvrir chaque site dont le stock
  bouge (affecté au site, ou agissant sur toutes les agences). Préréglage : rôle `admin_entreprise`
  seul (18/12/2026).

### 10. Commissions

Aucune règle de calcul ne change. Effets mécaniques : avec le déclencheur « réception effectuée »
(défaut des transferts), la commission porte sur la quantité reçue en bon état ; la réception d'une
vente commissionne la quantité acceptée, surplus compris, qui est sortie du stock (D2 révisée) ;
une régularisation ne touche aucune commission.

### 11. Coordination avec l'ADR 0079 (D17)

La qualification (sens, motifs, répartition, journal) est conçue comme un mécanisme réutilisable,
indépendant du `TransfertLogistique`. Si l'ADR 0079 est accepté, son transfert de stock (STK-032)
l'utilise au lieu d'une règle propre ; s'il ne l'est pas, rien ne change ici. Cet ADR ne dépend
d'aucune décision de l'ADR 0079 : les mouvements créés passent par
`MouvementStockService::appliquer()` et seront valorisés si le CUMP (STK-022) est retenu.

Le CUMP retenu (P-VAL), les décisions de régularisation reçoivent ces natures (18/12/2026) :
provenance du site source confirmée = transfert, nature (c) ; retrouvé au site source = retour
d'une partie de la sortie au départ, nature (b), comme le retour après la réception (D18) ;
provenance inconnue = nature (d), comme un ajustement ; compensation = contre-mouvement, nature (b),
y compris pour un retour au site source (valeur unitaire de l'entrée du retour). Détail :
[ecarts-logistiques.md](../ecarts-logistiques.md#mise-en-œuvre-de-la-régularisation-18122026).

### 12. Surplus décidé à la réception (révision du 20/12/2026)

Constat : à la réception d'un transfert, la marchandise en trop se déclarait dans un second champ
(« Déclarer un excédent ») alors que le reçu restait plafonné au chargé. Deux saisies pour une
même réalité, et une décision prise plus tard, loin du terrain. Décisions du propriétaire du
produit :

- **R1** — Réception d'un transfert : la quantité reçue peut dépasser le chargé net des retours. Le
  surplus = reçu − chargé net est calculé, jamais ressaisi. Plus de « Déclarer un excédent ». La
  quantité de la ligne, l'entrée en stock et les commissions restent sur le chargé net : le
  surplus est hors stock (ni physique, ni disponible, ni réservations) jusqu'à sa régularisation.
- **R2** — Motifs d'un surplus de transfert : ceux de la vente (Erreur de chargement, Erreur de
  comptage, Autre). « Excédent constaté » reste posé par le serveur pour une ancienne application
  qui envoie encore `quantite_excedent`. Un surplus envoyé deux fois (dans le reçu et en
  excédent) est refusé.
- **R3** — Seconde étape, seulement s'il y a un surplus : son traitement. Transfert : Conserver à
  destination (sortie au site source + entrée à destination), Retourner au site source (aucun
  mouvement : pour le système, la marchandise n'a jamais quitté la source ; arrivée à confirmer),
  Classer sans suite (justification obligatoire). Pas de « provenance inconnue » à la réception :
  elle reste une décision de la fiche.
- **R4** — Le choix du réceptionnaire n'est qu'une proposition (REGUL-002 conservée : aucune
  décision avant l'accord). L'approbation de la réception est une seule action : accord, puis
  exécution des propositions, que le responsable peut modifier, dans la même transaction et sous
  le même verrou. Avec l'approbation automatique, elles s'exécutent à la réception.
- **R5** — Permissions inchangées : la proposition n'est exécutée que si l'approbateur a
  `logistique.regulariser_ecarts` et couvre les sites concernés ; sinon elle reste dans « Écarts à
  régulariser ».
- **R6** — Stock du site source insuffisant pour « Conserver » (REGUL-004) : la réception est
  approuvée, ce surplus reste en attente, avec un message.
- **R7** — Retour : la part passe « Retour en cours » ; « Confirmer l'arrivée » sur la fiche du
  transfert (`logistique.enregistrer_retour` et site source couvert) la régularise. Trace seule,
  aucun mouvement ; une confirmation ne se fait qu'une fois.
- **R8** — REGUL-007 révisée pour les surplus seulement : la clôture d'un transfert attend que tous
  ses surplus soient traités (retour en cours compris) ; le versement des commissions n'est pas
  bloqué ; la clôture se fait d'elle-même au dernier surplus traité si les commissions sont
  versées.
- **R9** — Réception d'une vente : un surplus est **accepté** par le client (ECLOG-013 inchangée :
  facturé, commissionné, sorti du stock) ou **refusé** : ni livré, ni facturé, ni sorti du stock ;
  son retour au site est décidé à la réception (aucune approbation pour une vente) et son arrivée se
  confirme sur la fiche de la vente (`ventes.enregistrer_retour`). Sans traitement envoyé (ancienne
  application), le surplus reste accepté.
- **R10** (remplacée le 21/12/2026, avant tout déploiement) — L'encaissement devait être refusé tant
  qu'un surplus n'était pas régularisé. Le propriétaire du produit y renonce : l'encaissement, la
  facturation et les commissions suivent leur cours normal ; c'est le **véhicule** qui est bloqué
  (R12).
- **R11** — L'application pro (réception de transfert) suit les mêmes règles ; le serveur accepte
  toujours l'ancien format (`quantite_excedent`).
- **R12** (21/12/2026) — Un véhicule dont un surplus de réception n'est pas régularisé (en attente ou
  retour en cours) ne prépare aucun nouveau chargement : création et modification d'un transfert,
  d'une vente ou d'une précommande avec ce véhicule, passage d'une précommande en livraison, vente au
  comptoir, et démarrage d'un chargement déjà préparé (web et application livreur). Même
  fonctionnement que les factures impayées : le véhicule reste visible et sélectionnable, le message
  nomme l'opération à régulariser, le serveur refuse. Le blocage porte sur ce véhicule seulement, vaut
  aussi pour un surplus de vente refusé par le client, ne dépend d'aucun réglage ni dérogation, et
  tombe avec le dernier surplus traité. Une marchandise déjà en chargement ou en route n'est pas
  arrêtée. Aucun indicateur n'est stocké : l'état se lit dans le journal des écarts, il ne peut donc
  pas rester bloqué par erreur. **Confirmé le 21/12/2026** par le propriétaire du produit : un surplus
  refusé par le client bloque le véhicule jusqu'à l'arrivée confirmée à l'agence, sans mouvement de
  stock (la marchandise n'en était jamais sortie) ; un chargement déjà commencé peut partir. Les
  surplus déjà en attente bloquent dès le déploiement : les identifier avant
  ([requête](../ecarts-logistiques.md#avant-le-déploiement--véhicules-qui-seront-bloqués)).

Modèle : parts `est_excedent`, `traitement_propose`, `traitement_propose_commentaire` ; décision
« Surplus retourné au site source » (`retour_surplus`) avec `arrivee_confirmee_at` /
`arrivee_confirmee_par_id`, seuls champs modifiables une fois ; statut de part `retour_en_cours`
(migration `2026_12_20_100000_add_surplus_reception_to_ecarts_tables`, non destructive, qui marque
les anciens excédents). Services : `SurplusReceptionService` (transferts), `SurplusVenteService`
(ventes) et `BlocageSurplusVehiculeService` (R12).

## Conséquences

- Les équipes doivent être prévenues : la casse se déduit de la quantité reçue ; un transfert ne
  peut plus être réceptionné au-delà du chargé ; la commission des transferts baisse des packs
  cassés ; une vente peut être réceptionnée au-delà du chargé, avec un motif, et ce surplus sort
  du stock de l'agence.
- Migration : trois tables nouvelles ; aucune reprise de données, aucune colonne supprimée.
  `MouvementStockMotifService` classe les pertes de chargement sous Casse ou Perte (carte « Pertes
  et casses » de Stat-Stock) et les régularisations sous une nouvelle clé « Écart logistique ».
- Stat-Écarts et Stat-Stock : plus aucun surplus de réception pour les transferts réceptionnés
  après le déploiement ; les excédents se lisent dans le journal.
- Les écarts antérieurs ne sont pas repris dans le journal ; ils restent lisibles sur les lignes.
- API mobile : compatibilité ascendante ; contrôle strict activé par un réglage après la mise à
  jour des téléphones, comme pour l'ADR 0077 (`LOGISTIQUE_ECARTS_API_STRICTS`, code de refus
  `application_a_mettre_a_jour`). Le détail d'un transfert fournit les motifs, références et
  plafonds : les applications ne recopient aucune règle.

## Alternatives écartées

- **Encaissement refusé tant qu'un surplus n'est pas régularisé** (R10, 20/12/2026) : retardait une
  recette due par le client pour un problème de marchandise ; remplacé le 21/12/2026 par le blocage du
  véhicule.
- **Bloquer toute l'agence, ou retirer le véhicule des listes** : les autres véhicules doivent
  continuer à travailler, et l'agent doit savoir pourquoi celui-ci est refusé.
- **Type d'écart choisi par l'utilisateur, contrôlé par le serveur** : saisie inutile, le sens se
  déduit des quantités.
- **Répartition d'un écart entre plusieurs motifs** (D8 du 15/12/2026, codée puis retirée le
  20/12/2026) : saisie trop longue et source d'erreurs en livraison ; l'écart prend un seul motif et
  la précision passe par le commentaire général.
- **Commentaire obligatoire avec « Autre »** (ECLOG-005 du 15/12/2026, retiré le 20/12/2026) :
  bloquait la validation sans apporter de qualification exploitable ; remplacé par le commentaire
  général facultatif.
- **Commentaire libre sur chaque ligne** : dispersait l'information et alourdissait la fenêtre.
- **Quatre colonnes de motif sur les lignes** : ne gardent ni l'historique des réceptions
  invalidées, ni la répartition, ni les régularisations.
- **Sortie « perte » à la réception** : la marchandise est déjà sortie au départ ; elle serait
  retirée deux fois.
- **Excédent en stock sous réservation de quarantaine** (D16, option B) : crée du stock physique
  sans origine et mélange quarantaine et commandes dans le « réservé » affiché.
- **Deux ajustements manuels indépendants pour un excédent** : aucun lien avec le transfert.
- **Service unique pilotant chargements et réceptions** : mélange les conséquences de stock, de
  facture et de commission ; chaque processus garde son service.
- **Liste de motifs paramétrable par organisation** : les codes servent de clé aux statistiques.
- **Brouillon de motifs enregistré par l'API avant la validation** : obligerait à réécrire le
  journal ; les motifs sont envoyés avec la validation.
- **Plus aucun retour après la réception** (D18, option B) : retire un geste opérationnel utile
  quand la marchandise revient réellement au site source.
- **Surplus de vente sans mouvement de stock, marqué « inventaire à faire »** (D2 révisée) :
  reproduit le défaut relevé par l'audit (marchandise facturée restée en stock).
- **Surplus de vente refusé, à vendre par une seconde commande** (D2 initiale) : impose une saisie
  artificielle chez le client et laisse la première commande fausse.
