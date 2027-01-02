# Retour de livraison avant encaissement (vente standard)

Décision produit du **23/09/2026** — cf. [ADR 0003](adr/0003-retour-de-livraison-avant-encaissement.md).
Depuis le **26/12/2026**, le retour se fait en **deux temps** : déclaration, puis réception physique
à l'agence — cf. [ADR 0082](adr/0082-retour-de-livraison-declare-puis-receptionne.md) et la section
[Réception à l'agence](#réception-à-lagence-adr-0082).

## Règle centrale

> Un retour déclaré avant encaissement réduit la quantité effectivement livrée et entraîne la
> régularisation de la facture. La commission de vente est réajustée sur la quantité facturée. La
> marchandise n'entre en stock qu'à sa **réception à l'agence**, pour sa seule part saine ; d'ici là
> le véhicule ne peut pas repartir en chargement. Un retour peut être partiel ou total.

**Quantité livrée = quantité chargée − quantité retournée**, ligne par ligne. Les quantités
**demandée** et **chargée** d'origine ne sont jamais modifiées : un retour est un mouvement métier
tracé, pas une correction silencieuse de la commande.

## Précommandes (amendement du 04/10/2026, ADR 0019 lot 3)

Une précommande livrée a souvent été payée en tout ou partie **avant** la livraison (acomptes).
Pour elle seulement :

- les **acomptes** (`encaissements_ventes.est_acompte`) ne bloquent pas le retour : seul un
  encaissement **hors acompte** (le solde, versé après la remise) ferme la fenêtre, comme pour toute
  vente ;
- une précommande soldée par ses acomptes reste `livraison_en_cours` après le chargement (elle ne
  passe « Livrée » qu'à « Confirmer la livraison ») : le retour reste donc possible si la livraison
  échoue ;
- après le retour, le statut de la facture est recalculé depuis l'encaissé net ; l'excédent devient
  un **trop-perçu** à rembourser (« Rembourser le trop-perçu », D 411000 / C trésorerie) et bloque la
  clôture ;
- **retour total** : commande `retournee`, facture annulée, mais tout l'encaissé net reste à
  rembourser au client (`FactureVente::tropPercu()`).

Stock, commission, comptabilité (`vente_retour`) et garde-fous : identiques à une vente standard.

## Périmètre

- **Toutes les ventes standard** en `livraison_en_cours` : celles dont la livraison est confirmée par
  le premier encaissement (`CommandeVenteService::passerEnLivree()`).
- **Hors périmètre — commandes à réception explicite** (`CommandeVente::requiertReceptionExplicite()` :
  `distribution_client`, Grossiste + Livraison). Elles constatent déjà ce que le client a accepté à
  la **validation de réception** (`quantite_livree`, écart de réception) et gardent leurs règles :
  **pas de réintégration de stock** (décision du 30/08/2026) et commission générée sur le réceptionné
  (cf. [commissions.md](commissions.md) COMM-004, [grossiste.md](grossiste.md)). Le retour leur est
  refusé (`raisonRetourImpossible()`).
- **Hors périmètre — vente directe** (sans véhicule, statut `facturation`) : pas de livreur, donc pas
  de retour de livraison.

## Quand un retour est possible

`CommandeVente::raisonRetourImpossible()` est la source de vérité unique (Policy, écran et service
la relisent). Un retour n'est possible que si :

| Condition | Pourquoi |
|---|---|
| statut `livraison_en_cours` | la marchandise est partie et n'a pas encore été confirmée livrée |
| vente sans réception explicite | voir Périmètre |
| facture non annulée **et** aucun encaissement hors acompte | « avant encaissement » — le premier encaissement fait passer la commande en `livree` ; le montant encaissé est aussi contrôlé directement (un encaissement peut être créé hors du contrôleur : import, API). Les acomptes d'une précommande ne comptent pas (cf. ci-dessus) ; une vente ordinaire n'en a jamais |
| au moins une ligne avec une quantité encore retournable | chargé − déjà retourné > 0 |
| la commission de la commande est encore **régularisable** | voir Commission |

Un retour n'est **pas** possible sur une commande `a_charger` / `chargement_en_cours` (rien n'est parti),
déjà `livree` / `facturation` / `cloturee` (encaissement commencé), `annulee` ou `retournee`.

Un retour **partiel** laisse la commande en `livraison_en_cours` : d'autres retours peuvent suivre,
jusqu'à épuisement des quantités chargées. Le **retour total** (plus rien de livré sur aucune ligne,
en un ou plusieurs retours) passe la commande en **`retournee`** (statut terminal).

## Effets d'un retour

Tout est fait dans **une seule transaction** (`CommandeVenteRetourService::enregistrer()`), sous verrou
de la commande : deux retours concurrents se sérialisent.

1. **Quantités et facture** — pour chaque ligne retournée : `quantite_retournee` cumulée,
   `quantite_livree = quantite_chargee − quantite_retournee`, `total_ligne = quantite_livree × prix
   unitaire facturé` (même mode de tarification que la commande). Le total de la commande et de la
   facture (`montant_brut`/`montant_net`) sont recalculés par `CommandeVenteService::recalculerTotaux()`.
   Le client n'est facturé que sur ce qui a été livré. Retour total : facture **annulée**
   (`statut_facture = annulee`), aucun encaissement possible (`StoreEncaissementVenteController`
   refuse une facture annulée).
2. **Stock** — **aucun mouvement à la déclaration** (ADR 0082) : le retour est créé
   `en_attente_reception`, avec le chauffeur de l'équipe du véhicule (`livreur_id`). L'entrée en stock
   se fait à la [réception à l'agence](#réception-à-lagence-adr-0082).
3. **Commission** — voir ci-dessous.
4. **Comptabilité** — voir ci-dessous.
5. **Traçabilité** — `commande_vente_retours` (qui, quand, motif, commentaire, quantité, montant,
   retour total ou non) et `commande_vente_retour_lignes` (produit, quantité, prix unitaire figé,
   montant) ; entrée dans le journal d'activité de la commande (`retour_enregistre` / `retournee`).

### Commission

La commission d'une vente standard est calculée sur la **quantité facturée** : la quantité chargée
**nette des retours** (`CommandeVenteLigne::quantite_nette_chargee`, lue par
`CommissionEnveloppeGenerator` pour toute commande sans réception explicite).

- **Aucune commission générée à ce stade** (déclencheur `FACTURE_ENCAISSEE`, ou génération en échec) :
  rien à faire, la génération à venir se base déjà sur la quantité nette.
- **Retour partiel** : les enveloppes encore `creee` sont **supprimées puis régénérées** sur les
  quantités nettes, en conservant leur **date de gain d'origine** (donc leur barème et leur période de
  paiement). Suppression plutôt qu'« annulée + nouvelle » : la contrainte d'unicité (source, cible)
  des enveloppes interdit d'en garder deux pour la même cible ; l'historique des tentatives de
  génération (`commission_generation_attempts`) reste conservé. Les bénéficiaires connectés reçoivent
  une nouvelle notification « commission générée » au montant réajusté.
- **Retour total** : parts et enveloppes passent à `annulee`, sans régénération — même traitement que
  l'annulation d'une commande (`CommandeVenteService::annulerCommissionsAssociees()`).
- **Garde-fou** (révisé le 27/09/2026, ADR 0008) : le retour est **refusé** (erreur `retour`) si une
  part de commission de la commande a déjà fait l'objet d'une **décision humaine** — validée par un
  utilisateur (`validated_by` renseigné), montant ajusté, versée ou payée — ou si elle figure sur une
  fiche d'une période **déjà payée en partie ou clôturée**
  (`CommissionTriggerService::raisonCommissionsNonRegularisables()`). Recalculer effacerait ou
  dupliquerait un engagement déjà pris envers un bénéficiaire ; la commission doit d'abord être
  régularisée.
- Une validation **système** (part propriétaire/site/consultant validée à la génération) et la
  validation automatique de la période qui s'ensuit ne bloquent plus le retour : la période, sans
  paiement, est rouverte puis recalculée automatiquement (pièces comptables des fiches contrepassées).
  Avant cette révision, toute part sortie de `creee` ou validée bloquait le retour.

### Comptabilité

La facture a déjà été comptabilisée à la validation du chargement (`vente_facturee`, débit Client /
crédit Ventes). Chaque retour poste une pièce **`vente_retour`** — écriture inverse sur la seule valeur
retournée (débit `produit_vente` 701, crédit `client` 411) —
(`VenteComptabilisationService::comptabiliserRetourVente()`). **Une pièce par retour**, jamais une
contrepassation de la pièce d'origine : des retours partiels successifs se cumuleraient sinon en double
(la somme des pièces `vente_retour` d'une commande intégralement retournée annule la pièce d'origine).
Sans effet si la facture n'avait jamais été comptabilisée avant le retour
(`VenteComptabilisationService::retourARegulariser()`, source unique de cette règle).

**Échec de la comptabilisation.** Mode « shadow » comme `vente_facturee` : un retour est une opération
physique déjà survenue (la marchandise est revenue), le refuser parce qu'une écriture échoue (mapping
manquant, période comptable clôturée) la laisserait sans trace. Le retour, la facture, le stock et la
commission restent donc validés — mais l'échec n'est **jamais silencieux** :

- journalisé (`laravel.log`, avec `retour_id`) ;
- inscrit dans le **journal d'activité de la commande** (« Comptabilisation du retour en échec — à
  régulariser », action `comptabilisation_retour_echouee`) ;
- signalé à l'utilisateur par un avertissement orange à l'enregistrement du retour ;
- **retrouvable** : `php artisan comptabilite:auditer` compte les retours dont la pièce manque (ligne
  « Retours de livraison », code retour ≠ 0) ;
- **rattrapable** : `php artisan comptabilite:rattraper --type=retour` (`--dry-run` pour simuler)
  comptabilise les retours manquants, à leur date réelle, de façon idempotente.

Le rattrapage ne double jamais un retour : la régularisation n'est due que si la pièce de vente
existait déjà **quand le retour a été enregistré** (`created_at` de la pièce ≤ celui du retour). Une
vente dont la comptabilisation avait échoué et qui est rattrapée (`--type=vente`) **après** le retour
est comptabilisée directement au montant net — y ajouter la pièce de retour compterait le retour deux
fois. Lancer `vente` avant `retour` (ordre par défaut) est donc sans risque.

Déploiement : les mappings `vente_retour` de chaque organisation existante sont créés par la migration
de données `2026_09_23_100200_backfill_compta_mapping_vente_retour` (copie des mappings
`vente_facturee`) ; les nouvelles organisations les reçoivent via `PlanComptableBootstrapService`.

## Réception à l'agence (ADR 0082)

Lots 1 et 2 codés le 26/12/2026 (serveur et blocage du véhicule), lot 3 (écrans web) le 31/12/2026,
poussés ensemble sur dev le 31/12/2026 ; lot 4 (documentation, cahier de recette) et lot 5
(avertissement à l'ajustement de stock) le 31/12/2026. Les trois premiers lots se déploient ensemble, **après la recette Formation** (scénarios RET-01 à RET-19
de l'ADR, reportés dans le cahier de recette unique ADR 0081). Avant le déploiement, prévenir les agences
que tout retour déclaré devra être réceptionné par un administrateur d'entreprise (ou un rôle
délégué), sinon le véhicule reste bloqué. Effets sur l'encaissement et la régularisation :
[encaissements.md](encaissements.md#retour-de-livraison-avant-encaissement),
[regularisation-vente.md](regularisation-vente.md#marchandise-revenue-au-delà-dun-retour-déclaré-adr-0082).

- **Route** : `POST /ventes/{commande_vente}/retours/{retour}/reception`
  (`ventes.retours.reception.store`, `Ventes\ReceptionnerRetourCommandeVenteController`), règle dans
  `Ventes\ReceptionRetourVenteService::receptionner()`.
- **Répartition exacte** : pour chaque ligne du retour, toute la quantité déclarée se répartit entre
  saine (`quantite_recue_saine`), cassée, perdue, restée chez le client, refus annulé par le client et
  autre (justification obligatoire). La somme doit être **exactement** la quantité déclarée : ni moins,
  ni plus (refus serveur).
- **Stock** : seule la part saine entre en stock — une **ENTRÉE** par ligne de retour, distincte de la
  SORTIE du chargement (`MouvementStockService::reintegrerRetour()`, source `CommandeVenteRetourLigne`),
  au site de la commande, valorisée à la valeur de la sortie du chargement
  (`ContexteValorisation::retour`). La sortie reste intacte dans le journal : `SORTIE chargement −10`,
  `ENTRÉE retour +3`. Produits sans gestion de stock ignorés, idempotent par ligne de retour. Le journal
  de stock affiche « Retour livraison — CMD-… » (`MouvementStockMotifService`, filtre
  `retour_livraison`). Les autres catégories ne créent aucun mouvement (la marchandise est déjà sortie
  au chargement).
- **Facture** : jamais augmentée à la réception. Une quantité restée chez le client ou un refus annulé
  ouvre le **suivi commercial** (`suivi_commercial = a_suivre`), qui ne bloque ni le véhicule ni la
  clôture.
- **Marchandise revenue en plus** (`quantite_mise_de_cote`, hors répartition, sans mouvement) :
  refusée tant qu'un retour complémentaire est possible, ou si la vente relève de la régularisation
  après encaissement (ADR 0043) ; sinon mise de côté et suivi commercial ouvert.
- **Avertissement à l'ajustement de stock** (RETREC-024, lot 5) : la fenêtre « Ajuster le stock »
  (fiche produit et page Stock) affiche, quand le produit choisi a au site de l'ajustement de la
  marchandise mise de côté encore à suivre, « Marchandise mise de côté à la suite d'un retour (vente
  VTE-…, retour du …, N mis de côté) : elle ne doit pas être réintégrée par un ajustement manuel. »
  Le site est celui de la vente. Le message informe seulement : il ne bloque aucun ajustement et ne
  crée aucune réservation. Données : `App\Support\Ventes\MisesDeCoteRetours::aSuivre()` (organisation
  de l'utilisateur, suivi « à suivre », quantité mise de côté non nulle), transmises par
  `ShowProduitController` et `IndexStockController` (produits de la page) seulement à qui peut
  ajuster le stock (`mises_de_cote_retours`).
- **Définitive** : un retour ne se réceptionne qu'une fois.
- **Séparation des tâches** : le déclarant ne réceptionne pas son propre retour, super administrateur
  compris. Dérogation possible par l'organisation (paramètre `ventes_retour_reception_par_declarant`,
  désactivé par défaut, modifiable seulement avec `ventes.receptionner_retour`) ; son usage est tracé
  (`derogation_meme_auteur`).
- **Véhicule** : tant qu'un retour de sa vente est en attente, le véhicule ne peut préparer ni démarrer
  aucun chargement (vente, précommande, transfert, vente au comptoir), web et applications, par le
  contrôle commun `Vehicules\BlocageChargementVehiculeService` qui assemble cette cause et le surplus
  non régularisé ([ecarts-logistiques.md](ecarts-logistiques.md), ECLOG-014). Le véhicule reste proposé
  dans les listes avec la raison (champ `blocage_surplus`, nom conservé pour les applications).
- **Clôture** : une vente ne se clôture pas tant qu'un de ses retours attend sa réception ; la
  réception du dernier relance la clôture (`CommandeVente::cloturerSiComplete()`).
- **Traçabilité** : `receptionne_at`, `receptionne_par_id`, `commentaire_reception`, activité
  `retour_receptionne` sur la commande et journal d'audit `retour_receptionne`.
- **Historique** : les retours antérieurs et ceux de la régularisation après encaissement sont
  `receptionne` (valeur par défaut ; migration `2026_12_26_100000_add_reception_to_commande_vente_retours_tables`,
  part saine = quantité retournée, puisque leur stock était déjà réintégré).

## Motif obligatoire

`App\Enums\MotifRetourCommande` : client absent, le client a refusé la commande, quantité non acceptée
par le client, erreur de préparation, problème de livraison, autre (**commentaire obligatoire** pour
« autre »). Un commentaire libre est toujours possible.

**« Produit endommagé » est volontairement absent** du motif de déclaration : l'état de la
marchandise se constate à la réception à l'agence (part cassée, perdue…), qui n'entre en stock que la
part saine.

## Permission et autorisations

- Permission dédiée **`ventes.enregistrer_retour`** (`PermissionCatalog::STANDALONE`, domaine Ventes >
  « Cycle de vente »), indépendante de `ventes.update` : un retour réduit la facture et réajuste la
  commission. Préréglages du seeder : `admin_entreprise` et `manager`. La migration
  `2026_09_23_100100_backfill_ventes_enregistrer_retour_permission` l'accorde à tous les rôles existants
  qui ont déjà `ventes.valider_reception` (ceux qui constatent la livraison).
- `CommandeVentePolicy::enregistrerRetour()` : permission + même organisation + `isRetournable()`. Le
  `Gate::before` de `super_admin` contourne la Policy : le bouton est donc aussi conditionné à
  `isRetournable()` côté contrôleur (`can_enregistrer_retour`) et **le service revérifie toutes les
  conditions métier**, jamais uniquement la Policy.
- Isolation organisationnelle : Policy (`sameOrganization`) + tests d'isolation.
- **Réception** : permission dédiée **`ventes.receptionner_retour`** (domaine « Cycle de vente »),
  préréglée sur `admin_entreprise` seulement (seeder et migration
  `2026_12_26_100100_backfill_ventes_receptionner_retour_permission`), Policy
  `CommandeVentePolicy::receptionnerRetour()`. Le service revérifie la permission, l'organisation et la
  séparation des tâches (le `Gate::before` du super administrateur contourne la Policy).

## Écran

`Ventes/Show.vue` : bouton **Retour** (« Déclarer un retour » dans le menu sur téléphone, visible
uniquement avec `can_enregistrer_retour`), dialogue `partials/RetourDialog.vue` « Déclarer un retour
de livraison » (quantité par produit avec plafond, « Tout retourner », motif, commentaire,
aperçu du montant retourné et de la nouvelle facture, avertissement de retour total, ce qui reste à
compléter à côté du bouton), colonnes **Retournée** / **Livrée** dans l'onglet Produits dès le premier
retour, bloc « Retours de livraison » (qui, quand, motif, lignes). Statut **Retournée** : point orange
(`StatusDot`, attention et non erreur). Les montants affichés dans le dialogue sont une
prévisualisation : le montant définitif est toujours recalculé côté serveur. Le dialogue indique que
la marchandise n'entre en stock qu'à sa réception à l'agence.

**Réception (lot 3 de l'ADR 0082)** — dans le même bloc « Retours de livraison », sans nouvelle carte :

- chaque retour porte son statut de réception (`StatusDot` : « En attente de réception » ambre,
  « Réceptionné » vert), le livreur figé à la déclaration ;
- retour en attente : rappel que la marchandise n'est pas en stock et que le véhicule est bloqué ;
  bouton **Réceptionner le retour** pour qui peut le faire (`can_receptionner`, calculé par
  `ReceptionRetourVenteService::raisonReceptionImpossible()`, et `can('ventes.receptionner_retour')`) ;
  au déclarant habilité sans dérogation, la raison s'affiche à la place du bouton ;
- retour réceptionné : répartition par produit (« 1 saine · 1 cassée »), justification de « Autre »,
  auteur et date de la réception, mention quand le déclarant l'a faite grâce au réglage, commentaire,
  et « À suivre commercialement » avec les quantités restées chez le client, refus annulés et mises
  de côté — affiché aussi sur une vente clôturée.

Fenêtre `partials/ReceptionRetourDialog.vue` : une ligne par produit, quantité déclarée, puis saine,
cassée, perdue, restée chez le client, refus annulé, autre — **rien n'est prérempli**, la répartition
se constate. Reste à répartir par produit, entrée en stock calculée, justification obligatoire
(astérisque, A13) dès qu'« Autre » est saisi, « Revenue en plus, mise de côté » seulement quand la
vente le permet (`mise_de_cote_permise`, section 7 de l'ADR), commentaire général facultatif en bas.
Bouton désactivé tant que la répartition n'est pas exacte, ce qui manque affiché à côté (A14),
chargement et fermeture verrouillés pendant l'envoi. Données préparées par
`app/Support/Ventes/PresentationRetoursVente.php`.

**Paramètres → Ventes**, bloc « Retours de livraison » : case « Autoriser la personne qui a déclaré
un retour à le réceptionner elle-même » (désactivée par défaut ; modifiable seulement avec
`parametres.update` et `ventes.receptionner_retour`, contrôlé aussi par le serveur).

## Non couvert (volontairement)

- Application mobile livreur : l'enregistrement se fait depuis le back-office.
- Retour **après** encaissement : hors périmètre du retour. Depuis le 30/10/2026, une quantité
  saisie en trop sur une vente déjà encaissée se corrige par la **régularisation après encaissement**
  ([regularisation-vente.md](regularisation-vente.md), ADR 0043), qui réutilise le même mouvement
  (`commande_vente_retours.nature = regularisation`, motif réservé, refusé par le formulaire de
  retour). Une commande **saisie par erreur** (aucune vente réelle) se défait par l'annulation
  exceptionnelle — cf. [annulation-exceptionnelle.md](annulation-exceptionnelle.md). Elle est refusée
  sur une commande qui a déjà un retour enregistré.
- Étiquette de retour sur le ticket imprimé et l'export des ventes.
- Le raccourci `VehiculeSituationVentesService` exclut les commandes `retournee` (comme `annulee`) ;
  « quantité vendue » y lit `quantite_livree` et reflète donc les retours partiels.

## Fichiers clés

`app/Services/CommandeVenteRetourService.php`, `app/Models/CommandeVenteRetour.php`,
`app/Models/CommandeVenteRetourLigne.php`, `app/Enums/MotifRetourCommande.php`,
`app/Http/Controllers/Ventes/EnregistrerRetourCommandeVenteController.php` (route
`POST /backoffice/ventes/{commande_vente}/retour`, nom `ventes.retour.store`),
`CommissionTriggerService::onRetourEnregistre()`, `MouvementStockService::reintegrerRetour()`,
`VenteComptabilisationService::comptabiliserRetourVente()`, `app/Services/Ventes/ReceptionRetourVenteService.php`,
`app/Http/Controllers/Ventes/ReceptionnerRetourCommandeVenteController.php`,
`app/Services/Vehicules/BlocageRetourVehiculeService.php`,
`app/Services/Vehicules/BlocageChargementVehiculeService.php`,
`app/Support/Ventes/MisesDeCoteRetours.php` (avertissement de `Produits/partials/AjusterStockModal.vue`). Tests :
`tests/Feature/CommandeVenteRetourTest.php`, `tests/Feature/Ventes/ReceptionRetourVenteTest.php`,
`tests/Feature/Vehicules/BlocageRetourVehiculeTest.php`, Vitest
`resources/js/pages/Ventes/partials/__tests__/ReceptionRetourDialog.spec.ts` et `RetourDialog.spec.ts`,
`resources/js/pages/Produits/partials/__tests__/AjusterStockAvertissementMiseDeCote.spec.ts`,
Playwright `tests/e2e/vente-retour-reception.spec.ts`.
