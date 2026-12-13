# Anomalies de ravitaillement (Stat-Carburant & Pneus)

> **Statut** : **en place** (13/12/2026). Le compteur partagé et la règle (seuil, activation) sont
> utilisés par le contrôle de saisie (DEPCARB-009, ADR 0080) et par la carte « Anomalies de
> ravitaillement » de Stat-Carburant & Pneus (`AnomaliesRavitaillementService`). Tableau de bord :
> [tableau-de-bord-carburant-pneus.md](tableau-de-bord-carburant-pneus.md).

Carte de **conformité** du tableau de bord Stat-Carburant & Pneus : repérer les véhicules qui ont
eu un plein dans Dépenses avant d'avoir réalisé le nombre de commandes requis depuis leur plein
précédent, pour détecter anomalies informatiques, erreurs de saisie et contournements possibles. Ce
n'est **pas** la statistique de fréquence de ravitaillement (même document, section « Fréquence »),
qui observe des intervalles avec une précision de ±1 à 2 voyages et ne peut pas qualifier une
non-conformité.

## Règle

La règle est celle du contrôle de saisie, **DEPCARB-009**
([depenses-carburant-commande.md](depenses-carburant-commande.md), [ADR 0080](adr/0080-nombre-de-commandes-entre-deux-pleins.md)) :
seuil N réglé dans Paramètres → Dépenses (3 par défaut) ; premier plein permis dès la première
commande ; après un plein, le suivant est permis sur la N-ième nouvelle commande (N = 3 : commandes 1,
4, 7) ; le compteur repart à chaque plein et suit le véhicule **toutes agences confondues**.

Une « commande » est une vente (`VTE`), une distribution (`DST`) ou un transfert logistique (`TRF`)
assuré par le véhicule, jamais un bon de commande d'achat.

## Définition partagée du compteur

`app/Support/Depenses/CompteurCommandesRavitaillement.php` est la **seule** implémentation du
calcul ; le contrôle de saisie (`FrequenceCarburantService`) et la carte l'utilisent tous les deux.
Les décisions A1 et A2 prises d'abord pour la carte (ordre de départ avec un compte en bornes,
commandes non annulées, pleins soumis ou validés) ont été **remplacées le 13/12/2026** par celles du
contrôle de saisie, pour qu'il n'existe qu'une définition :

| Élément | Règle |
|---|---|
| Plein | Dépense d'un type « Commande obligatoire » (`typesControles()`), bénéficiaire le véhicule, **non rejetée ni annulée, brouillon compris**. Rien n'est mémorisé : une dépense rejetée ou annulée cesse aussitôt de compter. |
| Commandes comptées | Ventes et transferts du véhicule **non annulés, brouillons compris**, non supprimés, **toutes agences**. |
| Ordre | **Date de création** de la commande, puis identifiant à la même seconde : un **rang** toujours certain. Aucune borne d'incertitude. |
| Ancrage | Chaque plein prend le rang de **sa commande rattachée** (DEPCARB-002), même annulée depuis. Un plein sans commande (historique des 16-17/10/2026 et d'avant l'ADR 0031) n'a pas de rang. |
| Compte d'un plein | Commandes comptées après le rang du plein précédent (exclu) et jusqu'au sien (inclus). |
| Pleins du même jour | Évalués **un par un**. |

Interface :

- `rang(creeLe, id)` ;
- `typesControles(orgId)` : types de dépense qui exigent une commande ;
- `pleins(orgId, types)` : requête des pleins ; `pleinsVehicule(orgId, vehicule, …)` : pleins d'un
  véhicule rangés, avec lecture verrouillante pour le contrôle ;
- `ancre(commande_vente_id, transfert_logistique_id)` : commande rattachée d'un plein ;
- `commandes(orgId, vehicules, depuis)` : commandes comptées de plusieurs véhicules, en **deux
  requêtes** quel que soit leur nombre ;
- `compter(commandes, rangApres, rangJusqua)` : nombre de commandes.

## Seuil et entrée en vigueur

`app/Support/Depenses/RegleRavitaillement.php` est la **seule source** de la règle :

- `actif(orgId)`, `seuil(orgId)` : lus dans le paramètre de l'organisation (actif à 3 par défaut) ;
- `controleEnVigueurDepuis(orgId)` : date **réelle de la dernière activation** du contrôle serveur
  (écrite par la migration du déploiement, puis à chaque réactivation ; date de création pour une
  organisation créée depuis) ; null quand le contrôle est désactivé.

**Changement de seuil (décision du 13/12/2026)** : chaque plein est évalué avec le seuil **en vigueur
à sa date** ; une modification du paramètre ne change jamais rétroactivement la conformité d'un plein
(ex. seuil 3 en décembre, 4 en janvier : un plein de décembre reste évalué à 3). Cela suppose
d'**historiser** le paramètre (valeurs successives avec leur date d'effet), à la charge du chantier du
paramétrage (DEPCARB-009, ADR 0080) ; `RegleRavitaillement` exposera alors le seuil à une date. Tant
que cet historique n'existe pas, la carte ne peut appliquer que le seuil actuel et devra le signaler.

## Classes de résultat (A5)

| Classe | Condition | Présentation |
|---|---|---|
| Conforme | Premier plein du véhicule, ou compte ≥ seuil | Non affichée dans la carte |
| **Anomalie avérée** (rouge) | Compte < seuil, dépense **saisie** après l'activation du contrôle serveur (`created_at` ≥ `controleEnVigueurDepuis`) | Le contrôle aurait dû la bloquer : anomalie informatique ou contournement |
| **Écart potentiel** (ambre) | Compte < seuil, dépense saisie avant l'activation, ou contrôle désactivé | Écart à la règle, jamais présenté comme une fraude |
| **Indéterminée** (gris) | Plein sans commande ; plein précédent sans commande (le dernier plein avant lui n'en a pas, ou un plein sans commande se trouve entre les deux) ; compte sous le seuil alors qu'une vente de l'intervalle a été annulée **après le jour du plein** | Comptée à part, consultable dans le détail, jamais ajoutée aux anomalies ni au dénominateur |

Décisions du 13/12/2026 : une vente annulée après le plein qui fait passer le compte sous le seuil
rend le plein **indéterminé** (s'il reste au seuil, il est conforme) ; aucun plein historique n'est
qualifié d'anomalie avérée ; les pleins d'un même jour sont évalués un par un.

Premier plein connu d'un véhicule : conforme par la règle. L'historique des pleins commence au
03/10/2026.

## Carte (en place le 13/12/2026)

Onglet Carburant véhicules, tous véhicules, après la répartition par agence des montants
(`CarburantPneusAnomaliesWidget.vue`, `CarburantPneusAnomaliesDetailWidget.vue`) :

- Cartes : **véhicules concernés** (indicateur principal, véhicules distincts, « dont N anomalies
  avérées » en rouge), **pleins sous le seuil** avec leur part **des pleins évaluables** (compte
  établi : ni premier plein ni indéterminé ; le nombre exact est dans l'infobulle, distinct du nombre
  total de pleins de la période), **règle de référence** (seuil du paramètre, date d'activation du
  contrôle), **indéterminés** à part.
- Répartition par agence (agence de la dépense), en nombre de pleins sous le seuil.
- Détail paginé par le serveur (`page_anomalies`, rechargement de `anomalies_detail` seul) :
  date (lien vers la dépense), véhicule, agence, référence `VTE`/`DST`/`TRF`, commandes depuis le
  plein précédent, seuil, écart (commandes manquantes), classe et motif, statut, montant.
- Filtres du tableau de bord : période (date du plein ; le plein précédent peut être antérieur),
  agence (de la dépense ; le compteur reste toutes agences), véhicule.
- Droits D3 : `depenses.read`, `ventes.read`, `logistique.read`, modules actifs. Périmètre limité : un
  véhicule dont un plein ou une commande utilisé sort du périmètre est exclu, avec une mention sans
  chiffre.
- Aucune migration ; ADR 0031, fréquence et Stat-Véhicules inchangés.
- Seuil : le seuil **actuel** est appliqué à tout l'historique tant que le paramètre n'est pas
  historisé (voir « Changement de seuil ») ; l'infobulle de la règle le signale.
- Performances : pleins de la période et du dernier jour de plein avant elle, puis commandes par lots
  de 25 véhicules (`LOT_VEHICULES`), index du véhicule au-delà de 62 jours de fenêtre
  (`CompteurCommandesRavitaillement::parVehicule`). Mesures sous MySQL 8.4 sur 140 véhicules,
  121 571 ventes et 37 595 pleins (environ 2,5 fois une année de production) : « Ce mois » 1,3 s et
  8 Mo ; « Cette année » 5,7 s et 95 Mo. Un index composite (véhicule, date de création) sur les
  ventes et les transferts réduirait encore la longue fenêtre : migration non faite (hors périmètre).

## Diagnostic de production

`c:\tmp\diagnostic-anomalies-ravitaillement.sql` (hors dépôt, lecture seule) : pleins sans commande
ou rattachés à une commande non partie ou annulée depuis ; répartition des pleins par nombre de
commandes depuis le plein précédent ; doubles pleins du même jour ; ventes annulées après coup.
Résultats du 13/12/2026 (seuil 3) : 2 534 pleins validés du 03/10 au 13/12/2026, dont 400 sans
commande ; parmi les 2 134 rattachés, 138 premiers pleins, **151 pleins à 1 commande (45 véhicules)
et 171 à 2 commandes (48 véhicules)**, 1 674 conformes, soit 322 pleins sous le seuil (16 % des
1 996 pleins évaluables) ; 204 jours à 2 pleins et 18 à 3 ; 10 ventes annulées après coup.
