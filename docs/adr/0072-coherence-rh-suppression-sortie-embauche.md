# ADR 0072 — Cohérence RH : suppression, salarié sorti, date d'embauche, mois figés

- **Date** : 2026-11-29
- **Statut** : accepté le 2026-11-29 (arbitrages de l'utilisateur après l'audit de cohérence RH du
  28/11/2026, anomalies A2, A3, A6, A8 et A9)
- **Détail fonctionnel** : [rh-depart-salarie.md](../rh-depart-salarie.md),
  [rh-employes-identite.md](../rh-employes-identite.md),
  [import-dossiers-rh.md](../import-dossiers-rh.md), [transmission-paie.md](../transmission-paie.md)

## Contexte

L'audit du 28/11/2026 a relevé cinq comportements sans règle explicite :

- **A2** : supprimer un salarié le retire de la paie, sans aucune alerte. La paie ne charge que les
  salariés non supprimés, et son contrat reste « actif ».
- **A3** : un contrat actif ou signé se supprime sans aucun contrôle.
- **A6** : le départ et les primes refusent un mois de paie figé, mais pas les contrats, les
  absences ni la date d'embauche.
- **A8** : un salarié sorti peut encore être transféré vers une autre agence.
- **A9** : la date d'embauche se corrige sans être comparée aux contrats, absences et primes déjà
  enregistrés.

## Décision

1. **Suppression d'un salarié (A2)** : refusée si le salarié a un contrat actif, ou des données
   de paie :
   - un contrat, même terminé : il porte le salaire de base (ADR 0040) ;
   - une prime ou un avantage non annulé ;
   - une ligne de transmission de paie ;
   - une ligne de paie.

   Le salarié part par « Enregistrer le départ ». La suppression reste possible pour une fiche
   saisie par erreur.
2. **Suppression d'un contrat (A3)** : refusée pour un contrat actif (le terminer ou le rompre
   depuis « Modifier ») ou pour un contrat qui a une version signée (le corriger depuis
   « Modifier »).
3. **Mois de paie figés (A6)** : l'ADR 0040 est maintenu.
   - Les contrats, les absences et la date d'embauche restent modifiables, même pour un mois figé.
   - La version validée ne change jamais. L'écart apparaît dans « Changements depuis cette
     version » (TRANS-016), et la correction passe par une nouvelle version avec un motif
     (TRANS-014).
   - Le départ (ADR 0045) et les primes et avantages (ADR 0039) refusent toujours un mois figé.
4. **Salarié sorti (A8)** : il ne change plus d'agence. Le contrôle est dans
   `EmployeAffectationService`, le point d'entrée unique, et s'applique au transfert, à la fiche et
   à la validation de compte. Sa fonction peut encore être corrigée si l'agence ne change pas
   (import RH).

   Aucun parcours de correction exceptionnelle n'existe encore. En attendant, le seul retour
   possible, tracé, est « Annuler le départ » (si le mois n'est pas figé), puis le transfert, puis un
   nouveau départ.
5. **Date d'embauche (A9)** : une nouvelle date ne peut pas suivre le premier événement RH
   enregistré : contrat (début), absence non annulée ou prime ou avantage non annulé. Il faut
   d'abord corriger l'événement concerné.
   - La règle s'applique à la fiche et à l'import RH (`DossierEmployeService`).
   - Une date inchangée n'est pas recontrôlée, pour ne pas bloquer une fiche dont les données sont
     antérieures à la règle.
   - Effacer la date reste possible.

## Conséquences

- Les refus sont contrôlés côté serveur (`SuppressionRhService`, `EmployeAffectationService`,
  `DossierEmployeService`). La suppression se fait sous le verrou du salarié ou du contrat.
- L'écran affiche le motif du refus de suppression. Le champ Agence d'un salarié sorti est
  désactivé.
- **Aucune migration, aucune donnée existante modifiée** : un salarié déjà supprimé le reste, et une
  date d'embauche déjà incohérente n'est pas corrigée automatiquement.
- **Réembauche** (rh-depart-salarie.md, § 4 bis) : supprimer l'ancienne fiche pour en créer une
  nouvelle n'est plus possible pour un salarié qui a des contrats. La procédure de réembauche reste
  à définir.
- **Contrat terminé** : un contrat terminé, non signé, se supprime encore, même s'il couvre un mois
  de paie qui n'est pas encore transmis.
