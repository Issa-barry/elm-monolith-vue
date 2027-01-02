# ADR 0084 — Circuit unique de transfert entre sites

- **Date** : 2027-01-01
- **Statut** : **accepté** — validé par le propriétaire du produit le 01/01/2027 ; **lot 0 codé** le
  01/01/2027 (création des TS fermée, recensement fait) ; **lot 1 codé** le 02/01/2027, non déployé
  (section 14.1) ; **lot 2 codé** le 02/01/2027, non déployé (section 14.2) ; les lots 3 à 5 attendent une autorisation séparée. Arbitrages sur les mesures manquantes (TRL-015, TRL-016) et sur l'annulation après
  clôture (section 4.7) rendus le 01/01/2027
- **Périmètre** : tout déplacement physique de stock entre deux sites de l'organisation
- **Remplacera en partie, une fois codé** :
  [ADR 0079](0079-moteur-commun-de-stock-et-sorties.md) (STK-030 à STK-036, décision « circuit
  propre plutôt que `TransfertLogistique` ») et les règles TRS-001 à TRS-013 de
  [stock-transferts.md](../stock-transferts.md)
- **Modifie, depuis le lot 1** : [ADR 0081](0081-ecarts-de-quantites-logistiques.md) (REGUL-005 et
  REGUL-007)
- **S'appuie sur, sans les modifier** :
  [ADR 0029](0029-retour-au-site-source-sur-transfert-logistique.md) (retour),
  [ADR 0042](0042-capacite-vehicule-obligatoire-par-categorie.md) (capacité obligatoire pour vendre),
  [ADR 0069](0069-idempotence-des-paiements-de-fiche.md) (clé d'opération),
  [ADR 0077](0077-changement-de-destination-d-un-transfert.md) (changement de destination),
  [ADR 0078](0078-commission-des-transferts-reservee-aux-produits-fabricables.md) (commission
  réservée aux produits Fabricable)
- **Hors périmètre** : sorties de stock, ventes, livraisons aux distributeurs et grossistes,
  réceptions fournisseurs, tournée multi-destinations

## 1. Contexte

Deux circuits déplacent du stock entre sites :

- **Le transfert logistique (TRF)**, en production. Il gère le transport, les écarts, les retours, le
  changement de destination, l'API et les applications. Son formulaire ne propose que les produits
  fabriqués et exige un véhicule. Il n'a ni validation de la demande, ni réservation.
- **Le transfert de stock (TS)**, présent en Formation seulement, jamais utilisé en production. Il
  gère la validation, la réservation, l'annulation motivée et la clôture « non reçu », pour les
  produits non fabriqués. Il n'a ni transport, ni API, et n'apparaît ni dans le transit de Stat-Stock
  ni dans Stat-Écarts.

Le propriétaire du produit veut un seul processus. Exemple de référence : 4 pneus quittent le dépôt
de Matoto pour celui de CBA. Ce n'est ni une vente, ni une sortie pour usage interne.

## 2. Décision

Le **transfert logistique devient l'unique circuit** de transfert physique entre sites, pour tous les
produits gérés en stock, avec un véhicule de la flotte ou un autre moyen de transport. Il reprend les
fonctions utiles du TS, dont la création est fermée, puis l'accès retiré.

| Opération | Circuit |
|---|---|
| Un produit quitte un site pour entrer dans le stock d'un autre | **Transfert logistique** |
| Un produit est utilisé, consommé, monté sur un véhicule ou remis à un bénéficiaire | Sortie de stock |
| Un produit est livré à un client, un distributeur ou un grossiste | Vente |

## 3. Statuts

| Statut | Valeur | Effet sur le stock |
|---|---|---|
| Demandé | `brouillon` (valeur conservée, libellé changé) | aucun |
| Validé | `valide` (nouveau) | réservé au site de départ |
| En chargement | `chargement` | réservation maintenue |
| En transit | `transit` | sorti du site de départ, compté en transit |
| Réceptionné | `reception` | entré au site destinataire |
| Clôturé | `cloture` | aucun |
| Annulé | `annule` | réservation libérée |
| Retourné | `retourne` | revenu au site de départ (ADR 0029) |
| Non reçu | `non_recu` (nouveau) | transit sorti en perte |

Parcours normal : Demandé → Validé → En chargement → En transit → Réceptionné → Clôturé.

Deux retours en arrière existent, chacun par une opération contrôlée : En transit ← Réceptionné
(invalidation de la réception, règles actuelles et REGUL-006) et Réceptionné ← Clôturé (annulation
d'une régularisation, section 4.7).

## 4. Règles métier

### 4.1 Demande et validation

- **TRL-001 — Demande.** Deux sites actifs, différents, de la même organisation ; au moins une ligne,
  quantité entière ≥ 1, une variante une seule fois. Le demandeur couvre le site de départ.
- **TRL-002 — Produits.** Tout produit géré en stock est transférable, choisi par variante. Un
  service est refusé par le serveur. Le libellé du produit est figé sur la ligne.
- **TRL-003 — Modification.** Les sites et les lignes se modifient au statut Demandé seulement.
  Ensuite, on annule et on refait une demande.
- **TRL-004 — Validation.** Obligatoire pour tous les transferts. Elle réserve les quantités au site
  de départ. Si le disponible manque sur une seule ligne, tout est refusé sans effet.
- **TRL-005 — Créer et valider.** Une seule action et une seule transaction, pour qui possède les
  deux permissions. Si la validation échoue, rien n'est créé.
- **TRL-006 — Annulation.** Possible avant l'expédition, motif obligatoire. Les réservations sont
  libérées.

### 4.2 Transport

- **TRL-007 — Mode.** `flotte` ou `autre`. Facultatif à la demande, obligatoire pour démarrer le
  chargement, modifiable jusqu'à l'expédition.
- **TRL-008 — Flotte.** Véhicule actif, autorisé pour la logistique, avec une équipe. Le blocage
  (ECLOG-014) est contrôlé à l'affectation ou au changement du véhicule et au démarrage du
  chargement, jamais au départ (TRL-037). La capacité (section 4.3) est contrôlée à l'affectation et
  au départ.
- **TRL-009 — Autre moyen.** Nom du transporteur ou du porteur obligatoire ; téléphone et référence
  facultatifs. Aucun contrôle de capacité ; ni rotation, ni carburant, ni commission.
- **TRL-010 — Équipe figée.** Le véhicule et l'équipe sont figés à l'expédition, pour la traçabilité
  et les commissions applicables. Un changement ultérieur de l'équipe du véhicule n'a aucun effet
  (même principe que COMM-023 pour les ventes).

### 4.3 Capacité du véhicule

**Existant.** La capacité se règle par véhicule et par catégorie de produit, en nombre d'unités
([capacites-vehicule.md](../capacites-vehicule.md)). Ce mécanisme accepte déjà une catégorie de pneus
ou de pièces. Il a deux limites :

- les plafonds sont **indépendants** : un véhicule au maximum de ses packs peut recevoir en plus le
  maximum de ses pneus, sans que la charge totale soit contrôlée ;
- une catégorie sans plafond est illimitée, sans avertissement pour un transfert.

Le contrôle a donc deux niveaux, qui s'appliquent ensemble.

- **TRL-011 — Niveau 1, par catégorie (conservé).** Les plafonds existants s'appliquent à tous les
  produits transférés, fabriqués ou non. Une catégorie sans plafond reste acceptée à ce niveau. Les
  réglages actuels ne changent pas.
- **TRL-012 — Niveau 2, charge totale (nouveau).** Un véhicule peut avoir une **charge utile** (kg) et
  un **volume utile** (m³), tous deux facultatifs. Une limite absente n'est pas contrôlée et ne vaut
  jamais zéro.
- **TRL-013 — Mesures des produits.** Chaque variante peut avoir un poids et un volume par unité de
  stock, **emballage compris**. Ces valeurs sont saisies. Le système n'en déduit aucune d'un autre
  produit et n'établit aucune équivalence entre un pneu et un pack.
- **TRL-014 — Calcul.** Poids total = somme de quantité × poids unitaire, sur **toutes** les lignes ;
  même calcul pour le volume. Chaque limite est contrôlée séparément. Un dépassement est refusé par
  le serveur, sans exception de rôle ; le message indique le total, la limite et le dépassement.
- **TRL-015 — Mesure manquante.** Le total des lignes connues est toujours calculé :
  - s'il dépasse déjà une limite, l'affectation et le départ sont refusés ;
  - sinon, le départ est autorisé avec la mention explicite « **Contrôle incomplet** ». L'écran nomme
    chaque produit concerné et ce qui lui manque (poids, volume ou les deux). La trace du départ
    conserve cette liste, les totaux connus, les limites et l'auteur.
- **TRL-016 — Mesures exigées.** Un réglage d'organisation, désactivé par défaut, rend le poids et le
  volume obligatoires : le départ est alors refusé dès qu'une mesure nécessaire à une limite du
  véhicule manque. L'autorisation de TRL-015 est donc temporaire : le réglage s'active une fois le
  catalogue renseigné.
- **TRL-017 — Moments du contrôle.** À l'affectation ou au changement du véhicule, sur les quantités
  validées (ou demandées si la demande n'est pas validée) ; puis au départ, sur les quantités
  réellement chargées. Règle identique sur le web, l'API et les applications. Le poids et le volume
  retenus au départ sont figés sur le transfert.
- **TRL-018 — Périmètre.** Le niveau 2 s'applique d'abord aux transferts de la flotte. Les contrôles
  des ventes, des distributions, du PDV et la capacité obligatoire (ADR 0042) restent inchangés. Le
  calcul est placé dans le service de capacité existant et accepte plusieurs documents, pour servir
  plus tard à la tournée.

Résultat affiché pour la charge totale, séparément pour le poids et pour le volume :

| Résultat | Condition | Départ |
|---|---|---|
| Conforme | limite renseignée, **toutes** les mesures connues, total ≤ limite | autorisé |
| Contrôle incomplet | limite renseignée, au moins une mesure manquante, total connu ≤ limite | autorisé, ou refusé si les mesures sont exigées (TRL-016) |
| Dépassement | total connu > limite, même si des mesures manquent | refusé |
| Non contrôlé | aucune limite renseignée sur le véhicule | autorisé, jamais présenté comme conforme |

Le volume total ne garantit pas que les marchandises s'agencent dans le véhicule : il refuse un
dépassement certain, il ne remplace pas le jugement du responsable du chargement.

### 4.4 Expédition

- **TRL-019 — Chargement.** Réservé aux utilisateurs autorisés du site de départ et, en mode flotte,
  au livreur de l'équipe affectée.
- **TRL-020 — Départ unique.** Une seule expédition par transfert. Toute la réservation est soldée ;
  seule la quantité chargée sort du stock, avec les pertes de chargement (ECLOG-008). Le reliquat
  redevient disponible. Un nouveau besoin fait l'objet d'un nouveau transfert.
- **TRL-021 — Quantités.** Motifs et plafonds de l'ADR 0081. Le plafond est le stock disponible,
  augmenté de la réservation du transfert lui-même. Un départ entièrement à zéro est refusé
  (ECLOG-015).

### 4.5 Réception

- **TRL-022 — Réception.** Par un utilisateur autorisé du site destinataire actuel (ADR 0077). Les
  quantités reçues sont saisies explicitement.
- **TRL-023 — Écarts.** Un seul motif par ligne, choisi dans la liste de l'ADR 0081 ; le motif libre
  du TS n'est pas repris. Le surplus suit REGUL-011 à REGUL-013.
- **TRL-024 — Approbation.**

| Contenu du transfert | Sans écart de réception | Avec écart de réception |
|---|---|---|
| Au moins un produit Fabricable | règle actuelle, manuelle ou automatique selon le réglage de l'organisation | idem |
| Aucun produit Fabricable | **accord automatique**, tracé comme tel | **approbation manuelle** |

- **TRL-025 — Non reçu.** Un transfert en transit jamais arrivé se clôt avec un motif obligatoire, par
  une permission dédiée. Tout le transit restant sort en perte valorisée. Aucun délai automatique.

### 4.6 Clôture

- **TRL-026 — Conditions.** Automatique quand la réception est approuvée, qu'aucun écart n'attend de
  traitement et que les commissions dues sont entièrement versées. Un transfert sans commission
  n'attend aucun versement.
- **TRL-027 — Écart traité.** Ne bloquent pas : une perte constatée, un écart documenté, une part
  régularisée ou classée sans suite. Bloquent : une part « À régulariser » en attente et un retour de
  surplus en cours.
- **TRL-028 — Déclenchement.** Les conditions sont vérifiées à l'approbation, au traitement du dernier
  écart et au paiement de la dernière commission. Aujourd'hui, la clôture attend une commission de
  l'ancien moteur, qui n'est plus créée : elle n'aboutit donc pas. Le lot 1 corrige ce défaut.
- **TRL-029 — Anciens transferts.** La nouvelle clôture automatique ne s'applique qu'aux transferts
  dont la réception est approuvée après sa mise en service. Les transferts déjà réceptionnés en
  production ne sont **jamais clôturés en masse**, ni par effet indirect d'un paiement ou d'une
  régularisation. Ils sont d'abord recensés (section 13), puis leur traitement est décidé
  individuellement. Cette exclusion ne vise pas un transfert déjà clôturé que TRL-034 ramène à
  « Réceptionné » : il se clôture de nouveau automatiquement, quelle que soit sa date.

### 4.7 Annulation d'une régularisation, y compris après clôture

**Existant.** La compensation (REGUL-005) exige déjà une permission et un motif, écrit les
contre-mouvements, trace l'opération et refuse une seconde compensation. Elle est possible sur un
transfert clôturé, mais **ne change pas son statut** : un écart en attente peut donc rester sur un
dossier clôturé.

- **TRL-030 — Pas de réouverture seule.** Aucun bouton ni aucune action ne rouvre simplement un
  transfert. Seule la compensation d'une décision, avec tous ses effets, peut le ramener à
  « Réceptionné ».
- **TRL-031 — Autorisation.** Permission dédiée `logistique.annuler_regularisation`, couverture de
  chaque site dont le stock bouge, motif obligatoire.
- **TRL-032 — Opération atomique.** Contrôles, contre-mouvements, valorisation, état de la part,
  statut du transfert et historique forment une seule transaction. Si une seule condition n'est pas
  remplie, l'annulation est refusée en entier et rien ne change.
- **TRL-033 — Stock et disponibilité.** Chaque mouvement de la décision est annulé par un
  contre-mouvement ; aucun mouvement n'est supprimé ni modifié.
  - Le contrôle porte sur la marchandise à retirer : même variante, même site que l'entrée annulée, et
    quantité de la décision.
  - Le disponible est le stock physique moins les réservations, relu sous verrou. Le stock d'un autre
    site ou en transit ne compte pas.
  - S'il ne suffit pas, l'annulation est refusée ; aucun stock négatif ni fictif n'est créé. L'écart se
    traite d'abord par un ajustement d'inventaire justifié par un constat physique.
  - Une décision sans mouvement (classement sans suite, par exemple) n'en crée aucun et n'exige aucun
    disponible.
- **TRL-034 — Statut.** La part redevient « en attente » et un transfert clôturé revient à
  « Réceptionné ». Un transfert déjà « Réceptionné » garde son statut. L'approbation de la réception
  est conservée. Une nouvelle décision permet de nouveau la clôture, aux conditions de TRL-026.
- **TRL-035 — Valorisation.** Le contre-mouvement retire ou rétablit la valeur inscrite à l'origine, pas
  une valeur recalculée au coût moyen du jour. Avant confirmation, l'écran présente l'effet sur la
  quantité, la valeur et le coût moyen ; le serveur le recalcule sous verrou. L'annulation est refusée
  si la valeur devenait négative ou incohérente avec la quantité. Une variante non valorisée est
  signalée comme telle, jamais à 0.
- **TRL-036 — Commissions.** L'annulation ne crée, ne modifie ni n'annule aucune commission ou aucun
  paiement (REGUL-007).
- **TRL-037 — Véhicule.** Si la part annulée est un surplus, le véhicule du constat redevient bloqué
  dans la même transaction. L'écran l'annonce avant confirmation. Le blocage suit la règle existante
  (ECLOG-014) : il empêche de commencer une opération, il n'immobilise pas une opération engagée.

| Situation du véhicule bloqué | Comportement |
|---|---|
| Création d'un transfert avec ce véhicule, ou affectation de ce véhicule à un transfert existant | refusée |
| Démarrage d'un chargement, même si le transfert a été créé ou validé avant le blocage | refusé |
| Chargement déjà commencé avec ce véhicule, pas encore parti | départ autorisé ; le véhicule reste bloqué pour les opérations suivantes |
| Livraison déjà partie | aucune interruption |
| Dernier surplus régularisé | déblocage automatique, si aucune autre cause ne bloque le véhicule (retour de vente à réceptionner, ADR 0082) |

- **TRL-038 — Aucune double régularisation.** Une décision se compense une seule fois, et une
  compensation ne se compense pas. Une nouvelle décision ne dépasse jamais la quantité en attente. Le
  verrou du transfert et la clé d'opération protègent des actions simultanées et des doubles envois.
- **TRL-039 — Traçabilité de l'annulation.** L'historique du transfert conserve l'auteur, la date, le
  motif, la décision annulée, la quantité, les mouvements, l'effet sur la valeur, et les statuts avant
  et après.

### 4.8 Garanties techniques

- **TRL-040 — Un seul mouvement.** Une ligne produit au plus une sortie active au départ et une entrée
  active à l'arrivée, hors pertes et régularisations tracées. Aucun TS n'est converti en TRF.
- **TRL-041 — Concurrence.** Chaque étape relit le transfert sous verrou, puis verrouille les stocks
  dans l'ordre des variantes.
- **TRL-042 — Double envoi.** La création et chaque étape utilisent la clé d'opération de l'ADR 0069.
  Un rejeu rend le premier résultat.
- **TRL-043 — Traçabilité.** Chaque étape enregistre son auteur et sa date. La validation de la
  demande a ses propres champs, distincts de `validated_by` et `validated_at`, qui portent déjà
  l'approbation de la réception.

## 5. Valorisation et comptabilité

- Le transfert ne change pas le coût moyen. La marchandise en transit reste dans la quantité
  valorisée.
- La valeur unitaire est figée sur la ligne à l'expédition. Si la valorisation de la variante n'est
  pas ouverte, elle reste inconnue, jamais 0.
- Seuls les pertes, les surplus et les régularisations changent la quantité ou la valeur valorisée,
  selon les ADR 0079 et 0081.
- Le transfert ne crée ni facture, ni dette, ni écriture comptable propre. Les écritures de commission
  gardent leur circuit.
- Tant qu'un TS est expédié en Formation, son transit reste compté.

## 6. Commissions

| Opération | Processus | Décision |
|---|---|---|
| Vente, livraison à un distributeur ou à un grossiste | processus de vente existants | inchangé |
| Transfert entre sites, **flotte**, produits Fabricable | `logistique_transfert` | **conservé** : propriétaire, équipe, site et consultant selon le barème, avec l'équipe figée |
| Transfert entre sites, **autre moyen** | aucun | aucune commission, pour aucun bénéficiaire |
| Produits non Fabricable | aucun | aucune commission (ADR 0078) |

- Un transfert entre sites ne génère jamais de commission de vente. La commission de transport des
  packs est une règle en production : cet ADR ne modifie ni son barème, ni son déclencheur, ni ses
  bénéficiaires.
- L'absence de commission prévue par ces règles est tracée et ne crée pas d'alerte « commission
  manquante ».
- Le barème `logistique_transfert` sert aussi aux distributions clients tant qu'elles n'ont pas le
  leur (COMM-005). Le mettre à zéro supprimerait donc aussi leurs commissions.

## 7. Permissions

| Action | Permission | Site exigé |
|---|---|---|
| Consulter | `logistique.read` | périmètre de consultation actuel |
| Créer | `logistique.create` | départ |
| Modifier, organiser le transport | `logistique.update` | départ |
| Valider la demande | `logistique.valider_demande` (nouvelle) | départ |
| Charger et expédier | `logistique.valider_chargement` (rendue effective) | départ |
| Réceptionner | `logistique.valider_reception` (rendue effective) | destinataire |
| Approuver la réception | `logistique.approuver_reception` (nouvelle) | destinataire |
| Annuler | `logistique.annuler` (nouvelle) | départ |
| Clore non reçu | `logistique.clore_non_recu` (nouvelle) | départ |
| Annuler une régularisation | `logistique.annuler_regularisation` (existante) | sites dont le stock bouge |
| Retour, redirection, régularisation | permissions actuelles | inchangé |

- Chaque permission est indépendante : `logistique.update` n'autorise plus les autres étapes.
- Les utilisateurs qui agissent sur toutes les agences gardent ce périmètre, mais ont besoin de la
  permission.
- Le livreur charge grâce à son appartenance à l'équipe affectée, sans permission de back-office.
- `logistique.cloturer`, sans effet aujourd'hui, est retirée de l'écran des rôles : la clôture est
  automatique.
- La charge utile et les mesures des produits se règlent avec les permissions de modification des
  véhicules et des produits.
- **Reprise des rôles** : les nouvelles permissions sont ajoutées aux rôles qui font déjà ces actions.
  Les rôles de production sont contrôlés avant le déploiement pour ne bloquer personne.

## 8. API et applications mobiles

L'API applique les mêmes règles que le web. Aujourd'hui, la création par l'application pro ne contrôle
ni le stock, ni la capacité, ni l'usage logistique du véhicule, et n'affecte pas d'équipe.

Ajouts : variante, mode de transport, nouveaux statuts, résultat du contrôle de capacité (conforme,
incomplet avec produits et mesures manquants, dépassement, non contrôlé) et quantités neutres. Les champs `nb_packs_*` restent pendant la transition.

| Application | Évolution |
|---|---|
| `elm-mobile-pro` | tous les produits stockés, mode de transport, validation, capacité, nouveaux statuts |
| `elm-mobile-client` | démarrage du chargement depuis « Validé », message de capacité, transferts de son équipe seulement |

**Ordre imposé** : applications publiées et installées, puis activation par un réglage d'organisation.
Avant l'activation, le circuit actuel des packs reste inchangé.

## 9. Écrans et document

- Les écrans Logistique existants évoluent. Aucune carte ni aucun bloc n'est ajouté sans demande
  (standard A9).
- « Packs » devient « unités » quand le transfert contient d'autres produits.
- La fiche véhicule reçoit la charge utile et le volume utile ; la variante reçoit son poids et son
  volume.
- Un bon de transfert PDF est créé au modèle officiel
  ([ADR 0033](0033-modele-officiel-factures-et-bons-pdf.md)), sans montant.

## 10. Rapports

| Rapport | Impact |
|---|---|
| Stat-Stock, Stat-Écarts | tous les transferts inclus, avec distinction par type de produit |
| Stat-Véhicules, carburant, ravitaillement | transferts de la flotte seulement |
| Historique des mouvements | motif « Transfert » et référence TRF |
| Recherche globale | TRF, quel que soit le produit |
| Suivi des commissions | aucun faux signalement hors flotte ou sans produit Fabricable |

La commande de purge des transactions libère aujourd'hui toutes les réservations actives : elle doit
épargner celles des transferts validés.

## 11. Impacts sur les ADR existants

Ces ADR ne sont modifiés qu'avec le lot de code concerné, après validation.

| ADR | Modification prévue |
|---|---|
| **0079** | STK-030 à STK-036 et décision « circuit propre » remplacées par cet ADR ; STK-003 : « transfert de stock » retiré des circuits ; permissions `transferts-stock.*` retirées. Moteur, valorisation et sorties de stock conservés. |
| **0081** | REGUL-007 : toute part à régulariser en attente bloque la clôture, et plus seulement un surplus. REGUL-005 : la compensation ramène un transfert clôturé à « Réceptionné » et contrôle la cohérence de la valorisation. Le reste est conservé et s'étend à tous les produits. |
| **0042** | Décision inchangée : la capacité obligatoire reste propre à la vente. |
| **0078** | Décision inchangée ; le formulaire propose désormais tous les produits stockés. |
| **0029, 0077** | Règles inchangées, appliquées à tous les produits. |
| **0031, 0080** | Précision : les transferts hors flotte ne comptent pas. |

## 12. Retrait du transfert de stock

- **Production** : aucune donnée à reprendre. La création de TS doit être fermée avant la prochaine
  livraison, qui contiendrait sinon cette fonctionnalité.
- **Formation** :
  1. compter les TS par statut et vérifier les dépendances ;
  2. fermer la création ;
  3. terminer ou annuler les opérations en cours ;
  4. garder l'historique en consultation pour les administrateurs ;
  5. retirer le menu, les actions et les permissions après la recette du nouveau circuit.
- Les tables et migrations déjà déployées sont conservées. Aucun TS n'est supprimé directement : les
  mouvements et la valorisation deviendraient incohérents.

## 13. Activation et données existantes

- Les transferts déjà en chargement ou plus avancés finissent sans réservation. Les brouillons
  existants doivent être validés avant leur chargement.
- Une fois le réglage activé, les quantités validées ne sont plus disponibles à la vente au site de
  départ.
- Aucune charge utile, aucun poids ni volume n'est prérempli : sans saisie, seul le contrôle par
  catégorie s'applique, comme aujourd'hui.
- **Anciens transferts réceptionnés (TRL-029)** : recensement en lecture seule avant toute décision,
  avec pour chacun la référence, la date de réception, l'approbation, les écarts en attente et le solde
  des commissions. La liste est présentée au propriétaire du produit, qui décide du traitement.

## 14. Lots

| Lot | Contenu |
|---|---|
| 0 | vérification de Formation ; fermeture de la création de TS (TRS-014) ; recensement des anciens transferts réceptionnés ([requêtes](../transferts-recensement-adr-0084.md)) |
| 1 | permissions, contrôles de l'API, équipe figée, clôture, annulation d'une régularisation après clôture |
| 2 | tous les produits stockés, variantes, mode de transport, capacité à deux niveaux |
| 3 | validation, réservation, annulation motivée, non reçu, bon PDF |
| 4 | API, applications, rapports, purge |
| 5 | recette en Formation, activation, retrait du TS |

Chaque lot comprend ses tests et sa documentation.

### 14.1 Lot 1, tel que codé (02/01/2027)

| Règles | Mise en œuvre |
|---|---|
| Permissions (section 7) | `TransfertLogistiquePolicy` : chargement, réception, approbation et annulation ont leur permission et leur site. Migration `2027_01_02_100100` : les rôles qui ont `logistique.update` reçoivent le chargement, la réception et l'annulation ; `admin_entreprise` reçoit l'approbation. Aucun retrait. |
| API (section 8) | `CreationTransfertService`, commun au web et à l'API : véhicule logistique non bloqué, capacité par catégorie, partage de commission, stock disponible au départ, équipe du véhicule, produit géré en stock, variante du produit demandé. |
| TRL-010 | `equipe_livraison_id` et `equipe_figee_at` écrits au départ ; la commission va à cette équipe, même supprimée ou passée à un autre véhicule. Parti avant la règle, ou véhicule sans équipe au départ : équipe actuelle du véhicule, comme avant. |
| TRL-026 à TRL-029 | `ClotureTransfertService`, seul chemin vers « Clôturé ». `cloture_automatique` marque les réceptions approuvées depuis la mise en service et les transferts rouverts par TRL-034 ; les anciens restent « Réceptionné ». |
| TRL-030 à TRL-039 | `RegularisationEcartsService::compenser()` et `EffetCompensationService` : aperçu avant confirmation, contrôle de la valeur sous verrou, retour à « Réceptionné », trace complète, clé d'opération. |

Précisions retenues :

- Une commission dont la dernière génération a échoué, même en partie, est encore due : elle bloque la
  clôture jusqu'à sa relance et son versement.
- Annuler un versement après la clôture ne rouvre pas le transfert (TRL-030).
- La clé d'opération (TRL-042) ne couvre encore que l'annulation d'une régularisation ; la création et
  les autres étapes la reçoivent avec les lots 3 et 4. D'ici là, le verrou du transfert et le contrôle
  du statut écartent un double envoi de ces étapes, mais pas celui d'une création.
- `logistique.valider_demande` et `logistique.clore_non_recu` arrivent avec le lot 3.

### 14.2 Lot 2, tel que codé (02/01/2027)

| Règles | Mise en œuvre |
|---|---|
| TRL-001, TRL-002 | `VariantesTransferables` propose chaque variante active d'un produit géré en stock ; `CreationTransfertService` refuse un service et une variante présente sur deux lignes, et fige le libellé (`transfert_lignes.produit_libelle`). |
| TRL-007 à TRL-009 | `TransportTransfertService`, commun au web et à l'API. Bouton « Modifier le transport » jusqu'à l'expédition (`PUT logistique/{transfert}/transport`, permission `logistique.update`, site de départ), tracé dans l'historique. |
| TRL-011 à TRL-018 | `VehiculeCapaciteService::chargeTotale()` et `ControleChargeTransfertService`. Limites sur la fiche du véhicule, mesures sur la variante, réglage « Exiger le poids et le volume des produits au départ d'un transfert » (Paramètres → Logistique). Totaux et résultat figés au départ (`poids_depart_kg`, `volume_depart_m3`, `controle_charge`). |
| TRL-024 | Accord automatique tracé `validation_admin_auto_sans_ecart` ; avec un écart, approbation manuelle même si l'organisation approuve automatiquement. |
| Section 6 | `EligibiliteCommissionTransfert` : hors flotte, aucune commission pour aucun bénéficiaire, et aucune anomalie au monitoring. |

Précisions retenues :

- Le lot 2 est actif dès sa livraison, sans interrupteur : le réglage d'activation de la section 13
  concerne la validation et la réservation (lot 3).
- Une variante en double est refusée. Auparavant, seule la première ligne était gardée, sans message.
- L'équipe est toujours celle du véhicule : un véhicule **sans équipe** est refusé à l'affectation et
  au démarrage du chargement. `equipe_livraison_id` n'est plus lu à la création ni à la modification.
- Le partage de commission n'est revu, à la modification, que si le véhicule change.
- **Conséquence de TRL-024 et TRL-026** : sans produit Fabricable ni écart, la réception est accordée
  puis clôturée aussitôt. Elle ne peut donc plus être renvoyée en livraison ; une erreur de saisie se
  corrige par un ajustement de stock.
- La migration `2027_01_03_100000` ne préremplit aucune mesure ; les transferts qui ont un véhicule
  passent en mode `flotte`.

## 15. Critères d'acceptation

Les poids et limites ci-dessous sont des valeurs de test, pas des références métier.

### Circuit

| # | Situation | Résultat attendu |
|---|---|---|
| 1 | 20 pneus à Matoto, transfert de 4 vers CBA, tout reçu | Matoto 16, CBA +4, coût moyen inchangé, aucune commission, accord automatique |
| 2 | Même transfert, 3 pneus reçus, motif « Casse » | CBA +3, perte de 1, approbation manuelle |
| 3 | Validation de 25 pneus pour 20 disponibles | refus, aucune réservation |
| 4 | Deux validations simultanées dépassant ensemble le stock | une seule aboutit |
| 5 | « Créer et valider » sans l'une des deux permissions | refus, rien n'est créé |
| 6 | Utilisateur d'une autre agence | chargement et réception refusés |
| 7 | Accès depuis une autre organisation | refus |
| 8 | Service ajouté par l'API | refus |
| 9 | Réception envoyée deux fois | une seule entrée en stock |
| 10 | Transfert jamais arrivé, clos « non reçu » | transit à 0, perte valorisée |

### Commissions et clôture

| # | Situation | Résultat attendu |
|---|---|---|
| 11 | Packs transférés par la flotte | commission identique à la règle actuelle pour chaque bénéficiaire |
| 12 | Packs transportés hors flotte | stock déplacé, aucune commission, aucune alerte |
| 13 | Packs et pneus dans un véhicule de la flotte | commission sur les packs seulement |
| 14 | Équipe du véhicule changée après le départ | commission à l'équipe du départ |
| 15 | Écart à régulariser, puis classé sans suite | clôture bloquée, puis possible |
| 16 | Commission d'un ancien transfert réceptionné payée après la mise en service | transfert non clôturé automatiquement |

### Capacité

| # | Situation | Résultat attendu |
|---|---|---|
| 17 | Plafond de 10 pneus sur le véhicule, 11 pneus | refus par catégorie |
| 18 | Charge utile 1 000 kg ; 900 kg de packs et 150 kg de pneus, plafonds par catégorie respectés | refus : 1 050 kg, dépassement de 50 kg |
| 19 | Même véhicule, 900 kg de packs et 100 kg de pneus | accepté |
| 20 | Poids respecté, volume utile dépassé | refus sur le volume |
| 21 | Pneus sans poids, packs à 900 kg | départ autorisé, « Contrôle incomplet », pneus et poids manquant nommés à l'écran et dans la trace |
| 22 | Même cas, réglage « mesures exigées » actif | départ refusé, produits à compléter nommés |
| 23 | Pneus sans poids, packs à 1 050 kg | refus, réglage actif ou non |
| 24 | Véhicule sans charge utile ni volume | contrôle par catégorie comme aujourd'hui ; charge totale « Non contrôlé », jamais « Conforme » |
| 25 | Toutes les mesures de poids connues, un volume manquant, deux limites renseignées | poids « Conforme », volume « Contrôle incomplet » |
| 26 | Quantité chargée augmentée après l'affectation, au-delà de la limite | départ refusé |
| 27 | Vente, distribution et PDV avec le même véhicule | contrôles actuels inchangés |
| 28 | Création ou départ par l'API au-delà d'une limite | même refus que sur le web |

### Annulation d'une régularisation

| # | Situation | Résultat attendu |
|---|---|---|
| 29 | Annulation sans permission, sans motif ou sans couvrir un site concerné | refus, aucun effet |
| 30 | Décision avec mouvement annulée après clôture | contre-mouvements écrits, part en attente, transfert « Réceptionné », historique complet |
| 31 | Classement sans suite annulé après clôture | aucun mouvement, part en attente, transfert « Réceptionné » |
| 32 | Marchandise à retirer déjà sortie du site | refus complet, statut inchangé |
| 33 | Marchandise présente mais réservée, ou disponible seulement sur un autre site | refus complet |
| 34 | Erreur provoquée après le premier contre-mouvement | tout est annulé : stock, valeur, part et statut inchangés |
| 35 | Coût moyen modifié depuis la décision | valeur d'origine retirée, pas celle du jour |
| 36 | Valeur négative ou incohérente après annulation | refus complet |
| 37 | Même annulation envoyée deux fois, ou par deux utilisateurs en même temps | un seul effet |
| 38 | Nouvelle décision supérieure à la quantité en attente | refus |
| 39 | Commissions déjà versées | aucune modification ; nouvelle clôture automatique après une nouvelle décision |
| 40a | Surplus annulé, puis création d'un transfert ou démarrage d'un nouveau chargement avec le même véhicule | refus jusqu'à une nouvelle décision ; blocage annoncé avant confirmation de l'annulation |
| 40b | Surplus annulé alors qu'un chargement est déjà commencé avec le même véhicule | départ autorisé ; véhicule toujours bloqué pour les opérations suivantes |
| 41 | Tentative de passer un transfert de « Clôturé » à « Réceptionné » sans annuler de décision | refus |

## 16. Solutions écartées

- **Garder les deux circuits** : deux façons de faire le même transport, règles et rapports
  divergents.
- **Étendre le TS** : il faudrait y reconstruire le transport, les écarts, les retours, l'API et les
  applications.
- **Convertir les TS en TRF** : risque de doubles mouvements, sans intérêt pour des données de
  Formation.
- **Rendre le véhicule obligatoire** : exclurait les transports organisés autrement.
- **Équivalence entre produits** (un pneu = tant de packs) : arbitraire, fausse dès que le poids ou le
  volume varie.
- **Remplacer les plafonds par catégorie par le poids** : casserait les réglages et les contrôles
  actuels des ventes, avec des données de poids qui n'existent pas encore.
- **Ignorer les pneus et les pièces** : laisserait passer une surcharge réelle.
- **Rouvrir un transfert sans compensation** : laisserait en place les effets sur le stock et la
  valeur.

## 17. Suite

La tournée multi-destinations fera l'objet d'un autre ADR. Elle regroupera ces transferts et des
livraisons sans remplacer leurs règles, et contrôlera la capacité sur l'ensemble du chargement avec le
calcul de la section 4.3.
