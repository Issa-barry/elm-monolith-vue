# Stock d'un transfert : départ, réception, invalidation

> **Statut** : en place · **Dernière vérification** : 15/12/2026, d'après
> `MouvementStockService`, `tests/Feature/TransfertLogistiqueStockTest.php`,
> `tests/Unit/MouvementStockServiceTest.php` et
> `tests/Feature/TransfertLogistiqueChangementDestinationTest.php`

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
  Sans produit Fabricable ni écart, la réception est accordée et clôturée aussitôt (ADR 0084,
  TRL-024) : elle ne s'invalide plus.
- **TRF-STOCK-003** — La réception saisie ensuite entre en stock pour la nouvelle quantité reçue,
  autant de fois que la réception est invalidée puis ressaisie.
- **TRF-STOCK-004** — Le journal distingue ces passages par le rang `occurrence` (0 pour le
  premier, puis 1, 2…). L'index unique `(source_type, source_id, site_id, type, occurrence)`
  remplace l'ancien `(source_type, source_id, site_id, type)` et refuse toujours deux écritures
  concurrentes du même passage.
- **TRF-STOCK-005** — Annuler un mouvement applique la quantité inverse **en entier** : stock après
  = stock avant ± quantité, jamais ramené à 0. Le stock de la destination peut donc devenir négatif
  si la marchandise est déjà ressortie ; la nouvelle réception le corrige. Cette règle vaut pour
  toutes les annulations de mouvement (`MouvementStockService::annulerMouvement()`), dont
  l'annulation d'une vente.
- **TRF-STOCK-006** — Un mouvement n'est annulé qu'une fois, même par deux demandes simultanées : il
  est relu sous verrou avant l'écriture du contre-mouvement.
- **TRF-STOCK-007** — Un changement de destination (ADR 0077) n'écrit aucun mouvement : la SORTIE
  du départ reste au site source et l'ENTRÉE de la réception va au site destinataire au moment de
  la réception. Voir [changement-destination-transfert.md](changement-destination-transfert.md).
- **TRF-STOCK-008** — La première réception est datée (`premiere_reception_at`) dans la transaction
  de la réception ; ni l'invalidation ni une nouvelle réception ne changent cette date.
  L'invalidation la complète si elle manquait (réception antérieure au 07/12/2026 sans trace
  reprise), avec la date d'arrivée réelle qu'elle efface.
- **TRF-STOCK-009** — La réception (web et API) relit sous le verrou du transfert la destination vue
  par l'écran (`destination_attendue_id`, obligatoire sur le web ; dans l'API, obligatoire quand le
  réglage `LOGISTIQUE_RECEPTION_API_DESTINATION_OBLIGATOIRE` est actif, cf. ADR 0077) et les droits
  du réceptionnaire
  sur la destination en cours : après une redirection, la réception ouverte par l'ancienne
  destination est refusée et rien n'entre en stock.
- **TRF-STOCK-010** — Valorisation (ADR 0079, variante ouverte seulement) : le départ et la
  réception ne changent ni la quantité ni la valeur valorisées ; la quantité non reçue est une perte
  comptée une seule fois à la réception, reprise par l'invalidation. Une ligne reçue à 0 d'une
  variante valorisée écrit une ENTRÉE de quantité 0 qui porte cette perte
  ([stock-valorisation.md](stock-valorisation.md), VAL-008 à VAL-010).

La saisie des quantités (champs vides, motif d'un écart, double envoi) suit
[saisie-quantites.md](saisie-quantites.md).

Exemple de TRF-STOCK-005 : stock 5, réception de 30 (35), vente de 25 (10). L'invalidation de la
réception donne −20, puis la nouvelle réception de 28 donne 8, soit 5 + 28 − 25.

## Correctif du 30/11/2026

L'annulation ramenait à 0 un stock qui devait être négatif, alors que le contre-mouvement gardait
la quantité entière. Dans l'exemple ci-dessus, la nouvelle réception donnait 28 au lieu de 8, soit
20 unités fictives. Les stocks et les mouvements antérieurs ne sont pas modifiés : une
régularisation éventuelle se décide à part.

## Correctif du 29/11/2026

Avant ce correctif, la nouvelle réception était ignorée : le contrôle de doublon comptait l'entrée
annulée, et l'ancien index unique interdisait de toute façon une seconde entrée. La nouvelle
quantité reçue manquait donc au journal (constaté en production sur TRF-141126-009 et
TRF-151126-003, Pack de 25 Sachets, Lambanyi : 1 719 et 1 704). **Ces quantités ne sont pas le stock
à remettre** : sur ces deux transferts, l'annulation avait aussi ramené le stock à 0 (correctif du
30/11/2026) et laissé 399 et 1 349 unités de la première réception. Les lignes touchées avant le
correctif ne sont pas rattrapées automatiquement : la régularisation se décide à part, après
comptage physique et prise en compte des ajustements manuels.
