# ADR 0080 — Nombre de commandes entre deux pleins d'un véhicule

- **Date** : 2026-12-13
- **Statut** : accepté (codé)
- **Périmètre** : Dépenses (saisie, modification, soumission des dépenses de carburant), Paramètres →
  Dépenses, carte « Anomalies de ravitaillement » de Stat-Carburant & Pneus
- **Doc métier** : [depenses-carburant-commande.md](../depenses-carburant-commande.md) (DEPCARB-009),
  [anomalies-ravitaillement.md](../anomalies-ravitaillement.md)
- **Complète** : [ADR 0031](0031-rattachement-depense-carburant-commande.md), qui reste entièrement applicable

## Contexte

Depuis l'ADR 0031, une dépense de carburant est rattachée à une commande du véhicule, du jour et de
l'agence, et une commande ne sert qu'à un plein. Rien n'empêchait un véhicule de faire un plein à
chaque commande. Le métier veut limiter la fréquence des pleins : un premier plein dès la première
commande, puis un nombre minimal de commandes avant le plein suivant, ce nombre étant réglé par
l'organisation.

Le même jour, une autre session préparait une carte de conformité (« Anomalies de ravitaillement »)
avec sa propre définition du compteur (ordre de départ des commandes avec un compte en bornes,
brouillons de dépense exclus). Deux définitions auraient fait signaler par la carte des pleins
acceptés par le contrôle.

## Décision

1. **Paramètre de l'organisation** (Paramètres → Dépenses, `parametres.update`) : contrôle actif ou
   non, et nombre N de commandes entre deux pleins (1 à 50). **Actif à 3 dès le déploiement**,
   décision de l'utilisateur ; une migration écrit ce réglage et la date réelle d'activation pour les
   organisations existantes.
2. **Lecture du seuil** : avec N = 3, plein sur la commande 1, prochain plein permis sur la commande
   4 (la 3e nouvelle commande après le dernier plein), puis 7.
3. **Commandes comptées** : ventes, distributions et transferts du véhicule, toutes agences,
   **brouillons compris**, annulés exclus.
4. **Ordre** : date de **création** de la commande (puis identifiant) : un ordre toujours certain,
   donc une décision de blocage nette. L'ordre de départ, envisagé pour la carte, a été écarté.
5. **Plein** : dépense non rejetée ni annulée, **brouillon compris**, comme pour l'unicité de la
   commande (DEPCARB-004).
6. **Plein précédent et plein suivant** contrôlés : une dépense saisie en retard ne s'intercale pas.
7. **Serveur** : contrôle à la validation du formulaire et à la soumission, reposé sous verrou du
   véhicule dans la transaction d'enregistrement. Aucune exception.
8. **Calcul, pas de compteur stocké** : rien n'est mémorisé ; une annulation ou un changement de
   véhicule est pris en compte au contrôle suivant.
9. **Une seule définition** : `CompteurCommandesRavitaillement` (calcul) et `RegleRavitaillement`
   (activation, seuil, date d'entrée en vigueur) servent au contrôle et à la carte.

## Conséquences

- Un véhicule ravitaillé plus souvent que le seuil ne peut plus enregistrer la dépense : le seuil se
  règle dans Paramètres → Dépenses (le diagnostic du 03/12/2026 montre une médiane de 4 voyages entre
  deux pleins : beaucoup d'intervalles actuels sont plus courts).
- Une dépense en brouillon réserve sa place : tant qu'elle n'est pas rejetée, annulée ou supprimée,
  elle bloque les pleins trop proches.
- Historique intact : aucune dépense existante modifiée.
- La carte « Anomalies de ravitaillement » suit ces règles ; ses classes fondées sur des bornes
  d'incertitude sont à revoir par ce chantier.
- Aucune colonne ajoutée ; trois lignes de `parametres` (groupe `depenses`) par organisation.
