# Stock d'un transfert : départ, réception, invalidation

> **Statut** : en place · **Dernière vérification** : 29/11/2026, d'après
> `MouvementStockService` et `tests/Feature/TransfertLogistiqueStockTest.php`

## Mouvements écrits

| Étape | Mouvement | Site | Quantité |
|---|---|---|---|
| Départ (passage en Livraison en cours) | SORTIE | source | chargée |
| Réception | ENTRÉE | destination | reçue |
| Invalidation de la réception par un admin | contre-mouvement SORTIE de l'entrée | destination | reçue |
| Nouvelle réception après invalidation | nouvelle ENTRÉE | destination | nouvelle quantité reçue |

Source de chaque mouvement : la ligne de transfert (`TransfertLigne`). L'écart reçu − chargé n'est
jamais remis en stock (ADR 0032) : le site source perd le chargé, la destination gagne le reçu.

## Règles

- **TRF-STOCK-001** — Une ligne n'a jamais plus d'une ENTRÉE active à destination. Rejouer la
  réception sans invalidation n'écrit rien.
- **TRF-STOCK-002** — Invalider une réception annule son ENTRÉE par un contre-mouvement (le
  mouvement d'origine reste au journal, marqué annulé) et remet le transfert en Livraison en cours.
- **TRF-STOCK-003** — La réception saisie ensuite entre en stock pour la nouvelle quantité reçue,
  autant de fois que la réception est invalidée puis ressaisie.
- **TRF-STOCK-004** — Le journal distingue ces passages par le rang `occurrence` (0 pour le
  premier, puis 1, 2…). L'index unique `(source_type, source_id, site_id, type, occurrence)`
  remplace l'ancien `(source_type, source_id, site_id, type)` et refuse toujours deux écritures
  concurrentes du même passage.

## Correctif du 29/11/2026

Avant ce correctif, la nouvelle réception était ignorée : le contrôle de doublon comptait l'entrée
annulée, et l'ancien index unique interdisait de toute façon une seconde entrée. Le stock de la
destination restait diminué de la quantité reçue (constaté en production sur TRF-141126-009 et
TRF-151126-003, Pack de 25 Sachets, Lambanyi : 1 719 + 1 704). Les lignes touchées avant le
correctif ne sont pas rattrapées automatiquement : la régularisation se décide à part.
