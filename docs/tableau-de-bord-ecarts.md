# Tableau de bord des écarts de stock

> **Statut** : en place (29/11/2026, lot 1) · Menu **Tableau de bord → Autres stats → Stat-Écarts**
> (`/backoffice/tableau-de-bord/ecarts`, route `dashboard.ecarts`).

Vue **strictement consultative** des écarts entre les quantités chargées et reçues des transferts,
et des anomalies du journal de stock. Elle ne modifie ni le stock ni les transferts : un écart n'est
jamais remis en stock automatiquement ([ADR 0032](adr/0032-signalement-ecarts-reception-transfert.md)).
Le traitement des anomalies (statuts, régularisation) est un lot ultérieur.

| Élément                        | Fichier                                                                                                                                            |
| ------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| Contrôleur                     | `app/Http/Controllers/Divers/IndexDashboardEcartsController.php`                                                                                   |
| Calculs                        | `app/Services/Stock/TableauDeBordEcartsService.php`                                                                                                |
| Page                           | `resources/js/pages/DashboardEcarts.vue`                                                                                                           |
| Cartes, graphiques et tableaux | `resources/js/components/dashboard/ecarts/`                                                                                                        |
| Filtres (partagés)             | `SelecteurAgence.vue`, `SelecteurArticle.vue` (Stat-Stock), `SelecteurPeriode.vue`, `TranchesPeriode`                                              |
| Tests                          | `tests/Feature/DashboardEcartsTest.php`, `tests/Feature/TableauxDeBordActivationTest.php`, `tests/Feature/Periodes/RegistreFiltresPeriodeTest.php` |

## Accès et périmètre

- **Activation** : activé par défaut (Paramètres → Tableaux de bord, ADR 0071,
  [tableaux-de-bord-activation.md](tableaux-de-bord-activation.md)).
- **Droit** : `logistique.read` et module Logistique actif, comme les listes de transferts. Aucune
  permission dédiée.
- **Périmètre** : toutes les agences pour la vision toutes agences, sinon les agences de
  rattachement (`EtatStock::sitesConsultables`). Un transfert est retenu si son agence de **départ
  ou** de **réception** est dans le périmètre : un responsable voit les écarts de ce qu'il envoie et
  de ce qu'il reçoit.
- **Filtres** : agence (départ ou réception), article, période (`ce_mois` par défaut, périodes des
  tableaux de bord et dates libres, A7). Une agence, un article ou un type inconnus sont refusés
  avec un message, jamais remplacés en silence.

## Règles de calcul

- **ECART-001 — Ligne retenue** : ligne d'un transfert non annulé, non supprimé, reçu sur la
  période (`date_arrivee_reelle`), avec quantités chargée et reçue renseignées.
- **ECART-002 — Écart physique** : `reçu + retourné − chargé` (règle de Stat-Stock,
  `TransfertLigne::ecart`). Négatif = **manquant**, positif = **surplus**. Depuis l'ADR 0081 (D3),
  une réception ne dépasse plus le chargé : les transferts réceptionnés après son déploiement n'ont
  plus de surplus, l'excédent (déclaré à part, ou depuis le 20/12/2026 saisi dans le reçu) se lit
  au journal des écarts. Les manquants et les
  surplus sont sommés ligne par ligne, jamais compensés entre lignes : les cartes de Stat-Écarts et
  la carte « Écarts de réception » de Stat-Stock donnent les mêmes chiffres pour le même périmètre.
- **ECART-003 — Anomalie informatique** : le journal du stock ne correspond pas aux quantités
  déclarées — somme des sorties actives au départ ≠ chargé, ou somme des entrées actives à la
  réception ≠ reçu (mouvements annulés exclus, retours au site source à part). Exemple : une
  réception invalidée puis ressaisie avant le correctif du 29/11/2026
  ([transfert-reception-stock.md](transfert-reception-stock.md)). Elle se lit indépendamment de
  l'écart physique : une ligne conforme peut être une anomalie informatique, et inversement.
- **ECART-004 — Pas de total entre articles** : manquants, surplus, évolution et répartition par
  agence portent sur l'article choisi. Seuls les nombres de transferts, de lignes et d'anomalies se
  comptent tous articles confondus. Article par défaut : celui qui a le plus de manquants.
- **ECART-005 — Intervenants** : lus dans l'historique du transfert (`transfert_activites`) —
  dernier chargement validé, dernière réception validée, dernière décision d'approbation, nombre
  de réceptions invalidées. Livreurs : ceux de la commission du transfert, seule trace historique
  (la composition des équipes n'est pas historisée) ; « Aucun livreur commissionné » sinon.

## Écran

1. **Cartes** (sur la période) : transferts avec écarts (et nombre de lignes), quantités manquantes
   et excédentaires de l'article, anomalies informatiques. Ton ambre dès qu'une valeur est non nulle
   (A8 : rien n'est bloqué).
2. **Évolution des écarts** : manquants et surplus de l'article par jour ou par mois.
3. **Écarts par agence de réception** : manquants et surplus de l'article, du plus grand manquant
   au plus petit.
4. **Écarts par article** : lignes en écart, manquants, surplus, anomalies, sans total.
5. **Détail des écarts** : tous articles, plus récent d'abord, 25 lignes par page, filtre par type
   (manquants, surplus, anomalies informatiques). Colonnes : arrivée, transfert (lien vers la fiche,
   départ → réception), article, chargé, reçu (et retourné), écart (avec l'anomalie en infobulle),
   type déclaré (« Sans motif » signalé), intervenants, véhicule et livreurs. Ligne dépliée :
   motifs, décision, historique du transfert et mouvements de stock (annulés barrés).

## Limites et suites

- Aucune donnée n'est écrite : pas de statut de traitement, pas de régularisation (lot 2, avec
  migration, permission et ADR).
- Le chauffeur réel du jour n'est connu que par la commission ; l'enregistrement de l'équipe au
  départ du transfert est proposé au lot 3.
