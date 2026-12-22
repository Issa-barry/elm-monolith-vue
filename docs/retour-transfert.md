# Retour au site source sur un transfert logistique

Décision produit du **16/10/2026** — cf. [ADR 0029](adr/0029-retour-au-site-source-sur-transfert-logistique.md).
Équivalent, pour les transferts, du [retour de livraison d'une vente](retour-commande.md).

## Règle centrale

> Une marchandise partie sur un transfert et revenue au site source est réintégrée au stock du site
> source par une entrée distincte. Les quantités chargée et reçue ne sont jamais modifiées : la
> quantité retournée est cumulée à part. Un retour peut être partiel ou total, en un ou plusieurs
> retours.

## Quand un retour est possible

`TransfertLogistique::raisonRetourImpossible()` est la source de vérité unique (Policy, écran,
service).

| Statut du transfert | Retour possible | Quantité retournable par ligne |
|---|---|---|
| Brouillon, En chargement | non | rien n'est parti |
| Livraison en cours (`transit`) | oui | chargée − retournée |
| Réceptionné (`reception`) | oui | chargée − reçue − retournée ; pour une réception au journal des écarts, seulement les parts « Ramené au site source » ou « Erreur de chargement » encore en attente (ADR 0081, D18) |
| Clôturé, Annulé, Retourné | non | — |

En TRANSIT, une quantité reçue déjà saisie (brouillon de réception, reliquat d'une réception
invalidée) n'est pas déduite : la réception n'est pas encore effective.

Après un [changement de destination](changement-destination-transfert.md) (ADR 0077), un retour
revient toujours au site source ; les retours déjà enregistrés restent acquis et seul le reliquat
part vers la nouvelle destination.

## Effets d'un retour

Une seule transaction (`TransfertRetourService::enregistrer()`), sous verrou du transfert :

1. **Quantités** — `transfert_lignes.quantite_retournee` cumulée. Les quantités demandée, chargée et
   reçue restent celles d'origine.
2. **Stock** — une ENTRÉE au **site source** par ligne de retour
   (`MouvementStockService::reintegrerRetour()`, source `TransfertRetourLigne`), sans doublon possible
   pour une même ligne de retour. La SORTIE du départ reste intacte : `SORTIE transfert −30`, puis
   `ENTRÉE retour +10`. Journal de stock : « Retour transfert — TRF-… » (filtre `retour_transfert`).
3. **Statut** — si toute la marchandise chargée est revenue alors que le transfert est en TRANSIT,
   il passe en **Retourné** (`retourne`, statut terminal, point orange). En RECEPTION, le statut ne
   change pas.
4. **Traçabilité** — `transfert_retours` (qui, quand, motif, commentaire, site de réintégration,
   quantité, retour total) et `transfert_retour_lignes` ; journal d'activité du transfert
   (`retour_enregistre` / `retourne`).
5. **Régularisation (après la réception)** — le retour vaut décision « Retour au site source » sur
   les parts en attente, « Ramené au site source » d'abord (`ecarts_regularisations`, origine : la
   ligne de retour). Une part entièrement couverte passe au statut « régularisée ». Relu sous le
   verrou du transfert : une même quantité n'est jamais régularisée deux fois (ADR 0081,
   REGUL-009, REGUL-010). Une marchandise déclarée cassée, perdue ou dont l'écart est seulement
   documenté ne revient jamais en stock par un retour. Un retour après la réception se corrige par
   **compensation** depuis « Écarts à régulariser » (REGUL-005) : sortie au site source, quantité
   retournée diminuée, part de nouveau en attente. Un retour pendant la livraison ne s'annule pas.

## Réception et écarts

- **Écart = reçue + retournée − chargée** : négatif = manquant, 0 = conforme. La quantité reçue ne
  compte que la marchandise en bon état ; le sens et les motifs suivent
  [ecarts-logistiques.md](ecarts-logistiques.md) (ADR 0081).
- **Réception bornée** : la quantité reçue entrée en stock ne dépasse jamais chargée − retournée,
  retour ou non (ADR 0081, D3, qui remplace l'arbitrage A1). Depuis le 20/12/2026, la marchandise
  en trop se saisit dans le reçu : le surplus est calculé et reste hors stock jusqu'à sa
  régularisation (ECLOG-010 révisée) ; elle ne se déclare plus à part.
- **Invalidation de la réception** (« renvoyer en livraison ») : refusée tant qu'une régularisation
  avec mouvement, **retour après la réception compris**, n'est pas compensée (ADR 0081, REGUL-006,
  18/12/2026 ; remplace l'arbitrage A2 « toujours permise »). Les retours faits pendant la livraison
  restent acquis ; la nouvelle réception est soumise à la même borne. La saisie d'écart invalidée
  reste au journal avec le statut « remplacé ».
- **Saisies par étape** : la quantité chargée n'est modifiable qu'en chargement, la réception qu'en
  livraison en cours.
- **Signalement des écarts** ([ADR 0032](adr/0032-signalement-ecarts-reception-transfert.md)) : une
  réception dont une ligne a un écart non nul, un type d'écart autre que « Conforme » ou un excédent
  déclaré notifie le réceptionnaire, le créateur, l'agence source (`logistique.update`) et les
  administrateurs — dans l'application (cloche web, API mobile), par push et par email. Un seul
  signalement par réception, regroupant les lignes. L'écart reste **traité manuellement** : rien
  n'est réintégré ni régularisé. Une invalidation retire les signalements non lus de la cloche.

## Commissions (COMM-007 maintenue)

Aucun retour ne recalcule ni n'annule une commission :

- déclencheur **À la réception** (`RECEPTION_EFFECTUEE`, défaut) : la commission porte sur la quantité
  reçue, déjà nette des retours. Un transfert retourné n'est jamais réceptionné : aucune commission ;
- déclencheur **Au chargement** (`CHARGEMENT_VALIDE`) : la commission générée au départ sur la
  quantité chargée **reste due, même si toute la marchandise revient** (choix assumé, provisoire) ;
- monitoring des commissions non générées : un transfert retourné n'est jamais relancé.

## Motif obligatoire

`App\Enums\MotifRetourTransfert` : refus de réception, erreur de chargement, livraison ou transfert
impossible, autre (**commentaire obligatoire**). **Pas de « produit endommagé »** : la marchandise
retournée rejoint le stock disponible ; une marchandise abîmée en est sortie par un ajustement de
stock « Casse » (ou constatée à la réception comme manquant de motif « Casse », qui n'entre pas en
stock à destination).

## Permission et autorisations

- Permission dédiée **`logistique.enregistrer_retour`** (Logistique > Chargement / Réception).
  Préréglages : `admin_entreprise`, `manager`. La migration
  `2026_10_16_100100_backfill_logistique_enregistrer_retour_permission` l'accorde aux rôles existants
  qui ont `logistique.update`.
- `TransfertLogistiquePolicy::enregistrerRetour()` : permission + même organisation +
  `isRetournable()` + rattachement au **site source** (ou `isAdmin()`). Le `Gate::before` du super
  admin contourne la Policy : l'écran reçoit `can_enregistrer_retour` revérifié et le service
  revérifie toutes les conditions métier.
- Pas de double validation, pas de suppression ni d'annulation d'un retour. Une erreur se corrige par
  un ajustement de stock tracé.

## Point d'entrée

`POST /backoffice/logistique/{transfert}/retour` (`logistique.retour.store`,
`Logistique\EnregistrerRetourTransfertController`) — `motif`, `commentaire`, `lignes[] = {id,
quantite}`. La fiche transfert (`Logistique/Show`) reçoit `can_enregistrer_retour`, `motifs_retour`,
`transfert.retours[]` et, par ligne, `quantite_retournee`, `quantite_retournable`,
`quantite_recevable_max`.

## Écran

`Logistique/Show.vue` (lot 2, 16/10/2026) :

- bouton **Enregistrer un retour** dans l'en-tête et le menu mobile, icône colis (`PackageMinus`) —
  jamais un simple « Retour » avec une flèche, qui se confondrait avec la navigation vers la page
  précédente ; affiché seulement avec `can_enregistrer_retour` ;
- dialogue `partials/RetourTransfertDialog.vue` : quantité par produit plafonnée au retournable,
  « Tout retourner », motif, commentaire (obligatoire pour « Autre »), colonne « Reste à livrer »
  (livraison) ou « Non justifié » (après réception), avertissement de retour total en livraison ;
  fermeture bloquée pendant l'envoi ;
- onglet **Lignes produits** : colonne « Retourné » dès le premier retour, carte « Retours au site
  source » (motif, date, auteur, site, détail par produit, commentaire) ;
- statut **Retourné** : bandeau orange à la place du suivi des étapes ;
- **Historique du transfert** : chaque retour y figure avec son motif, son commentaire et, depuis le
  17/12/2026, la quantité retournée et chargée par produit, figées à l'enregistrement
  ([ecarts-logistiques.md](ecarts-logistiques.md), JOURNAL-006) ;
- `partials/ReceptionDialog.vue` (fiche et liste) : quantité reçue vide à l'ouverture, à saisir
  ([ADR 0074](adr/0074-saisie-explicite-des-quantites.md)), plafonnée par `quantite_recevable_max`,
  colonne « Retourné », écart et type d'écart calculés sur reçu + retourné − chargé, motif
  obligatoire en cas d'écart.

## Non couvert

- Renvoi de marchandise depuis la destination après réception : transfert inverse, à étudier.
- Correction / annulation d'un retour.
- Saisie depuis l'application mobile (l'API expose seulement `quantite_retournee` par ligne).

## Fichiers clés

`app/Services/TransfertRetourService.php`, `app/Models/TransfertRetour.php`,
`app/Models/TransfertRetourLigne.php`, `app/Enums/MotifRetourTransfert.php`,
`TransfertLogistique::raisonRetourImpossible()`, `TransfertLigne::quantite_retournable` /
`quantite_recevable_max` / `ecart`, `TransfertLogistiqueService::checkReception()`. Tests :
`tests/Feature/TransfertLogistiqueRetourTest.php`, `tests/Feature/CommissionTriggerLogistiqueTest.php`
(section retour).
