# Tableau de bord carburant et pneus (Stat-Carburant & Pneus)

> **Statut** : en place (02/12/2026, V1) · Menu **Tableau de bord → Autres stats → Stat-Carburant & Pneus**
> (`/backoffice/tableau-de-bord/carburant-pneus`, route `dashboard.carburant-pneus`).

Vue **strictement consultative** des dépenses de carburant et de pneus : elle lit la table
`depenses` (module Dépenses, source unique) et ne touche ni au circuit de validation
([depenses-validation.md](depenses-validation.md)) ni à la comptabilisation. **Aucune migration,
aucune donnée nouvelle à la saisie** : la V1 n'utilise que les montants existants.

| Élément | Fichier |
|---|---|
| Contrôleur | `app/Http/Controllers/Divers/IndexDashboardCarburantPneusController.php` |
| Agrégations | `app/Services/Depenses/TableauDeBordCarburantPneusService.php` |
| Fréquence de ravitaillement | `app/Services/Depenses/FrequenceRavitaillementService.php` ; définition des rotations partagée avec Stat-Véhicules : `app/Support/Vehicules/RotationsVehicule.php` |
| Anomalies de ravitaillement | `app/Services/Depenses/AnomaliesRavitaillementService.php` ; compteur et règle partagés avec le contrôle de saisie (DEPCARB-009, ADR 0080) : `app/Support/Depenses/CompteurCommandesRavitaillement.php`, `RegleRavitaillement.php` |
| Types suivis (codes exacts) | `app/Support/Depenses/SuiviCarburantPneus.php` |
| Page | `resources/js/pages/DashboardCarburantPneus.vue` |
| Sections, graphiques, tableaux | `resources/js/components/dashboard/carburant-pneus/` ; cartes : `shared/LignesIndicateursApollo.vue` ; agences : `depenses/DepensesBarresWidget.vue` |
| Filtres | `SelecteurPeriode.vue`, `SelecteurAgence.vue`, `resources/js/components/filters/SelecteurVehicule.vue` |
| Tests | `tests/Feature/DashboardCarburantPneusTest.php`, `tests/Feature/FrequenceRavitaillementTest.php`, `tests/Feature/AnomaliesRavitaillementTest.php`, `tests/Feature/TableauxDeBordActivationTest.php`, `tests/Feature/Periodes/RegistreFiltresPeriodeTest.php`, `resources/js/components/dashboard/carburant-pneus/__tests__/`, `resources/js/pages/__tests__/DashboardCarburantPneus.spec.ts`, `resources/js/components/__tests__/AppSidebarTableauDeBord.spec.ts` |

## Types de dépense suivis (décision V1 du 02/12/2026)

Les types sont reconnus par leur **code exact** (`depense_types.code`, unique par organisation,
fixé à la création du type et jamais modifié ensuite, même si le libellé change). Aucune recherche
sur le libellé : un nouveau type « Gasoil » n'entre pas dans le tableau de bord sans modification
de `SuiviCarburantPneus`.

| Section | Rubrique | Codes | Production (02/12/2026) |
|---|---|---|---|
| Carburant véhicules | Carburant véhicules | `carburant`, `carburant_vehicule` | CARBURANT (Véhicule, commande obligatoire) |
| Groupe électrogène | Carburant groupe électrogène | `carburant_groupe` | CARBURANT GROUPE (Interne) |
| Pneumatiques | Achats de pneus | `pneus`, `achat_pneu` | PNEUS (Véhicule) |
| Pneumatiques | Pneumatique, **affiché à part** | `pneumatique` | PNEUMATIQUE (Véhicule) |

- `carburant_vehicule`, `achat_pneu` et `carburant_groupe` sont les codes du jeu de types par
  défaut d'une nouvelle organisation (`DepenseTypesSeeder`, « Carburant groupe électrogène »).
- **Pneumatique** n'est jamais assimilé à un achat de pneu : à environ 64 000 GNF en moyenne contre
  415 000 GNF pour PNEUS, il recouvre probablement des réparations. Il a sa carte, sa colonne et sa
  série, jamais additionnées aux achats de pneus dans un même indicateur.
- **Exclus de la V1**, à intégrer après clarification métier : `carburant_2` (« CARBURANT
  INTERNE » depuis le 03/12/2026, ADR 0076, Interne, environ 4,4 M GNF par dépense : risque de double compte s'il s'agit de
  carburant mis ensuite dans les véhicules), `vulganisateur`, `geante`, `touplex`.
- Aucun type n'est fusionné ni modifié. Un type désactivé ou supprimé garde ses dépenses dans le
  tableau de bord.

## Accès et périmètre

- **Activation** : désactivé par défaut (Paramètres → Tableaux de bord, clé
  `tableau_de_bord.carburant_pneus`) ; désactivé, il quitte le menu et sa route est refusée avant
  tout calcul ([tableaux-de-bord-activation.md](tableaux-de-bord-activation.md), ADR 0071).
- **Droit** : `depenses.read`, module Dépenses actif — les mêmes que la liste des dépenses et
  Stat-Dépenses. Aucune permission dédiée. Liens vers les fiches véhicule seulement avec
  `vehicules.read`.
- **Périmètre** : celui de la liste des dépenses, `DepensePerimetre::appliquer`
  ([depenses-visibilite.md](depenses-visibilite.md)).
- **Filtre agence** : les agences du filtre de la liste (`DepensePerimetre::sitesProposes`) ;
  une agence hors de cette liste est refusée avec un message. Masqué avec une seule agence.
- **Filtre véhicule** : les véhicules (non supprimés) de l'organisation ; tout autre identifiant est
  refusé avec un message. Il ne s'applique qu'aux sections par véhicule (carburant véhicules,
  pneumatiques) : sur l'onglet Groupe électrogène il est masqué et la page rappelle qu'il ne
  s'applique pas.
- **Filtre période** : celui des autres tableaux de bord (`Periode::TABLEAU_DE_BORD`, dates libres
  comprises), « Ce mois » par défaut. Chaque filtre conserve les autres et l'onglet ouvert.

## Règles de calcul

- **Montants et nombres** : dépenses au statut **Validé** seulement (payée = validée, comme
  Stat-Dépenses).
- **En attente de validation** : dépenses **Soumises**, comptées à part (nombre et montant), jamais
  dans les montants validés.
- Brouillons, rejetées, annulées et supprimées : exclues partout.
- **Date** : `date_depense`, bornes de la période incluses. **Agence** : agence de la dépense
  (`site_id`) ; une dépense sans agence forme « Sans agence ». **Véhicule** : bénéficiaire Véhicule
  de la dépense.
- **Aucune quantité** : la dépense n'enregistre ni litres, ni nombre de pneus, ni kilométrage. Le
  tableau de bord ne calcule donc ni prix au litre, ni prix par pneu, ni consommation. Les litres
  parfois écrits dans le commentaire (« 20l ») ne sont pas lus.

## Contenu de la page

Trois onglets, l'onglet actif dans l'adresse (`?tab=carburant|groupe|pneus`, `useUrlTab`) :

| Section | Cartes | Graphiques et tableaux |
|---|---|---|
| Carburant véhicules | Montant validé, Dépenses validées, En attente de validation | Évolution, Répartition par agence, Classement des véhicules, Historique (avec la commande de référence, ADR 0031) |
| Groupe électrogène | Montant validé, Dépenses validées, En attente de validation | Évolution, Répartition par agence, Historique |
| Pneumatiques | Achats de pneus, Pneumatique (montant et nombre de chaque), En attente de validation | Évolution (deux séries empilées), Répartition par agence, Classement des véhicules (une colonne par rubrique), Historique (avec le type) |

- **Évolution** : une barre par jour jusqu'à 31 jours, par mois au-delà (`TranchesPeriode`, comme
  les autres tableaux de bord).
- **Classement des véhicules** : du plus gros montant validé au plus petit ; part du total de la
  section, nombre de dépenses, date de la dernière dépense. Un véhicule supprimé reste affiché, sans
  lien.
- **Historique** : dépenses validées et soumises de la période, les plus récentes d'abord, 20 par
  page, **paginées par le serveur** (`page_carburant`, `page_groupe`, `page_pneus`). Changer de page
  ne recharge que l'historique de la section (rechargement partiel Inertia). Chaque ligne ouvre la
  dépense d'origine (`/backoffice/depenses/{id}`) ; statut en point coloré (`StatusDot`).
- Section sans aucun type suivi dans l'organisation : un message l'indique, les chiffres sont à zéro.

## Fréquence de ravitaillement (03/12/2026)

Onglet **Carburant véhicules**, **véhicule sélectionné** seulement : combien de voyages le véhicule
fait-il entre deux pleins ? Il s'agit des pleins **enregistrés dans Dépenses**, **pas d'une mesure
de consommation** : ni litres, ni distance, ni distinction entre un plein complet et un appoint.

### Règles (FREQ-001 à FREQ-008)

- **FREQ-001 — Plein** : dépense **validée** d'un type Carburant véhicules (`carburant`,
  `carburant_vehicule`), bénéficiaire le véhicule, non supprimée. Les dépenses `carburant_2`
  (catégorie Interne) ne sont rattachées à aucun véhicule : elles n'entrent pas dans ce calcul
  individuel.
- **FREQ-002 — Pleins d'un même jour (D4)** : un seul ravitaillement journalier, montants
  additionnés, signalé dans l'historique (« 2 pleins regroupés »).
- **FREQ-003 — Voyage (D1)** : une **rotation** de Stat-Véhicules, définition unique
  `RotationsVehicule` ([tableau-de-bord-vehicules.md](tableau-de-bord-vehicules.md#rotations-période)) :
  vente partie avec ce véhicule (chargement validé, ou validation au comptoir) ou transfert parti,
  hors annulés. Des ventes chargées à quelques minutes d'écart comptent chacune.
- **FREQ-004 — Convention du jour (D2)** : les dépenses et les transferts n'ont pas d'heure ; les
  voyages d'un intervalle sont ceux des jours **[plein précédent, plein suivant[** : le plein du jour
  J couvre les voyages du jour J.
- **FREQ-005 — Période** : un intervalle appartient à la période par son **plein de fin** ; son
  plein de début peut précéder la période (dernier plein avant le début, relu).
- **FREQ-006 — Signalement (D5)** : intervalle de **plus de 7 jours** (strictement) ou **sans
  voyage**, signalé en ambre ; **toujours compté** dans la répartition, la médiane et la moyenne.
- **FREQ-007 — Indicateurs (D6)** : la **médiane** en avant (une décimale si le nombre d'intervalles
  est pair : « 3,5 »), la **moyenne** en second, à une décimale, avec la mention de sa sensibilité aux
  intervalles très longs. La répartition liste **toutes** les valeurs constatées (0, 1, 2… n voyages),
  avec le nombre de fois et la part (`lib/pourcentages.ts`).
- **FREQ-008 — Intervalle en cours** (dernier plein → aujourd'hui, si la période va jusqu'à
  aujourd'hui) : affiché à part, **jamais compté** comme un intervalle complet.

Le **filtre agence ne s'applique pas** : tous les pleins et voyages du véhicule sont comptés (sinon
les intervalles seraient faux).

### Droits et périmètre (D3)

- `depenses.read`, **`ventes.read`** et **`logistique.read`**, modules Dépenses, Ventes et
  Logistique actifs ; sinon un message, **aucun chiffre** (état `droits`).
- Vision de toutes les agences (`User::voitToutesLesAgences()`) : toutes les données du véhicule.
- Périmètre limité : calcul sur les données complètes du véhicule, puis contrôle serveur que chaque
  plein utilisé est dans `DepensePerimetre` et chaque rotation dans ses agences (agence de la vente,
  agence de départ du transfert). Un seul élément hors périmètre : **aucune statistique** n'est
  transmise (ni date, ni montant, ni nombre, ni identifiant), seulement l'état `hors_perimetre` et
  une explication. Les voyages du jour du dernier plein d'une période passée appartiennent à
  l'intervalle suivant : ils ne sont ni lus ni contrôlés.

### Contenu

Cartes Médiane, Intervalles analysés (avec les intervalles signalés) et Moyenne ; intervalle en
cours ; graphique et tableau « Voyages entre deux pleins | Nombre de fois | Part » ; historique des
intervalles (plein précédent et suivant : date liée à la dépense et montant ; jours ; voyages ;
signalement), du plus récent au plus ancien, **20 par page, paginé par le serveur**
(`page_intervalles`, rechargement partiel de `frequence_intervalles` seul, sans les statistiques).

### Limites constatées en production (diagnostic du 03/12/2026)

- Historique des pleins depuis le **03/10/2026** seulement.
- **±1 à 2 voyages par intervalle** : 69 % des journées-véhicule comptent au moins 2 voyages, et la
  commande rattachée au plein ne dit pas à quel moment de la journée il a eu lieu (répartie presque
  uniformément dans la journée).
- Environ **10 % des voyages** sont des ventes chargées à moins de 5 minutes d'écart (D1 : comptées
  séparément).
- **10 % des pleins journaliers** regroupent 2 ou 3 pleins (D4).
- Environ **10 % des intervalles** dépassent 15 voyages, surtout sur des véhicules rarement
  ravitaillés dans Dépenses : probablement des pleins non enregistrés par véhicule ; ils restent
  affichés et signalés au-delà de 7 jours. La médiane (4 en production) est plus représentative que
  la moyenne (6,4).

## Anomalies de ravitaillement (13/12/2026)

Carte de **conformité** de l'onglet Carburant véhicules, pour tous les véhicules : pleins faits avant
le nombre de commandes requis depuis le plein précédent (règle DEPCARB-009, seuil de Paramètres →
Dépenses). Règles, classes et décisions : [anomalies-ravitaillement.md](anomalies-ravitaillement.md).

- Le compte vient **uniquement** du compteur partagé (rang de la commande rattachée à chaque plein,
  ADR 0031), jamais de la convention du jour de la fréquence ; pleins d'un même jour évalués un par
  un ; compteur toutes agences confondues.
- Classes : anomalie **avérée** (saisie après l'activation du contrôle, rouge), **écart potentiel**
  (avant, ambre), **indéterminé** (gris, compté à part : plein ou plein précédent sans commande, vente
  annulée après le plein).
- Indicateur principal : **véhicules distincts** ; part des pleins sous le seuil rapportée aux
  **pleins évaluables**, jamais à tous les pleins.
- Filtres : période (date du plein), agence (de la dépense), véhicule. Droits D3 comme la fréquence ;
  périmètre limité : véhicule exclu si un plein ou une commande utilisés sortent du périmètre, avec
  une mention sans chiffre.
- Propriétés Inertia `anomalies` et `anomalies_detail` (paginé par `page_anomalies`), une seule
  évaluation par requête.

## Performances

Chaque section et chaque historique est une propriété Inertia calculée à la demande. Par section :
une somme par jour × type × statut, une somme par agence et une somme par véhicule × type ; une
page d'historique (une jointure par ligne affichée sur les types, agences, véhicules et commandes) ;
puis deux petites lectures de libellés (agences, véhicules). Le nombre de requêtes ne dépend ni du
nombre de dépenses ni du nombre de véhicules (test « N+1 »). Les sommes imposent l'index
`(organization_id, statut, date_depense, …)` de Stat-Dépenses, couvrant pour les totaux par type et
agence ; la somme par véhicule relit les lignes de la période (bénéficiaire hors de l'index), soit
quelques milliers de dépenses de carburant par an.

**Fréquence de ravitaillement** : propriétés `frequence` et `frequence_intervalles`, calculées
seulement avec un véhicule choisi, à partir d'un seul calcul par requête : 2 lectures de pleins
(période, plein précédent), 2 de rotations (ventes, transferts), et, en périmètre limité, 1 comptage
des pleins visibles et 2 lectures des agences de l'utilisateur, soit 7 requêtes au plus, quel que
soit le volume (test). Toutes partent d'un index du véhicule : `dep_org_ben_idx` (croisé avec
l'index du type de dépense), index `vehicule_id` des ventes et des transferts. Plans vérifiés sous
MySQL 8.4 sur 60 000 dépenses, 50 000 ventes et 6 000 transferts : aucun parcours de table, environ
55 ms pour l'ensemble. Aucune migration.

## Évolutions envisagées (hors V1)

- Intégrer les types exclus après clarification métier (`carburant_2`, `vulganisateur`, `geante`,
  `touplex`).
- Quantités (litres, nombre de pneus) saisies une seule fois sur la dépense, puis prix au litre et
  prix par pneu ; kilométrage et consommation avec Stat-Véhicules (lot V4).
- Sens métier des dépenses `carburant_2` (non rattachées à un véhicule) : à confirmer avant toute
  explication des intervalles longs.
- **Performance des anomalies sur longue période** (sujet ouvert le 13/12/2026) : « Cette année »
  prend 5,7 s (administrateur) et 5,2 s (agent limité) sur environ 2,5 fois une année de production,
  contre 1,3 s pour « Ce mois ». Piste : index composite (véhicule, date de création) sur les ventes et
  les transferts, à décider après mesure de son coût sur les écritures et les autres requêtes ; pas de
  migration pour l'instant (décision du 13/12/2026).
- **Seuil historisé** : évaluer chaque plein avec le seuil en vigueur à sa date (chantier du
  paramétrage DEPCARB-009) ; d'ici là, le seuil actuel est appliqué à tout l'historique et la carte le
  signale.
