# ADR 0079 — Moteur commun de stock : transferts, sorties et imputation à la destination

- **Date** : 2026-12-15 (version 2, après la revue externe du même jour)
- **Statut** : **proposé** — orientation validée par l'utilisateur le 15/12/2026. **P-VAL validé le
  15/12/2026** (CUMP à l'échelle de l'organisation, transit inclus) ; le **lot 1 (valorisation)**
  est codé, non déployé ([stock-valorisation.md](../stock-valorisation.md)) ; le **lot 2 (catalogue des
  destinations de sortie)** est codé et intégré à `dev` ([stock-destinations-sortie.md](../stock-destinations-sortie.md)). **P-MOT et P-DEF validés le
  18/12/2026** : le **lot 3 (circuit des bons de sortie)** est codé, non commité
  ([stock-sorties.md](../stock-sorties.md)). Six arbitrages restent ouverts (section 14) ; les autres lots ne démarrent pas avant leur validation explicite.
- **Périmètre** : catalogue (catégories), stock (valorisation, transferts, sorties), fiches
  Propriétaire, comptabilité, espace client. Premier cas d'usage : les pneus.
- **Complète** : [ADR 0021](0021-achats-bon-de-commande-valide-par-plafond-de-role.md) (Achats),
  [ADR 0022](0022-factures-fournisseurs-dette-et-comptabilisation.md) (factures d'achat),
  [ADR 0078](0078-commission-des-transferts-reservee-aux-produits-fabricables.md) (commissions des
  transferts)
- **Remplace** : les orientations « matériels » et « pneus » du cadrage du 08/12/2026 lorsqu'elles
  sont contradictoires (voir « Contradictions levées »)

## Contexte

Les pneus sont achetés, stockés, puis une dépense PNEUS (concerné Véhicule) est saisie au montage.
La dépense est à la fois la trace du paiement et l'imputation : rien ne relie l'achat, le stock et
le véhicule, et le montant est libre.

Le code existant fournit déjà :

- un circuit d'achat complet (`docs/achats.md`) : bon validé par plafond, réceptions multiples,
  entrée en stock au coût de la commande (`ReceptionAchatService::receptionner()`), facture d'achat
  comptabilisée en charge (débit `achat` → 601000, `FactureFournisseurComptabilisationService`),
  dette et paiement ;
- une primitive unique de stock (`MouvementStockService::appliquer()`), des réservations
  (`StockReservationService`), des annulations par contre-mouvement ;
- des règles de validation par rôle avec périmètre et plafond (`RegleValidationRole`,
  `ValidationParPlafondService`) ;
- la retenue des dépenses Véhicule sur la fiche Propriétaire (`PeriodeCalculatorService`), avec
  l'avance 467130 débitée à la validation de la dépense
  (`DepenseComptabilisationService::comptabiliserAvanceTiers()`) et créditée à la validation de la
  fiche (`FicheComptabilisationService::comptabiliserFicheValidee()`, rôle `avance_tiers_proprietaire`
  = total des déductions).

Il manque : la valeur des mouvements de stock (aucun coût sur `mouvements_stock`), un transfert de
stock sans véhicule, une sortie vers un véhicule ou un usage interne, et une règle qui dise quels
produits peuvent sortir vers où.

L'objectif de l'utilisateur est un **moteur de stock commun** à toute l'organisation, dont les pneus
sont le premier paramétrage, jamais une fonction propre aux pneus.

## Décisions validées (15/12/2026)

| # | Décision |
|---|---|
| V1 | Les pneus s'achètent **toujours via le module Achats**, y compris au comptant. Aucune dépense n'enregistre le même achat. |
| V2 | **Véhicule interne : la retenue est conservée** sur la fiche du propriétaire interne (`organizations.proprietaire_interne_id`), comme aujourd'hui pour les dépenses. |
| V3 | **Dépôt central** qui distribue aux agences par transfert ; stocks physiquement distincts. |
| V4 | Sortie autorisée **selon les permissions et des plafonds configurables** ; aucun seuil inventé. |
| V5 | Suivi **par référence et quantité** ; numéro de série **facultatif** sur la ligne de sortie. |
| V6 | **La destination de la sortie décide qui supporte le coût** ; la catégorie du produit ne décide que des destinations autorisées. |
| V7 | Quatre valeurs de configuration de catégorie : Véhicule, Usage interne, Les deux, Aucune ; une sous-catégorie peut hériter de sa catégorie parente. |
| V8 | Une modification de configuration ne vaut que pour les sorties futures ; chaque sortie garde la configuration qui lui a été appliquée. Le changement de catégorie reste possible, tracé, avec aperçu de ses effets. |

## Contradictions levées avec les décisions antérieures

| Cadrage du 08/12/2026 | Décision retenue | Raison |
|---|---|---|
| Véhicule interne = consommation (aucune retenue) | Retenue conservée (V2) | Décision de l'utilisateur ; même règle que les dépenses actuelles |
| Généraliser `DepenseImputation` à une origine « sortie de stock » | Nouvelle **source de ligne de fiche** (`SortieStock`) | La fiche ne lit pas `depense_imputations` : `PeriodeCalculatorService` lit `depenses` directement |
| Prix de sortie = dernier `prix_achat_snapshot`, modifiable avec motif | **En attente** : CUMP recommandé (section 2) | Le dernier prix ne permet aucun rapprochement entre achats, stock et retenues |
| Stock de matières réparti dans les agences (réception sur `commandes_achats.site_id`) | Dépôt central : le bon d'achat désigne le dépôt comme agence de livraison | Aucun changement du module Achats : la réception entre sur l'agence de livraison du bon, et un site de type `depot` (`SiteType::DEPOT`) peut déjà l'être. Le dépôt n'est **pas imposé** par le code : c'est un choix de saisie du bon. |
| Transferts internes de matériel : circuit propre plutôt que `TransfertLogistique` | **Confirmé** (section 4) | `TransfertLogistique` exige un véhicule, une équipe et alimente les statistiques logistiques ; l'ADR 0078 a retiré la commission des produits non fabricables mais pas ces contraintes |

## Principes du moteur commun

1. **Une seule primitive** : toute variation de stock passe par `MouvementStockService::appliquer()`.
   Aucun second compteur, aucun stock « pneus ».
2. **Deux documents nouveaux, communs à tous les produits** : le **transfert de stock** (d'un site à
   un autre, sans véhicule) et la **sortie de stock** (vers un véhicule ou un usage interne). Les
   entrées restent la réception d'achat (existante) et l'ajustement d'inventaire (existant).
3. **Le serveur fait foi** : destination autorisée, propriétaire, catégorie du véhicule, valeur,
   plafond et disponibilité sont déterminés et revérifiés côté serveur, sous verrou, au moment de
   l'action.
4. **Tout est figé sur le document** au moment où il produit son effet : configuration appliquée,
   propriétaire, valeur. Aucun recalcul rétroactif.
5. **Aucune dépense créée par le stock** : une dépense crédite la trésorerie à sa validation ; en
   créer une à la sortie paierait le produit une seconde fois.

## 1. Catalogue : destinations de sortie

### Règles

| Code | Règle |
|---|---|
| STK-001 | Chaque catégorie porte un réglage **« Sorties autorisées »** : `vehicule`, `interne`, `les_deux`, `aucune`, ou vide = **hérite** de la catégorie parente (`categories.parent_id`). |
| STK-002 | Résolution : la catégorie du produit, puis ses parents, jusqu'à la première valeur renseignée. Racine sans valeur, ou produit **sans catégorie** (`produits.categorie_id` est facultatif) : `aucune`. Valeur par défaut sûre : un produit non configuré ne sort jamais par ce circuit. |
| STK-003 | `aucune` : le produit ne sort que par ses circuits propres (vente, transfert logistique, transfert de stock, ajustement d'inventaire). **Une fois le circuit des sorties activé pour l'organisation (décision du 18/12/2026), un produit dont la catégorie autorise une destination ne se diminue par ajustement que pour un motif d'inventaire** : perte, casse, correction de stock (`MotifAjustementStock`). Les motifs « sortie exceptionnelle », « don » et « autre » sont refusés par le serveur pour ces produits : la consommation passe par une sortie. Le droit de diminuer reste régi par `DroitAjustementStock` ; l'ajustement est valorisé (STK-022) et visible au rapprochement. |
| STK-004 | Pas de réglage par produit en V1 : un produit d'usage différent se range dans une autre catégorie. |
| STK-005 | Le **type de produit** (`produit_types`) continue seul de dire si le produit est géré en stock (`gere_stock`) et s'il est achetable ; il n'intervient pas dans les destinations. Un produit non géré en stock ne sort jamais par ce circuit, quelle que soit sa catégorie. Les produits finis ne sortent pas par ce circuit parce que leur catégorie est réglée sur `aucune`. |

Paramétrage indicatif (libre, fait par l'organisation) : « Pièces & consommables véhicules »
(catégorie par défaut, `CategorieDefaultSeeder`) → `vehicule`, héritée par Pneus et Pièces
détachées ; fournitures → `interne`. La sous-catégorie « Carburant » du jeu par défaut n'est pas
concernée tant que le carburant n'est pas un produit stocké (il reste une dépense, ADR 0031).

### Changement de catégorie d'un produit qui a du stock et des mouvements

Constat : aujourd'hui la catégorie d'un produit se change librement (`UpdateProduitController`,
`ProduitFormValidator` : `categorie_id` facultatif), le parent d'une catégorie aussi
(`UpdateCategorieRequest`), et **ni l'un ni l'autre n'est tracé** : `ProduitAuditSnapshot::pour()`
n'inclut pas la catégorie, `UpdateCategorieController` n'écrit aucun journal. Les règles ci-dessous
sont **à créer** (lot 2).

| Code | Règle |
|---|---|
| STK-010 | Le changement de catégorie reste **autorisé**, même avec du stock et des mouvements : bloquer pousserait à créer un second produit pour corriger un classement, donc des doublons de stock (cas déjà constaté sur les variantes). |
| STK-011 | Il est **tracé** : la catégorie entre dans le journal d'audit du produit (`ProduitAuditSnapshot`) ; le réglage « Sorties autorisées » et le parent d'une catégorie entrent dans un journal d'audit de la catégorie (ancienne et nouvelle valeur, auteur, date), qui n'existe pas encore. |
| STK-012 | Il ne touche **aucune sortie remise** : chaque ligne fige la catégorie (identifiant et nom) et la destination résolue au moment de la remise. |
| STK-013 | Une sortie **en cours** (demandée ou validée, pas encore remise) est **revérifiée à chaque étape**, dans la transaction de l'étape, après **lecture verrouillante de la chaîne de catégories** du produit (la catégorie et ses parents) : une modification concurrente de catégorie attend la fin de l'étape, ou l'étape voit la nouvelle règle. Si la destination n'est plus autorisée, l'étape est refusée avec un message qui nomme le produit et sa catégorie ; la demande peut être annulée. |
| STK-014 | Avant d'enregistrer un changement de catégorie ou de réglage, l'écran indique son effet : nombre de produits concernés (héritage compris), quantité en stock, sorties en cours qui deviendraient refusées. Information seulement : le serveur applique STK-013. |
| STK-015 | Permissions inchangées : `produits.update` pour la catégorie d'un produit, `categories.update` pour le réglage et le parent. |

**Précisions du lot 2 (18/12/2026)** : le journal de la catégorie (STK-011) réutilise `audit_logs`
(création et modification, parent et réglage). La lecture verrouillante de STK-013 se prend
**après** le verrou de la ligne de stock du site, pour garder l’ordre site → produit de STK-026 ;
l’ajustement (STK-003) lit la chaîne sans verrou, comme toute règle lue au moment de l’opération.
Depuis le lot 3, l’aperçu (STK-014) compte aussi les sorties en cours (demandées ou validées) que
le changement rendrait refusées. **Décision du 18/12/2026** : STK-003 ne s’applique qu’après
l’**activation du circuit des sorties** pour l’organisation (date et auteur sur `organizations`,
journal d’audit) ; avant, les ajustements gardent tous leurs motifs, à l’écran comme par l’API.
L’activation se fait depuis la liste des sorties (permission `sorties-stock.activer`, lot 3).
L’écran d’historique d’une catégorie est reporté ; le journal est déjà enregistré.

## 2. Valorisation — CUMP (P-VAL validé le 15/12/2026)

**Décision** : CUMP par variante, à l'échelle de l'organisation (commun aux agences et au dépôt),
la quantité en transit étant incluse dans la quantité valorisée. Comparaison qui a fondé le choix :

| | **CUMP par variante, à l'échelle de l'organisation** (retenu) | **Dernier prix d'achat** (08/12) |
|---|---|---|
| Valeur d'une sortie | quantité × CUMP du moment | quantité × coût de la dernière réception |
| Exemple (10 à 500 000, puis 10 à 600 000 GNF ; sortie de 2) | 2 × 550 000 = 1 100 000 GNF | 2 × 600 000 = 1 200 000 GNF |
| Valeur du stock | Σ entrées valorisées − Σ sorties valorisées : se rapproche des achats | Quantité × dernier prix : ne correspond à aucun achat réel |
| Équité envers le propriétaire | Coût moyen réellement payé | Prix du jour, même pour un pneu acheté moins cher (ou plus cher) |
| Rapprochement achats / stock / retenues | Possible | Impossible : les retenues ne s'additionnent pas aux achats |
| Coût de réalisation | Une table de valorisation, deux colonnes de valeur sur les mouvements, une nature de mouvement transmise par les transferts et les retours | Aucune donnée nouvelle |

Règles (codées au lot 1, détail et exemples : [stock-valorisation.md](../stock-valorisation.md)) :

| Code | Règle |
|---|---|
| STK-020 | **Un CUMP par variante et par organisation.** La **quantité valorisée** est celle que l'organisation possède : somme des stocks physiques des sites **plus la quantité en transit** (transferts de stock expédiés non reçus, transferts logistiques partis non reçus). La valeur valorisée suit la même définition. |
| STK-021 | Seule une **réception d'achat** fixe un nouveau coût d'entrée : nouveau CUMP = (valeur valorisée + quantité reçue × coût de la ligne de réception) / (quantité valorisée + quantité reçue). Si la quantité valorisée avant est ≤ 0 (stock négatif autorisé à la vente), le CUMP devient le coût reçu et la valeur est remise à quantité × CUMP. |
| STK-022 | Les mouvements sont valorisés selon leur **nature**, transmise à `appliquer()` par l'appelant : **(a) entrée d'achat** au coût de réception (STK-021) ; **(b) mouvement qui annule ou retourne un mouvement antérieur** (contre-mouvement, retour de vente, retour de sortie, retour de transfert logistique) **à la valeur unitaire du mouvement d'origine**, puis le CUMP est recalculé ; **(c) transfert** (sortie au départ, entrée à l'arrivée) valorisé au CUMP pour la traçabilité, **sans changer ni la quantité ni la valeur valorisées** ; **(d) tout autre mouvement** (vente, sortie, ajustement, écart de transfert) au CUMP du moment. Conséquence : les transferts logistiques, les retours et les annulations passent leur nature ; la réception d'achat passe son coût. |
| STK-023 | Le coût de réception reste celui de la commande (ACH-010). Un prix facturé différent ne modifie pas le CUMP en V1 (écart à traiter avec le comptable, P-CPT). |
| STK-024 | Une variante sans valorisation (stock antérieur, produit fabriqué) a une valeur **inconnue**, jamais 0 : sa sortie vers un véhicule est refusée tant que la reprise d'inventaire ne l'a pas valorisée. |
| STK-025 | La valeur est figée sur la ligne de sortie à la remise. Aucune modification manuelle de la valeur en V1 (le « prix modifiable avec motif » du 08/12 est abandonné si le CUMP est retenu). |
| STK-026 | **Verrou propre** : la ligne de `variante_valorisations` (organisation, variante) est verrouillée (`lockForUpdate`) dans la transaction du mouvement. Deux réceptions simultanées sur deux sites différents ne peuvent donc pas calculer le CUMP sur la même base (prouvé sur MySQL réel). **Précision du lot 1** : l'ordre retenu est stock du site → produit → valorisation, et non valorisation avant site. Chaque mouvement prend déjà le stock du site puis le produit (resynchronisation de `produits.qte_stock`) ; placer la valorisation avant le site aurait créé un ordre nouveau, source d'interblocages avec le point de vente, qui verrouille ses lignes de stock en groupe. Une ouverture de valorisation verrouille d'abord le produit, dans sa propre transaction. |
| STK-027 | **Contrôle de cohérence** (commande de rapprochement) : pour chaque variante valorisée, quantité valorisée = Σ stocks des sites + transit, et valeur valorisée = Σ valeurs des mouvements depuis la reprise d'inventaire. Tout écart est listé, jamais corrigé automatiquement. **Lot 1** : `php artisan stock:rapprocher-valorisation`, qui part de l'ouverture de la valorisation. |
| STK-028 | **Ouverture de la valorisation** (lot 1) : une variante n'est valorisée qu'une fois ouverte ; sans ouverture, ses mouvements restent sans valeur, comme avant. Ouverture déclarée (coût, motif, justificatif facultatif depuis le 31/12/2026, quantités recomptées par le serveur, aucun mouvement de stock, permission `produits.ouvrir_valorisation`) ou à la première réception d'achat d'une variante dont la quantité de l'organisation est nulle ou négative. L'inventaire par comptage (STK-080) reste au lot 6 et s'appuiera sur cette ouverture. |
| STK-029 | **Transferts logistiques** (lot 1) : à la réception, la quantité restée en transit (sortie moins retours) et non reçue sort de la valorisation comme une perte, une seule fois ; l'invalidation la reprend en recalculant le transit de la ligne (retours postérieurs à la réception compris). Une ligne reçue à 0 d'une variante valorisée écrit une entrée de quantité 0 qui porte cette perte. |

## 3. Achats et réception au dépôt

- Aucun changement du module Achats : le bon désigne le dépôt (site `depot`) comme agence de
  livraison ; la réception entre au dépôt (ACH-009, ACH-010). La réception partielle existe déjà
  (commande « partiellement réceptionnée », clôture du reliquat avec motif, ACH-008).
- Achat au comptant : même circuit ; la facture d'achat est réglée en espèces depuis la caisse
  dédiée du payeur (PAF-002, PAF-009). La règle « Peut valider ses propres bons » (ACH-005) se règle
  par rôle si un même agent achète et valide.
- **En attente (P-REC)** : une quantité « refusée » distincte de la quantité non reçue n'existe pas
  aujourd'hui (une ligne de réception n'a que `qte_recue`). Recommandation : la V1 n'en ajoute pas ;
  un article refusé n'est pas reçu et reste en reliquat, avec la clôture motivée existante.

## 4. Transferts de stock (dépôt → agences, agence → agence)

| Code | Règle |
|---|---|
| STK-030 | **Création fermée le 01/01/2027** ([ADR 0084](0084-circuit-unique-de-transfert-entre-sites.md), lot 0). Circuit : **demandé** → **validé** (quantités réservées au site source, `StockReservationService`) → **expédié** (SORTIE au site source) → **reçu** (ENTRÉE au site destinataire). Quantités expédiées et reçues saisies explicitement (ADR 0074). **Une seule expédition par transfert** : une quantité expédiée inférieure à la quantité validée exige un motif, le reliquat est **clos** à l'expédition et sa réservation libérée ; un nouveau besoin fait un nouveau transfert. Annulable avec motif tant qu'il n'est pas expédié. |
| STK-031 | **En transit** entre l'expédition et la réception : ni au site source (sorti), ni au destinataire (pas encore entré), mais compté dans la quantité valorisée (STK-020). Le stock en transit se lit sur les transferts expédiés non reçus. |
| STK-032 | **Une seule réception, qui clôt le transfert.** Écart reçu ≠ expédié : motif obligatoire ; l'écart **sort du transit** à la réception comme une perte constatée, valorisée au CUMP (nature (d) de STK-022), jamais remise en stock automatiquement (même principe que les transferts logistiques, ADR 0032). |
| STK-033 | Un transfert expédié et jamais reçu reste visible « en transit » avec son ancienneté, et une alerte est émise après un délai réglé par l'organisation (aucun délai par défaut inventé). Seul un détenteur de `transferts-stock.cloturer` peut le clore comme **non reçu** (motif obligatoire) : la quantité sort du transit comme une perte valorisée. **Décision du 19/12/2026** : aucun délai par défaut en V1, paramètre réglable par l’organisation prévu plus tard. |
| STK-034 | Aucun véhicule, aucune équipe, aucune commission : ce n'est pas un `TransfertLogistique`. Valeur : nature (c) de STK-022 ; seule la perte (STK-032, STK-033) change la valeur valorisée. |
| STK-035 | Une réception rejouée n'écrit rien (index unique `(source_type, source_id, site_id, type, occurrence)` existant). |
| STK-036 | **Deux périmètres distincts** : demander, valider et expédier exigent que le périmètre du rôle couvre le **site source** ; réceptionner exige qu'il couvre le **site destinataire** (comme « Peut réceptionner pour », ACH-009). **V1 (19/12/2026)** : permission et rattachement au site concerné ; la règle « Peut réceptionner pour » n’est pas étendue aux transferts ([stock-transferts.md](../stock-transferts.md), TRS-008). |

## 5. Sorties de stock

### Circuit

```
Demandée ──valider (permission + plafond + séparation)──► Validée (réservée) ──remettre──► Remise
   │                                                        │   │
   └── annuler (motif) ──► Annulée ◄── annuler (motif) ─────┘   └─ montant > plafond de la validation
                                                                   ──► retour à « Demandée » (revalidation)
Remise ──retour (motif, quantité ≤ remise)──► entrée au site, retenue compensée
```

### Règles

| Code | Règle |
|---|---|
| STK-040 | Une sortie a **un site** (dépôt ou agence), **une destination** (`vehicule` ou `interne`), des lignes (variante, quantité), un motif choisi dans une liste (P-MOT), des observations facultatives et **deux dates métier** : la **date d'intervention** (montage sur le véhicule ou usage interne), saisie, jamais dans le futur, qui gouverne la retenue (STK-064) ; la **date de remise**, celle de la sortie physique, qui date le mouvement de stock (aujourd'hui par défaut, jamais dans le futur). Les deux dates peuvent être dans un ordre quelconque (pneu remis avant ou après le montage). |
| STK-041 | Destination `vehicule` : un véhicule de l'organisation, non supprimé. Destination `interne` : le site bénéficiaire (agence, usine, dépôt) de l'organisation. **Jamais de sortie sans bénéficiaire.** |
| STK-042 | Chaque ligne doit être autorisée pour la destination (STK-001 à STK-005) : vérifié à la demande, à la validation et à la remise (STK-013). Aucune dérogation en V1. |
| STK-043 | L'utilisateur ne choisit **ni le propriétaire ni l'imputation** : le serveur les déduit de la destination et du véhicule. |
| STK-044 | **Validation** : permission + règle de rôle couvrant le site (`ValidationParPlafondService`, domaine `sorties_stock`) + montant estimé (Σ quantité × CUMP, relu sous verrou) ≤ plafond. Le demandeur et le dernier modificateur ne valident pas, sauf réglage « Peut valider ses propres sorties » de leur rôle. Aucun passe-droit, super administrateur compris (comme ACH-004). **Remplacé le 20/12/2026 (recette)** : le demandeur et le dernier modificateur valident s'ils ont la permission et une règle qui couvre le site et le montant ; le réglage n'est plus lu, seule la trace `sa_propre_demande` est figée ([stock-sorties.md](../stock-sorties.md), SOR-006). La règle appliquée (rôle, plafond, sites) est figée sur la sortie. |
| STK-045 | La validation **réserve** les quantités au site ; la disponibilité est relue sous verrou. **19/12/2026 (recette)** : la demande et sa modification refusent aussi une quantité supérieure au disponible du site de sortie, sans rien réserver ; la validation reste le seul point qui réserve et départage deux demandes sur le même stock ([stock-sorties.md](../stock-sorties.md), SOR-001). |
| STK-046 | **Remise** (sortie physique), dans une seule transaction : relecture sous verrou du statut, de la chaîne de catégories (STK-013) et de la valorisation (STK-026) ; montant recalculé au CUMP du moment. **Si ce montant dépasse le plafond de la règle figée à la validation, la remise est refusée et la sortie revient à « Demandée »** (réservation libérée), avec un message qui donne les deux montants. Sinon : SORTIE de stock (consommation de la réservation), valeur figée (STK-025), et figés sur le document : catégorie du véhicule, propriétaire (identifiant et nom), imputation, catégorie et destination résolue de chaque ligne. Une seule fois : statut relu sous verrou, index unique du mouvement. |
| STK-047 | Une sortie validée ou remise **n'est jamais modifiée** : on l'annule (avant remise) ou on enregistre un retour (après remise), avec motif et auteur. |
| STK-048 | **Retour** après remise (pneu démonté encore utilisable, erreur) : ENTRÉE au site de la sortie, **à la valeur unitaire figée de la ligne** (nature (b) de STK-022, sans contradiction avec la valorisation), quantité ≤ quantité remise non encore retournée ; compense la retenue (STK-065). |
| STK-049 | Bon de sortie PDF au **modèle officiel** (`<x-pdf.document>`, A6 des standards), filigrane « NON VALIDÉ » / « ANNULÉ » ; ajouté à `ModeleDocumentPdfTest`. |
| STK-050 | Numéro de série et repère (position sur le véhicule) : texte facultatif par ligne, jamais contrôlé en V1. |
| STK-051 | **Historique de la sortie** (20/12/2026, recette) : la fiche affiche la chronologie de la sortie, du plus récent au plus ancien, lue dans `audit_logs` (`AuditLogService`, déjà alimenté à chaque étape) et limitée aux entrées de cette sortie : date et heure, auteur (nom figé), action, statut avant et après, détail. Une modification enregistre les anciennes et les nouvelles valeurs des seuls champs changés (`old_values.contenu` / `new_values.contenu`) ; un retour à « Demandée » à la remise (STK-046) garde la valeur du jour, le plafond et `valeur_inconnue`. Les entrées antérieures restent affichées sans détail ni statut avant qui ne se déduit pas de l'étape : rien n'est reconstitué. Aucune nouvelle table ni migration ; aucune route ni aucun écran ne modifie ces entrées. La liste propose un menu d'actions limité à ce que l'état et les droits permettent, calculé par le serveur ([stock-sorties.md](../stock-sorties.md), Écrans). |
| STK-052 | **Idempotence de la demande, des étapes et du retour** (20/12/2026, recette) : mécanisme de l'ADR 0069 réutilisé (`OperationPaiement::cleDeLaRequete` et `empreinte`, `OperationSortieStock`, `useCleOperation` côté écran), sans second système. Le rejeu d'une même clé rend le résultat d'origine avant tout contrôle dépendant de l'état (stock, statut, quantité retournable) ; une clé réutilisée pour une autre saisie est refusée. Demande et retour : la clé est portée par le document (index uniques `sorties_stock_operation_unique` et `sortie_stock_retours_operation_unique`). Validation, remise et annulation : une ligne par étape dans `sortie_stock_operations` (index unique `sortie_stock_operations_operation_unique`), écrite dans la transaction de l'étape ; elle garde le refus d'une remise au-delà du plafond, que le rejeu rend à l'identique. Principe (validé le 20/12/2026) : même clé = même résultat initial, même si la situation métier évolue ensuite (plafond relevé, nouvelle validation) ; une nouvelle tentative utilise une nouvelle clé. Garantie serveur : relecture de la clé sous le verrou de la sortie (étapes, retour) ou avant la création (demande), puis index unique ; une violation d'unicité rend le résultat de l'envoi jumeau. Le statut relu sous verrou continue de refuser un second envoi portant une autre clé. Concurrence réelle vérifiée à deux processus sous MySQL, sur une base temporaire propre au test (`SortiesStockIdempotenceConcurrenceTest`, absent de la CI faute de serveur MySQL). Migration additive `2026_12_20_160000` ([stock-sorties.md](../stock-sorties.md), SOR-029). |

**Précisions du lot 3 (18/12/2026)** :

- **Motifs (P-MOT)** : `remplacement_usure`, `crevaison_dommage`, `equipement_initial`, `autre`
  (précision obligatoire) ; le motif est figé avec la sortie.
- **Réservation** : une réservation par ligne de sortie (source `SortieStockLigne`). Après un retour
  à « Demandée » (STK-046), la réservation libérée est réactivée à la nouvelle validation, avec un
  nouveau contrôle de disponibilité.
- **Valeur inconnue** : une variante sans valorisation ouverte vers un **véhicule** est refusée dès
  la demande (STK-024). Vers un **usage interne**, la sortie est permise ; son montant reste inconnu
  (`null`) et seule une règle sans limite peut la valider.
- **Périmètre** : demander, modifier, remettre, annuler et retourner exigent d’être rattaché au
  site de la sortie (administrateur et superviseur : tous les sites). La consultation suit les
  agences visibles, plus les sorties qu’on a demandées ou validées.
- **Bons de sortie, documents sensibles** (décision du 25/12/2026) : ils portent le propriétaire, le
  demandeur, le véhicule, le motif et les valeurs. Le **demandeur** consulte la fiche et télécharge
  le PDF de **ses propres bons** avec la seule permission `sorties-stock.create`, et la liste ne lui
  montre alors que ses demandes ; jamais celles des autres, même dans son agence. La permission
  `sorties-stock.read` garde son périmètre d’agences. Le menu « Sorties de stock » et le formulaire
  s’ouvrent avec la permission de demander ; sans accès au catalogue (`produits.read`), le lien est
  une entrée de premier niveau du menu, sans aucun lien vers les produits ou le stock (fil
  d’Ariane compris), et le catalogue, le stock et les fiches produit restent refusés par le serveur. L’onglet « Pièces » de la fiche véhicule reste réservé
  à `sorties-stock.read` (`viewAny`). Contrôle serveur (`SortieStockPolicy::view` et `viewList`,
  `PerimetreConsultationSorties`), y compris par l’adresse directe du PDF. **Trace** : chaque
  ouverture de la fiche (évènement `viewed`, action `consultation`) et du PDF (`printed`, action
  `pdf`, mode aperçu ou téléchargement) est écrite dans le journal d’audit du bon avec
  l’utilisateur, la date et l’heure et le numéro ; ces entrées ne figurent pas dans l’historique de
  la fiche, qui ne montre que les étapes du circuit. Seules les consultations **volontaires**
  comptent : le retour automatique sur la fiche après une action (demande, modification,
  validation, remise, annulation, retour, réussie ou refusée) et le rechargement partiel ne sont
  pas des consultations ; les actions restent tracées par leur propre entrée. La valorisation n’est pas concernée : CUMP inchangé (P-VAL, STK-025).
- **Mouvements** : la sortie a pour source la ligne de sortie, le retour a pour source le retour ;
  l’historique du produit les affiche « Sortie de stock » et « Retour de sortie » avec le numéro du
  bon (`BS-JJMMAA-NNN`).

## 6. Imputation et fiches Propriétaire

État du code (`PeriodeCalculatorService`) : `calculerProprietaires()` ne crée de fiche que pour les
propriétaires ayant des commissions de vente ou logistiques sur la période, puis y ajoute leurs
dépenses ; `signatureSource()` détecte les changements de données qui imposent un recalcul ;
`prevoirFiche()` ne reporte un net négatif (`report_a_deduire`) que sur une fiche complémentaire ou
une fiche qui porte déjà un report ; une période validée ou clôturée n'est jamais recalculée
(`LogicException`). Les montants positifs d'une fiche forment le brut (débit `charge_commission`),
les négatifs les déductions (crédit 467130).

| Code | Règle |
|---|---|
| STK-060 | Destination `vehicule` : la valeur de la sortie est **retenue sur une fiche du propriétaire figé** (interne ou partenaire, V2). |
| STK-061 | Destination `interne` : **aucune retenue, aucune écriture** ; la charge a été passée à la validation de la facture d'achat. |
| STK-062 | Nouvelle source de ligne : type `SORTIE_STOCK` (nouvelle valeur de `TypeLignePaiement`), **montant négatif** (déduction), source = la sortie, libellé « Sortie BS-… — véhicule ». À modifier : `calculerProprietaires()` (propriétaires à retenue en attente), `prevoirFiche()`, **`signatureSource()`** (sinon une nouvelle sortie ne déclenche pas le recalcul), l'affichage et les exports des fiches. **Une sortie n'apparaît que sur une seule fiche** : même contrôle que les dépenses (lignes figées, `depensesHorsFiches()`), plus un contrôle sous verrou à la validation de la fiche. |
| STK-063 | Propriétaire = **celui figé sur la sortie**, jamais le propriétaire actuel du véhicule (les dépenses, elles, suivent le propriétaire actuel). |
| STK-064 | **File des retenues en attente** : une sortie remise **et comptabilisée** (STK-071) est « en attente de retenue » jusqu'à ce qu'elle figure sur une fiche. Elle entre sur la **première période Propriétaire non validée dont la date de fin est ≥ sa date d'intervention**, et **crée la fiche** du propriétaire s'il n'en a pas (brut 0, véhicule immobilisé sans commission). Aucune réouverture de période validée : une intervention datée dans une période déjà validée ou clôturée passe sur la période ouverte suivante. Statut de retenue affiché sur la sortie : en attente / retenue sur la fiche FICHE-…. **À valider** (P-HF, P-PER). |
| STK-065 | **Retour après une fiche validée** : ligne de type `SORTIE_STOCK_RETOUR` sur la fiche suivante, qui **réduit les déductions** (jamais du brut : un montant positif augmenterait la charge de commission). Total des déductions = Σ retenues − Σ retours ; s'il devient négatif, l'écriture de la fiche **débite** 467130 de la différence au lieu de le créditer (`FicheComptabilisationService` à adapter). Retour avant que la sortie soit sur une fiche : la ligne de la sortie est réduite d'autant au prochain calcul. **Codé le 19/12/2026** (SOR-025, SOR-027) : « fiche validée » s'entend de toute retenue figée (période validée ou clôturée, fiche payée ou portant un report) ; une ligne par retour (source = le retour), sur la première période ouverte qui couvre la date du retour ; retours déjà déduits retrouvés à partir du montant de la retenue figée ; la régularisation de clôture débite aussi 467130 quand les déductions sont négatives. |
| STK-066 | **Net négatif** : quand les retenues d'une fiche dépassent son brut, la fiche affiche un net de 0 et le reste est **reporté** sur la fiche suivante du propriétaire, **y compris sur une première fiche** (exemple : brut 300 000, retenue 800 000 → 300 000 appliqués, 500 000 reportés). Aujourd'hui le report ne vaut que pour une fiche complémentaire ou portant déjà un report : l'étendre touche aussi les dépenses — **validé et codé le 18/12/2026** (P-NEG ; report posé à la validation de la période). **Écriture de la fiche** : elle ne crédite 467130 que des **déductions appliquées** (brut − net) ; la part reportée reste au débit de 467130 jusqu'à la fiche qui l'impute (ligne REPORT) ; la ligne de dette n'est pas écrite quand le net est nul. |
| STK-067 | Le propriétaire voit ses sorties dans l'espace client : nouvel endpoint (ou extension de `Api/Client/DepensesController`, `GET /v1/mobile/depenses/mine`) qui renvoie les sorties remises de **son** propriétaire figé : numéro, date d'intervention, véhicule, produits, quantités, montant, statut de retenue ; contrat `api-espace-client-contract.md` et export OpenAPI mis à jour. **Codé le 19/12/2026** (SOR-028) : endpoint propre `GET /v1/mobile/sorties-stock/mine` plutôt qu'une extension des dépenses (une sortie n'est pas une dépense, et son propriétaire est figé, quand une dépense suit le propriétaire actuel du véhicule) ; statut dit au propriétaire « à retenir » ou « retenue sur la fiche … ». |
| STK-068 | Fiche véhicule, onglet « Pièces » (`?tab=pieces`, `useUrlTab`), demandé par l'utilisateur : liste paginée des sorties **remises** vers ce véhicule — date d'intervention, bon, produit, quantité, valeur, propriétaire figé, statut de retenue, retours — avec un filtre de période (moteur des périodes, ADR 0057). Visible avec `vehicules.read` et `sorties-stock.read`. **Codé le 18/12/2026** (SOR-015) : route JSON propre, pour ne pas mêler sa période à celle de l'onglet Situation ; même périmètre de consultation que la liste des sorties ; statut de retenue ajouté avec STK-064. |

## 7. Règles comptables à faire valider par le comptable

Aucune règle comptable n'est modifiée sans validation. Proposition :

| Événement | Écriture proposée | Statut |
|---|---|---|
| Facture d'achat validée | D `achat` (601000) / D TVA / C 401000 — **inchangée** | existant (comptes provisoires, ADR 0022) |
| Remise vers un véhicule (interne ou partenaire) | **D `avance_tiers_proprietaire` (467130, tiers = propriétaire figé) / C `refacturation_stock`** — nouvel événement `sortie_stock_imputee` | **compte de contrepartie à choisir** ; le mapping n'existe pas (`PlanComptableBootstrapService` ne provisionne ni 781 ni ce rôle) |
| Remise pour un usage interne | aucune | proposé |
| Validation de la fiche | C 467130 = total des déductions (sorties comprises) ; D 467130 si les retours l'emportent (STK-065) | existant, à adapter |
| Annulation, retour | contrepassation, ou écriture inverse de la partie retournée ; une pièce par retour (idempotence) | proposé |

Candidats pour `refacturation_stock` : 781 « Transferts de charges d'exploitation » (annule la charge
d'achat refacturée ; aucun produit, aucune TVA) ou un compte de produit (706/707, refacturation
avec question de TVA). La recommandation technique est 781 ; le choix appartient au comptable.

| Code | Règle |
|---|---|
| STK-070 | Une pièce par sortie remise et une par retour (index `compta_pieces_idempotency_unique`, `EcritureComptableService::comptabiliser()`). |
| STK-071 | **Pas de « pièce en attente »** : le moteur résout les comptes avant de créer la pièce et lève une erreur si un compte manque. Comme pour les factures d'achat (FAF-007, `FactureFournisseurService`) : la remise physique n'est pas bloquée, l'erreur est capturée, son motif est enregistré sur la sortie, l'état comptable est affiché (Comptabilisée / Non comptabilisée) et la relance se fait depuis la fiche de la sortie ou par `comptabilite:rattraper --type=sortie-stock` (type à ajouter à `ComptabiliteRattrapageCommand`). **Une sortie non comptabilisée n'entre pas dans la file des retenues** (STK-064) : sinon la fiche créditerait 467130 d'un montant jamais débité. |
| STK-072 | La bascule (STK-081) exige que le compte de contrepartie soit paramétré et validé. |

Points à soumettre au comptable :

1. **Propriétaire interne** (V2) : la retenue crée une créance 467130 sur l'organisation elle-même,
   soldée sur sa propre fiche. C'est déjà le cas pour les dépenses. Il faut distinguer la retenue
   (décision métier, maintenue) de son règlement : une fiche du propriétaire interne ne doit pas
   produire un décaissement assimilable à un paiement à un tiers. Le diagnostic
   (`c:\tmp\diagnostic-pneus-stock.sql`, requête 2) montre si ces fiches sont aujourd'hui payées.
2. **Double comptabilisation** : la charge d'achat (601) et la contrepartie de la retenue (781) se
   compensent pour la part refacturée ; la part consommée en interne reste en charge. Aucune
   dépense de trésorerie n'est créée.
3. **Inventaire intermittent** : le stock n'a pas de compte (aucun compte 3x). La valeur du stock
   (CUMP) sert au contrôle de gestion ; une variation de stock en fin d'exercice reste à la main du
   comptable.
4. Écart entre prix facturé et coût de réception (STK-023).

## 8. Autorisations et plafonds

Réutilisation de `regles_validation_roles` (`RegleValidationRole`) et de
`ValidationParPlafondService` (règle la plus favorable parmi les rôles couvrant le site, motif de
refus, rôles pouvant valider), comme les achats et les réceptions :

| Domaine | Réglages par rôle |
|---|---|
| `sorties_stock` | périmètre de sites (son site / sélection / tous), plafond en GNF ou sans limite (vide = ne valide rien), **nouveau réglage** `peut_valider_ses_propres_sorties` (ajouté à `REGLAGES_AUTO_VALIDATION` ; jamais `peut_valider_ses_propres_bons`, qui a un autre sens) |
| `transferts_stock` | périmètre du site source (demander, valider, expédier) ; périmètre de réception du site destinataire (STK-036) ; pas de plafond en V1 |

Permissions (indépendantes, aucune implicite), à ajouter à `PermissionCatalog`,
`RolesAndPermissionsSeeder` et à l'écran des rôles :

| Permission | Action |
|---|---|
| `sorties-stock.read` / `create` / `update` | lire, demander, modifier une demande |
| `sorties-stock.valider` | valider (borné par le plafond du rôle) |
| `sorties-stock.remettre` | remettre (sortie physique) |
| `sorties-stock.annuler` | annuler avant remise |
| `sorties-stock.retour` | enregistrer un retour après remise |
| `transferts-stock.read` / `create` / `update` / `valider` / `expedier` / `receptionner` / `annuler` | circuit des transferts (`update` : modifier une demande non validée, ajouté au lot 5) |
| `transferts-stock.cloturer` | clore un transfert non reçu (STK-033) |

Aucun seuil n'est fixé par le code. Règles de départ (migration et installation) : « tous les sites,
sans limite » pour le super administrateur, **sans** auto-validation ; aucune règle pour les autres
rôles (P-DEF). **V1 (P-DEF validé le 18/12/2026)** : la règle du super administrateur est la seule
règle du domaine `sorties_stock` ; aucun écran de paramétrage n'est livré, aucun autre rôle ne peut
donc recevoir de règle, et la revérification du plafond à la remise (STK-046) est sans effet tant
que la règle est sans limite. **20/12/2026 (recette)** : l'écran **Paramètres → Sorties de
stock** (permission `parametres.update`, sur le modèle des Paramètres Achats) donne à chaque rôle
visible une règle du domaine `sorties_stock` : agences couvertes (`toutes_agences`, `son_agence`,
`agences_selectionnees`) et plafond par sortie ou sans limite ; décocher un rôle retire sa règle.
La règle seule ne donne aucun droit sans la permission `sorties-stock.valider`, et la permission
seule ne suffit pas sans règle ; le moteur (`ValidationParPlafondService`), le plafond relu à la
remise (STK-046) et les contrôles de stock restent inchangés. La règle du super administrateur
reste celle de départ tant qu'elle n'est pas modifiée. **25/12/2026** : elle est **fixe** (toutes les
agences, sans limite) : verrouillée dans l'écran, refusée par le serveur si une autre valeur est
envoyée, rétablie à chaque enregistrement et par la migration `2026_12_25_120000` pour chaque
organisation. Le moteur reste sans exception de rôle (décision du 07/10/2026) : le droit vient de
cette règle toujours présente. Pas de paliers de montant. Toute décision est
enregistrée sur le document (auteur, date, règle appliquée figée, comme
`validation_regle_snapshot` des achats).

## 9. Modèle de données proposé

| Table | Colonnes principales |
|---|---|
| `categories` (+) | `destinations_sortie` (nullable : `vehicule`, `interne`, `les_deux`, `aucune`) |
| journal d'audit des catégories | via le journal d'audit existant (`AuditLogService`) : réglage, parent, nom |
| `variante_valorisations` (lot 1) | `organization_id`, `produit_variante_id` (unique ensemble), `quantite`, `valeur`, `cump`, `ouverte_le`, horodatage |
| `valorisation_ouvertures` (lot 1) | trace de l'ouverture : `origine` (`declaree`, `reception_achat`), `quantite_sites`, `quantite_transit`, `quantite`, `cump`, `valeur`, `motif`, `justificatif`, `detail_sites`, source, auteur |
| `mouvements_stock` (+, lot 1) | `nature_valorisation`, `valeur_unitaire`, `valeur_totale`, et l'effet sur la valorisation de l'organisation `valorisation_quantite`, `valorisation_valeur` (nullables : inconnues pour l'historique et les variantes non ouvertes) |
| `regles_validation_roles` (+) | `peut_valider_ses_propres_sorties` |
| `transferts_stock` | `numero` (TS-JJMMAA-NNN), `site_source_id`, `site_destination_id`, `statut`, demandeur, `validee_par/at`, `expediee_par/at`, `motif_reliquat`, `recue_par/at`, `cloturee_non_recue_par/at`, `annulee_par/at`, motifs, `regle_validation_snapshot` |
| `transfert_stock_lignes` | `produit_variante_id`, `qte_demandee`, `qte_validee`, `qte_expediee`, `qte_recue`, `motif_ecart`, `valeur_unitaire`, mouvements de sortie et d'entrée |
| `sorties_stock` | `numero` (BS-JJMMAA-NNN), `site_id`, `destination`, `vehicule_id`, `site_beneficiaire_id`, `motif`, `motif_precision`, `date_intervention`, `date_remise`, `observations`, `statut`, demandeur, `contenu_modifie_par/at`, `validee_par/at`, `montant_estime_validation`, `regle_validation_snapshot`, `remise_par/at`, `annulee_par/at`, `motif_annulation`, `compta_erreur` ; figés à la remise : `vehicule_categorie`, `proprietaire_id`, `proprietaire_nom`, `imputation` (`retenue_proprietaire` / `charge_interne`), `montant` |
| `sortie_stock_lignes` | `produit_variante_id`, `quantite`, `qte_retournee`, `categorie_id` et `categorie_nom` figés, `destinations_appliquees`, `valeur_unitaire`, `montant`, `numero_serie`, `repere`, `mouvement_stock_id` |
| `sortie_stock_retours` | `sortie_stock_ligne_id`, `quantite`, `motif`, auteur, date, `mouvement_stock_id`, `compta_erreur` |
| `paiement_fiche_lignes` | inchangée ; nouvelles valeurs `type_ligne` = `sortie_stock`, `sortie_stock_retour` |

Pas de table générique « bons » : les deux circuits ont des statuts différents ; ils partagent la
numérotation (`ReferenceNumeroService`), le verrouillage, la règle de rôle et le modèle PDF.

## 10. Reprise de l'existant et bascule

| Code | Règle |
|---|---|
| STK-080 | **Inventaire initial** par site (dépôt et agences) : comptage physique, entrée « Reprise d'inventaire » valorisée, **sans écriture d'achat**. Valeur (P-REP) : CUMP reconstitué à partir des réceptions d'achat quand le produit en a ; sinon valeur déclarée, avec justificatif. Ouvre la valorisation de la variante (STK-027 part de cette reprise). |
| STK-081 | **Date de bascule par organisation** (paramètre). À partir de cette date, les types de dépense PNEUS (`pneus`) et Achat pneu (`achat_pneu`) sont **refusés par le serveur** à la saisie et à la soumission, puis désactivés. PNEUMATIQUE (`pneumatique`, réparations) reste une dépense. Codes présents dans le code (`SuiviCarburantPneus`, `DepenseTypesSeeder`) et dans l'export de production du 02/12/2026 ; le diagnostic du lot 0 les reconfirme avant la bascule. |
| STK-082 | Aucune dépense passée n'est réécrite ni convertie. Stat-Carburant & Pneus (`TableauDeBordCarburantPneusService`) lit les dépenses avant la bascule et les sorties après, sans doublon. |
| STK-083 | Pas de fonctionnement en parallèle des deux circuits ; bascule seulement après un test de bout en bout réussi (achat → réception au dépôt → transfert → sortie → fiche → paiement) et le compte comptable validé (STK-072). |

## 11. Lots

Découpage révisé le 15/12/2026 : le socle de valorisation passe en premier (lot 1, validé et codé).
Les lots 2 à 6 restent des propositions, soumises aux arbitrages de la section 14.

| Lot | Contenu | Dépend de | État |
|---|---|---|---|
| 0 | Diagnostic production (`c:\tmp\diagnostic-pneus-stock.sql`), arbitrages | — | fait |
| 1 | **Socle de valorisation au CUMP** : table et verrou, nature et valeur des mouvements, coût de réception, natures transmises par les transferts logistiques (perte à la réception, invalidation), retours et annulations, ouverture de la valorisation (déclarée ou à la première réception d'achat), commande de rapprochement en lecture seule, affichage du CUMP et des valeurs sur la fiche produit et dans l'historique (STK-020 à STK-029) | P-VAL | codé, non déployé |
| 2 | Catalogue : `categories.sorties_autorisees`, héritage, audit de la catégorie, aperçu d'impact, limitation des motifs d'ajustement (STK-001 à STK-015) | 0 | intégré à `dev` (PR #627 ; sorties en cours de l’aperçu ajoutées au lot 3) |
| 3 | Sorties : demande, validation par plafond, réservation, remise avec revérification du plafond, annulation, retour, PDF, règles de rôle | 1, 2, P-MOT, P-DEF | codé, non commité ([stock-sorties.md](../stock-sorties.md) ; P-MOT et P-DEF validés le 18/12/2026) |
| 4 | Imputation : file des retenues, lignes de fiche, signature, comptabilité et rattrapage, espace client, onglet véhicule | 3, compte comptable, P-CPT, P-HF, P-PER, P-NEG | proposé ; **onglet véhicule (STK-068) codé le 18/12/2026** sans le statut de retenue, seule partie indépendante des arbitrages ([stock-sorties.md](../stock-sorties.md), SOR-015) ; **19/12/2026 : file des retenues, lignes de fiche, signature, contrôle sous verrou et statut de retenue codés (SOR-020 à SOR-026), comptabilisation désactivée jusqu'à P-CPT** ; **retour après une retenue figée (STK-065) codé le même jour** ; **espace client (STK-067) codé le même jour** ; reste : écritures (STK-070 à STK-072) |
| 5 | Transferts de stock dépôt → agences, transit, clôture des non-reçus | 1, P-REC | P-REC validé le 19/12/2026 ; **19/12/2026 : socle serveur codé** (circuit, réservation, transit valorisé, perte, clôture non reçu, permissions, historique, [stock-transferts.md](../stock-transferts.md)), indépendant de l’activation des sorties ; **écrans, routes, bon PDF et parcours E2E codés le même jour** ; produits fabriqués exclus (transferts logistiques) |
| 6 | Inventaire initial par comptage, date de bascule, fermeture des types PNEUS, Stat-Carburant & Pneus | 3, 4, 5, P-REP | proposé |

Les sorties précèdent les transferts : elles portent la valeur métier (imputation) et se testent
de bout en bout au dépôt ; les lots 4 et 5 peuvent avancer en parallèle. Le correctif P-NEG
(fiches dont les retenues dépassent le brut) est un chantier indépendant et prioritaire, mené hors
de ces lots.

## 12. Scénarios de test

**Fonctionnels**

1. Pneu (catégorie héritant de `vehicule`) vers un véhicule partenaire : stock −2, valeur 2 × CUMP,
   retenue sur la fiche du propriétaire, visible dans l'espace client et l'onglet véhicule.
2. Même pneu vers un véhicule interne : retenue sur la fiche du propriétaire interne.
3. Pneu vers un usage interne : refusé (destination non autorisée).
4. Fourniture (`interne`) vers un site : stock diminué, aucune retenue, aucune écriture.
5. Produit sans catégorie, `aucune`, ou non géré en stock : refusé quelle que soit la destination.
6. Pneu diminué par ajustement « sortie exceptionnelle » : refusé ; « casse » : accepté, valorisé.
7. Catégorie changée pendant qu'une sortie est validée : la remise est refusée ; les sorties déjà
   remises gardent leur catégorie et leur valeur ; le changement apparaît au journal d'audit.
8. CUMP monté entre la validation et la remise au-dessus du plafond du validateur : remise
   refusée, sortie revenue à « Demandée ».
9. Intervention le 30/11, remise le 03/12 : mouvement daté du 03/12, retenue sur la première période
   ouverte couvrant le 30/11.
10. Changement de propriétaire du véhicule après la remise : la retenue reste sur l'ancien
    propriétaire.
11. Propriétaire sans commission sur la période : une fiche est créée et porte la retenue.
12. Retenue supérieure aux commissions sur une première fiche : le reste est reporté (si P-NEG est
    validé).
13. Retour après validation de la fiche : déductions réduites sur la fiche suivante, aucune hausse
    du brut ni de la charge de commission.
14. Sortie remise sans compte comptable paramétré : remise faite, « Non comptabilisée », absente des
    fiches ; après paramétrage et rattrapage, elle entre dans la file.
15. Transfert dépôt → agence : expédition partielle avec reliquat clos ; transit visible, disponible
    ni au dépôt ni à l'agence ; écart à la réception avec motif, sorti du transit comme perte.
16. Transfert jamais reçu : alerte après le délai réglé, clôture « non reçu » avec motif.
17. Validation au-dessus du plafond, par le demandeur, par un rôle hors périmètre ; réception d'un
    transfert hors périmètre du destinataire : refusées.
18. Après la date de bascule : dépense PNEUS refusée, PNEUMATIQUE acceptée.

**Techniques**

- Isolation entre organisations : catégorie, véhicule, site, variante d'une autre organisation
  refusés sur chaque point d'entrée.
- Concurrence (MySQL réel, comme `FactureFournisseurConcurrenceTest`) : deux validations ou deux
  remises simultanées de la même sortie ; deux sorties concurrentes sur le dernier pneu ; **deux
  réceptions d'achat simultanées de la même variante sur deux sites** (CUMP, STK-026) ; changement
  de catégorie pendant une remise (STK-013).
- Idempotence : une remise rejouée n'écrit ni second mouvement, ni seconde pièce, ni seconde ligne
  de fiche ; une sortie ne figure jamais sur deux fiches, même après recalcul.
- CUMP : réceptions successives, stock négatif puis réception, annulation d'une réception, retour de
  vente, transfert en transit (quantité valorisée inchangée), perte de transfert ; commande de
  rapprochement sans écart.
- Fiches : `signatureSource()` change à la remise d'une sortie ; période validée jamais recalculée.
- Comptabilité : D 467130 à la remise = C 467130 à la validation de la fiche ; aucune écriture pour
  l'usage interne ; erreur de compte capturée puis rattrapage ; retour > retenues : D 467130 sur la
  fiche.
- Permissions : chaque action refusée sans sa permission ; boutons masqués (`can()`).
- PDF : ajout à `ModeleDocumentPdfTest`. Périodes : écrans filtrés inscrits dans
  `RegistreFiltresPeriodeTest`. Architecture : contrôleurs à action unique, services dans
  `app/Services/Stock/` (`OrganisationArchitectureTest`).

## 13. Risques

| Risque | Parade |
|---|---|
| Dépense PNEUS saisie en plus d'une sortie | Refus serveur après la bascule (STK-081) |
| Achat payé par une dépense et par une facture d'achat | Achats seul point d'entrée (V1) ; type `achat_pneu` fermé |
| Sortie vers un usage interne ou ajustement pour éviter une retenue | Catégories de pièces véhicule sur `vehicule` seulement (STK-042) ; motifs d'ajustement limités (STK-003) |
| Retenue perdue (propriétaire sans fiche, net négatif) | File des retenues (STK-064), report du net négatif (STK-066) |
| Retenue appliquée deux fois | Une seule fiche par sortie (STK-062), contrôle sous verrou, test de recalcul |
| 467130 déséquilibré | Seules les sorties comptabilisées entrent en fiche (STK-071) |
| CUMP faux (concurrence, transit, retours) | Verrou propre (STK-026), natures de mouvement (STK-022), rapprochement (STK-027) |
| Valeur inconnue du stock existant | STK-024, inventaire valorisé avant la bascule |
| Stock réel faux au départ (variantes en double déjà constatées) | Contrôle des variantes similaires avant l'inventaire ; aucune fusion sans accord |
| Écriture comptable sans compte validé | Remise non bloquée, sortie hors file jusqu'au rattrapage ; bascule après validation du compte |
| Charge de travail du magasinier (demande, validation, remise) | Réglage « Peut valider ses propres sorties » par rôle, décidé par l'organisation |

## 14. Décisions en attente

| # | Décision | Recommandation |
|---|---|---|
| P-VAL | CUMP ou dernier prix d'achat | **Validé le 15/12/2026** : CUMP à l'échelle de l'organisation, transit inclus (STK-020 à STK-029) |
| P-CPT | Compte de contrepartie de la retenue (`refacturation_stock`), écart facture / réception, traitement et règlement de la fiche du propriétaire interne | 781 ; décision du comptable. **18/12/2026 : en attente du comptable, 781 non validé** (compte de contrepartie, traitement comptable des retenues, propriétaires internes et externes) ; le développement avance avec le paramétrage comptable isolé |
| P-REC | Quantité refusée distincte à la réception | **Validé le 19/12/2026** : non en V1 (reliquat + clôture motivée ; les écarts sont traités avec un motif et une régularisation) |
| P-HF | Fiche créée pour une retenue en attente, même sans commission | **Validé le 18/12/2026** : oui (STK-064) |
| P-PER | Retenue sur la première période ouverte couvrant la date d'intervention, sans réouverture | **Validé le 18/12/2026** : oui ; diffère des dépenses, qui rouvrent la période (ADR 0008) |
| P-NEG | Report du net négatif étendu à toutes les fiches (aussi pour les dépenses) | **Validé le 18/12/2026** : oui, **codé** (report posé à la validation de la période, écriture de la fiche corrigée, [commissions.md](../commissions.md)) ; change une règle existante des fiches |
| P-REP | Valeur de la reprise d'inventaire | CUMP reconstitué si des réceptions existent, sinon valeur déclarée avec justificatif. **Pneus** (diagnostic de production du 15/12/2026) : aucun produit pneu au catalogue, aucun achat, aucun stock dans l'application ; une dépense PNEUS correspond en général à un pneu, dimension en texte libre, prix stables → valeur déclarée, justifiée par les dernières factures du fournisseur |
| P-MOT | Liste des motifs de sortie | **Validé le 18/12/2026** : remplacement (usure), crevaison ou dommage, équipement initial, autre (précision obligatoire). Le motif est enregistré sur la sortie et figé à la remise |
| P-DEF | Règles de rôle de départ pour les sorties et les transferts | **Validé le 18/12/2026 pour la V1** : seul le super administrateur valide, sur tous les sites, sans plafond de montant, sans valider sa propre demande ; aucune autre règle. **20/12/2026** : la validation de sa propre demande est autorisée (STK-044) et les règles des autres rôles se règlent dans Paramètres → Sorties de stock (section 8). La validation est centralisée, pas par paliers de montant |

## Revue du 15/12/2026

Revue externe du brouillon. Points retenus : stock en transit et verrou du CUMP (STK-020, STK-026),
natures de valorisation (STK-022, contradiction avec l'ancien STK-048 levée), reliquat et transit
des transferts (STK-030 à STK-033), deux périmètres de transfert (STK-036), deux dates
(STK-040), plafond revérifié à la remise (STK-046), signe des retours (STK-065), net négatif
(STK-066), absence de pièce en attente (STK-071), réglage d'auto-validation propre, permissions à
cataloguer, limitation des ajustements (STK-003).

Points écartés après vérification sur `origin/dev` : `depensesHorsFiches()` existe
(`PeriodeCalculatorService`, ligne 305) ; `TableauDeBordCarburantPneusService` et les codes `pneus`
et `pneumatique` (`SuiviCarburantPneus`) existent.

## Hors périmètre signalé

- **Dépenses Véhicule sans fiche** : une dépense d'un propriétaire qui n'a aucune commission sur la
  période n'est retenue sur aucune fiche (`calculerProprietaires()` ne part que des commissions).
  Limite existante, non traitée ici ; STK-064 évite de la reproduire pour les sorties.
- **Net négatif d'une première fiche** non reporté — **corrigé le 18/12/2026 (P-NEG)** : (`prevoirFiche()` : `montant_net = max(0, net)`,
  report seulement sur une fiche complémentaire ou portant un report) : l'excédent des dépenses est
  perdu ; traité seulement si P-NEG est validé.
- **Fiche dont les déductions atteignent ou dépassent le brut : aucune écriture comptable** — **corrigé le 18/12/2026** (seules les déductions appliquées créditent l'avance, aucune ligne de dette à 0)
  (constat à la lecture du code, non reproduit par un test). `FicheComptabilisationService` écrit
  D brut / C net / C total des déductions : avec un net à 0, la ligne de dette vaut 0 et
  `EcritureComptableService::comptabiliser()` la refuse (`pourLigneInvalide`), et l'écriture n'est
  de toute façon pas équilibrée (brut ≠ net + déductions). L'erreur est seulement journalisée
  (`PeriodeValidationService`, comptabilisation « shadow ») : la fiche est validée sans pièce,
  467130 reste débité des dépenses et la charge de commission n'est pas passée. Les pneus rendront
  ce cas fréquent : à corriger avant le lot 4 (STK-066).
- Production (consommation des matières) : module futur, sur le même moteur (destination
  supplémentaire `production`).
