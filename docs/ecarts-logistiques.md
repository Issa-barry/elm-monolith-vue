# Écarts de quantités logistiques

> **Statut** : en partie développé, pas encore déployé (voir « Mise en œuvre ») · **Dernière
> vérification** : 18/12/2026 (régularisation des transferts, compensation, REGUL-006), d'après
> `App\Support\Stock\Ecarts`, `JournalEcartsService`, `RegularisationEcartsService` et
> `tests/Feature/Stock/{JournalEcarts,EcartsVente,EcartsTransfert,RegularisationEcartsTransfert}Test.php`

Ce document décrit comment un écart de quantité est constaté, qualifié, tracé et régularisé au
chargement et à la réception. Décision et raisons :
[ADR 0081](adr/0081-ecarts-de-quantites-logistiques.md). Les règles de saisie communes (quantité
obligatoire, verrou) restent celles de [saisie-quantites.md](saisie-quantites.md).

## Mise en œuvre

| Partie | État au 15/12/2026 |
|---|---|
| Sens calculé, plafonds, un seul motif par ligne, commentaire général facultatif (ECLOG-001 à 007, D8 et ECLOG-005 révisées le 20/12/2026) | en place sur les quatre étapes, web et API |
| Surplus accepté à la réception d'une vente, sorti du stock (ECLOG-013, D2 révisée le 17/12/2026) | en place |
| Ancienne saisie (type + motif libre) | acceptée, convertie et tracée tant que le contrôle strict est désactivé ; le type n'est jamais cru |
| Journal : saisies, répartitions, remplacement à l'invalidation, annulation exceptionnelle (JOURNAL-001 à 003, 005) | en place |
| Trace des étapes au journal d'activité et à l'historique, ventes et transferts (JOURNAL-006, 17/12/2026) | en place |
| Excédent d'un transfert déclaré à part, hors stock (ECLOG-010) | en place, web (lien « Déclarer un excédent » de chaque ligne de la réception, 18/12/2026) et API |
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
| Réception d'un transfert | chargée − revenue au site source | reçue en bon état | chargée − revenue | entrée du reçu à destination |
| Réception d'une vente | chargée (nette des retours) | acceptée en bon état | aucun | manquant : aucun mouvement (décision du 30/08/2026) ; surplus : sortie au site de la commande (ECLOG-013) |

## Règles

- **ECLOG-001** — Le serveur calcule le sens : saisie = référence → Conforme ; saisie > référence →
  Surplus ; saisie < référence → Manquant. L'écran affiche le même calcul pendant la saisie. Aucun
  sens n'est accepté du client.
- **ECLOG-002** — Une quantité reçue ou acceptée ne compte que la marchandise en bon état. Une casse
  constatée à la réception est un manquant de motif Casse.
- **ECLOG-003** — Une quantité au-delà du plafond de l'étape est refusée avec un message qui nomme
  l'article, la quantité saisie et le plafond.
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
- **ECLOG-010** — L'excédent physique d'un transfert se déclare dans un champ séparé de la
  réception (motif « Excédent constaté »). Il reste hors stock jusqu'à sa régularisation : il ne
  touche ni le stock physique, ni le disponible, ni les réservations, ni le PDV.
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
  sortis du stock, écart +100 au journal.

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
- **Excédent** (réception d'un transfert seulement, ECLOG-010) : lien « Déclarer un excédent » sur
  chaque ligne, quantité d'au moins 1 et commentaire facultatif. La quantité reçue reste plafonnée
  au chargé net des retours.
- **Plafond** (ECLOG-003, 19/12/2026) : une quantité au-delà du plafond de l'étape n'est jamais
  ramenée en silence au plafond. Elle reste affichée, un message sur la ligne nomme le produit, la
  quantité saisie et le plafond avec son origine, et le bouton de validation reste désactivé.
  Exemple à la réception d'un transfert : « Pack Bouteille de 500ml » : 10 saisis, au plus 5
  autorisés (chargé 5). Déclarez la marchandise en trop avec « Déclarer un excédent ». Pour 10
  physiquement reçus sur 5 chargés : 5 reçus (entrés en stock) et 5 en excédent (hors stock, à
  régulariser). Au chargement d'une précommande, le plafond est le préparé, sans excédent.
- Une ligne conforme n'a qu'un champ de quantité : la liste des motifs reste fermée (« Aucun
  écart ») et l'excédent ne s'ouvre qu'à la demande.
- **Bouton de validation** (19/12/2026) : désactivé dès l'ouverture et tant qu'une ligne est
  incomplète ou incohérente (quantité vide, négative ou invalide ; écart sans motif ; quantité
  au-delà du plafond ; excédent ouvert sans quantité). Son infobulle donne la première raison. Une ligne conforme n'exige aucun motif. Ce
  contrôle reprend les règles du contrôle à l'envoi (`erreursSaisie`) ; le serveur reste seul juge.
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
| Erreur de chargement | Manquant ; Surplus à la réception d'une vente | — | À régulariser | Manquant : documenté, inventaire à faire ; Surplus : documenté, sorti du stock (ECLOG-013) |
| Ramené au site source | Manquant | — | À régulariser | — |
| Refus du client | Manquant | — | — | Documenté |
| Erreur de préparation | Les deux | Documenté | — | — |
| Ajout demandé | Surplus | Documenté | — | — |
| Erreur de comptage | Les deux | Documenté | Documenté | Documenté |
| Excédent constaté | Au-delà du plafond | — | À régulariser | — |
| Autre | Les deux | Documenté | Documenté | Documenté |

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
| Classer sans suite (commentaire obligatoire) | Toute part à régulariser | aucun | `logistique.regulariser_ecarts` |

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
  corrige d'abord par un ajustement d'inventaire.
- **REGUL-006** — Tant qu'une décision avec mouvement n'est pas compensée, la réception ne peut pas
  être invalidée. Tranché le 18/12/2026 par le propriétaire du produit : cela vaut aussi pour un
  retour après la réception ; toute correction passe par une compensation tracée. Un classement
  sans suite, sans mouvement, ne bloque pas l'invalidation. Le refus est relu sous le verrou du
  transfert, sur le web comme par l'API.
- **REGUL-007** — Une régularisation ne crée ni ne modifie aucune commission et ne bloque pas la
  clôture du transfert ; une part en attente reste visible après la clôture.
- **REGUL-008** — L'utilisateur doit couvrir chaque site dont le stock bouge : affecté au site, ou
  agissant sur toutes les agences.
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
  « Écart logistique ».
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
