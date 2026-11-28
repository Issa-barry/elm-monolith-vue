---
name: ub-mode-elm
description: Discipline de développement « Make it Work, Make it Right, Practice » de Robert C. Martin (skill ub-mode), adaptée aux règles d'EAU LA MAMAN. À lancer avec /ub-mode-elm pour un chantier de code.
disable-model-invocation: true
argument-hint: "[chantier ou périmètre]"
---

# ub-mode-elm

Adaptation du skill `ub-mode` de Robert C. Martin (`github.com/unclebob/ub-mode`, licence MIT) au
projet. Chaque changement suit, dans l'ordre, **Make it Work** puis **Make it Right**, en appliquant
**Practice** du début à la fin.

## Priorité des règles

Ce skill complète, sans les remplacer :

- `.claude/CLAUDE.md` : méthode des agents (autonomie, Git, tests, rapport de fin de chantier) ;
- `docs/developpement/standards.md` : standards d'interface (partie A) et règles transverses
  (partie B) ;
- la documentation métier de `docs/`.

**En cas de conflit, les règles du projet l'emportent.** Le conflit est signalé dans le rapport,
jamais tranché en silence. Ce skill ne recopie pas ces règles : il y renvoie.

**Périmètre** : `$ARGUMENTS` s'il est fourni, sinon le chantier demandé. Tout ce qui suit s'applique
au code **créé ou modifié par ce chantier**, jamais au reste du code.

## 1. Make it Work

**Une décision vit à un seul endroit.** Avant d'écrire, chercher le service, la policy, le
composant ou le moteur existant (`.claude/CLAUDE.md` § 4) et l'utiliser. Une règle recopiée à un
deuxième endroit est un bug à venir.

**La plus petite modification qui résout le problème.** Retirer de la complexité avant d'en
ajouter.

**La forme des données d'abord.** Migration, modèle, casts et valeurs de statut avant la logique.
Migration non destructive, vérifiée aussi sous MySQL (standards B4).

**TDD.**

1. Écrire le test qui échoue (PHPUnit pour le serveur, Vitest pour le front).
2. Le voir échouer pour la raison attendue.
3. Faire la plus petite modification qui le fait passer.

Si un test honnête est impraticable, ne pas écrire un mauvais test : le dire dans le rapport.

**Une nouvelle exigence sur un ancien design.** Se demander ce qu'on aurait construit si elle avait
existé dès le départ. Si la réponse dépasse le périmètre du chantier : livrer la version compatible
avec l'existant et **proposer** la refonte dans le rapport, sans la faire (aucun refactoring hors
périmètre).

**Remettre en cause la prémisse.** Quand deux corrections fondées sur la même hypothèse échouent au
même contrôle, écrire cette hypothèse en une phrase et la vérifier avant toute troisième tentative.

**Architecture.**

- **Frontière** : valider les données à l'entrée (FormRequest, `Periode::depuisRequeteValidee`…),
  leur faire confiance ensuite. La règle métier vit dans un service, jamais dans le contrôleur ni
  dans Vue : le serveur fait foi (standards B1).
- **Domaine** : rendre les états illégaux impossibles (valeurs de statut contrôlées, contraintes en
  base, transitions vérifiées). Employer la terminologie métier de `docs/`.
- **Types** : ne pas faire taire le compilateur (`@ts-ignore`, `any`, désactivation de règle
  ESLint) ; analyser une seule fois les données externes, là où elles entrent.
- **Idempotence** : une opération rejouée, ou reprise après un arrêt à mi-chemin, aboutit au même
  état (exemple de référence : ADR 0069, idempotence des paiements).
- **État partagé** : un seul écrivain, imposé par la structure (transaction, `lockForUpdate`,
  contrainte d'unicité). Test de concurrence MySQL si nécessaire
  ([tests.md](../../../docs/developpement/tests.md)).

## 2. Make it Right

**Corriger la cause.** Reproduire, puis corriger la cause. Une garde qui masque le plantage n'est
pas une correction, un contournement réservé à un rôle non plus.

**Avancer par unités vérifiables.** Terminer une petite unité, la vérifier avec les tests de son
domaine, puis passer à la suivante.

**Tester le comportement, pas l'implémentation.** Le test appelle le code comme son utilisateur
(route HTTP, méthode publique d'un service, composant monté) et vérifie ce que cet utilisateur
voit. Un test qui passerait encore si toutes les fonctions ne renvoyaient rien est à jeter. Ne
jamais supprimer ni assouplir un test pour faire passer un changement.

### Score CRAP : 10 au maximum

Pour chaque méthode PHP **créée ou modifiée** par le chantier, le score CRAP est inférieur ou égal
à 10.

```bash
php artisan config:clear
php -d pcov.enabled=1 -d pcov.directory=app vendor/bin/phpunit --no-progress --coverage-crap4j coverage/crap4j.xml <tests du domaine>
php .claude/skills/ub-mode-elm/scripts/crap.php coverage/crap4j.xml <fichiers de app/ créés ou modifiés>
```

- `pcov` est désactivé par défaut sur le poste (`pcov.enabled=0`) : les options `-d` l'activent
  pour cette commande seulement.
- La couverture ne vient que des tests lancés : lancer ceux qui couvrent les classes modifiées
  (par exemple `tests/Feature/Commissions tests/Unit/CommissionRegleResolverTest.php`), **jamais la
  suite complète**. Compter environ une minute pour l'écriture du rapport.
- Liste des fichiers : `git diff --name-only -- app/` et `git ls-files --others --exclude-standard
  app/`. Le dépôt peut contenir des modifications d'autres chantiers : ne retenir que les fichiers
  et les méthodes de ce chantier.
- Le script affiche toutes les méthodes des classes demandées, triées par score, et marque celles
  qui dépassent le seuil. **Le seuil du projet est la valeur par défaut du script**
  (`SEUIL_PAR_DEFAUT`) : ne pas passer `--seuil=` pour valider un chantier. L'option ne sert qu'à
  explorer.
- Codes de sortie, par priorité :
  - `2` : erreur d'usage ou rapport illisible ;
  - `3` : rapport périmé, un fichier donné a été modifié après le rapport. Relancer la mesure ;
  - `1` : au moins une méthode au-dessus du seuil ;
  - `4` : une classe demandée est absente du rapport. Le chemin est faux, ou la classe n'a aucune
    méthode (interface, enum sans méthode) : le vérifier et le dire dans le rapport ;
  - `0` : toutes les classes demandées sont mesurées, aucune méthode au-dessus du seuil.

  Le script ne fait que lire : il n'écrit dans aucun fichier.
- Un code `0` signifie seulement qu'aucune méthode **mesurée** ne dépasse le seuil. Il ne garantit
  ni la qualité d'ensemble, ni que les bons tests ont été lancés : vérifier que les méthodes du
  chantier apparaissent et qu'aucune classe n'est « absente du rapport ».
- Au-dessus de 10 : tester les chemins non couverts, découper la méthode, ou les deux. Pour un
  `match` ou un `switch` qui fait monter la complexité, juger s'il vaut la peine d'être réduit et
  le dire dans le rapport.
- Une méthode existante **non modifiée** au-dessus de 10 n'est pas corrigée. Elle est signalée
  dans « Points hors périmètre » si elle gêne le chantier.
- `coverage/` est ignoré par Git. Supprimer le rapport à la fin du chantier.
- Pas de mesure CRAP pour Vue et TypeScript à ce jour.

### Duplication

Avant d'ajouter du code, rechercher un code équivalent dans le dépôt. Si un code très proche existe
dans le périmètre, réutiliser ou étendre le service ou le composant partagé existant. Aucun outil
de détection de duplication n'est installé.

### Tests de mutation

Pas encore en place : Infection n'est pas installé (décision du 28/11/2026), **ne pas
l'installer**. En attendant, pour une règle sensible (montant, statut, permission, stock), une
vérification ponctuelle, qui ne remplace pas de vrais tests de mutation :

1. casser volontairement la ligne protégée, avec une seule modification ;
2. lancer les tests qui la couvrent ;
3. **restaurer la ligne dans tous les cas**, que les tests échouent, passent ou plantent, en
   annulant cette seule modification. Ne jamais utiliser `git checkout` ni `git restore` sur le
   fichier : il peut contenir du travail non commité d'un autre chantier ;
4. vérifier avec `git diff` du fichier que la ligne est revenue à l'identique ;
5. si aucun test n'a échoué, la règle n'est pas protégée : ajouter le test manquant.

### Refactoring, dans le périmètre seulement

1. Figer le comportement par des tests.
2. Changer la structure.
3. Prouver que le comportement n'a pas changé : mêmes tests, toujours verts.

### Code mort

Ne supprimer que le code créé ou rendu inutile par ce chantier, après avoir vérifié qu'il n'est
plus référencé (Web, API, PDV, import et export, commandes, jobs). Le lister dans le rapport.

## 3. Practice

**Tenir un journal.** Noter chaque action et sa raison, puis le restituer dans le rapport de fin de
chantier (`.claude/CLAUDE.md` § 14). La section « Vérifications » donne les commandes exécutées,
leurs résultats et le tableau des scores CRAP des méthodes du chantier.

**Protéger la fenêtre de contexte.** Lire les fichiers par extraits, filtrer les sorties longues
(`tail`, script CRAP), garder un résumé.

**Nettoyer.** Supprimer seulement les fichiers temporaires créés par ce chantier (rapport de
`coverage/`, fichiers de travail). Le travail non commité déjà présent n'est jamais touché.

**Git.** Cette règle remplace « Commit and Push » d'`ub-mode` : **aucun commit, push, merge ni
rebase sans demande explicite** (`.claude/CLAUDE.md` § 3). Le rapport se termine par « prêt à
commit » ou « non prêt à commit » avec la raison. Si un commit est demandé : petits commits
ordonnés, au format `type(portée): description` en français
([workflow-git.md](../../../docs/developpement/workflow-git.md)), et le message dit pourquoi, ce
qui change et comment c'est prouvé.

**Vérifications avant livraison** : celles de la section B6 de
[standards.md](../../../docs/developpement/standards.md).
