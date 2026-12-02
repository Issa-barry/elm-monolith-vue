# Saisie des quantités au chargement et à la réception

> **Statut** : développé, pas encore déployé · **Dernière vérification** : 01/12/2026, d'après
> `SaisieQuantites`, `CommandeVenteService`, `TransfertLogistiqueService` et
> `tests/Feature/Stock/SaisieQuantites{Vente,Transfert}Test.php`

Ces règles s'appliquent aux ventes et aux transferts. Décision et raisons :
[ADR 0074](adr/0074-saisie-explicite-des-quantites.md). Le calcul du stock ne change pas, et aucun
écart n'est corrigé automatiquement.

## Les quatre fenêtres

| Étape | Fenêtre | Quantité saisie | Écart | Motif enregistré dans |
|---|---|---|---|---|
| Chargement d'une vente | `Ventes/partials/ChargementDialog.vue` | chargée | chargé − demandé | `commentaire_ecart` |
| Réception d'une vente | `Ventes/partials/ReceptionDialog.vue` | livrée | livré + retourné − chargé | `commentaire_ecart_reception` |
| Chargement d'un transfert | `Logistique/Show.vue` | chargée | chargé − demandé | `motif_ecart_chargement` |
| Réception d'un transfert | `Logistique/partials/ReceptionDialog.vue` | reçue | reçu + retourné − chargé | `ecart_motif` |

Les fenêtres des ventes servent aussi aux distributions. La réception d'une vente ne concerne que
les commandes à réception explicite (distribution, Grossiste livré).

## Règles

- **SAISIE-001** — Les fenêtres s'ouvrent vides : quantité, type d'écart et motif. Une saisie
  précédente (réception invalidée, brouillon) n'est jamais reprise.
- **SAISIE-002** — Chaque ligne doit avoir une quantité saisie. **0 est une vraie valeur**, un champ
  vide est refusé. Sur le web, une quantité déjà en base ne remplace jamais une saisie absente.
- **SAISIE-003** — Tout écart doit avoir un motif ; des espaces ne comptent pas. Sans écart, le
  motif est facultatif. Le type d'écart est prérempli d'après la quantité et reste modifiable ; il
  ne remplace pas le motif.
- **SAISIE-004** — Le statut est relu sous verrou au moment de l'enregistrement. S'il a changé
  (double clic, autre utilisateur, annulation), tout est refusé : « Cette étape a déjà été validée
  ou a changé entre-temps : rien n'a été enregistré. Actualisez la page. » Un renvoi du chargement ne
  valide jamais la réception. Selon ses droits, l'utilisateur peut recevoir à la place un refus
  d'autorisation.
- **SAISIE-005** — La saisie et le changement d'étape sont enregistrés ensemble. Si l'étape est
  refusée (motif absent, stock insuffisant…), aucune quantité n'est enregistrée.

Le serveur applique toutes ces règles, sauf le préremplissage du type d'écart et l'ouverture des
fenêtres à vide, propres à l'écran. Avant l'envoi, la fenêtre vérifie aussi les quantités et les
motifs, et ignore un second clic pendant l'envoi.

## API des applications mobiles

L'API travaille en deux temps : elle enregistre la saisie, puis valide l'étape.

| Étape | Saisie | Validation, où le motif est exigé |
|---|---|---|
| Chargement d'un transfert | `PUT …/quantites-chargees`, champ facultatif `motif_ecart_chargement` | `POST …/confirmer-depart` |
| Réception d'un transfert | `PUT …/reception`, champ `ecart_motif` | `POST …/valider-reception` |

- Un écart sans motif est enregistré comme brouillon, puis l'étape est refusée (422) avec le nom de
  l'article.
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
- Cohérence entre le type et l'écart : « Conforme » reste accepté avec un écart motivé, et une casse
  peut être déclarée sans écart (ADR 0032).
- Données existantes : aucun motif n'est demandé après coup.
