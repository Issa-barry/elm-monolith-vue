# Produits à déclinaisons : ce que modifie la fiche produit

> **Statut** : en place · **Dernière vérification** : 01/01/2027, d'après
> `app/Services/ProduitService.php` (`mettreAJourSimple`) et
> `tests/Feature/Produits/ModificationProduitADeclinaisonsTest.php`

Un produit porte toujours au moins une **variante** : c'est elle qui a la référence (SKU), le
code-barres, les prix et le stock par agence.

- **Produit simple** : une seule variante, dite « par défaut », invisible dans l'interface.
- **Produit à déclinaisons** (options choisies à la création, ex. Dimension « 185/65 R15 ») : une
  variante par combinaison d'options, **aucune variante par défaut**, même s'il n'y a qu'une
  déclinaison. Les options ne s'ajoutent qu'à la création.

## Enregistrer la fiche (Produits > Modifier, API de mise à jour)

Le nom, la catégorie, le type, le statut, le fournisseur et la description sont toujours
enregistrés. Le code-barres et les prix vont à une variante seulement quand elle est sans
ambiguïté :

| Produit | Code-barres et prix du formulaire |
|---|---|
| Sans aucune variante (cas historique) | La variante par défaut est créée avec ces valeurs |
| Produit simple | Variante par défaut mise à jour |
| Une seule déclinaison | Cette déclinaison est mise à jour (c'est elle que le formulaire affiche) |
| Plusieurs déclinaisons | Aucune variante n'est modifiée : valeur inchangée → ignorée ; valeur modifiée → **refusée** avec le message « Ce produit a plusieurs déclinaisons : ce champ se modifie variante par variante, dans la liste des variantes. » |

Le formulaire affiche le code-barres et les prix de la variante par défaut, sinon de la première
déclinaison (ordre des options). Avec plusieurs déclinaisons, chaque variante se modifie depuis la
liste des variantes de la fiche.

**Jamais de variante par défaut ajoutée à un produit qui a déjà des variantes** (recette D-04,
01/01/2027). Avant cette correction, enregistrer la fiche d'un produit à déclinaisons créait une
variante vide supplémentaire : la référence affichée du produit changeait et le produit apparaissait
deux fois dans les listes de choix (ex. Nouvelle sortie de stock). Les variantes vides déjà créées
ne sont pas supprimées automatiquement.

Un **changement de type** est refusé, avant toute écriture, si une variante existante n'a pas les
prix exigés par le nouveau type (message sur le type).

## Unicité du code-barres

Le code-barres est unique par organisation. À l'enregistrement de la fiche, la variante affichée
par le formulaire est exclue de ce contrôle : renvoyer son propre code-barres n'est pas un
doublon.

L'import Excel de produits ne met à jour que les produits simples : une référence de déclinaison
est refusée comme hors périmètre.
