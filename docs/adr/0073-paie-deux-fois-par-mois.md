# ADR 0073 — Paie deux fois par mois (quinzaines fixes)

- **Date** : 2026-11-30
- **Statut** : accepté le 2026-11-29 (décisions de l'utilisateur, 6 points validés). Lot 1 codé
  (rythme, calcul et transmission RH), lot 2 (Comptabilité, paiements, idempotence, trésorerie,
  écrans, tableau de bord RH) et lot 3 (prime « Tous les 2 semaines ») codés ; les trois lots sont
  validés le 2026-11-30, audit transversal fait le même jour. Rythme non activé
  (`PAIE_QUINZAINES_DISPONIBLES` à `false`) jusqu'à la validation finale. Date
  d'effet stricte confirmée le 2026-11-30 : jamais rétroactive, un mois passé reste mensuel même
  s'il n'est pas transmis.
- **Détail fonctionnel** : [transmission-paie.md](../transmission-paie.md), [paie.md](../paie.md)

## Contexte

Les salaires sont versés deux fois par mois, alors que toute la chaîne de paie fonctionnait au
mois : transmission RH, reprise et validation de la Comptabilité, paiement, gel des mois,
prévision de trésorerie. Une prime « Tous les 2 semaines » (demande d'origine) n'a de sens que si
les salaires eux-mêmes sont transmis et payés par période. Sinon, on calcule deux fois la prime
dans le mois, mais elle reste payée en une seule fois en fin de mois, ce que l'utilisateur refuse.

## Décision

1. **Rythme de paie de l'organisation** (pas salarié par salarié) :
   - les deux rythmes sont *Mensuel* (par défaut) et *Deux fois par mois* ;
   - réglage dans *Paramètres → RH → Rythme de paie*, droit `parametres.update`.
2. **Quinzaines fixes** :
   - 1re quinzaine du 1er au 15, 2e quinzaine du 16 au dernier jour du mois (13 à 16 jours) ;
   - jamais un intervalle glissant de 14 jours.
3. **Historique** :
   - un changement de rythme prend effet au premier mois non figé, et au plus tôt au mois en cours :
     jamais un mois passé ;
   - les mois précédents gardent leur rythme et ne sont jamais recalculés ;
   - le changement est refusé tant qu'un brouillon RH ou une paie entamée par la Comptabilité
     existe sur ces mois. Les périodes vides créées à la consultation sont retirées ;
   - le rythme est conservé avec son historique (`paie_rythmes`) et son journal.
4. **Salaire de base** : chaque quinzaine reçoit la **moitié du salaire mensuel** du contrat. En cas
   d'entrée ou de départ, cette moitié est proratisée sur les jours réels de la quinzaine :
   - exemple : 3 000 000 GNF par mois donnent 1 500 000 GNF par quinzaine ;
   - entrée le 10 décembre : 1 500 000 × 6/15 = 600 000 GNF ;
   - départ le 20 décembre : 1 500 000 × 5/16 = 468 750 GNF.
5. **Éléments calculés au mois** (primes mensuelles, ponctuelles, en pourcentage, montants saisis
   chaque mois) :
   - leur calcul ne change pas ;
   - ils sont versés **en entier avec la 2e quinzaine**, jamais avec la 1re ;
   - leurs anomalies ne bloquent donc que la 2e quinzaine.
6. **Une transmission RH par quinzaine**, avec ses propres versions :
   - valider, corriger ou annuler la 1re quinzaine ne touche jamais la 2e ;
   - la Comptabilité qui valide une quinzaine ne bloque pas l'autre.
7. **Gel par période** :
   - une 1re quinzaine figée fige le 1er au 15 : contrat, embauche, départ ;
   - elle ne fige pas les primes du mois, qui sont figées avec la 2e quinzaine (sauf les primes
     « Tous les 2 semaines », figées quinzaine par quinzaine : voir le point 10).
8. **Avances et retenues** (lot 2) : rattachées à la quinzaine de la date de la dépense. Si cette
   quinzaine est déjà validée, elles passent à la prochaine quinzaine ouverte.
9. **Prévision de trésorerie** (lot 2) : deux échéances, le 15 et le dernier jour du mois.
10. **Prime « Tous les 2 semaines »** (lot 3, libellé imposé, valeur `quinzaine`) :
    - le montant attribué est versé **dans chaque quinzaine** (1er au 15, 16 au dernier jour du
      mois) : 500 000 GNF attribués = 500 000 GNF par quinzaine, 1 000 000 GNF par mois ;
    - montant fixe uniquement (ni pourcentage du salaire de base, ni montant saisi chaque mois) ;
    - prorata sur les jours réels de la quinzaine si la prime est proratisable (entrée le 10
      décembre : 500 000 × 6/15 = 200 000 GNF ; départ le 20 : 500 000 × 5/16 = 156 250 GNF) ;
      montant entier dès un jour de droit sinon ;
    - refusée par le serveur si l'organisation est au rythme mensuel : création du type (sauf si le
      rythme *Deux fois par mois* est déjà programmé), attribution sur un mois payé au mois ou
      suivi d'un retour au mois ; le retour au rythme mensuel est refusé tant qu'une telle prime est
      versée ; une paie mensuelle qui en rencontre une est bloquée (`periodicite_incompatible`) ;
    - **gel quinzaine par quinzaine** : une 1re quinzaine figée fige ces primes du 1er au 15, la 2e
      reste ouverte (les primes mensuelles et ponctuelles restent figées au mois, sans changement) ;
    - PRIME-007 étendue : le passage à « Tous les 2 semaines » ou le retour suit la règle des
      attributions sur des mois de paie encore ouverts ;
    - fiche salarié (rémunération mensuelle totale) : montant × 2 ; contrat PDF : « 500 000 GNF
      tous les 2 semaines, du 1er au 15 et du 16 au dernier jour du mois ».

## Mise en œuvre par lots

- **Lot 1 (fait)** :
  - colonne `quinzaine` (0 = mois entier) sur `transmissions_paie` et `paie_periodes`, et index
    uniques par période ;
  - table `paie_rythmes` ;
  - calcul (`CalculElementsPaieService`), transmission (`TransmissionPaieService`) et gel
    (`CalendrierPaieService`) par période ;
  - écran du rythme et choix de la quinzaine dans la transmission RH ;
  - migration `2026_11_29_130000` vérifiée sous MySQL dans les deux sens (2026-11-30) : l'historique
    mensuel reçoit `quinzaine = 0` sans autre changement ; le retour arrière est refusé, avant toute
    modification, dès qu'une quinzaine ou un choix de rythme existe.
- **Lot 2 (fait)** :
  - Comptabilité : une période par quinzaine ; reprise, validation, clôture et paiement
    indépendants ; paiement global de la période la plus ancienne à la plus récente ;
  - avances et retenues rattachées à la quinzaine de la dépense, régularisation dans la période
    ouverte suivante ;
  - prévision de trésorerie : colonnes `salaires_p1` (échéance du 15) et `salaires` (fin de mois) ;
  - écran *Paiement salaire* (filtre Quinzaine, passé au format `ListPageActions`, filtres dans le
    tiroir), exports, fiche salarié, ancien écran Paie, page Financement, tableau de bord RH ;
  - **idempotence des paiements de salaire** (anomalie E3 de l'audit Paie) : clé d'opération
    obligatoire, rejeu = paiement d'origine, clé réutilisée ou d'un paiement annulé = refus,
    contrainte unique en dernier filet, archive `paie_paiements_annules`. Preuve sous MySQL réel
    (`PaiementSalaireConcurrenceTest`). Retour arrière de la migration vérifié sous MySQL le
    2026-11-30 : paiements historiques identiques (empreinte), schéma rétabli à l'identique ; il
    refuse de supprimer une archive `paie_paiements_annules` non vide.
- **Lot 3 (fait)** : périodicité `quinzaine` (`PeriodiciteRemuneration`), calcul par quinzaine
  (`CalculElementsPaieService`), contrôles du référentiel (`TypeRemunerationService`) et des
  attributions (`AffectationRemunerationService`, `RythmePaieService`), gel au jour pour ces primes,
  fiche salarié (`RemunerationMensuelleService`, `PrimesSalarie.vue`), contrat PDF
  (`DocumentContratService::texteAvantage`), écran *Primes et avantages*. Aucune migration : la
  colonne `periodicite` est une chaîne.

**Recette (2026-11-30)** : parcours complet dans le navigateur, sur une copie isolée et une base
MySQL temporaire, option activée seulement dans cet environnement. Seul le contrat du salarié a été
créé hors écran (aucun modèle de contrat validé dans le jeu de données). Novembre 2026 : salaire
3 000 000 GNF, Logement 200 000 (mensuelle), Transport 100 000 (« Tous les 2 semaines »), avance
300 000 le 5, retenue 50 000 en 2e quinzaine.
- 1re quinzaine : 1 300 000 GNF, payés en deux fois ; 2e quinzaine : 1 750 000 GNF ;
- corrigé pendant la recette : *Nouvelle version (correction)* n'envoyait pas la quinzaine (refus
  sans message), l'export PDF du menu d'un salarié non plus (il pouvait sortir l'autre quinzaine) ;
  des libellés « du mois » restaient affichés sur la fiche d'une quinzaine.

**Garde-fou d'activation** :
- le rythme *Deux fois par mois* ne peut pas être activé tant que `config('paie.quinzaines_disponibles')`
  (`PAIE_QUINZAINES_DISPONIBLES`) vaut `false`. Valeur par défaut conservée à `false` jusqu'à la
  validation finale de l'utilisateur (après le lot 3) ;
- la Comptabilité refuse toute reprise d'une transmission dont la quinzaine diffère de celle de sa
  période : une quinzaine n'entre jamais dans une paie mensuelle, ni l'inverse.

## Conséquences

- Au rythme mensuel, rien ne change : toutes les données existantes ont `quinzaine = 0`, les
  calculs, les libellés et le gel sont identiques.
- La colonne `jours_mois` d'une ligne de salaire de quinzaine contient les jours de la quinzaine,
  qui servent de base au prorata.
- Les paiements de salaire exigent désormais une clé d'opération, comme les paiements de fiche :
  les trois écrans l'envoyaient déjà (`useDecaissement`), les tests aussi.
- Non concerné : l'ancien chemin `PeriodeCalculatorService::calculerSalaries()` (fiches de type
  « salarié »), qui lit les lignes de paie par mois de création. Il n'est pas utilisé pour payer les
  salaires.
