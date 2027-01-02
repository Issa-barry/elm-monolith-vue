# ADR 0083 — Dépenses : vue consolidée des dépenses saisies et des imputations issues du stock

- **Date** : 2027-01-01
- **Statut** : **accepté, lots 1, 2 et 3 faits** (serveur et écran le 01/01/2027, commit
  8e878c13 ; largeur du tableau et lot 3, export et impression, le 02/01/2027, commit 4a3676b1 ;
  pull request #649 vers `dev`, non déployé). Les six
  arbitrages ont été rendus par le propriétaire du produit le 01/01/2027 (section 3). Le développement suit le découpage en lots de la section 11.
- **Périmètre** : page Finance › Dépenses (liste, export CSV, impression), cf.
  [depenses-filtres.md](../depenses-filtres.md), [depenses-visibilite.md](../depenses-visibilite.md)
- **S'appuie sur, sans le modifier** : [ADR 0079](0079-moteur-commun-de-stock-et-sorties.md)
  (sorties de stock : valeur figée à la remise, propriétaire figé, retours, file des retenues
  STK-060 à STK-068, écritures STK-070 à STK-072 en attente de P-CPT),
  [ADR 0065](0065-visibilite-des-depenses-par-agence.md) (périmètre de consultation des dépenses),
  [ADR 0057](0057-standard-unique-des-periodes.md) (moteur des périodes)
- **Hors périmètre** : Stat-Dépenses, Stat-Carburant & Pneus, caisse et trésorerie, rapports de
  charges, remise d'agent, fiches Propriétaire, comptabilité, moteur du coût moyen (CUMP),
  mouvements de stock, activation des retenues de stock (P-CPT)

## 1. Contexte

Le responsable financier veut voir, au même endroit, tout ce qui est imputé aux propriétaires de
véhicules. Aujourd'hui, deux familles coexistent sans vue commune :

| Famille | Enregistrement | Effet financier | Propriétaire retenu |
|---|---|---|---|
| **Dépense saisie** (carburant, pneus achetés en dépense…) | `depenses`, saisie et validation dans Dépenses | Sortie de trésorerie à la validation ; pour les catégories Véhicule et Propriétaire, avance à récupérer sur le tiers (467130), déduite de la fiche Propriétaire | Propriétaire **actuel** du véhicule (STK-063) |
| **Imputation issue du stock** (pièce sortie du stock et remise pour un véhicule) | `sorties_stock`, `sortie_stock_lignes`, `sortie_stock_retours` | **Aucune** sortie de trésorerie : le matériel a été payé à l'achat. Retenue sur la fiche Propriétaire seulement une fois la sortie comptabilisée, ce qui attend P-CPT (SOR-021) | Propriétaire **figé à la remise** (SOR-020) |

Le 31/12/2026, l'audit a montré qu'aucune autre source automatique n'impute aujourd'hui un montant
à un propriétaire. Les reports d'une fiche à l'autre (ligne « Report de déduction ») sont une
mécanique des fiches, pas des opérations. Les variables de paie concernent les salariés. La retenue
d'une casse sur un livreur n'est qu'une évolution envisagée ([ecarts-logistiques.md](../ecarts-logistiques.md)).

Créer une vraie dépense pour chaque sortie a été écarté (section 9) : elle ferait sortir l'argent
une seconde fois, activerait les retenues sans P-CPT, changerait le propriétaire retenu, ignorerait
les retours et doublerait la retenue.

## 2. Décision

La page Dépenses affiche, **à la demande**, les imputations issues du stock à côté des dépenses
saisies. Ces imputations sont **lues** depuis les bons de sortie, en lecture seule, **sans créer
aucune ligne** en base (ni dépense, ni imputation de dépense, ni écriture comptable, ni mouvement
de stock). Les deux familles restent distinctes : leurs montants ne sont **jamais additionnés**.

## 3. Arbitrages rendus le 01/01/2027

| N° | Arbitrage | Décision |
|---|---|---|
| 1 | Origine par défaut | **Dépenses saisies** : à l'ouverture, la page est identique à aujourd'hui |
| 2 | Choix de l'origine | **Filtre « Origine » dans le tiroir de filtres**, sans onglet (standard A2) |
| 3 | Droit d'accès aux lignes automatiques | **Permission `sorties-stock.read`**, avec le périmètre des bons de sortie, contrôlée par le serveur |
| 4 | Date des lignes automatiques | **Date de remise** ; la date d'intervention reste une information secondaire |
| 5 | Résumé supplémentaire dans « Toutes » | **Non en V1** : aucune carte ni résumé ajouté |
| 6 | Signal de doublon possible | **Non en V1** : aucun avertissement ni blocage ; lot ultérieur possible |

## 4. Règles

| Code | Règle |
|---|---|
| DEPIMP-001 | **Origine** : paramètre `origine` de la liste, de l'export et de l'impression. Valeurs `saisies`, `stock`, `toutes`. **Absent ou `saisies`** : comportement actuel, à l'identique (lignes, colonnes, quatre indicateurs, filtres, export, impression, bouton « Nouvelle dépense »). Les adresses et filtres enregistrés existants, qui n'ont pas ce paramètre, restent donc inchangés. Une valeur inconnue est refusée avec un message, jamais remplacée en silence. |
| DEPIMP-002 | **Lignes automatiques retenues** : sorties `statut = remise` **et** `imputation = retenue_proprietaire` (destination véhicule, figée à la remise). Sont exclues : les sorties pour usage interne (`charge_interne`), les sorties demandées, validées non remises et annulées. |
| DEPIMP-003 | **Une ligne par bon de sortie**, qui affiche le **numéro du bon** et le **nombre de produits**. Matériel : le produit de la première ligne du bon, suivi de « et N autres » s'il y en a plusieurs. Quantités remise et retournée : affichées seulement pour un bon d'une seule ligne, sinon « — ». Le détail de chaque ligne (produit, quantité remise, quantité retournée, valeur) se consulte dans la **fiche du bon**, ouverte depuis la ligne (DEPIMP-009). |
| DEPIMP-004 | **Montants** : valeur remise = `sorties_stock.montant` (figée à la remise) ; valeur retournée = somme des `sortie_stock_retours.montant` ; **net imputable** = valeur remise − valeur retournée, jamais négatif. C'est le calcul de `RetenuesSortiesStockService::montantRetenu`, réutilisé et non recopié : un test vérifie que les deux donnent le même résultat. |
| DEPIMP-005 | **Sortie intégralement retournée** : elle reste visible (ex. 360 000 remis, 360 000 retournés, **0** net), avec la mention « Retour intégral » (ou « Retour partiel ») de `SortieStock::libelleEtatRetour`. Son statut d'imputation n'est pas modifié artificiellement. |
| DEPIMP-006 | **Propriétaire et véhicule** : ceux figés à la remise (`proprietaire_id`, `proprietaire_nom`, `vehicule_immatriculation`), jamais le propriétaire actuel du véhicule. |
| DEPIMP-007 | **Statut d'imputation** : celui de `RetenuesSortiesStockService::statut`, avec ses libellés : « Non comptabilisée : retenue en attente du paramétrage comptable », « En attente de retenue », « Retenue sur la fiche FICHE-… ». Tant que P-CPT n'est pas tranché, toutes les lignes sont « Non comptabilisée ». Une ligne automatique n'est **jamais** présentée comme comptabilisée sans `comptabilisee_at`. |
| DEPIMP-008 | **Date** : date de remise (`date_remise`) pour le classement, la période et l'affichage. La date d'intervention est affichée en information secondaire. |
| DEPIMP-009 | **Lecture seule** : aucune action (valider, rejeter, modifier, supprimer, historique de dépense) sur une ligne automatique. Un clic ouvre le bon de sortie (sa fiche, avec sa propre autorisation). « Nouvelle dépense » ne crée que des dépenses saisies. |
| DEPIMP-010 | **Aucune écriture** : afficher, filtrer, exporter ou imprimer des lignes automatiques ne crée ni ne modifie aucune ligne en base. |

## 5. Droits d'accès

| Code | Règle |
|---|---|
| DEPIMP-020 | L'accès à la page reste celui d'aujourd'hui (`DepensePolicy::viewAny`), tout comme l'export et l'impression. |
| DEPIMP-021 | Les lignes automatiques exigent **en plus** `sorties-stock.read`, contrôlée par le serveur. Sans elle, **aucune** ligne automatique n'est renvoyée, avec n'importe quelle origine, export et impression compris. Le repli « ses propres demandes » de `PerimetreConsultationSorties` (permission de demander seule) ne s'applique **pas** ici : un demandeur sans `sorties-stock.read` ne voit aucune ligne automatique. |
| DEPIMP-022 | Avec `sorties-stock.read`, le périmètre est exactement celui de la liste des bons de sortie, appliqué par le serveur dans la requête : `PerimetreConsultationSorties::appliquer` (organisation ; agences accessibles ; plus, comme dans la liste des bons, ceux que l'utilisateur a lui-même demandés ou validés dans une autre agence). Aucun écran n'en montre davantage que la liste des bons. Le filtre Agence (`site_ids[]`) ne fait que restreindre ce périmètre, sur l'agence de la sortie (`sorties_stock.site_id`), exactement comme dans la liste des bons : une agence demandée ne renvoie que les bons de cette agence déjà visibles dans la liste des bons (par exemple ceux que l'utilisateur y a lui-même demandés ou validés). |
| DEPIMP-023 | Le choix « Issues du stock » et « Toutes » n'est proposé dans le tiroir qu'aux utilisateurs qui ont `sorties-stock.read`. Ce masquage n'est qu'un confort : une demande `origine=stock` ou `toutes` envoyée sans la permission renvoie des dépenses saisies seules pour `toutes` et une liste vide pour `stock`, sans erreur. |
| DEPIMP-024 | Les dépenses saisies gardent leur périmètre, `DepensePerimetre` (ADR 0065), inchangé. |

## 6. Filtres

Ordre du tiroir inchangé (A2), le filtre **Origine** ajouté après la Période, et **Statut
d'imputation** à la fin. Règle générale : **un filtre propre à une famille exclut l'autre famille**
quand il est renseigné.

| Filtre | Dépenses saisies | Lignes automatiques |
|---|---|---|
| Agence (`site_ids[]`) | Inchangé | Agence de la sortie, dans le périmètre DEPIMP-022 |
| Statut | Inchangé | Une sortie remise compte comme « Validée » : les autres statuts excluent les lignes automatiques |
| Recherche (`search`) | Inchangée | N° du bon, immatriculation figée, nom du propriétaire figé, nom ou SKU d'un produit du bon |
| Période | Inchangée (date de la dépense) | Date de remise, via le moteur des périodes (`Periode::appliquer`) |
| Origine (`origine`) | — | Saisies (par défaut) / Issues du stock / Toutes |
| Concerné (`concerne`) | Inchangé | Nom du propriétaire figé |
| Téléphone du concerné | Inchangé | Téléphone actuel du propriétaire figé |
| Propriétaire (`proprietaire_id`) | Inchangé (véhicules qu'il possède aujourd'hui) | Propriétaire figé à la remise |
| Véhicules (`vehicule_ids[]`), Véhicule (`vehicule`) | Inchangés | Véhicule de la sortie ; texte sur l'immatriculation figée |
| Type de dépense (`type`) | Inchangé | **Exclut** les lignes automatiques |
| Catégorie (`categorie`) | Inchangée | Une sortie compte comme « Véhicule » : les autres catégories l'excluent |
| Montant (`montant`) | Inchangé | Porte sur le **net imputable** |
| Statut d'imputation (`statut_imputation`, nouveau) | **Exclut** les dépenses saisies ; avec `origine=saisies` (ou sans origine), refusé avec un message | Non comptabilisée / En attente de retenue / Retenue sur une fiche |

Le filtre Propriétaire ne suit pas la même règle dans les deux familles, et c'est voulu (STK-063 :
les dépenses suivent le propriétaire actuel ; SOR-020 : les sorties, le propriétaire figé).
L'infobulle du filtre le dit.

## 7. Liste, indicateurs, export et impression

| Code | Règle |
|---|---|
| DEPIMP-030 | **Colonnes** : avec `origine=saisies`, les colonnes actuelles. Avec `stock` ou `toutes`, la liste ajoute Net imputable et Document source juste après le Montant (numéro du bon ; « — » pour une dépense saisie, dont la référence de commande reste affichée sous le type), puis Valeur remise, Valeur retournée et Statut d'imputation ; la colonne Origine (« Saisie » / « Sortie de stock ») n'apparaît qu'en `toutes`, toutes les lignes de `stock` ayant la même origine. Largeur (décision du propriétaire du produit, 02/01/2027, mesurée au navigateur : aucun défilement horizontal à partir de 1 440 px) : Valeur remise, Valeur retournée, Site et Saisi par n'apparaissent en colonnes qu'à partir de 1 920 px ; en dessous, l'agence et « Saisi par … » figurent sous la date, pour que l'information ne disparaisse jamais ; colonne Type élargie, marges resserrées, date d'intervention sur deux lignes. Le Montant d'une ligne automatique affiche « — ». Pour une dépense saisie, la valeur remise et la valeur retournée affichent « — », et le net imputable est son montant si elle est **validée** et imputée à un tiers (catégorie autre qu'Interne), « — » sinon (dépense interne, brouillon, soumise, rejetée ou annulée : rien n'est imputé). Même règle sur la liste mobile. |
| DEPIMP-031 | **Indicateurs** : les quatre emplacements actuels, **sans carte ni résumé ajouté** (arbitrage 5). `saisies` et `toutes` : les quatre indicateurs actuels, calculés **sur les dépenses saisies seulement** ; en `toutes`, leur libellé précise « dépenses saisies ». `stock` : les mêmes emplacements avec les libellés Sorties, Valeur remise, Valeur retournée, Net imputable. Aucun montant n'additionne les deux familles. |
| DEPIMP-032 | **Pagination** : 30 lignes, triées par date décroissante (date de la dépense ou date de remise), puis par origine et identifiant pour un ordre stable d'une page à l'autre. Total = nombre de dépenses saisies + nombre de lignes automatiques, calculés séparément. |
| DEPIMP-033 | **Export CSV** : avec `origine=saisies`, fichier identique à aujourd'hui (14 colonnes). Avec `stock` ou `toutes`, les 14 colonnes, suivies de Origine, Valeur remise, Valeur retournée, Net imputable, Statut d'imputation, Statut comptable, Date d'intervention, Document source et Nombre de produits. Pour une ligne automatique, la colonne « Montant (GNF) » reste **vide**, pour qu'une somme de cette colonne dans un tableur n'additionne jamais les deux familles ; ses montants sont **uniquement** dans « Valeur remise », « Valeur retournée » et « Net imputable ». Référence = n° du bon, Date = date de remise, Type = « Sortie de stock », Catégorie = Véhicule, Concerné = propriétaire figé, Véhicule = immatriculation figée. |
| DEPIMP-034 | **Impression** : avec `saisies`, identique à aujourd'hui. Avec `toutes`, deux parties, « Dépenses saisies » (présentation actuelle, totaux par agence) et « Imputations issues du stock » (valeur remise, valeur retournée et net, totaux par agence) ; avec `stock`, la seconde partie seulement, l'origine excluant les dépenses saisies. Aucun total général commun. |

## 8. Performances

- **`saisies`** : le code actuel (`DepenseListingService`, index imposé aux statistiques), inchangé.
- **`stock`** : lecture de `sorties_stock` par l'index existant (`organization_id`, `statut`) ; les
  retours sont additionnés par une sous-requête groupée, et les statuts d'imputation de la page sont
  lus en une requête pour les 30 lignes (même règle que `RetenuesSortiesStockService::statut`,
  jamais une requête par ligne).
- **`toutes`** : chaque famille ne lit que les `page × 30` premières lignes de son tri avant la
  fusion ; les indicateurs restent deux requêtes distinctes. Pas d'union non bornée sur la table
  des dépenses.
- **Aucune migration en V1.** Avant la livraison, mesure sur une base MySQL temporaire d'environ
  200 000 dépenses. Si un index (`organization_id`, `statut`, `date_remise`) devient nécessaire, il
  fera l'objet d'une migration non destructive distincte, vérifiée sous MySQL.

## 9. Alternatives écartées

| Alternative | Raison |
|---|---|
| Créer une vraie dépense pour chaque sortie remise | Seconde sortie de trésorerie et doublon avec l'achat ; retenue activée sans P-CPT ; propriétaire actuel au lieu du propriétaire figé ; retours impossibles sur une dépense validée ; double retenue (ligne Dépense + ligne Sortie de stock) |
| Rubrique séparée « Imputations » dans le menu | Écartée au profit d'une seule page Dépenses, plus naturelle pour les utilisateurs |
| Onglets Toutes / Saisies / Automatiques | Contraire au standard des listes (A2 : filtres dans le tiroir) ; arbitrage 2 |
| Lister aussi les reports de déduction et les retours comme lignes séparées | Ils feraient compter deux fois : les retours sont dans la ligne de leur bon, les reports sont une mécanique des fiches |

## 10. Cas limites

| Cas | Comportement |
|---|---|
| Véhicule vendu à un autre propriétaire après la remise | La ligne automatique garde le propriétaire figé ; les dépenses saisies du véhicule suivent le propriétaire actuel (section 6) |
| Bon à plusieurs produits | Une ligne avec le numéro du bon et le nombre de produits, « Produit et N autres », quantités « — » ; détail des lignes dans la fiche du bon (DEPIMP-003) |
| Retour partiel, puis retour du reste | Valeur retournée cumulée ; net jusqu'à 0, jamais négatif |
| Retour enregistré après une retenue figée (après P-CPT) | Net imputable = valeur − retours ; le statut d'imputation reste celui de la sortie ; la compensation sur la fiche suivante (SOR-027) n'est pas une ligne de la liste |
| Sortie annulée après validation | Jamais listée (DEPIMP-002) |
| Utilisateur avec `sorties-stock.create` seule | Aucune ligne automatique (DEPIMP-021), même pour ses propres bons |
| Utilisateur sans `sorties-stock.read` qui force `origine=toutes` | Dépenses saisies seules (DEPIMP-023) |
| Filtre « Type de dépense » ou « Statut : Soumise » en `toutes` | Lignes automatiques exclues (section 6) |
| Filtre « Statut d'imputation » en `toutes` | Dépenses saisies exclues (section 6) |
| Même pneu acheté en dépense PNEUS et sorti du stock | Les deux lignes apparaissent ; aucun signal en V1 (arbitrage 6) |
| P-CPT tranché plus tard | Les statuts « En attente de retenue » et « Retenue sur la fiche… » apparaissent d'eux-mêmes ; aucune modification de cette vue |

## 11. Découpage en lots

| Lot | Contenu | Dépend de |
|---|---|---|
| 1 | Serveur : lecture des imputations issues du stock, fusion, filtres, indicateurs, droits | Cet ADR |
| 2 | Écran ordinateur et téléphone : filtre Origine, colonnes, lignes en lecture seule, indicateurs | 1 |
| 3 | Export CSV et impression | 1 |
| Ultérieur | Signal de doublon possible ou règle à la saisie ; index si la mesure l'exige | Décision à venir |
| Après P-CPT | Rien à coder ici (DEPIMP-007) ; contrôle en recette | P-CPT |

Aucun lot ne modifie `DepenseListingService` pour l'origine `saisies`, les dépenses, les sorties,
les retenues, la comptabilité ou le CUMP.
