# ADR 0074 — Saisie explicite des quantités et motif obligatoire en cas d'écart

- **Date** : 2026-12-01
- **Statut** : accepté (décisions validées par l'utilisateur le 30/11/2026, périmètre confirmé le
  01/12/2026) — **SAISIE-003 remplacé** par l'[ADR 0081](0081-ecarts-de-quantites-logistiques.md)
  (type d'écart calculé par le serveur, motif choisi dans une liste, 2026-12-15)
- **Périmètre** : chargement et réception des ventes et des transferts
- **Complète** : [ADR 0029](0029-retour-au-site-source-sur-transfert-logistique.md) (écart net et
  verrou) et [ADR 0032](0032-signalement-ecarts-reception-transfert.md) (signalement)
- **Détail fonctionnel** : [saisie-quantites.md](../saisie-quantites.md)

## Contexte

La détection des écarts de stock compare les quantités déclarées. Elle n'est fiable que si ces
quantités ont réellement été comptées :

- les quatre fenêtres étaient préremplies avec la quantité attendue : un clic validait une
  quantité que personne n'avait comptée ;
- le motif d'un écart était facultatif, et le chargement d'un transfert n'avait aucun champ pour
  le saisir ;
- **ventes** : le serveur acceptait une réception partielle ou sans quantité, et ne relisait pas le
  statut sous verrou. Pour une commande à réception explicite, renvoyer la demande de chargement
  pouvait valider la réception ;
- **transferts** : la saisie et la transition utilisaient deux transactions. Une saisie concurrente
  pouvait donc remplacer les quantités juste avant la validation. Une demande simultanée pouvait
  aussi passer à l'étape suivante, si ses conditions étaient remplies ;
- **API** : la saisie des quantités chargées pouvait encore s'enregistrer après le départ.

## Décision

1. **Les fenêtres s'ouvrent vides.** Chaque quantité est saisie, 0 compris.
2. **Tout écart doit avoir un motif**, au chargement comme à la réception. Le contrôle est fait par
   le serveur, sur le web et à la validation par l'API. Pour les ventes, le commentaire existant sert
   de motif.
3. **Chargement d'un transfert** : le motif est enregistré dans une nouvelle colonne facultative,
   `transfert_lignes.motif_ecart_chargement`. `ecart_motif` est réservé à la réception, et une même
   ligne peut avoir les deux écarts.
4. **Le statut est relu sous verrou** avant tout enregistrement. S'il ne correspond plus à l'étape
   demandée, la demande est refusée.
5. **Sur le web, la saisie et le changement d'étape sont dans une seule transaction** : si l'étape
   est refusée, rien n'est enregistré. Avant, un transfert refusé gardait sa saisie ; cela n'a plus
   d'utilité puisque les fenêtres s'ouvrent vides.

Les calculs de stock, de facture et de commission ne changent pas. Aucun stock n'est corrigé
automatiquement.

## Conséquences

- Les équipes doivent saisir chaque quantité : elles sont à prévenir avant le déploiement.
- `elm-mobile-client` ne permet pas encore de saisir le motif de chargement. Un départ avec écart y
  est refusé tant que l'application n'est pas à jour ; il se valide sur le web.
- Migration : une colonne facultative, sans reprise de données. Elle doit être exécutée avec le
  déploiement du code.
- Une quantité saisie n'est pas une preuve de comptage : quelqu'un peut recopier la quantité
  attendue, qui reste affichée à côté du champ.

## Alternatives écartées

- **Enregistrer le motif de chargement dans `ecart_motif`** : la réception l'aurait remplacé.
- **Utiliser `notes`** : ce champ sert aux notes saisies avec le transfert.
- **Exiger le motif seulement sur le web** : l'API aurait permis de contourner la règle.
- **Désactiver le bouton tant que la saisie est incomplète** : le champ PrimeVue n'enregistre sa
  valeur qu'en perdant le focus, donc le premier clic aurait été perdu.
