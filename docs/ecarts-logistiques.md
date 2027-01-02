# Écarts de quantités logistiques

> **Statut** : en partie développé, pas encore déployé (voir « Mise en œuvre ») · **Dernière
> vérification** : 21/12/2026 (véhicule bloqué par un surplus), d'après
> `App\Support\Stock\Ecarts`, `JournalEcartsService`, `RegularisationEcartsService`,
> `SurplusReceptionService`, `SurplusVenteService`, `BlocageSurplusVehiculeService` et
> `tests/Feature/Stock/{JournalEcarts,EcartsVente,EcartsTransfert,RegularisationEcartsTransfert,SurplusReceptionTransfert,SurplusReceptionVente,BlocageSurplusVehicule}Test.php`

Ce document décrit comment un écart de quantité est constaté, qualifié, tracé et régularisé au
chargement et à la réception. Décision et raisons :
[ADR 0081](adr/0081-ecarts-de-quantites-logistiques.md). Les règles de saisie communes (quantité
obligatoire, verrou) restent celles de [saisie-quantites.md](saisie-quantites.md).

## Mise en œuvre

| Partie | État au 15/12/2026 |
|---|---|
| Sens calculé, plafonds, un seul motif par ligne, commentaire général facultatif (ECLOG-001 à 007, D8 et ECLOG-005 révisées le 20/12/2026) | en place sur les quatre étapes, web et API |
| Surplus accepté à la réception d'une vente, sorti du stock (ECLOG-013, D2 révisée le 17/12/2026) | en place |
| Surplus refusé à la réception d'une vente, arrivée confirmée sur la fiche (ECLOG-013 révisée, 20/12/2026) | codé, non déployé, web |
| Véhicule bloqué pour tout nouveau chargement tant qu'un surplus n'est pas régularisé ; l'encaissement reste possible (ECLOG-014 révisée, 21/12/2026) | codé, non déployé : web, API et `elm-mobile-pro` (raison affichée dès la sélection du véhicule) ; `elm-mobile-client` affiche le refus du serveur au démarrage du chargement |
| Départ d'un transfert refusé quand toutes les quantités chargées sont à zéro (ECLOG-015, 31/12/2026) | codé, non déployé : web et API ; `elm-mobile-client` affiche le refus du serveur |
| Ancienne saisie (type + motif libre) | acceptée, convertie et tracée tant que le contrôle strict est désactivé ; le type n'est jamais cru |
| Journal : saisies, répartitions, remplacement à l'invalidation, annulation exceptionnelle (JOURNAL-001 à 003, 005) | en place |
| Trace des étapes au journal d'activité et à l'historique, ventes et transferts (JOURNAL-006, 17/12/2026) | en place |
| Surplus d'un transfert saisi dans le reçu, traitement proposé à la réception et exécuté à l'approbation (ECLOG-010 révisée, REGUL-011 à 013, 20/12/2026) | codé, non déployé : web, API et `elm-mobile-pro` ; l'excédent déclaré à part reste accepté de l'API (anciennes applications) |
| Retour après la réception limité aux parts à régulariser, tracé comme décision (REGUL-009, REGUL-010) | en place |
| Écrans : type affiché en lecture seule, un seul motif choisi dans la liste de l'étape et du sens, commentaire général en bas | en place sur les quatre étapes, dans une fenêtre commune (18/12/2026, revue le 20/12/2026, voir « Écran de saisie ») |
| Sortie automatique des pertes au chargement (ECLOG-008) et leur annulation (D11) | en place (18/12/2026), ventes et transferts, web et API |
| Décisions de régularisation de la fiche du transfert, compensation, blocage de l'invalidation (REGUL-001 à 008), permissions | en place (18/12/2026), web seulement |
| Applications mobiles : motifs du serveur, un seul motif par ligne, commentaire général, excédent à la réception (lot 6 du 19/12/2026, alignées le 20/12/2026) | codé : `elm-mobile-pro` (réception), `elm-mobile-client` (chargement) ; à publier |
| Contrôle strict de l'API activé par un réglage (lot 6, 19/12/2026) | codé, **désactivé** par défaut ; à activer selon « Activer le contrôle strict » |

## Les quatre étapes

| Étape | Référence | Quantité saisie | Plafond | Stock à la validation |
|---|---|---|---|---|
| Chargement d'une vente ou distribution | demandée | chargée | préparée (précommande) et stock disponible | sortie du chargé ; sortie des pertes |
| Chargement d'un transfert | demandée | chargée | stock disponible du site source | sortie du chargé ; sortie des pertes |
| Réception d'un transfert | chargée − revenue au site source | reçue en bon état | aucun refus : au-delà de la référence, surplus hors stock (ECLOG-010) | entrée à destination du reçu, plafonné à la référence |
| Réception d'une vente | chargée (nette des retours) | reçue en bon état | aucun | manquant : aucun mouvement (décision du 30/08/2026) ; surplus accepté : sortie au site de la commande ; surplus refusé : aucun mouvement (ECLOG-013) |

## Règles

- **ECLOG-001** — Le serveur calcule le sens : saisie = référence → Conforme ; saisie > référence →
  Surplus ; saisie < référence → Manquant. L'écran affiche le même calcul pendant la saisie. Aucun
  sens n'est accepté du client.
- **ECLOG-002** — Une quantité reçue ou acceptée ne compte que la marchandise en bon état. Une casse
  constatée à la réception est un manquant de motif Casse.
- **ECLOG-003** — Une quantité au-delà du plafond de l'étape est refusée avec un message qui nomme
  l'article, la quantité saisie et le plafond. Exception (20/12/2026) : à la réception, une
  quantité au-delà de la référence n'est jamais refusée, c'est un surplus (ECLOG-010, ECLOG-013).
- **ECLOG-004** (D8 révisée le 20/12/2026) — Tout écart prend **un seul motif choisi**, permis
  pour l'étape et le sens, qui couvre toute la valeur absolue de l'écart à qualifier. Ni ajout d'un
  deuxième motif, ni répartition manuelle : le serveur refuse plusieurs motifs choisis sur une
  ligne (« Un seul motif par ligne »), y compris venant d'une ancienne application ou d'un client
  modifié. Les parts posées par le serveur (Non préparé de la précommande, Excédent constaté) ne
  comptent pas comme motif choisi. Une ligne conforme n'a aucun motif.
- **ECLOG-005** (révisée le 20/12/2026) — Aucun commentaire par ligne : le motif suffit, « Autre »
  compris. Un **commentaire général** facultatif par opération (chargement ou réception, 500
  caractères au plus) est enregistré dans la trace d'activité de l'étape, absent s'il est vide ; il
  ne remplace jamais la qualification. Le commentaire d'un excédent reste distinct. Un commentaire
  encore envoyé sur un motif par une ancienne application est accepté et conservé sur sa part.
  Les répartitions et commentaires enregistrés avant le 20/12/2026 restent tels quels.
- **ECLOG-006** — Précommande : la part demandée − préparée est créée par le serveur avec le motif
  « Non préparé (précommande) », non modifiable ; l'utilisateur qualifie le reste. Exemple :
  540 demandés, 500 préparés, 490 chargés → 40 Non préparé (précommande) + 10 à qualifier.
- **ECLOG-007** — Le traitement (perte, documenté, à régulariser) est déduit du motif et de l'étape,
  jamais choisi.
- **ECLOG-008** — Au chargement, une part traitée en perte sort du stock du site source. Le contrôle
  de disponibilité porte sur chargé + pertes. Le réglage « ventes sans stock » s'applique aux ventes,
  jamais aux transferts. Mise en œuvre (18/12/2026, `App\Services\Stock\PertesChargementService`) :
  une sortie par part en perte, dans la transaction du chargement, rattachée à la part du journal
  (`source_type` = `EcartRepartition`), avec le motif de stock **Casse** (Casse, Détérioration) ou
  **Perte** (Perte) : l'historique du stock affiche « Casse au chargement — référence » et Stat-Stock
  la compte dans « Pertes et casses ». Sans stock suffisant pour chargé + pertes, le chargement est
  refusé, rien n'est écrit, et le message le rappelle. Un produit sans gestion de stock ne sort
  rien. Exemple : 540 demandés, 500 chargés, 30 Casse + 10 Capacité du véhicule → 530 sortent du
  stock (500 + 30), la part documentée reste au dépôt.
- **ECLOG-009** — À la réception, une perte ne crée aucun mouvement : la marchandise est sortie au
  départ.
- **ECLOG-010** (révisée le 20/12/2026) — À la réception d'un transfert, la quantité reçue peut
  dépasser le chargé net des retours. Le surplus (reçu − chargé net) est calculé, jamais ressaisi :
  il prend un motif de la liste des surplus (Erreur de chargement, Erreur de comptage, Autre) et un
  traitement proposé (REGUL-011). La quantité de la ligne, l'entrée en stock et les commissions
  restent sur le chargé net : le surplus reste hors stock jusqu'à sa régularisation (ni stock
  physique, ni disponible, ni réservations, ni PDV). Une ancienne application qui déclare encore
  un excédent à part (`quantite_excedent`) reste acceptée : part « Excédent constaté », sans
  proposition. Un surplus envoyé à la fois dans le reçu et en excédent est refusé. Exemple : 10
  chargés, 3 revenus au site source, 8 reçus → 7 en stock à destination, 1 en surplus.
- **ECLOG-011** — Les écarts sont enregistrés au journal dans la même transaction que la validation
  de l'étape ; si l'étape est refusée, rien n'est enregistré (SAISIE-005).
- **ECLOG-012** — Par l'API, les quantités peuvent être enregistrées avant la validation (brouillon
  existant) ; les motifs sont envoyés avec la validation (`confirmer-depart`, `valider-reception`)
  et le journal est écrit à ce moment.
- **ECLOG-013** — À la réception d'une vente, le client peut accepter plus que le chargé net des
  retours (D2 révisée le 17/12/2026). Le surplus exige un motif (Erreur de chargement, Erreur de
  comptage, Autre) ; la facture et la commission portent sur la quantité acceptée ; le surplus
  sort du stock du site de la commande dans la transaction de la réception, rattaché à la ligne
  de vente (l'annulation exceptionnelle le réintègre avec la sortie du chargement). Même contrôle
  de disponibilité et même politique de vente sans stock qu'au chargement : sans stock suffisant,
  la réception est refusée. Exemple : 500 chargés, 600 acceptés → facture sur 600, 100 de plus
  sortis du stock, écart +100 au journal. Révisée le 20/12/2026 : à une seconde étape, le surplus
  est **accepté** (ce qui précède) ou **refusé** par le client. Refusé : la quantité livrée, la
  facture et la commission restent sur le chargé net, aucun mouvement de stock ; le surplus entre
  au journal à part avec son motif, son retour au site est décidé à la réception (« Retour en
  cours ») et son arrivée se confirme sur la fiche de la vente (`ventes.enregistrer_retour`), trace
  seule. Sans traitement envoyé (ancienne application), le surplus reste accepté.
- **ECLOG-014** (révisée le 21/12/2026) — Un véhicule dont un surplus de réception n'est pas régularisé
  ne prépare aucun nouveau chargement. Le surplus vient d'un transfert (en attente ou retour en
  cours) ou d'une vente (refusé par le client, arrivée non confirmée). Avant l'approbation de la
  réception, le véhicule est déjà bloqué, mais rien ne se régularise encore (REGUL-002).
  - **Contrôle commun** (26/12/2026, ADR 0082) : tous les points ci-dessous appellent
    `BlocageChargementVehiculeService`, qui assemble deux causes — le surplus non régularisé
    (`BlocageSurplusVehiculeService`) et le retour de vente déclaré mais pas encore réceptionné à
    l'agence (`BlocageRetourVehiculeService`, [retour-commande.md](retour-commande.md#réception-à-lagence-adr-0082)).
    Quand les deux existent, le message les nomme toutes les deux (« … De plus, ce véhicule a un
    retour de la vente VTE-… »).
  - **Refus serveur** (`BlocageChargementVehiculeService`, appelé sous le verrou du véhicule pour les
    ventes, au même endroit que le contrôle des impayés) : création et modification d'un transfert (web
    et application pro), d'une vente ou d'une précommande, passage d'une précommande en livraison,
    vente au comptoir ; puis de nouveau au démarrage du chargement d'un transfert (web et application
    livreur) ou d'une vente, car un surplus a pu apparaître depuis la création.
  - **Écran** : le véhicule reste dans les listes et sélectionnable ; dès sa sélection, la raison
    s'affiche et le bouton d'enregistrement est désactivé. Exemple : « Chargement impossible : ce
    véhicule possède un surplus provenant du transfert TRF-… qui n'a pas encore été régularisé.
    Veuillez régulariser cet écart avant de procéder à un nouveau chargement. » S'il y en a plusieurs,
    toutes les opérations sont nommées. L'application pro fait de même à la création d'un transfert :
    `GET /api/v1/backoffice/logistique/ressources` donne `blocage_surplus` (raison ou `null`) pour
    chaque véhicule. Ce champ informe seulement : la création est contrôlée à nouveau par le serveur.
  - **Déblocage** : automatique au dernier surplus traité (régularisé, classé sans suite ou arrivée
    confirmée).
  - **Non concernés** : les autres véhicules, l'encaissement, la facturation, les commissions, un
    chargement déjà commencé, le véhicule propre d'un client. Aucun réglage ni dérogation aux impayés
    ne lève ce blocage.
  - **Surplus refusé par le client** (confirmé le 21/12/2026) : le véhicule reste bloqué jusqu'à la
    confirmation d'arrivée à l'agence. Cette confirmation ne crée aucun mouvement : la marchandise
    refusée n'a jamais quitté le stock du système (le chargement n'a sorti que la quantité chargée),
    la réintégrer créerait un stock fictif. Le retour de livraison, réservé à la marchandise chargée
    et avant la réception, est refusé sur une vente réceptionnée : pas de double réintégration.
  - **Chargement déjà commencé** (confirmé le 21/12/2026) : il part normalement, même si un surplus
    apparaît entre-temps sur le même véhicule.
  - **Vente au comptoir** : la page affiche désormais les refus du serveur (elle n'avait aucun
    composant de message, tout refus y était invisible).

- **ECLOG-015** (31/12/2026) — Un transfert ne part jamais vide. Si toutes les quantités chargées sont
  à zéro, la validation du chargement est refusée, sur le web comme par l'API (`confirmer-depart`),
  avant toute demande de motif : « Aucune marchandise n'a été chargée. Vous ne pouvez pas valider le
  départ de ce transfert. Si aucun produit ne doit être transféré, veuillez annuler le transfert. »
  Rien n'est écrit (ni stock, ni journal des écarts, ni commission) et le transfert reste en
  chargement : il n'est jamais annulé automatiquement. Dès qu'une ligne est chargée, les autres
  peuvent rester à zéro, avec leur écart et leur motif. Une casse ou une perte constatée alors que
  rien ne part n'est donc pas enregistrée par le chargement : elle se déclare par un ajustement de
  stock. La règle ne s'applique ni aux ventes ni aux réceptions, où zéro partout reste accepté.
  Mise en œuvre : `TransfertLogistiqueService::exigerMarchandiseChargee()` ; parcours complet :
  `tests/e2e/logistique-chargement-vide.spec.ts`. Exemple : 10 et 10
  demandés ; 0 et 0 chargés → refusé ; 10 et 0 → départ, écart de -10 à motiver sur la seconde ligne.

## Écran de saisie

Une seule fenêtre sert aux quatre étapes (18/12/2026,
`resources/js/components/stock/SaisieQuantitesDialog.vue`) : chargement et réception d'une vente
ou d'une distribution, chargement et réception d'un transfert. Chaque étape garde ses quantités
de référence, son plafond, son adresse d'envoi et son service serveur ; le serveur refait tous
les contrôles.

- Chaque quantité est saisie (0 compris), jamais reprise d'une saisie antérieure ; l'écart et le
  type sont calculés pendant la saisie.
- **Colonnes** (20/12/2026) : produit, quantités de référence, quantité saisie, écart, type
  (calculé, lecture seule) et une seule liste de motifs par ligne, sans commentaire par ligne ni
  bouton « Ajouter un motif » (ECLOG-004). Le motif choisi couvre tout l'écart ; un changement de
  sens retire le motif devenu impossible. « Autre » ne demande aucun commentaire (ECLOG-005).
- **Commentaire général** : un seul champ facultatif, en bas de la fenêtre après les lignes,
  « Commentaire général (facultatif) », 500 caractères au plus ; envoyé avec la validation
  (`commentaire`) seulement s'il est renseigné, enregistré dans la trace d'activité de l'étape et
  affiché sous l'entrée du journal (« Commentaire : … »).
- **Longues listes** : sur tablette et ordinateur, l'en-tête du tableau reste visible et seule la
  liste des produits défile ; les boutons Annuler et Valider restent accessibles sans défiler.
- **Surplus à la réception** (20/12/2026) : la marchandise en trop se saisit dans la quantité
  reçue, sans champ à part. Le surplus est calculé et qualifié par son motif sur la ligne. S'il y
  en a un, la fenêtre a deux étapes (« Étape 1 sur 2 — Quantités reçues », puis « Traitement du
  surplus ») : « Suivant : traitement du surplus » remplace le bouton de validation, puis un bloc
  par ligne en surplus propose le traitement (boutons radio obligatoires) ; « Retour aux
  quantités » revient à la saisie. Transfert : Conserver à destination, Retourner au site source,
  Classer sans suite (justification obligatoire) ; simple proposition, exécutée à l'approbation.
  Vente : Accepté ou Refusé par le client. Corriger la quantité pour supprimer le surplus supprime
  la seconde étape et le traitement choisi. Sur l'application pro, le traitement se choisit sous
  la ligne, sans seconde étape.
- **Plafond** (ECLOG-003, 19/12/2026) : une quantité au-delà du plafond de l'étape n'est jamais
  ramenée en silence au plafond. Elle reste affichée, un message sur la ligne nomme le produit, la
  quantité saisie et le plafond avec son origine, et le bouton de validation reste désactivé.
  Exemple au chargement d'une précommande : « Bidon » : 510 saisis, au plus 500 autorisés (préparé
  500). Les réceptions n'ont plus de plafond bloquant (surplus).
- Une ligne conforme n'a qu'un champ de quantité : la liste des motifs reste fermée (« Aucun
  écart »).
- **Bouton de validation** (19/12/2026) : désactivé dès l'ouverture et tant qu'une ligne est
  incomplète ou incohérente (quantité vide, négative ou invalide ; écart sans motif ; quantité
  au-delà du plafond ; surplus sans traitement ou classement sans justification) ou, au chargement
  d'un transfert, que toutes les quantités sont à zéro (ECLOG-015, message affiché dans la fenêtre). Son infobulle
  donne la première raison. Une ligne conforme n'exige aucun motif. Ce contrôle reprend les règles
  du contrôle à l'envoi (`erreursSaisie`, `erreursTraitements`) ; le serveur reste seul juge.
- Sur téléphone (moins de 640 px), les lignes s'affichent en cartes et la fenêtre s'ouvre en bas
  de l'écran, pour les ventes comme pour les transferts.

## Motifs

| Motif | Sens | Chargement | Réception transfert | Réception vente |
|---|---|---|---|---|
| Casse | Manquant | Perte | Perte | Perte |
| Perte | Manquant | Perte | Perte | Perte |
| Détérioration | Manquant | Perte | Perte | Perte |
| Non préparé | Manquant | Documenté | — | — |
| Non préparé (précommande) — créé par le serveur | Manquant | Documenté | — | — |
| Capacité du véhicule | Manquant | Documenté | — | — |
| Stock physique insuffisant | Manquant | Documenté, inventaire à faire | — | — |
| Erreur de chargement | Manquant ; Surplus à la réception | — | À régulariser (surplus compris) | Manquant : documenté, inventaire à faire ; Surplus accepté : documenté, sorti du stock ; refusé : à régulariser (ECLOG-013) |
| Ramené au site source | Manquant | — | À régulariser | — |
| Refus du client | Manquant | — | — | Documenté |
| Erreur de préparation | Les deux | Documenté | — | — |
| Ajout demandé | Surplus | Documenté | — | — |
| Erreur de comptage | Les deux | Documenté | Manquant : documenté ; Surplus : à régulariser | Documenté ; surplus refusé : à régulariser |
| Excédent constaté — posé par le serveur pour une ancienne application | Au-delà du plafond | — | À régulariser | — |
| Autre | Les deux | Documenté | Manquant : documenté ; Surplus : à régulariser | Documenté ; surplus refusé : à régulariser |

Un surplus de réception de transfert est toujours à régulariser, quel que soit son motif.

- « Inventaire à faire » : la part est marquée dans le journal ; le stock du site est probablement
  faux (marchandise annoncée absente, ou marchandise sortie du système mais restée au dépôt).
  Aucune correction automatique, aucune notification en V1 ; la correction passe par l'ajustement
  d'inventaire existant.
- Pertes de chargement dans Stat-Stock : Casse et Détérioration sous le motif de stock Casse, Perte
  sous Perte (carte « Pertes et casses »).

## Régularisation des transferts

- **REGUL-001** — Les parts « À régulariser » apparaissent dans la section « Écarts à
  régulariser » de la fiche du transfert : produit, quantité, motif, commentaire, auteur du constat,
  équipe, véhicule, date, statut et décisions déjà prises.
- **REGUL-002** — Une décision n'est possible qu'après l'accord de la réception (manuel ou
  automatique). Une réception refusée n'est pas régularisable tant qu'un accord n'est pas donné.
- **REGUL-003** — Décisions :

| Décision | Applicable à | Mouvements | Permission |
|---|---|---|---|
| Provenance du site source confirmée | Excédent constaté | sortie au site source + entrée à destination | `logistique.regulariser_ecarts` |
| Provenance inconnue (commentaire obligatoire) | Excédent constaté | entrée à destination | `logistique.regulariser_ecarts_sans_provenance` |
| Retrouvé au site source | Erreur de chargement | entrée au site source | `logistique.regulariser_ecarts` |
| Surplus retourné au site source (20/12/2026) | Surplus de réception | aucun ; arrivée à confirmer (REGUL-013) | `logistique.regulariser_ecarts` |
| Classer sans suite (commentaire obligatoire) | Toute part à régulariser | aucun | `logistique.regulariser_ecarts` |

Les décisions de l'excédent (provenance confirmée ou inconnue, retour) s'appliquent à tout surplus
de réception, quel que soit son motif ; « Retrouvé au site source » et le retour au site source
(REGUL-009) ne s'appliquent jamais à un surplus.

- **REGUL-004** — « Provenance du site source confirmée » est refusée si le stock disponible du site
  source est insuffisant : l'inventaire de la source est à faire d'abord.
- **REGUL-005** — Une décision n'est jamais modifiée. Elle s'annule par **compensation**
  (`logistique.annuler_regularisation`, motif obligatoire) : contre-mouvements et décision
  d'annulation au journal ; la part redevient « en attente ». Une décision ne se compense qu'une
  fois ; une compensation ne se compense pas (une nouvelle décision se prend à la place). Les
  mouvements de la décision sont annulés par contre-mouvements (`annule_par_id`). Un retour au site
  source (REGUL-009) se compense aussi : sortie au site source rattachée à la compensation (l'entrée
  du retour reste au journal) et quantité retournée de la ligne diminuée d'autant. Une compensation
  qui retirerait du stock un site où la marchandise n'est plus disponible est refusée : le stock se
  corrige d'abord par un ajustement d'inventaire. **Révisée le 02/01/2027**
  ([ADR 0084](adr/0084-circuit-unique-de-transfert-entre-sites.md), TRL-030 à TRL-039) : la
  compensation ramène un transfert clôturé à « Réceptionné » ; l'écran présente avant confirmation
  l'effet sur le stock, la valeur et le coût moyen, et le véhicule qui sera de nouveau bloqué ; elle
  est refusée si la valeur du stock devenait négative ou incohérente avec sa quantité.
- **REGUL-006** — Tant qu'une décision avec mouvement n'est pas compensée, la réception ne peut pas
  être invalidée. Tranché le 18/12/2026 par le propriétaire du produit : cela vaut aussi pour un
  retour après la réception ; toute correction passe par une compensation tracée. Un classement
  sans suite, sans mouvement, ne bloque pas l'invalidation. Le refus est relu sous le verrou du
  transfert, sur le web comme par l'API.
- **REGUL-007** (révisée le 20/12/2026 pour les surplus, le 02/01/2027 par l'ADR 0084) — Une
  régularisation ne crée ni ne modifie aucune commission. **Toute part à régulariser** non traitée
  (en attente ou retour en cours), surplus ou non, bloque la clôture du transfert, pas le versement
  des commissions : la clôture se fait au dernier écart traité si les commissions sont versées. Une
  part en attente d'un transfert clôturé avant cette révision reste visible et régularisable.
- **REGUL-008** — L'utilisateur doit couvrir chaque site dont le stock bouge : affecté au site, ou
  agissant sur toutes les agences.
- **REGUL-011** (20/12/2026) — Le traitement choisi à la réception pour un surplus est une
  proposition (REGUL-002 conservée). La fenêtre « Approuver la réception » liste chaque surplus en
  attente avec sa proposition ; le responsable la garde, la change ou laisse le surplus en attente.
  L'accord et l'exécution des propositions forment une seule action, dans la même transaction et
  sous le verrou du transfert ; avec l'approbation automatique, elles s'exécutent à la réception.
- **REGUL-012** (20/12/2026) — Une proposition n'est exécutée que si l'approbateur a
  `logistique.regulariser_ecarts` et couvre les sites concernés (REGUL-008) ; sinon elle reste à
  décider dans « Écarts à régulariser ». Un stock du site source insuffisant pour « Conserver »
  (REGUL-004) n'empêche pas l'approbation : ce surplus reste en attente et un message l'indique.
  Sur la fiche du transfert (web), ce message s'affiche en avertissement orange après la
  notification de succès, jusqu'à sa fermeture (recette SUR-08, 01/01/2027). L'API mobile et
  l'approbation automatique ne le renvoient pas encore.
- **REGUL-013** (20/12/2026) — « Retourner au site source » ne crée aucun mouvement : pour le
  système, la marchandise n'a jamais quitté la source. La part passe « Retour en cours » ;
  « Confirmer l'arrivée » sur la fiche du transfert (`logistique.enregistrer_retour`, site source
  couvert) la régularise et trace l'action au journal du transfert. Une arrivée ne se confirme
  qu'une fois ; un retour compensé ne se confirme plus.
- **REGUL-009** — Après la réception, un retour au site source ne porte que sur les parts
  « Erreur de chargement » ou « Ramené au site source » en attente, et vaut décision de
  régularisation pour la quantité retournée, tracée au journal. Une part traitée en perte ou
  documentée ne peut pas revenir en stock par un retour. Le retour pendant la livraison (TRANSIT)
  ne change pas.
- **REGUL-010** — La quantité d'une décision, retour compris, ne dépasse jamais la quantité de la
  part encore en attente. L'écran envoie aussi la quantité en attente qu'il affichait : si elle a
  changé entre-temps (double envoi, autre décision, retour), la décision est refusée. Elle est relue sous le verrou du transfert, déjà pris par la réception,
  le retour et l'invalidation : deux décisions simultanées sur la même part ne peuvent pas toutes
  deux aboutir, et une même quantité n'est jamais régularisée deux fois. Toute correction ultérieure
  passe par une compensation (REGUL-005).

### Mise en œuvre de la régularisation (18/12/2026)

- Écran : section « Écarts à régulariser » de l'onglet Lignes de la fiche du transfert. Par part :
  produit, motif, quantité, quantité en attente, statut, auteur et date du constat, véhicule,
  commentaire, décisions prises et compensations. L'équipe du constat n'a pas de nom affichable :
  son identifiant est conservé dans les données de la fiche et de l'historique (décision du
  18/12/2026). Les boutons « Régulariser » et « Compenser » ne
  s'affichent qu'à qui a la permission et couvre les sites concernés.
- Statut d'une part : **En attente** tant qu'une quantité reste à décider, **Classé sans suite**
  si seuls des classements la couvrent, **Régularisé** sinon ; relu après chaque décision ou
  compensation.
- Mouvements : chaque mouvement d'une décision a pour origine la décision elle-même
  (`source_type` = `EcartRegularisation`) ; il s'affiche dans l'historique du stock et Stat-Stock
  sous « Écart logistique (décision) — référence du transfert » (clé `ecart_logistique`).
- Valorisation (ADR 0079, variante dont la valorisation est ouverte). À la réception, ce qui
  manque a déjà quitté la valeur au CUMP, comme une perte ; rien de la ligne n'est plus en
  transit. Ensuite :
  - **Provenance du site source confirmée** : transfert non enregistré, nature « Transfert » ; la
    valeur de l'organisation ne change pas ;
  - **Retrouvé au site source** : à la valeur unitaire de la sortie de la ligne au départ, comme
    un retour au site source (STK-022 b), et non au CUMP du moment ;
  - **Provenance inconnue** : entrée au CUMP du moment, comme un ajustement d'inventaire ;
  - **Compensation** : contre-mouvements à la valeur exacte des mouvements de la décision ; celle
    d'un retour au site source sort à la valeur unitaire de l'entrée du retour (nature
    « Annulation »), ce qui retire exactement la valeur que le retour avait ajoutée.
- Historique du transfert : `regularisation_decidee` et `regularisation_compensee` (produit, motif
  de l'écart, décision, quantité, commentaire ou motif, sites touchés, identifiants de l'équipe et
  du véhicule du constat).
- Permissions : préréglage du seul rôle `admin_entreprise` (seeder et migration de données du
  18/12/2026), jamais du manager (décision du 18/12/2026 : elles touchent au stock) ; les autres
  rôles les reçoivent explicitement depuis « Rôles et permissions ». Le classement sans suite,
  sans mouvement, ne demande aucun rattachement à un site.

## Journal

| Table | Une ligne par | Contenu |
|---|---|---|
| `ecarts_saisies` | ligne d'opération × étape × passage | organisation, étape, ligne et opération d'origine, produit, site du constat, site d'origine, référence, saisie, écart, sens, auteur, équipe, véhicule, date ; statut actif / remplacé / annulé avec auteur, date et motif |
| `ecarts_repartitions` | motif d'une saisie | motif, quantité, commentaire, traitement, mouvement de perte éventuel, statut de régularisation (`en_attente`, `regularisee`, `classee_sans_suite`) |
| `ecarts_regularisations` | décision | part, décision, quantité, mouvements créés, auteur, date, commentaire ; décision compensée et décision de compensation |

- **JOURNAL-001** — Aucune ligne n'est supprimée ni réécrite. Seuls les champs d'annulation d'une
  saisie ou d'une décision sont renseignés, une fois.
- **JOURNAL-002** — Une réception invalidée passe au statut « remplacé » (auteur, date, motif de
  l'invalidation) ; la nouvelle réception crée une nouvelle saisie. Une réception refusée reste
  active, avec le refus indiqué.
- **JOURNAL-003** — Une annulation exceptionnelle de vente passe ses saisies au statut « annulé » et
  annule les sorties de perte dans la même transaction. La perte revient en stock une seule fois
  (contre-mouvement, `annule_par_id`) et figure dans la quantité à réintégrer du récapitulatif
  (18/12/2026). La purge de formation (`transactions:purge`) efface les pertes et le journal des
  ventes, jamais ceux des transferts.
- **JOURNAL-004** — Tout mouvement de stock né d'un écart a pour origine sa part ou sa décision.
  Les pertes de chargement sont affichées sous Casse ou Perte ; les régularisations sous le motif
  « Écart logistique ». Un contre-mouvement (compensation, invalidation d'une réception, annulation)
  s'affiche « Annulation — » suivi du motif et de la référence du mouvement annulé
  (`MouvementStockMotifService::annoter()`, 31/12/2026), jamais avec l'identifiant interne de ses
  notes ; les mouvements déjà enregistrés en profitent sans réécriture.
- **JOURNAL-005** — Les colonnes d'écart des lignes restent remplies (sens calculé, résumé des
  motifs) pour les écrans, les notifications, Stat-Écarts et l'API existants.
- **JOURNAL-006** (17/12/2026) — Sur la fiche d'une vente ou d'une distribution, le chargement et la
  réception validés sont tracés à deux endroits, dans la transaction de l'étape
  (`App\Services\Ventes\TracabiliteEtapesVente`, détail par ligne `App\Support\Stock\Ecarts\TraceSaisie`) :
  - **Journal d'activité** (`commande_vente_activites`, actions `chargement_valide` et
    `reception_validee`) : auteur, date et heure, quantité totale, et par produit la quantité
    saisie, la référence (demandée au chargement, chargée nette des retours à la réception),
    l'écart, le sens et chaque motif (quantité, commentaire) ; montant avant et après recalcul ;
    le commentaire général de l'opération (`commentaire`, ECLOG-005), affiché sous l'entrée.
    Le détail s'ouvre sous l'entrée (« Détail par produit »).
  - **Historique des modifications** (`audit_logs`, événements `chargement_valide` et
    `reception_validee`) : statut et total avant / après, quantités déclarées par produit
    (« Quantités chargées », « Quantités acceptées »).

  Les valeurs sont copiées au moment de la validation, jamais relues sur les lignes : une
  annulation exceptionnelle ou une correction ajoute sa propre trace sans effacer ni réécrire
  celle-ci. Une étape refusée n'est pas tracée ; une double soumission ou une requête concurrente
  est refusée sous le verrou de la commande et ne laisse qu'une trace. Les entrées antérieures au
  17/12/2026 n'ont que la quantité totale chargée.

  **Transferts** (17/12/2026) : même trace dans l'**Historique du transfert**
  (`transfert_activites`, seul journal d'un transfert, exposé aussi par l'API), écrite par
  `App\Services\Logistique\TracabiliteEtapesTransfert` dans la transaction et sous le verrou du
  transfert, sur le web comme par l'API (application des livreurs, back-office mobile) :
  - `chargement_valide` : par produit, chargé sur demandé, écart, sens et motifs ;
  - `reception_validee` : par produit, reçu sur attendu (chargé net des retours), écart, sens,
    motifs et excédent déclaré (« Excédent constaté », ECLOG-010) ;
  - `reception_invalidee` : quantités reçues annulées, figées avant la nouvelle saisie, et motif
    « Réception renvoyée en livraison » ; l'entrée de la réception annulée est conservée, la
    nouvelle réception ajoute la sienne ;
  - `retour_enregistre` / `retourne` : en plus du motif et du total, quantité retournée et chargée
    par produit.

  Chaque entrée porte son étape (`details.etape`) et l'auteur réel (le livreur pour un départ
  confirmé par l'application). Les contrôleurs n'ajoutent plus de seconde entrée sans détail pour
  ces actions. Un transfert n'a pas d'historique des modifications (`audit_logs`) : aucun n'est
  créé pour cette trace.

## Cohérence et concurrence

- Chaque écriture se fait sous le verrou de l'opération (transfert ou commande), déjà pris par la
  saisie, le retour, l'invalidation et le changement de destination ; le statut est relu sous ce
  verrou (SAISIE-004).
- Une régularisation verrouille aussi sa part et relit son statut : deux décisions simultanées ne
  peuvent pas toutes deux aboutir.
- Chaque mouvement porte une origine unique (part ou décision) ; l'index unique
  `(source_type, source_id, site_id, type, occurrence)` empêche un double mouvement.
- Annuler un mouvement est idempotent (`annule_par_id`) : une compensation ou une annulation rejouée
  ne réintègre rien deux fois.

## Commissions

| Cas | Effet |
|---|---|
| Perte au chargement | la commission porte sur le chargé : les pertes n'en font pas partie |
| Perte à la réception d'un transfert, déclencheur « réception effectuée » | commission sur le reçu en bon état |
| Perte à la réception d'un transfert, déclencheur « chargement validé » | inchangée |
| Réception d'une vente | commission sur l'accepté, surplus compris (ECLOG-013) |
| Régularisation | aucun effet |

## API des applications mobiles

Seuls les transferts passent par l'API : chargement par l'application des livreurs
(`elm-mobile-client`), réception par l'application pro (`elm-mobile-pro`). Le serveur reste la seule
source des motifs, des sens, des plafonds et des règles ; les applications ne recopient aucune liste
(lot 6, 19/12/2026, `app/Support/Logistique/EcartsTransfertApi.php` et `SaisieEcartsApi.php`).

- **Détail d'un transfert** (`GET …/transferts/{id}` du back-office, `GET …/livraisons-transferts/{id}`
  du livreur) :
  - `motifs_ecart` : motifs proposés par étape (`chargement_transfert`, `reception_transfert`) et par
    sens (`surplus`, `manquant`), avec `commentaire_obligatoire`, toujours `false` depuis le
    20/12/2026 (gardé pour les applications publiées avant ECLOG-005 révisée) ;
  - par ligne, `ecarts.chargement` et `ecarts.reception` : `reference` et `plafond` calculés par le
    serveur (réception : chargé − retourné), et `ecart`, l'écart validé (sens, motifs avec leur
    quantité et leur commentaire, `excedent`), ou `null`.
  Les listes n'exposent ni motifs ni écarts.
- **Enregistrements intermédiaires** (`PUT …/quantites-chargees`, `PUT …/reception`) : les quantités
  seulement.
- **Validation** (`POST …/confirmer-depart`, `POST …/valider-reception`) : par ligne `ecarts[]`
  avec **au plus un élément** (`motif`, `quantite` ; `commentaire` encore accepté des anciennes
  applications), `[]` pour une ligne conforme, et à la réception `quantite_excedent`,
  `commentaire_excedent` ; au niveau de la requête, `commentaire` (commentaire général facultatif,
  500 caractères au plus). Le contenu est toujours contrôlé (un seul motif, motif permis, quantité
  égale à l'écart, plafond), quel que soit le réglage. Plusieurs motifs sur une ligne : refus 422
  sur `lignes.N.ecarts` (« Un seul motif par ligne »), sans code de mise à jour.
- **Compatibilité des applications** : les versions publiées sont antérieures au lot 6 et envoient
  l'ancien format, converti en une seule part (ci-dessous) ; elles ne sont donc pas touchées par
  D8. Les versions de test du lot 6 (19/12/2026, jamais publiées) n'envoient qu'un motif tant que
  l'utilisateur ne répartit pas ; une répartition y est refusée avec un message clair, et « Autre »
  y reste exigé avec un commentaire côté application (plus contraignant, sans refus serveur). Les
  versions alignées du 20/12/2026 sont à publier.
- **Ancien format** (type d'écart choisi, motif en texte libre aux enregistrements intermédiaires,
  écart validé sans `ecarts[]`) :
  - contrôle strict désactivé (défaut) : accepté et tracé dans le journal de l'application
    (« Écart de transfert envoyé par l'API à l'ancien format ») ; un ancien motif libre devient une
    seule part « Autre » ; un type `casse` ou `perte` avec un écart nul est refusé ; le type envoyé
    est ignoré ;
  - contrôle strict activé : refusé en 422 avec le code `application_a_mettre_a_jour` et un message
    qui demande de mettre à jour l'application. Une ligne conforme n'est jamais refusée faute de
    répartition ; un type `conforme` sans motif reste accepté aux enregistrements intermédiaires.
- Les refus de la validation gardent leur message par article (`message`) ; une destination changée
  garde son code `transfert_destination_changee` (ADR 0077).
- Double envoi : la validation relit le statut sous verrou ; un second envoi est refusé (422) sans
  rien écrire.
- La régularisation se fait sur le web uniquement.

### Activer le contrôle strict

Réglage `LOGISTIQUE_ECARTS_API_STRICTS` (`config/logistique.php`, `false` par défaut). Ordre à suivre,
sans raccourci, comme pour l'ADR 0077 :

1. Déployer le serveur du lot 6 (compatible avec les applications installées).
2. Publier les versions d'`elm-mobile-pro` et d'`elm-mobile-client` du lot 6, puis faire mettre à
   jour les téléphones des équipes.
3. Vérifier l'usage réel, pas la seule publication : aucun avertissement « Écart de transfert envoyé
   par l'API à l'ancien format » depuis plusieurs jours de chargements et de réceptions normaux
   (`grep "ancien format" storage/logs/laravel*.log`) ; pour chaque utilisateur encore tracé
   (`user_id`, `user_agent`), faire mettre à jour son téléphone.
4. Passer `LOGISTIQUE_ECARTS_API_STRICTS=true` dans le `.env` du serveur, puis
   `php artisan config:cache`.
5. Contrôler les premiers chargements et réceptions par les applications. Retour arrière : repasser
   le réglage à `false`, puis `php artisan config:cache`.

## Avant le déploiement : véhicules qui seront bloqués

Le blocage s'applique dès le déploiement aux surplus déjà en attente. Il faut donc les identifier et
les régulariser avant. La requête ci-dessous est en **lecture seule** et fonctionne avant comme après la
migration `2026_12_20_100000` (vérifiée sous MySQL le 21/12/2026). Une ligne = un surplus ; un
véhicule est débloqué quand il n'a plus aucune ligne. Une ligne sans véhicule ne bloque rien.

```sql
SELECT o.name AS organisation, v.nom_vehicule AS vehicule, v.immatriculation,
       COALESCE(t.reference, c.reference) AS operation, si.nom AS agence,
       p.nom AS produit, r.quantite AS surplus, r.regularisation_statut AS statut,
       s.constate_at AS constate_le
FROM ecarts_repartitions r
JOIN ecarts_saisies s ON s.id = r.ecart_saisie_id
JOIN organizations o ON o.id = r.organization_id
JOIN sites si ON si.id = s.site_id
JOIN produit_variantes pv ON pv.id = s.produit_variante_id
JOIN produits p ON p.id = pv.produit_id
LEFT JOIN vehicules v ON v.id = s.vehicule_id
LEFT JOIN transferts_logistiques t ON t.id = s.operation_id
LEFT JOIN commandes_ventes c ON c.id = s.operation_id
WHERE s.statut = 'actif'
  AND s.etape IN ('reception_transfert', 'reception_vente')
  AND r.motif = 'excedent_constate'
  AND r.regularisation_statut = 'en_attente'
ORDER BY o.name, v.immatriculation, s.constate_at;
```

- Base **sans** la table `ecarts_saisies` (la branche `production` au 21/12/2026) : aucun surplus
  ancien, aucun véhicule bloqué au déploiement. Les surplus antérieurs au journal ne bloquent rien.
- Base **avec** le journal (branche `pre-prod`, Formation) : exécuter la requête, prévenir les
  agences concernées, régulariser depuis la fiche du transfert, puis relancer la requête.
- À refaire juste avant chaque déploiement : la liste évolue avec les réceptions.

## Non couvert

- Remise en stock de la marchandise refusée par le client (D9, chantier ultérieur ; décision du
  30/08/2026 inchangée).
- Régularisation d'un manquant de vente (erreur de chargement constatée chez le client) :
  inventaire à faire, par l'ajustement existant. Un surplus de vente n'en a pas besoin : il sort
  du stock à la réception (ECLOG-013).
- Vente directe sans véhicule et retrait d'une précommande sans véhicule : aucune étape de
  chargement.
- Retour de livraison d'une vente standard et régularisation après encaissement (ADR 0043) : leurs
  motifs et leurs règles ne changent pas.
- Valeur des pertes : dépend du CUMP de l'ADR 0079.
- Retenue sur le livreur pour une casse.
- Tableau de bord des pertes (par livreur, véhicule, agence, produit, étape) : le journal le
  permet ; écran sur demande.
