# Recensement avant le circuit unique de transfert (ADR 0084, lot 0)

> **Statut** : requêtes prêtes, à exécuter · **Dernière vérification** : 01/01/2027
>
> Règles : [ADR 0084](adr/0084-circuit-unique-de-transfert-entre-sites.md), sections 12 et 13, TRL-029.

Requêtes de **lecture seule** (`SELECT`), à coller telles quelles dans phpMyAdmin. Elles ne modifient
rien. Les résultats contiennent des données de l'entreprise : ne jamais les déposer dans ce dépôt,
qui est public.

| Requête | Base | Question |
|---|---|---|
| 1 | Production et Formation | Quels anciens transferts logistiques sont restés « Réceptionné » ? |
| 2 | Formation | Lesquels ont un écart du journal (ADR 0081) encore en attente ? |
| 3 | Formation | Combien de transferts de stock (TS) par statut, et que retiennent-ils ? |
| 4 | Formation | Quels TS restent à terminer ou à annuler ? |

La production n'a ni transfert de stock, ni journal des écarts : seule la requête 1 y fonctionne. Un
écart y apparaît sous la forme reçu − chargé.

## 1. Anciens transferts réceptionnés

```sql
SELECT o.name AS organisation,
       t.reference,
       sd.nom AS depart,
       sa.nom AS destination,
       COALESCE(t.date_arrivee_reelle, DATE(t.premiere_reception_at)) AS date_reception,
       CASE t.validation_reception WHEN 'accord' THEN 'approuvée' WHEN 'refus' THEN 'refusée' ELSE 'non traitée' END AS approbation,
       COALESCE(l.charge, 0) AS quantite_chargee,
       COALESCE(l.recu, 0) AS quantite_recue,
       COALESCE(l.manquant, 0) AS manquant,
       COALESCE(l.surplus, 0) AS surplus,
       COALESCE(c.du, 0) AS commissions_dues,
       COALESCE(c.verse, 0) AS commissions_versees,
       COALESCE(c.reste, 0) AS commissions_restant_a_verser,
       COALESCE(a.montant_total - a.montant_verse, 0) AS reste_ancien_moteur
FROM transferts_logistiques t
JOIN organizations o ON o.id = t.organization_id
JOIN sites sd ON sd.id = t.site_source_id
JOIN sites sa ON sa.id = t.site_destination_id
LEFT JOIN (
    SELECT transfert_logistique_id,
           SUM(COALESCE(quantite_chargee, 0)) AS charge,
           SUM(COALESCE(quantite_recue, 0)) AS recu,
           SUM(GREATEST(COALESCE(quantite_chargee, 0) - COALESCE(quantite_recue, 0), 0)) AS manquant,
           SUM(GREATEST(COALESCE(quantite_recue, 0) - COALESCE(quantite_chargee, 0), 0)) AS surplus
    FROM transfert_lignes
    GROUP BY transfert_logistique_id
) l ON l.transfert_logistique_id = t.id
LEFT JOIN (
    SELECT e.source_id,
           SUM(COALESCE(p.montant_actuel, p.montant_net)) AS du,
           SUM(p.montant_verse) AS verse,
           SUM(GREATEST(COALESCE(p.montant_actuel, p.montant_net) - p.montant_verse, 0)) AS reste
    FROM commission_enveloppes e
    JOIN commission_enveloppe_parts p ON p.enveloppe_id = e.id
    WHERE e.source_type LIKE '%TransfertLogistique'
      AND e.statut <> 'annulee'
      AND p.statut <> 'annulee'
    GROUP BY e.source_id
) c ON c.source_id = t.id
LEFT JOIN commissions_logistiques a ON a.transfert_logistique_id = t.id
WHERE t.statut = 'reception'
  AND t.deleted_at IS NULL
ORDER BY o.name, date_reception, t.reference;
```

## 2. Écarts encore en attente (Formation)

```sql
SELECT t.reference,
       t.statut,
       r.motif,
       IF(r.est_excedent = 1, 'surplus', 'manquant') AS nature,
       r.quantite,
       r.regularisation_statut
FROM ecarts_repartitions r
JOIN ecarts_saisies s ON s.id = r.ecart_saisie_id
JOIN transferts_logistiques t ON t.id = s.operation_id
WHERE s.operation_type LIKE '%TransfertLogistique'
  AND s.statut = 'actif'
  AND r.regularisation_statut IN ('en_attente', 'retour_en_cours')
  AND t.deleted_at IS NULL
ORDER BY t.reference;
```

## 3. Transferts de stock par statut (Formation)

`reservation_active` ne doit concerner que les TS « valide » ; `en_transit` que les TS « expedie ».

```sql
SELECT t.statut,
       COUNT(*) AS nombre,
       MIN(DATE(t.created_at)) AS premier,
       MAX(DATE(t.created_at)) AS dernier,
       COALESCE(SUM(q.reserve), 0) AS reservation_active,
       COALESCE(SUM(IF(t.statut = 'expedie', l.expedie, 0)), 0) AS en_transit
FROM transferts_stock t
LEFT JOIN (
    SELECT transfert_stock_id, SUM(COALESCE(qte_expediee, 0)) AS expedie
    FROM transfert_stock_lignes
    GROUP BY transfert_stock_id
) l ON l.transfert_stock_id = t.id
LEFT JOIN (
    SELECT tl.transfert_stock_id, SUM(r.quantite) AS reserve
    FROM stock_reservations r
    JOIN transfert_stock_lignes tl ON r.source_id IN (tl.id, tl.transfert_stock_id)
                                  AND r.produit_variante_id = tl.produit_variante_id
    WHERE r.source_type LIKE '%TransfertStock%'
      AND r.statut = 'active'
    GROUP BY tl.transfert_stock_id
) q ON q.transfert_stock_id = t.id
GROUP BY t.statut;
```

## 4. Transferts de stock à terminer ou à annuler (Formation)

```sql
SELECT t.numero,
       t.statut,
       sd.nom AS depart,
       sa.nom AS destination,
       DATE(t.created_at) AS demande_le,
       t.date_expedition,
       l.libelle_snapshot AS produit,
       l.qte_demandee,
       l.qte_validee,
       l.qte_expediee,
       CASE t.statut
           WHEN 'expedie' THEN 'à réceptionner, ou à clore « non reçu »'
           ELSE 'à annuler, ou à mener jusqu’à la réception'
       END AS action_attendue
FROM transferts_stock t
JOIN transfert_stock_lignes l ON l.transfert_stock_id = t.id
JOIN sites sd ON sd.id = t.site_source_id
JOIN sites sa ON sa.id = t.site_destination_id
WHERE t.statut IN ('demande', 'valide', 'expedie')
ORDER BY t.numero;
```

## Suite

- Aucun ancien transfert réceptionné n'est clôturé en masse : la liste est présentée au propriétaire
  du produit, qui décide du traitement de chacun (TRL-029).
- Les TS ouverts se terminent ou s'annulent **depuis les écrans**, jamais en SQL : les réservations,
  les mouvements et la valorisation deviendraient incohérents.
