# Transferts de stock entre sites

> **Statut** : **création fermée** depuis le 01/01/2027 (lot 0 de l'[ADR 0084](adr/0084-circuit-unique-de-transfert-entre-sites.md),
> TRS-014) ; circuit codé au lot 5 de l'[ADR 0079](adr/0079-moteur-commun-de-stock-et-sorties.md), présent en
> Formation, jamais en production · **Dernière vérification** : 01/01/2027, d'après `TransfertStockService` et
> `tests/Feature/Stock/TransfertsStockCircuitTest.php`, `TransfertsStockHttpTest.php` et
> `tests/e2e/stock-transferts.spec.ts`

Un **transfert de stock** déplace des produits d'un site de l'organisation vers un autre (dépôt →
agence, agence → agence), sans véhicule, sans équipe et sans commission : ce n'est pas un transfert
logistique ([transfert-reception-stock.md](transfert-reception-stock.md)). Il passe par une demande,
une validation qui réserve les quantités au site de départ, une expédition qui les met en transit,
puis une réception au site destinataire.

**Création fermée.** Le transfert logistique devient l'unique circuit de transfert entre sites. Les
transferts de stock déjà créés se consultent, se terminent ou s'annulent normalement ; aucun nouveau
ne peut être créé. L'accès complet sera retiré au lot 5 de l'ADR 0084. Recensement des transferts à
terminer : [transferts-recensement-adr-0084.md](transferts-recensement-adr-0084.md). Depuis le
lot 2, un produit non fabriqué se transfère par ce circuit, avec ou sans véhicule de la flotte.

Les transferts de stock **ne dépendent pas** de l'activation du circuit des sorties (décision du
19/12/2026) : ils sont disponibles dès que les rôles ont les permissions.

**Écrans** (Produits → Transferts de stock, `/backoffice/stock/transferts`) : liste (filtres Agence
— départ ou destination —, Statut, Recherche, Période sur la date de la demande ; ancienneté du
transit), saisie et modification de la demande, fiche avec les actions que le serveur accepterait
pour l'utilisateur (Valider, Expédier, Réceptionner, Clore non reçu, Annuler, Modifier) et le
journal des étapes. **Bon PDF** au modèle officiel (A6) : sites, quantités demandée, expédiée et
reçue, motifs d'écart, emplacements de signature de l'expéditeur et du réceptionnaire, aucun
montant ; filigrane « NON VALIDÉ » ou « ANNULÉ ».

## Circuit

```
Demandé ──valider──► Validé (réservé au site de départ) ──expédier──► En transit ──réceptionner──► Reçu
   │                    │                                                 └──clore non reçu──► Clos non reçu
   └──── annuler ───────┴──► Annulé (réservations libérées)
```

## Règles

| Code | Règle |
|---|---|
| TRS-001 | **Demande** (STK-030) : site de départ et site destinataire actifs, de l'organisation, différents ; au moins une ligne (produit de l'organisation, quantité ≥ 1), un produit une seule fois ; observations facultatives. Numéro `TS-JJMMAA-NNN`. Aucune réservation. |
| TRS-013 | **Produits transférables** : gérés en stock et **non fabriqués**. Les produits fabriqués (eau) circulent par les transferts logistiques, avec véhicule, équipe et commissions (ADR 0078) ; les accepter ici ouvrirait un déplacement sans commission. Le transfert de stock sert au matériel (ADR 0079, section 4). Refus serveur à la demande et à la modification. |
| TRS-014 | **Création fermée** (ADR 0084, lot 0) : refus du serveur pour tous les rôles, super administrateur compris, même avec `transferts-stock.create` ; aucun bouton « Nouveau transfert ». Réglage `config/stock.php`, sans variable d'environnement. Les règles de la demande (TRS-001, TRS-013) restent appliquées à la modification d'une demande existante. |
| TRS-002 | **Modification** : seulement au statut « Demandé ». Les lignes sont remplacées ; auteur et date de la modification enregistrés. |
| TRS-003 | **Validation** (STK-030) : la quantité validée est la quantité demandée, réservée au site de départ (`StockReservationService`). Refus sans aucun effet si le disponible manque sur une ligne. |
| TRS-004 | **Expédition, une seule** (STK-030, STK-031) : quantité expédiée saisie par ligne, de 0 à la quantité validée, au moins une supérieure à 0 (sinon annuler). Une quantité inférieure exige un **motif** : le reliquat est clos et sa réservation libérée ; un nouveau besoin fait un nouveau transfert. La quantité expédiée sort du site de départ et passe **en transit** : elle n'est plus au site de départ, pas encore au destinataire, mais reste dans la quantité et la valeur valorisées. Le coût unitaire du moment est figé sur la ligne. |
| TRS-005 | **Réception, une seule, qui clôt le transfert** (STK-032) : quantité reçue saisie par ligne, de 0 à la quantité expédiée ; date de réception jamais avant la date d'expédition. Un écart exige un **motif par ligne** : la quantité non reçue sort du transit comme une **perte** valorisée au coût moyen, jamais remise en stock automatiquement. Une réception à 0 d'un produit valorisé laisse un mouvement de 0 qui porte la perte. Pas de quantité « refusée » distincte en V1 (P-REC). |
| TRS-006 | **Clôture « non reçu »** (STK-033) : un transfert en transit jamais reçu se clôt avec un motif obligatoire ; toute la quantité en transit sort comme une perte. Aucun délai d'alerte en V1 (décision du 19/12/2026) : un délai réglable par l'organisation viendra plus tard ; aucun délai n'est inventé par le code. |
| TRS-007 | **Annulation** : motif obligatoire, seulement avant l'expédition ; les réservations sont libérées. |
| TRS-008 | **Périmètres** (STK-036) : demander, modifier, valider, expédier, annuler et clore exigent d'être rattaché au **site de départ** ; réceptionner exige d'être rattaché au **site destinataire**. Seuls l'administrateur et le superviseur (agissent sur toutes les agences) couvrent tous les sites ; un utilisateur rattaché à aucun site ne peut rien faire. Chaque étape exige aussi sa permission. **Consultation** : transferts dont le site de départ ou le site destinataire est visible par l'utilisateur, plus ceux qu'il a demandés. |
| TRS-009 | **Concurrence** : chaque étape relit le transfert sous verrou, vérifie son statut, puis verrouille les stocks dans l'ordre des produits. Une étape rejouée est refusée par le statut ; une entrée rejouée n'écrit rien (index unique des mouvements, STK-035). |
| TRS-010 | **Valorisation** (STK-031, STK-034) : le transit compte les transferts logistiques et les transferts de stock en transit (somme des quantités expédiées). Seule la perte (TRS-005, TRS-006) change la quantité et la valeur valorisées. Le rapprochement (`stock:rapprocher-valorisation`) en tient compte. |
| TRS-011 | **Historique des mouvements** : motif « Transfert de stock » suivi du numéro `TS-…`, au départ comme à la réception ; filtrable. Le motif d'un écart reste sur la ligne du transfert. |
| TRS-012 | **Journal d'audit** à chaque étape (demande, modification, validation, expédition, réception, clôture, annulation), avec le statut et, selon l'étape, le reliquat, l'écart ou le motif. |

## Permissions

Indépendantes, aucune implicite ; accordées au seul super administrateur à l'installation
(migration `provisionner_permissions_transferts_stock`), à donner aux autres rôles dans Rôles et
permissions.

| Permission | Action |
|---|---|
| `transferts-stock.read` | consulter les transferts |
| `transferts-stock.create` | demander un transfert (sans effet : création fermée, TRS-014) |
| `transferts-stock.update` | modifier une demande non validée |
| `transferts-stock.valider` | valider (réserve le stock) |
| `transferts-stock.expedier` | expédier |
| `transferts-stock.receptionner` | réceptionner au site destinataire |
| `transferts-stock.annuler` | annuler avant l'expédition |
| `transferts-stock.cloturer` | clore un transfert non reçu |

## Choix de la V1

- **Périmètre de réception** : permission `transferts-stock.receptionner` **et** rattachement au
  site destinataire (même périmètre que l'écriture des autres circuits de stock). La règle « Peut
  réceptionner pour » des achats (ACH-009) n'est pas reprise : l'étendre aux transferts serait un
  réglage par rôle à décider séparément.
- **Aucune règle de validation par rôle** (pas de plafond, pas de `regle_validation_snapshot`) :
  la permission et le site de départ suffisent, conformément au « pas de plafond en V1 » de
  l'ADR 0079 (section 8).

## Données

| Table | Contenu |
|---|---|
| `transferts_stock` | numéro, sites de départ et destinataire, statut, observations, demandeur, auteur et date de chaque étape, dates d'expédition et de réception, motifs (reliquat, non reçu, annulation) |
| `transfert_stock_lignes` | produit, libellé figé, quantités demandée, validée, expédiée et reçue, motif d'écart, coût unitaire figé à l'expédition, mouvements de départ et d'entrée |
