# Saisie des quantités au chargement et à la réception

> **Statut** : développé, pas encore déployé · **Dernière vérification** : 15/12/2026, d'après
> `SaisieQuantites`, `SaisieEcarts`, `CommandeVenteService`, `TransfertLogistiqueService` et
> `tests/Feature/Stock/{SaisieQuantites,Ecarts}{Vente,Transfert}Test.php`

Ces règles s'appliquent aux ventes et aux transferts. Décision et raisons :
[ADR 0074](adr/0074-saisie-explicite-des-quantites.md). Le sens de l'écart, les motifs, les plafonds
et le journal relèvent de l'[ADR 0081](adr/0081-ecarts-de-quantites-logistiques.md), détaillé dans
[ecarts-logistiques.md](ecarts-logistiques.md). Aucun écart n'est corrigé automatiquement.

## Les quatre fenêtres

| Étape | Fenêtre | Quantité saisie | Écart | Plafond | Type et motif écrits dans |
|---|---|---|---|---|---|
| Chargement d'une vente | `Ventes/partials/ChargementDialog.vue` | chargée | chargé − demandé | préparée (précommande) | `type_ecart`, `commentaire_ecart` |
| Réception d'une vente | `Ventes/partials/ReceptionDialog.vue` | acceptée en bon état | livré + retourné − chargé | chargé − retourné | `type_ecart_reception`, `commentaire_ecart_reception` |
| Chargement d'un transfert | `Logistique/Show.vue` | chargée | chargé − demandé | — | `motif_ecart_chargement` |
| Réception d'un transfert | `Logistique/partials/ReceptionDialog.vue` | reçue en bon état | reçu + retourné − chargé | chargé − retourné | `ecart_type`, `ecart_motif` |

La répartition complète (motifs, quantités, commentaires) est au journal des écarts ; les colonnes
des lignes gardent le sens calculé et un résumé des motifs pour les écrans et les statistiques
existants.

Les fenêtres des ventes servent aussi aux distributions. La réception d'une vente ne concerne que
les commandes à réception explicite (distribution, Grossiste livré).

## Règles

- **SAISIE-001** — Les fenêtres s'ouvrent vides : quantité et motif. Une saisie précédente
  (réception invalidée, brouillon) n'est jamais reprise.
- **SAISIE-002** — Chaque ligne doit avoir une quantité saisie. **0 est une vraie valeur**, un champ
  vide est refusé. Exception (31/12/2026) : le chargement d'un transfert est refusé si **toutes** les
  lignes sont à 0 ([ECLOG-015](ecarts-logistiques.md)). Sur le web, une quantité déjà en base ne remplace jamais une saisie absente.
- **SAISIE-003** — *(remplacé par l'ADR 0081, 15/12/2026)* Le type d'écart n'est plus un champ :
  Conforme, Surplus ou Manquant est calculé à partir des quantités, affiché en lecture seule pendant
  la saisie et recalculé par le serveur, qui ignore tout type envoyé. Tout écart a **un seul**
  motif choisi dans la liste des motifs permis pour l'étape et le sens, sans commentaire par ligne,
  « Autre » compris (D8 et ECLOG-005 révisées le 20/12/2026). Sans écart, aucun motif n'est
  attendu. Un commentaire général facultatif accompagne l'opération.
- **SAISIE-004** — Le statut est relu sous verrou au moment de l'enregistrement. S'il a changé
  (double clic, autre utilisateur, annulation), tout est refusé : « Cette étape a déjà été validée
  ou a changé entre-temps : rien n'a été enregistré. Actualisez la page. » Un renvoi du chargement ne
  valide jamais la réception. Selon ses droits, l'utilisateur peut recevoir à la place un refus
  d'autorisation.
- **SAISIE-005** — La saisie et le changement d'étape sont enregistrés ensemble. Si l'étape est
  refusée (motif absent, stock insuffisant…), aucune quantité n'est enregistrée.

Le serveur applique toutes ces règles, sauf l'ouverture des fenêtres à vide, propre à l'écran. Avant
l'envoi, la fenêtre vérifie aussi les quantités et les motifs, et ignore un second clic pendant
l'envoi. Sur le web comme dans les applications, un écart est attribué à un seul motif ; le
serveur refuse plusieurs motifs sur une ligne, y compris par l'API (`ecarts[]`, un élément au plus,
cf. [ecarts-logistiques.md](ecarts-logistiques.md), ECLOG-004 et ECLOG-005).

## API des applications mobiles

L'API travaille en deux temps : elle enregistre la saisie, puis valide l'étape.

| Étape | Saisie | Validation, où le motif est exigé |
|---|---|---|
| Chargement d'un transfert | `PUT …/quantites-chargees`, champ facultatif `motif_ecart_chargement` | `POST …/confirmer-depart`, `lignes[].ecarts[]` facultatif |
| Réception d'un transfert | `PUT …/reception`, champs `ecart_motif` et `ecart_type` (facultatif, ignoré) | `POST …/valider-reception`, `lignes[].ecarts[]`, `quantite_excedent`, `commentaire_excedent` facultatifs |

- Un écart sans motif est enregistré comme brouillon, puis l'étape est refusée (422) avec le nom de
  l'article.
- Tant qu'une application n'envoie pas `ecarts[]`, son motif libre devient une part « Autre » qui
  couvre l'écart (« casse » ou « perte » comme type d'un manquant devient ce motif) ; un type
  « casse » ou « perte » sans écart est refusé. Une quantité au-delà du plafond est refusée (422).
- SAISIE-004 s'applique à la saisie comme à la validation, ainsi qu'à l'invalidation d'une réception
  (`POST …/validation-admin`).
- **Application des livreurs (`elm-mobile-client`)** : au 01/12/2026, son écran de chargement n'a pas
  de champ pour le motif. En cas d'écart, elle ne peut pas confirmer le départ : il faut valider le
  chargement sur le web, ou mettre l'application à jour.
- **Application professionnelle (`elm-mobile-pro`)** : le motif est affiché « optionnel », et
  seulement si le type d'écart n'est pas « Conforme ». Il faut donc choisir un autre type pour
  pouvoir le saisir.

## Non couvert

- Quantités préparées ou retirées d'une précommande ([precommandes.md](precommandes.md)), réception
  d'un achat et retours : leurs règles ne changent pas.
- Ventes standard : compter ce qui revient avant le premier encaissement est un lot séparé.
- Données existantes : aucun motif n'est demandé après coup.
