# Départ d'un salarié et contrats successifs

Décision : [ADR 0045](adr/0045-dates-contrat-depart-salarie.md) (31/10/2026). Voir aussi
[rh-employes-identite.md](rh-employes-identite.md), [paie.md](paie.md).

## 1. Quatre dates distinctes

| Date | Où | Rôle |
|---|---|---|
| Date d'embauche | Dossier (`employes.date_embauche`) | Début de la relation de travail (ancienneté). Renseignée par le premier contrat si vide, corrigeable dans la fiche, jamais après le premier événement RH (§ 1 bis). |
| Début du contrat | Contrat (`contrats.date_debut`) | Premier jour prévu d'exécution de ce contrat. |
| Fin prévue du contrat | Contrat (`contrats.date_fin`) | Obligatoire pour un CDD, vide pour un CDI. |
| Date de sortie effective | Dossier (`employes.date_sortie`) + motif | Départ réel, par « Enregistrer le départ ». |

La fin prévue d'un CDD ne fait jamais sortir le salarié : le contrat peut être suivi d'un autre.

### 1 bis. Correction de la date d'embauche (ADR 0072, 29/11/2026)

Une nouvelle date d'embauche ne peut pas suivre le **premier événement RH enregistré** : début du
premier contrat, première absence non annulée, première prime ou premier avantage non annulé.
- **Message** : « La date d'embauche ne peut pas suivre le premier événement RH enregistré
  (absence du 10/02/2026). Corrigez d'abord cet élément. »
- **Où** : fiche employé et import RH (`DossierEmployeService::incoherenceDateEmbauche`).
- **Date inchangée** : elle n'est pas recontrôlée (données antérieures à la règle). Effacer la date
  reste possible.

## 2. Contrats successifs

- Un salarié peut avoir plusieurs contrats au fil du temps (CDD, renouvellement, CDI…), un seul
  **actif** à la fois (règle existante). Chaque contrat garde ses propres dates et son salaire ;
  l'historique est sur la fiche employé.
- **Deux contrats ne peuvent pas couvrir les mêmes jours** (création et modification refusées :
  « Ces dates chevauchent un autre contrat de cet employé… »). Un contrat terminé ou rompu sans date
  de fin n'a pas de période connue : il est ignoré, comme dans la paie.
- La paie prend, pour chaque mois, le ou les contrats qui le couvrent (découpage par contrat) et
  signale toujours deux contrats chevauchants comme anomalie bloquante.

## 3. Enregistrer le départ

Bouton sur la fiche employé. Saisie : **date de sortie effective** et **motif** (obligatoires).

Contrôles serveur :
- salarié pas déjà sorti ; date pas dans le futur ; pas avant la date d'embauche ni avant le début
  du contrat en cours ;
- la date ne peut pas toucher un mois de paie figé (transmission RH validée ou paie validée :
  `CalendrierPaieService`).

Effets, en une transaction (salarié verrouillé) :
1. le salarié passe en « Sorti » avec sa date et son motif de sortie ;
2. son contrat actif est **terminé** à la date de sortie (un CDD déjà échu garde sa date de fin) ;
   sa date de fin d'origine est conservée (`date_fin_avant_depart`, `termine_par_depart`) ;
3. la paie s'arrête à la date de sortie (période d'emploi bornée, inchangé).

Les primes et avantages en cours ne sont pas modifiés : la paie ne les reprend plus au-delà de la
date de sortie.

## 4. Annuler le départ

Bouton sur la fiche d'un salarié sorti. Refusé si le mois de la date de sortie est figé, ou si un
autre contrat est actif. Sinon : salarié de nouveau « Actif », date et motif de sortie effacés,
contrat terminé par le départ rétabli tel qu'il était (statut actif, date de fin d'origine).

Un salarié sorti avant le 31/10/2026 par le formulaire (sans contrat marqué) peut aussi être
rétabli : seul son statut est concerné.

## 4 ter. Agence d'un salarié sorti (ADR 0072, 29/11/2026)

Un salarié sorti ne change plus d'agence : transfert, fiche et validation de compte sont refusés
(« Ce salarié est sorti : il ne peut plus être transféré vers une autre agence. »), et le champ
Agence de sa fiche est désactivé. Le contrôle est dans `EmployeAffectationService`. Sa fonction
peut encore être corrigée si l'agence ne change pas (import RH).

Aucun parcours de correction exceptionnelle n'existe encore. En attendant, le seul retour tracé
est « Annuler le départ » (si le mois n'est pas figé), puis le transfert, puis un nouveau départ.

## 4 quater. Suppression d'un salarié ou d'un contrat (ADR 0072, 29/11/2026)

La suppression est réservée aux saisies faites par erreur. Le serveur la refuse dans ces cas, et
l'écran affiche le motif.

| Suppression de | Refusée si | Chemin à suivre |
|---|---|---|
| Un salarié | Il a un contrat actif | « Enregistrer le départ » |
| Un salarié | Il a des données de paie : un contrat (même terminé), une prime ou un avantage non annulé, une ligne de transmission ou une ligne de paie | « Enregistrer le départ » |
| Un contrat | Il est actif | Le terminer ou le rompre depuis « Modifier » |
| Un contrat | Il a une version signée | Le corriger depuis « Modifier » |

Le contrôle est dans `SuppressionRhService`, sous le verrou du salarié ou du contrat. Supprimer
l'ancienne fiche pour réembaucher n'est donc plus possible pour un salarié qui a des contrats : la
réembauche reste à définir (§ 4 bis).

## 4 bis. Réembauche : pas encore définie (31/10/2026)

En attendant une procédure de réembauche, **aucun contrat ne peut être créé pour un salarié
sorti**, ni un contrat terminé lui être rendu actif (`ContratService::assertPasSorti`, écran
Contrats et import RH). Le bouton « Nouveau contrat » est masqué sur sa fiche et dans la liste, avec
un message explicatif ; le salarié n'est jamais réactivé automatiquement. Si le départ a été
enregistré par erreur, « Annuler le départ » reste le seul retour. Les contrats successifs d'un
salarié actif ne changent pas.

## 5. Accès

| Action | Règle |
|---|---|
| Enregistrer / annuler le départ | `rh-employes.update` + `rh-contrats.update`, même organisation, salarié d'une agence de rattachement (sauf administrateur ou superviseur) |

Les boutons ne s'affichent que si le serveur accepterait l'action (`peut_gerer_depart`). Le statut
« Sorti » ne se choisit plus dans le formulaire de l'employé (création : Actif ou Suspendu ; un
salarié sorti garde son statut). Il ne se choisit pas non plus à la validation d'un compte, qui ne
modifie jamais le statut d'une fiche existante (28/11/2026).

## 6. Données

Migration `2026_10_31_100000_add_depart_to_contrats_table` : deux colonnes nouvelles sur
`contrats` (`termine_par_depart` faux par défaut, `date_fin_avant_depart` vide). Aucun contrat ni
salarié existant n'est modifié.
