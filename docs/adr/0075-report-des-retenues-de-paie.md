# ADR 0075 — Report des retenues supérieures au salaire

- **Date** : 2026-12-01
- **Statut** : règles métier validées par l'utilisateur le 2026-12-01 ; codé, **désactivé par défaut**
  (`PAIE_REPORT_RETENUES_ACTIF` à `false`). Activation seulement après vérification des plafonds
  légaux (voir « Cadre légal ») et accord explicite.
- **Détail fonctionnel** : [paie.md](../paie.md), PAIE-008 et PAIE-009

## Contexte

Le net d'une ligne de paie ne descend jamais sous zéro. La part des retenues supérieure au salaire
était perdue (anomalie E1) : une dépense déjà présente dans une période validée n'est plus jamais
reprise. Exemple : salaire de 3 000 000 GNF payé par quinzaine, avance de 2 000 000 GNF. La 1re
quinzaine (1 500 000) était à zéro, la 2e versée en entier : 500 000 GNF n'étaient jamais récupérés.
Le rythme mensuel est concerné de la même façon.

Une retenue saisie à la main pouvait aussi être perdue, ou modifier une période, si elle était
enregistrée pendant une reprise ou une validation (PAIE-1c). Le solde à reporter aurait alors été
faux.

## Décision

1. **Ordre de récupération** : d'abord les absences de la période, puis les retenues les plus
   anciennes (date de la dépense, ou date de saisie d'une retenue manuelle).
2. **Report** : avances, retenues et autres déductions. **Jamais les absences.**
3. **Anciens excédents** : jamais prélevés automatiquement. Seules les périodes validées alors que le
   réglage est actif créent un solde à reporter (`reste_reportable`).
4. **Départ du salarié** : dès qu'il est « Sorti », son solde n'est plus prélevé automatiquement. Il
   reste enregistré et se traite au cas par cas.
5. **Suivi par retenue** (`paie_variables`) : montant demandé, montant retenu dans la période et solde
   à reporter. Ces deux derniers sont figés à la validation, à partir du net affiché. Chaque report
   garde le lien avec la retenue précédente (`reportee_de_id`) et avec la retenue d'origine
   (`origine_id`) : le montant initial, le montant récupéré et le solde se retrouvent période par
   période.
6. **Jamais deux fois** :
   - un solde n'a qu'une suite (index unique sur `reportee_de_id`) ;
   - il est placé dans la première période ouverte **postérieure** où le salarié a une ligne sans
     paiement ; sinon, il attend ;
   - il est replacé à chaque reprise RH, à chaque validation et à chaque changement de statut d'une
     dépense du salarié. Une nouvelle version RH ne crée donc pas de doublon ;
   - la dépense d'origine, déjà dans une période validée, n'est pas reprise une seconde fois.
7. **Période validée jamais modifiée** : si la 2e quinzaine est validée avant la 1re, le solde de la
   1re passe à la période ouverte suivante. Les paiements, même partiels, ne changent pas le suivi.
8. **Montants vus avant d'être validés** : si un report n'est plus à jour au moment de valider (salarié
   sorti entre-temps, réglage activé), il est corrigé et la validation est refusée. Le comptable
   vérifie les nouveaux montants, puis valide de nouveau.
9. **Dépense dévalidée** après la validation de sa période : le montant déjà retenu ne change pas
   (point ouvert, ADR 0041), mais son solde n'est plus reporté. Il l'est de nouveau si elle est
   revalidée.
10. **Verrou (PAIE-1c)** : l'ajout, la modification et la suppression d'une retenue manuelle, ainsi que
    la prise en compte d'une dépense, utilisent le verrou sur l'organisation déjà utilisé par la
    reprise et la validation. La période, la ligne et la retenue sont relues sous ce verrou. Cette
    protection ne dépend pas du réglage.

## Réglage désactivé

Le net et les totaux de la ligne restent calculés comme avant, et aucun nouveau solde n'est reporté.
Seule la part retenue est enregistrée à la validation, sans effet sur les montants. Si le réglage est désactivé après
avoir servi, les reports déjà affichés restent jusqu'à la prochaine reprise et les soldes déjà suivis
sont conservés. Ils reprennent quand il est réactivé.

## Cadre légal (à vérifier avant activation)

Lecture du Code du travail guinéen (loi L/2014/072/CNT du 10 janvier 2014,
[copie FAOLEX](https://faolex.fao.org/docs/pdf/gui212958.pdf)). Elle ne remplace pas l'avis d'un
juriste ou de l'Inspection du travail, et les textes d'application ou modifications ultérieures n'ont
pas été vérifiés :

- **art. 212.3** : les sanctions pécuniaires sont interdites, c'est-à-dire toute mesure qui réduit la
  rémunération normalement due. Une retenue disciplinaire est donc à examiner avant tout usage ;
- **art. 243.1** : prélèvements pour l'administration fiscale et la sécurité sociale ;
- **art. 243.2** : seule une partie du salaire, à hauteur de 30 %, peut être saisie ou cédée ;
- **art. 243.3** : une convention collective ou un contrat ne peut pas autoriser d'autres prélèvements
  que ceux de ce chapitre.

Ce chapitre ne parle pas expressément du remboursement d'une avance à l'employeur. À faire confirmer :
- ces règles s'appliquent-elles aux avances, aux achats personnels et aux autres déductions ?
- quel est le plafond, et sur quelle base (brut, net, primes comprises, mois ou quinzaine) ?
- l'accord écrit du salarié est-il nécessaire ?

Aucun plafond n'est donc codé : aujourd'hui, avec ou sans report, les retenues peuvent aller jusqu'à
la totalité du salaire. Un plafond validé s'ajouterait au montant disponible passé à
`RepartitionRetenues`, pour les nouvelles périodes seulement.

## Conséquences

- Migration `2026_12_01_110000` non destructive. L'historique n'est pas recalculé. Le retour arrière
  est refusé dès qu'un solde ou un report existe.
- Une fois le réglage actif, les totaux de retenues d'une ligne sont les montants réellement retenus :
  brut − retenues = net.
- Les anciennes fiches « salariés » (non payables) déduisent les montants réellement retenus. Sinon,
  le solde y serait déduit deux fois : dans la période d'origine, puis avec le report.
- Le tableau de bord RH et la prévision de trésorerie lisent le net, le payé et le reste des lignes :
  ils suivent donc le report. Les montants récupérés et les soldes se lisent dans l'écran
  *RH → Soldes de retenues* (PAIE-010, 02/12/2026, permission `rh-soldes-paie.read`), qui liste aussi
  les excédents non récupérés et les soldes des salariés sortis, sans aucune action.
- **Limite** : la correction du point 8 se fait juste avant la validation. Si une autre période est
  validée entre l'affichage et la validation, son report est bien compté, une seule fois, mais les
  montants affichés ne sont pas comparés à ceux qui sont validés. C'était déjà le cas pour une
  dépense validée entre-temps.
- Aucune écriture comptable n'est ajoutée. La comptabilisation des avances (C1) attend la validation
  du comptable ; elle pourra s'appuyer sur les montants figés par retenue.
- Les anciens excédents et les soldes des salariés sortis sont conservés, mais aucun écran ne les
  liste encore : un écran de suivi est nécessaire avant l'activation.

Tests : `ReportRetenuesTest` et `RetenuesPaieConcurrenceTest` (MySQL réel).
