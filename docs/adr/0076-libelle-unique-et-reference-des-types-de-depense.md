# ADR 0076 — Libellé unique et référence des types de dépense

- **Date** : 2026-12-03
- **Statut** : Accepté
- **Détail fonctionnel** : [depenses-concernes.md](../depenses-concernes.md#libellé-unique-et-référence-03122026-adr-0076)

## Contexte

Créer un type de dépense dont le libellé existait déjà était accepté : le code, dérivé du libellé,
recevait simplement un suffixe (`carburant_2`), et un test protégeait ce comportement. La
modification ne contrôlait pas le libellé non plus. Au 03/12/2026, la production comptait deux
doublons :

- « CARBURANT » : `carburant` (Véhicule, commande obligatoire, 2 195 dépenses) et `carburant_2`
  (Interne, 92 dépenses, surtout des achats en bidons et du carburant de véhicules de service) ;
- « PAYEMENT CHAUFFEURS ET CONVOYEURS » : deux types Interne au paramétrage identique, créés à 14
  secondes d'écart.

Deux types au même nom se confondent à la saisie, dans les filtres et dans les tableaux de bord.

## Décision

1. **Libellé unique par organisation, tous concernés confondus**, comparé sans majuscules, accents
   ni espaces en trop (colonne `libelle_normalise`, calculée par le modèle). Contrôle à la création,
   à la modification et à l'import ; contrainte d'unicité en base.
2. Un type **désactivé** bloque son libellé (on le réactive) ; un type **supprimé** le libère.
3. **Référence** : entier de 1 à n par organisation, attribué à la création sous verrou de
   l'organisation, jamais modifié ni réutilisé.
4. **Reprise** : aucune correction automatique. La migration refuse de s'exécuter tant qu'un
   doublon subsiste. Les doublons se renomment ; une fusion n'est admise qu'entre types au
   paramétrage identique.

## Conséquences

- Le code technique reste la clé des traitements (Stat-Carburant, rattachement à une commande) :
  renommer un type ne change aucun calcul.
- Un libellé historique renommé s'affiche sous son nouveau nom sur les dépenses passées (le libellé
  n'est pas recopié dans la dépense).
- `DepenseTypesSeeder` (non lancé au déploiement) recrée les types par défaut par code : relancé sur
  une organisation qui a renommé un type par défaut, il lui rendrait son libellé d'origine.
