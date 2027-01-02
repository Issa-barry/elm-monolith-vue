# Filtres de la liste des dépenses

Écran : **Finance → Dépenses → Filtres** (`/backoffice/depenses`). Les mêmes filtres s'appliquent
à l'export Excel et à l'impression (`DepenseListingService::query()` est partagé par les trois).

## DEPFIL-001 — Propriétaire du véhicule → Véhicules

- Le filtre **Propriétaire du véhicule** liste tous les propriétaires de l'organisation qui
  possèdent au moins un véhicule. Recherche par nom, prénom ou téléphone (avec ou sans espaces).
- Il est **indépendant de la personne concernée** par la dépense : un propriétaire est proposé
  même s'il n'est le concerné d'aucune dépense, et une dépense dont il est le concerné (ex. une
  avance) ne remonte pas par ce filtre.
- Une fois le propriétaire choisi, le filtre **Véhicule** ne propose que **tous les véhicules
  rattachés à ce propriétaire** (relation `vehicules.proprietaire_id`, propriétaire actuel), y
  compris les véhicules inactifs et ceux sans dépense. Sans propriétaire, tous les véhicules de
  l'organisation sont proposés.
- Le filtre **Véhicule** accepte un ou plusieurs véhicules (`vehicule_ids[]`).
- Résultat : uniquement les dépenses imputées à un véhicule (`beneficiaire_type = vehicule`) :
  - propriétaire seul → dépenses de n'importe lequel de ses véhicules ;
  - véhicules cochés → dépenses de ces véhicules ;
  - les deux → dépenses des véhicules cochés appartenant à ce propriétaire.
- Un véhicule coché qui n'appartient pas au propriétaire choisi est retiré de la sélection avant
  l'application du filtre.
- Isolation : propriétaires et véhicules sont toujours restreints à l'organisation de
  l'utilisateur ; un identifiant d'une autre organisation ne renvoie aucune dépense.

Paramètres : `proprietaire_id`, `vehicule_ids[]`. L'ancien paramètre texte `vehicule` (nom ou
immatriculation) reste accepté par le backend pour les liens existants, mais n'est plus proposé
à l'écran.

Tests : `tests/Feature/DepenseTest.php` (section « Filtre Propriétaire → Véhicules »),
`resources/js/components/filters/__tests__/DataFilters.spec.ts` (« options dépendantes »).

## DEPFIL-002 — Tri et pagination

- Ordre de la liste, de l'export et de l'impression : date de la dépense décroissante, puis date de
  saisie décroissante, puis identifiant décroissant. L'identifiant (ULID, croissant avec la saisie)
  départage les dépenses de même date et de même seconde de saisie : leur ordre ne dépend plus du
  plan d'exécution, et une dépense à la frontière de deux pages n'apparaît jamais deux fois ni ne
  disparaît (24/11/2026).
- Pagination de 30 lignes. Le total de la pagination est celui des statistiques affichées au-dessus
  du tableau (même requête, mêmes filtres) : aucun second `COUNT`.

## DEPFIL-003 — Origine : dépenses saisies et imputations issues du stock

[ADR 0083](adr/0083-depenses-vue-consolidee-imputations-stock.md). Serveur (lot 1) et écran
(lot 2) en place depuis le 01/01/2027, export et impression (lot 3) depuis le 02/01/2027.

- Paramètre `origine` : `saisies` (par défaut, ou absent), `stock`, `toutes`. Une autre valeur est
  refusée avec un message. **Sans ce paramètre ou avec `saisies`, la liste est celle d'avant** :
  mêmes lignes, mêmes indicateurs, mêmes filtres.
- Lignes automatiques (`stock`, `toutes`) : bons de sortie **remis** et imputés au propriétaire du
  véhicule, lus depuis les bons, en lecture seule, sans rien créer en base
  (`ImputationsStockListing`). Une ligne par bon : numéro, nombre de produits, valeur remise,
  valeur retournée, net imputable (valeur − retours, jamais négatif), propriétaire et véhicule
  figés à la remise, statut de retenue du bon, statut comptable. Date : **date de remise**
  (classement et période). Identifiant `stock-<id>` : jamais celui d'une dépense.
- Un filtre propre à une famille exclut l'autre : type de dépense, statut autre que « Validée »,
  catégorie autre que « Véhicule » excluent les lignes automatiques ; `statut_imputation`
  (`non_comptabilisee`, `en_attente`, `retenue`) exclut les dépenses saisies ; avec l'origine
  `saisies` (ou sans origine), il est refusé avec un message, jamais ignoré (règles communes à la
  liste, à l'export et à l'impression : `OrigineDepenses`). Recherche : celle de
  la liste des bons (`RechercheSorties`). Montant : le net imputable. Propriétaire : le propriétaire
  figé (pour les dépenses saisies, toujours les véhicules qu'il possède aujourd'hui, DEPFIL-001).
- `toutes` : fusion par date décroissante ; à date égale, la dépense saisie d'abord ; chaque famille
  garde son ordre (DEPFIL-002 pour les dépenses). Chaque famille ne lit que les `page × 30` premières
  lignes de son tri avant la fusion. Total = dépenses + lignes automatiques, comptés séparément.
- Indicateurs : `stats` reste celui des dépenses saisies (à zéro pour `stock`) ;
  `stats_imputations_stock` (nombre, valeur remise, valeur retournée, net imputable) est à part.
  Aucun total n'additionne les deux familles.
- Droits : [depenses-visibilite.md](depenses-visibilite.md#points-dentrée-couverts).

**Écran** (lot 2, ordinateur et téléphone) :

- Tiroir de filtres, pour les détenteurs de `sorties-stock.read` seulement : **Origine** après la
  Période (« Dépenses saisies », valeur vide et choix par défaut : aucune origine dans l'adresse ;
  « Issues du stock » ; « Toutes ») et **Statut d'imputation (sorties de stock)** à la fin. Les
  choix du statut d'imputation n'apparaissent qu'avec l'origine « Issues du stock » ou « Toutes » ;
  revenir aux dépenses saisies retire le choix en cours. Le filtre Propriétaire porte une
  infobulle qui rappelle ses deux règles (propriétaire actuel / propriétaire figé à la remise).
- `saisies` : écran inchangé. `stock` et `toutes` : Net imputable et Document source juste après le
  Montant, puis Valeur remise, Valeur retournée et Statut d'imputation ; colonne Origine en `toutes`
  seulement. Pour qu'aucun défilement horizontal ne soit nécessaire à partir de 1 440 px (mesuré au
  navigateur le 02/01/2027), Valeur remise, Valeur retournée, Site et Saisi par n'apparaissent
  en colonnes qu'à partir de 1 920 px (en dessous, l'agence et « Saisi par … » figurent sous la date : l'information ne disparaît jamais), la colonne Type est élargie, les
  marges resserrées et la date d'intervention tient sur deux lignes. Une sortie de stock
  affiche « — » dans Montant, sa date de remise (date d'intervention en dessous), le matériel
  (« Produit et N autres »), les quantités pour un bon d'un seul produit, l'état du retour, le
  numéro du bon et le nombre de produits. Document source : le numéro du bon, « — » pour une
  dépense saisie (sa référence de commande reste sous le type). Dépense saisie : « — » pour les
  valeurs remise et retournée et le statut d'imputation ; net = son montant si elle est validée et
  imputée à un tiers, « — » sinon.
- Une sortie de stock n'a **aucune action de dépense** : le numéro et l'icône « Voir le bon de
  sortie » ouvrent la fiche du bon, qui applique sa propre autorisation. Même règle sur téléphone
  (carte « Sortie de stock » entièrement cliquable vers le bon, sans menu d'actions).
- Indicateurs : mêmes quatre emplacements. `toutes` : ceux des dépenses saisies, libellés
  « dépenses saisies ». `stock` : Sorties, Valeur remise, Valeur retournée, Net imputable (résumé
  du téléphone : net imputable, valeur remise, valeur retournée). Aucun bloc ajouté.
- Sous le titre : « N dépenses », « N sorties de stock » ou « N lignes » selon l'origine.

**Export CSV et impression** (lot 3, mêmes filtres, même périmètre et même ordre que la liste,
`ListeConsolideeDepenses::toutesLesLignes`, sans rien créer en base) :

- `saisies` : fichier et impression identiques à avant (14 colonnes, « Liste des dépenses » par
  agence).
- CSV `stock` et `toutes` : les 14 colonnes, puis Origine, Valeur remise, Valeur retournée, Net
  imputable, Statut d'imputation, Statut comptable, Date d'intervention, Document source et Nombre
  de produits (`ExportCsvDepensesConsolidees`). Une sortie de stock laisse **vides** « Montant
  (GNF) » et « Dépenses (GNF) » : une somme de ces colonnes n'additionne jamais les deux familles.
  Référence et Document source = numéro du bon, Date = date de remise, Concerné = propriétaire
  figé, Véhicule = immatriculation figée. Une dépense saisie laisse vides les colonnes propres au
  stock ; son net imputable suit la règle de l'écran.
- Impression `toutes` : « Dépenses saisies » puis « Imputations issues du stock », par agence,
  chacune avec ses totaux (montant ; valeur remise, valeur retournée et net). `stock` : la seconde
  partie seulement. Aucun total général commun.
- Sans `sorties-stock.read` : aucune ligne du stock, dans le fichier comme à l'impression.

Tests : `tests/Feature/Depenses/DepensesImputationsStockTest.php` (liste vérifiée aussi sous MySQL ;
export et impression compris), `resources/js/pages/Depenses/__tests__/IndexOrigine.spec.ts` (écran).

## Performances

Mesures du 24/11/2026 sur une base de test de 400 000 dépenses (200 000 pour l'organisation
mesurée), MySQL 8.4 et MariaDB 11.8.9 (moteur de production), médianes de 5 mesures, temps SQL
d'un affichage de la liste.

- **Total repris des statistiques** (DEPFIL-002) : une lecture complète de la période en moins à
  chaque affichage.
- **Index de la liste** (migration `2026_11_25_100000_optimiser_index_liste_et_statistiques_depenses`) :
  - **tri** `(organization_id, date_depense, created_at)` : InnoDB y ajoute la clé primaire, donc
    l'ordre complet date, saisie, identifiant (DEPFIL-002) est lu dans l'index, sans tri. Page de la
    liste : de 0,04–2 s à 1–40 ms selon les filtres, MySQL comme MariaDB ;
  - **couvrant** `(organization_id, statut, date_depense, deleted_at, site_id, user_id,
    depense_type_id, montant)` : même nom et mêmes trois premières colonnes que l'index d'origine ;
    les statistiques et Stat-Dépenses se lisent dans l'index seul.
  - Jamais l'un sans l'autre : l'index couvrant seul fait choisir aux deux moteurs un mauvais index
    pour la page (jusqu'à 10 s). Migration en ligne (`ALGORITHM=INPLACE, LOCK=NONE`) : 8 s pour
    400 000 dépenses sous MariaDB 11.8.9, lectures et écritures permises ; retour arrière exact.
    Coût : +47 Mo d'index pour 400 000 dépenses, moins d'1 ms par écriture.
- **Index imposé aux statistiques avec un filtre de statut**
  (`DepenseListingService::queryStatistiques`, règle `imposeIndexStatut`) : avec un statut et sans
  filtre d'agence, de type, de catégorie ni de personne concernée, les statistiques imposent l'index
  couvrant (`FORCE INDEX`, MySQL et MariaDB seulement). Laissé libre, MySQL choisit un index qui ne
  filtre que l'organisation et relit chaque dépense (5 s au lieu de 0,2 s pour « Validées · Cette
  année »). Les lignes (page, export, impression) ne reçoivent aucune indication : l'index de tri
  leur suffit, et l'index de statut imposé y ralentissait la page (1,6 s au lieu de 4 ms). Les
  filtres d'agence, de type et de personne concernée ont leur propre index, que le moteur choisit
  mieux seul.
- Lignes, montants, compteurs et pagination identiques avant et après, sur 14 scénarios et les
  deux moteurs (`tests/Feature/Depenses/DepenseListePerformanceTest.php` pour les tests).
