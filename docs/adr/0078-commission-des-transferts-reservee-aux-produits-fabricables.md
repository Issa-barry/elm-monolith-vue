# ADR 0078 — Commission des transferts réservée aux produits Fabricable

- **Date** : 2026-12-08
- **Statut** : accepté le 2026-12-08 (décision du propriétaire du produit, 07/12 et 08/12/2026) ;
  codé le 2026-12-08
- **Périmètre** : commission des transferts logistiques (processus `logistique_transfert`) — cf.
  [commissions.md](../commissions.md), règle COMM-024
- **Hors périmètre** : commissions de vente (y compris distribution client et transfert grossiste),
  commissions déjà générées, futur module de gestion des matériels (ADR 0079 à venir)

## Contexte

Le moteur de commission (`CommissionEnveloppeGenerator`) calcule chaque ligne d'un transfert à
partir du barème résolu par variante, produit, catégorie, puis règle globale. Il ne regarde pas le
type du produit. Une règle globale rémunère donc toute ligne transférée, y compris du matériel
(pneus, pièces, équipements) ou des matières de production.

Le formulaire web ne propose que des produits Fabricable, mais l'API de création accepte tout
produit de l'organisation. Le client va aussi déplacer du matériel entre ses sites. Or seul le
produit fini transporté pour la distribution justifie une commission.

> **Mise à jour du 02/01/2027** ([ADR 0084](0084-circuit-unique-de-transfert-entre-sites.md), lot 2) :
> le formulaire web propose désormais tous les produits gérés en stock. Un transport hors flotte
> n'ouvre droit à aucune commission. La règle ci-dessous ne change pas.

## Décision

1. **Éligibilité ligne par ligne, selon le type de produit** : seule une ligne dont le produit est
   de type `fabricable` (`ProduitType.code`) ouvre droit à commission. Une ligne d'un autre type
   (matériel, service, achat/vente, matière de production) ou sans produit identifiable n'en ouvre
   aucune, **pour aucun bénéficiaire** : propriétaire du véhicule, équipe de livraison (livreurs,
   parrain), site, consultant.
2. **Exclusion avant le calcul** : les lignes non éligibles sont écartées dans l'adaptateur du
   transfert (`contexteDepuisTransfertLogistique()`), avant toute résolution de barème. Une règle
   globale ne les atteint donc jamais.
3. **Transfert mixte** : la commission porte sur les lignes Fabricable seulement, avec le calcul
   actuel. La présence de matériel ne supprime ni ne réduit jamais la commission due sur ces lignes.
4. **Traçabilité** : chaque ligne exclue est enregistrée dans la tentative de génération
   (`commission_generation_attempts.detail_erreur.lignes_exclues`) : ligne, variante, produit, type,
   quantité et motif « produit non Fabricable ». La tentative reste en succès quand rien d'autre
   n'échoue.
5. **Aucun faux signalement** : un transfert dont aucune ligne n'est éligible produit une tentative
   en succès, sans enveloppe, sans alerte « commission manquante » et sans anomalie au monitoring.
   Un transfert Fabricable sans barème reste signalé comme avant.
6. **Contrôle de partage à la création** : le partage des livreurs n'est exigé que pour les
   catégories des lignes Fabricable.
7. **Non-rétroactivité** : aucune enveloppe existante n'est recalculée ni annulée ; la règle
   s'applique aux générations faites à partir de son déploiement (une relance de génération
   manquante comprise). Les ventes ne changent pas.

Code : `App\Support\Commission\EligibiliteCommissionTransfert` (règle et trace),
`CommissionEnveloppeGenerator`, `TransfertLogistiqueController::ensurePartageLivraisonCategorieConfigure()`.

## Critères d'acceptation

| # | Situation | Résultat attendu |
|---|---|---|
| 1 | Transfert de matériel seul, règles globales pour les 4 cibles | Aucune enveloppe ; tentative en succès avec la ligne exclue tracée ; aucune alerte ; aucune anomalie |
| 2 | Même transfert validé au chargement (déclencheur `CHARGEMENT_VALIDE`) | Transfert en livraison en cours, aucune enveloppe, aucune anomalie au monitoring |
| 3 | Transfert mixte (100 Fabricable + 40 matériel), règles globales | 4 enveloppes calculées sur les 100 Fabricable seulement ; aucun partage exigé sur la catégorie du matériel ; tentative en succès |
| 4 | Transfert mixte à la réception (90 Fabricable reçus sur 100) | Commission sur les 90 reçus |
| 5 | Nouvelle génération sur un transfert déjà commissionné | Enveloppes inchangées, aucune nouvelle tentative |
| 6 | Création d'un transfert mixte, partage absent sur la catégorie du matériel | Création acceptée |
| 7 | Création d'un transfert Fabricable, partage absent sur sa catégorie | Création refusée, comme avant |
| 8 | Transfert Fabricable sans barème | Alerte « commission manquante » maintenue |
| 9 | Vente d'un produit non Fabricable | Commission de vente inchangée |

Tests : `tests/Feature/CommissionTransfertProduitFabricableTest.php`.

## Conséquences

- Les tests et fixtures qui commissionnent un transfert déclarent désormais leur produit en
  Fabricable (le type par défaut des tests était « materiel »).
- Le futur module de gestion des matériels (bons de sortie, transferts internes de matériel,
  ADR 0079) n'aura aucune commission à neutraliser : la règle est portée par le moteur.
- Production : aucune ligne de transfert de matériel n'existe à ce jour (constat du 08/12/2026),
  aucune commission passée n'est donc concernée.
