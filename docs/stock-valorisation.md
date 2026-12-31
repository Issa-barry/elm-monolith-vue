# Valorisation du stock au coût moyen (CUMP)

> **Statut** : codé, non déployé (lot 1 de l'[ADR 0079](adr/0079-moteur-commun-de-stock-et-sorties.md))
> · **Dernière vérification** : 15/12/2026, d'après `ValorisationStockService`,
> `MouvementStockService`, `tests/Feature/Stock/ValorisationStockTest.php`,
> `tests/Feature/Stock/OuvrirValorisationTest.php` et
> `tests/Feature/Stock/ValorisationConcurrenceTest.php`

Le stock d'une variante peut être valorisé au **coût unitaire moyen pondéré** (CUMP). Ce n'est pas
un second stock : les quantités restent celles de `variante_stocks`, modifiées seulement par
`MouvementStockService::appliquer()`, qui valorise chaque mouvement au passage.

## Règles

| Code | Règle |
|---|---|
| VAL-001 | **Un CUMP par variante et par organisation**, commun à toutes les agences et au dépôt. Quantité valorisée = somme des stocks des sites + quantité **en transit**. La valeur suit la même définition. |
| VAL-002 | **Seule une variante ouverte est valorisée.** Tant qu'elle ne l'est pas, ses mouvements n'ont aucune valeur et tout fonctionne comme avant. Aucune variante existante n'est ouverte automatiquement. |
| VAL-003 | **Ouverture déclarée** (fiche produit, onglet Valorisation, permission `produits.ouvrir_valorisation`) : coût unitaire et motif obligatoires, justificatif facultatif (31/12/2026). Le serveur recompte les quantités (sites et transit) et refuse si elles diffèrent de celles affichées, si la quantité de l'organisation est négative ou si la variante est déjà ouverte. Aucun mouvement de stock, aucune écriture comptable. |
| VAL-004 | **Ouverture à la première réception d'achat** : seulement si la quantité de l'organisation (sites + transit) est nulle ou négative. Une variante qui a déjà du stock sans valeur n'est jamais ouverte par une réception : elle exige une ouverture déclarée. |
| VAL-005 | Chaque ouverture laisse une trace non modifiable (`valorisation_ouvertures`) : quantités par site et en transit, CUMP, valeur, motif, justificatif, auteur, date. |
| VAL-006 | **Réception d'achat** : entrée au coût de la ligne de réception (prix de la commande). Nouveau CUMP = (valeur + quantité × coût) / (quantité + quantité reçue). Si la quantité valorisée était nulle ou négative, le CUMP devient le coût reçu et la valeur = quantité × coût. |
| VAL-007 | **Vente, point de vente, ajustement, tout autre mouvement** : au CUMP du moment ; le CUMP ne change pas. La sortie qui vide le stock emporte toute la valeur restante (aucun reliquat d'arrondi). |
| VAL-008 | **Transfert logistique** : le départ et la réception sont valorisés au CUMP pour l'historique, sans changer la quantité ni la valeur valorisées. À la réception, ce qui était en transit (sorti, moins les retours) et n'a pas été reçu est une **perte**, comptée une seule fois au CUMP. Une ligne reçue à 0 écrit un mouvement de quantité 0 qui porte cette perte. |
| VAL-009 | **Invalidation d'une réception** : la quantité de la ligne revient en transit (sortie moins tous les retours, y compris ceux enregistrés après la réception), à la valeur unitaire de la réception annulée. Une nouvelle réception constate à nouveau la perte, une seule fois. |
| VAL-010 | **Retour** (vente, transfert) : à la valeur unitaire de la sortie d'origine (au CUMP si elle n'était pas valorisée). Retour de transfert pendant la livraison : sans effet (du transit vers le site source) ; après la réception : la quantité revient d'une perte déjà constatée. |
| VAL-011 | **Annulation** (contre-mouvement) : inverse exactement l'effet du mouvement annulé. |
| VAL-012 | **Concurrence** : la valorisation est verrouillée dans la transaction du mouvement, après le stock du site et le produit (ordre déjà pris par chaque mouvement) : deux réceptions simultanées sur deux sites ne calculent jamais le CUMP sur la même base. Une ouverture verrouille d'abord le produit ; un mouvement en cours attend sa fin puis la met à jour. Prouvé sur MySQL réel. |
| VAL-013 | **Rapprochement** (`php artisan stock:rapprocher-valorisation [--organization=]`), lecture seule : pour chaque variante ouverte, quantité valorisée = sites + transit, et quantité et valeur = ouverture + effets des mouvements depuis l'ouverture ; signale aussi un mouvement non valorisé après l'ouverture. Les écarts sont listés, jamais corrigés ; code de sortie 1 s'il y en a. |
| VAL-014 | Valeurs en GNF à 2 décimales, CUMP à 4 décimales ; arrondi seulement à l'affichage. |

## Affichage

- **Fiche produit** : ligne « Valeur du stock (coût moyen) » du panneau de droite (somme des
  variantes ouvertes, « Non valorisé » sinon) et onglet **Valorisation** : par variante, quantité
  valorisée (dont transit), coût moyen, valeur, ouverture ; bouton « Ouvrir la valorisation » pour
  une variante non ouverte si l'utilisateur a la permission.
- **Historique des mouvements** (fiche produit et liste du stock) : colonne **Valeur** (quantité ×
  valeur unitaire, nature en infobulle) et, quand il diffère, l'effet sur la valeur du stock
  (transfert sans effet, perte en transit, annulation).

## Données

| Table | Contenu |
|---|---|
| `variante_valorisations` | une ligne par variante ouverte : quantité, valeur, CUMP, date d'ouverture |
| `valorisation_ouvertures` | trace de l'ouverture (voir VAL-005) |
| `mouvements_stock` (+) | `nature_valorisation` (achat, retour, annulation, transfert, standard), `valeur_unitaire`, `valeur_totale`, `valorisation_quantite` et `valorisation_valeur` (effet sur la valorisation de l'organisation) ; vides pour l'historique et les variantes non ouvertes |

La permission `produits.ouvrir_valorisation` est créée par la migration et accordée à aucun rôle :
seul le super administrateur l'a tant qu'un rôle ne la reçoit pas depuis « Rôles et permissions ».

## Hors périmètre (lots suivants de l'ADR 0079)

Écritures comptables du stock (inventaire intermittent inchangé), sorties vers un véhicule ou un
usage interne, transferts de stock sans véhicule, inventaire initial par comptage et bascule des
dépenses PNEUS.
