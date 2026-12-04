# Tableau de bord carburant et pneus (Stat-Carburant & Pneus)

> **Statut** : en place (02/12/2026, V1) · Menu **Tableau de bord → Stat-Carburant & Pneus**
> (`/backoffice/tableau-de-bord/carburant-pneus`, route `dashboard.carburant-pneus`).

Vue **strictement consultative** des dépenses de carburant et de pneus : elle lit la table
`depenses` (module Dépenses, source unique) et ne touche ni au circuit de validation
([depenses-validation.md](depenses-validation.md)) ni à la comptabilisation. **Aucune migration,
aucune donnée nouvelle à la saisie** : la V1 n'utilise que les montants existants.

| Élément | Fichier |
|---|---|
| Contrôleur | `app/Http/Controllers/Divers/IndexDashboardCarburantPneusController.php` |
| Agrégations | `app/Services/Depenses/TableauDeBordCarburantPneusService.php` |
| Types suivis (codes exacts) | `app/Support/Depenses/SuiviCarburantPneus.php` |
| Page | `resources/js/pages/DashboardCarburantPneus.vue` |
| Sections, graphiques, tableaux | `resources/js/components/dashboard/carburant-pneus/` ; cartes : `shared/LignesIndicateursApollo.vue` ; agences : `depenses/DepensesBarresWidget.vue` |
| Filtres | `SelecteurPeriode.vue`, `SelecteurAgence.vue`, `resources/js/components/filters/SelecteurVehicule.vue` |
| Tests | `tests/Feature/DashboardCarburantPneusTest.php`, `tests/Feature/TableauxDeBordActivationTest.php`, `tests/Feature/Periodes/RegistreFiltresPeriodeTest.php`, `resources/js/components/dashboard/carburant-pneus/__tests__/`, `resources/js/pages/__tests__/DashboardCarburantPneus.spec.ts`, `resources/js/components/__tests__/AppSidebarTableauDeBord.spec.ts` |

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

## Performances

Chaque section et chaque historique est une propriété Inertia calculée à la demande. Par section :
une somme par jour × type × statut, une somme par agence et une somme par véhicule × type ; une
page d'historique (une jointure par ligne affichée sur les types, agences, véhicules et commandes) ;
puis deux petites lectures de libellés (agences, véhicules). Le nombre de requêtes ne dépend ni du
nombre de dépenses ni du nombre de véhicules (test « N+1 »). Les sommes imposent l'index
`(organization_id, statut, date_depense, …)` de Stat-Dépenses, couvrant pour les totaux par type et
agence ; la somme par véhicule relit les lignes de la période (bénéficiaire hors de l'index), soit
quelques milliers de dépenses de carburant par an.

## Évolutions envisagées (hors V1)

- Intégrer les types exclus après clarification métier (`carburant_2`, `vulganisateur`, `geante`,
  `touplex`).
- Quantités (litres, nombre de pneus) saisies une seule fois sur la dépense, puis prix au litre et
  prix par pneu ; kilométrage et consommation avec Stat-Véhicules (lot V4).
