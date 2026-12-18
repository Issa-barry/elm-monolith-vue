# Destinations de sortie du catalogue

> **Statut** : codé, non déployé (lot 2 de l'[ADR 0079](adr/0079-moteur-commun-de-stock-et-sorties.md))
> · **Dernière vérification** : 18/12/2026, d'après `DestinationsSortieService`,
> `ApercuDestinationsSortieService` et `tests/Feature/Stock/DestinationsSortieCatalogueTest.php`

Chaque catégorie de produits porte un réglage **« Sorties autorisées »** qui dira, au lot 3, vers
quelle destination ses produits peuvent sortir du stock par un bon de sortie : un **véhicule**, un
**usage interne** (agence, usine, dépôt), **les deux**, ou **aucune**. Le circuit des sorties
n’existe pas encore : aujourd’hui, le réglage sert à l’affichage et à l’aperçu. La restriction des
motifs d’ajustement (DST-005) n’agit qu’après l’activation du circuit des sorties (DST-009).

## Règles

| Code | Règle |
|---|---|
| DST-001 | Le réglage est porté par la **catégorie** (`categories.sorties_autorisees`) : `vehicule`, `interne`, `les_deux`, `aucune`, ou vide = **hérite** de la catégorie parente. Aucun réglage par produit ni par type de produit (STK-004, STK-005). |
| DST-002 | **Résolution** : la catégorie du produit, puis ses parents, jusqu'au premier réglage renseigné. Racine sans réglage, produit **sans catégorie** ou produit **non géré en stock** (`produit_types.gere_stock`) : `aucune`. Refus par défaut : un produit non configuré ne sort jamais par ce circuit (STK-002). |
| DST-003 | Les catégories d'une autre organisation et les catégories supprimées sont ignorées : un parent introuvable arrête la remontée (résultat `aucune`). |
| DST-004 | **Aucun effet rétroactif** : changer un réglage, un parent ou la catégorie d'un produit ne modifie ni le stock, ni les mouvements, ni les valeurs passées. La règle est lue au moment de chaque opération (STK-012, STK-013). |
| DST-005 | **Ajustement** (STK-003), **seulement une fois le circuit des sorties activé pour l’organisation** (DST-009) : un produit dont la catégorie autorise une destination (`vehicule`, `interne` ou `les_deux`) ne se **diminue** par ajustement que pour **perte, casse ou correction de stock**. « Don », « sortie exceptionnelle » et « autre » sont refusés par le serveur, à l'écran comme par l'API (`motif_type`). Les augmentations ne sont pas concernées. La fenêtre d'ajustement ne propose que les motifs permis et l'explique. | Avant l’activation, les ajustements gardent exactement leur comportement historique : tous les motifs, à l’écran comme par l’API. |
| DST-006 | **Audit** (STK-011) : la création et la modification d'une catégorie écrivent au journal (`audit_logs`) le parent et le réglage, anciennes et nouvelles valeurs, auteur et date, seulement si l'un d'eux change. La catégorie entre dans le journal d'un produit (« Catégorie » dans l'historique des modifications). |
| DST-007 | **Aperçu avant enregistrement** (STK-014), lecture seule : en modification d'une catégorie, un changement de réglage ou de parent affiche la destination avant et après, le nombre de produits gérés en stock concernés (sous-catégories comprises), le nombre de sous-catégories touchées et la quantité en stock. En modification d'un produit, un changement de catégorie affiche la destination avant et après et la quantité en stock. Le serveur applique la règle à chaque opération, quel que soit l'aperçu. |
| DST-008 | **Permissions inchangées** (STK-015) : `categories.update` pour le réglage, le parent et l'aperçu d'une catégorie ; `produits.update` pour la catégorie d'un produit et son aperçu. |
| DST-009 | **Activation du circuit des sorties**, par organisation (`organizations.sorties_stock_activees_le` et `sorties_stock_activees_par`, `ActivationSortiesStockService`) : datée, attribuée et inscrite au journal d’audit de l’organisation ; jamais automatique, jamais faite par une migration ; une seconde activation ne change ni la date ni l’auteur. Son écran et sa permission arrivent avec le circuit des sorties (lot 3) : d’ici là, aucune organisation n’est activée. |

## Écrans

- **Produits › Catégories** : champ « Sorties autorisées » dans la fenêtre de création et de
  modification (vide = hériter de la catégorie parente) ; sous le nom de chaque catégorie qui
  autorise une sortie ou qui a un réglage, la ligne « Sorties : Véhicule (hérité de « Pièces ») ».
- **Modifier un produit** : sous le champ Catégorie, l'effet du changement sur les sorties
  autorisées.
- **Ajuster le stock** (fiche produit et page Stock) : après l’activation, motifs de diminution
  limités (DST-005) et message qui renvoie au bon de sortie ; avant, aucun changement.

## Points d'entrée

| Route | Rôle |
|---|---|
| `GET /backoffice/produits/categories/{categorie}/apercu-sorties?sorties_autorisees=&parent_id=` | Aperçu d'un changement de catégorie (JSON) |
| `GET /backoffice/produits/{produit}/apercu-categorie?categorie_id=` | Aperçu d'un changement de catégorie d'un produit (JSON) |

## Pour le lot 3 (sorties)

`DestinationsSortieService::resoudrePourProduit($produit, verrouiller: true)` relit le produit puis
chaque catégorie de la chaîne sous verrou (STK-013). Il s'appelle **après** le verrou de la ligne de
stock du site (`VarianteStock::lockOuCreer`), pour garder l'ordre site → produit de STK-026. Le
décompte des sorties en cours (demandées ou validées, pas encore remises) qui deviendraient
refusées est **à intégrer à l’aperçu** (`ApercuDestinationsSortieService`) dès que le modèle des
sorties existera (STK-014). L’activation du circuit (DST-009) se fera depuis un écran protégé par
une permission, à définir avec ce lot. L’écran d’historique d’une catégorie (journal déjà
enregistré, DST-006) est reporté à un lot ultérieur.
