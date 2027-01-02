# Commissions — nature de l'opération et moteur générique (vente / logistique)

Chantier du 30/08/2026 : distinguer les ventes standard des distributions clients dans les
tableaux de bord et leur appliquer des barèmes de commission indépendants, sans dupliquer la
mécanique commerciale (`CommandeVente`/`FactureVente`/encaissement/solvabilité). Étend ensuite le
même principe de barème dynamique au transfert logistique interne.

## Règles métier (IDs)

- **COMM-001** — Une `CommandeVente` porte une `nature_operation` (`vente_standard` ou
  `distribution_client`), figée à la création, jamais recalculée si le client change de type
  ensuite.
- **COMM-002** (révisée le 31/08/2026 — la version précédente ne conditionnait le défaut qu'à « un
  véhicule de flotte rattaché », sans distinguer son usage) — Défaut : `distribution_client`
  uniquement si `client.type = distributeur` **ET** le véhicule rattaché est autorisé pour la
  logistique (`vehicule.livraison_logistique = true`). Un distributeur sans véhicule ELM (retrait
  sur site) ou avec un véhicule vente-seulement reste `vente_standard`, au tarif distributeur, sans
  commission de distribution (`App\Enums\NatureOperation::deriverParDefaut()`, seule source de
  vérité). L'utilisateur peut modifier ce choix par défaut avant l'enregistrement, sous réserve de
  COMM-003.
- **COMM-003** (révisée le 31/08/2026 — verrouillage métier/backend d'une distribution client,
  cf. `tests/Feature/DistributionClientVehiculeLogistiqueTest.php`) — `nature_operation =
  distribution_client` exige, contrôlé côté backend (jamais uniquement par le formulaire, requête
  forgée incluse) :
  - un véhicule (`vehicule_id` non vide) ;
  - appartenant à la même organisation, actif (`is_active`) ;
  - autorisé pour la logistique (`livraison_logistique = true`) — un véhicule vente-seulement est
    refusé même si sa capacité suffirait ;
  - livreur obligatoire : le véhicule doit avoir une `EquipeLivraison` active portant au moins un
    chauffeur actif (`role = chauffeur` dans le pivot `equipe_livreurs`) — il n'existe pas de champ
    `livreur_id` sur `CommandeVente`, le livreur est entièrement dérivé de l'équipe du véhicule.

  Toute violation renvoie une `ValidationException` (422) sur `nature_operation` ou `vehicule_id`
  selon le cas (`CommandeVenteFormBuilder::ensureNatureOperationCoherente()`), appelée à la fois
  depuis `store()` et `update()` — deux points d'entrée indépendants, aucun ne suppose que l'autre a
  déjà protégé la donnée. `vente_standard` n'est soumise à aucune de ces exigences.

  Un livreur inactif (désactivé, ou auto-inscrit pas encore approuvé) peut rester membre d'une
  équipe. Le motif du blocage est donc calculé à un seul endroit
  (`CommandeVenteFormBuilder::motifChauffeurIndisponible()`) et nomme la cause réelle : pas
  d'équipe, équipe désactivée, aucun chauffeur, ou chauffeur(s) inactif(s) nommés (30/09/2026).
  Ce même motif est renvoyé par le refus serveur, exposé au formulaire de commande
  (`chauffeur_indisponible_motif`, qui bloque l'envoi dès la sélection du véhicule) et affiché sur
  la fiche véhicule (onglet Équipe : statut de chaque membre + bandeau). Un chauffeur inactif se
  réactive depuis la liste des livreurs (« Approuver » s'il a un compte, sinon « Réactiver »).

  **Équipe brouillon** (05/10/2026, incident du 04/10 : les 76 équipes de l'import du 22/08 restées
  inactives bloquaient toute distribution, sans aucun moyen de les activer depuis l'application) :
  - seul l'import de **création** (import flotte, `ImportFlotteExecutor`) crée une équipe
    inactive — le temps de configurer son partage Livreur. L'import de **mise à jour** ne change
    jamais l'état d'une équipe (VEHMAJ-009) ;
  - l'équipe **s'active d'elle-même** dès que son partage Livreur est conforme pour **chaque**
    processus exercé par son véhicule (statut « Fait » ou « Non requis » partout dans la colonne
    « Partages » de la liste des véhicules — même juge, `PartageConformiteVehiculesService`). Le
    contrôle (`ActivationEquipesBrouillonService`) est fait après chaque écriture de partage :
    enregistrement de l'équipe (« Gérer l'équipe »), changement de véhicule d'un livreur,
    application directe d'un barème (équipes à un seul livreur alignées), publication d'un
    brouillon de barème et, depuis le 25/10/2026, onglet **Parrain** (part du parrain, ajout,
    remplacement ou retrait du parrain). Incident du 25/10 (véhicule Achour) : le dernier partage
    fait depuis l'onglet Parrain laissait l'équipe inactive alors que tout était « Fait ». Les
    équipes restées inactives malgré un partage conforme s'activent avec
    `php artisan equipes:activer-brouillons-conformes` (aperçu), puis `--appliquer` ;
  - **`is_active` n'est jamais lu depuis la requête** (création comme modification d'équipe) : une
    création manuelle est active, un enregistrement conserve l'état existant, et seul ce contrôle
    de conformité active un brouillon — une requête forgée ne peut ni activer un brouillon sans
    partage, ni désactiver une équipe ;
  - une équipe active n'est **jamais désactivée** par ce mécanisme : si son partage devient non
    conforme, ses commandes sont refusées catégorie par catégorie (COMM-015), pas en bloc ;
  - **véhicule** : un véhicule créé par l'import naît inactif et s'active **avec** son équipe
    brouillon. Un véhicule **déjà existant** garde son état quand l'import lui crée une équipe
    brouillon (révisé le 05/10/2026 : il était désactivé, ce qui ajoutait un second blocage resté en
    place quand l'équipe s'activait par la publication d'un barème). Un véhicule désactivé à la main
    dont l'équipe est déjà active n'est jamais réactivé par ce mécanisme.

  Côté UI (`Ventes/Create.vue`), la liste de véhicules proposée à la saisie dépend du **type de
  client** (jamais de `nature_operation`, pour éviter une dépendance circulaire tant qu'aucun
  véhicule n'est choisi) : un client `distributeur` ne voit que les véhicules logistiques
  (prop `vehicules_distribution`, résolue par `CommandeVenteFormBuilder::vehiculesLogistiques()`) ;
  les autres types voient la liste vente-only historique (`vehicules`, inchangée). Un véhicule déjà
  sélectionné qui quitte le pool courant (changement de type de client, ou retour arrière) est
  désélectionné automatiquement (`useDistributionVehiculePool.ts`) plutôt que laissé affiché mais
  invalide. `Ventes/Edit.vue` n'est pas concerné par ce chantier (source de véhicules inchangée).
- **COMM-004** (révisée le 30/08/2026 — la version précédente de cette règle affirmait l'inverse :
  workflow strictement identique entre les deux natures ; étendue le 06/09/2026 à Grossiste +
  Livraison, cf. section « Réception Grossiste » plus bas — les méthodes citées ci-dessous ont été
  renommées à cette occasion, `validerReceptionDistribution()` → `validerReception()`,
  `onReceptionDistributionValidee()` → `onReceptionValidee()`) — `distribution_client` est un
  hybride vente/logistique : commercialement une vente à part entière (même
  `CommandeVente`/`FactureVente`, même créance/paiement, indépendants de la logistique), mais
  logistiquement soumise à une validation de réception explicite avant de passer LIVREE — mission
  de distribution non considérée réalisée avant que le distributeur ait effectivement accepté la
  marchandise. `vente_standard` sans réception (classique, Grossiste + Enlèvement) reste inchangée :
  LIVREE toujours déclenché par le premier encaissement (cf.
  `CommandeVenteService::passerEnLivree()`), jamais de validation de réception.
  - Workflow avec réception explicite (cf. `CommandeVente::requiertReceptionExplicite()`) : … →
    LIVRAISON_EN_COURS → **validation de réception** (`CommandeVenteService::validerReception()`,
    quantités par ligne dans `quantite_livree` — colonne préexistante mais jamais écrite avant
    cette révision, déjà lue par `CashbackService::quantiteEligible()`) → LIVREE. Un encaissement
    reçu avant la réception ne déclenche jamais LIVREE pour ces commandes
    (`Ventes\StoreEncaissementVenteController` le vérifie explicitement) — statut et paiement sont deux axes
    indépendants pour elles, contrairement à la vente standard où le premier encaissement fait les
    deux à la fois.
  - Écart de réception vs chargement : décision produit du 30/08/2026, la facture est
    **recalculée sur le réceptionné**, jamais figée au chargement — le client n'est jamais facturé
    au-delà de ce qu'il a accepté (garde-fou : refusé si le nouveau total tomberait sous ce qui est
    déjà encaissé). Contrairement à l'écart de chargement, un manquant de réception ne réajuste
    **jamais** le stock physique — les unités refusées restent sorties du stock, leur sort
    physique est traité hors de ce système. Un surplus accepté par le client (plus que le chargé,
    ADR 0081, D2 révisée le 17/12/2026) est facturé, commissionné et sort du stock du site à la
    validation de la réception ([ecarts-logistiques.md](ecarts-logistiques.md), ECLOG-013).
  - Commission d'une commande à réception explicite : la validation de réception est son
    **unique** déclencheur, jamais conditionné au paramètre organisation
    `Parametre::getDeclencheurCommissionVente()` (qui ne régit plus que les commandes sans
    réception) — calculée sur `quantite_livree`, jamais `quantite_chargee` (cf.
    `CommissionEnveloppeGenerator::contexteDepuisCommandeVente()`,
    `CommissionTriggerService::onReceptionValidee()`).
- **COMM-005** (révisée le 02/09/2026 — la version précédente affirmait l'inverse : un processus
  `distribution_client` totalement fusionné avec `logistique_transfert`, plus jamais résolu) —
  Décision produit du 02/09/2026 : le processus MÉTIER d'une commande (identité, reporting,
  historique) et le BARÈME (le montant réellement appliqué) sont deux notions distinctes. Une
  distribution génère **toujours** une `CommissionEnveloppe` rattachée à
  `CommissionProcessus::CODE_DISTRIBUTION_CLIENT` — jamais silencieusement reclassée en
  `logistique_transfert` — pour rester identifiable et reportée séparément, dès aujourd'hui, même
  si son barème est actuellement hérité de la logistique.
  - Tant qu'aucune `CommissionRegle` active n'existe pour `distribution_client`, le calcul du
    montant retombe automatiquement sur celui de `logistique_transfert`
    (`CommissionProcessusDefaults::processusResolutionBareme()`) — un distributeur ELM est livré
    par la même flotte/équipe qu'un transfert interne, décision confirmée par le métier. Bascule
    "tout ou rien" par ORGANISATION, jamais par cible : dès qu'UNE seule `CommissionRegle` active
    existe pour `distribution_client`, il cesse immédiatement d'hériter de `logistique_transfert`,
    même pour les cibles où lui-même n'aurait rien configuré.
  - Ce repli ne rend jamais `distribution_client` et `logistique_transfert` interchangeables pour
    autant : le métier pourrait demain configurer un barème distribution différent du barème
    logistique sans aucun changement de code — il suffit d'ajouter une `CommissionRegle` pour
    `distribution_client`. Fusionner les deux processus aurait rendu cette divergence future
    impossible sans dette technique (migration de données a posteriori) ; le repli l'évite en
    gardant l'identité et le barème séparés dès le départ.
  - `CommissionProcessus::CODE_DISTRIBUTION_CLIENT` reste absent de
    `Settings\CommissionRegleController::processusCodesDisponibles()` (pas d'onglet de
    configuration dédié dans Paramètres > Commissions, ni de tab dédié sur la fiche véhicule) tant
    que le métier n'a pas besoin d'un barème distinct — mais N'EST PAS pour autant "legacy" :
    chaque NOUVELLE distribution continue de générer une `CommissionEnveloppe` sous ce code, au
    même titre qu'avant cette révision.
  - Le garde-fou préventif à la création
    (`CommandeVenteFormBuilder::ensurePartageLivraisonCategorieConfigure()`) applique exactement la
    même résolution identité → barème que le générateur réel
    (`CommissionEnveloppeGenerator::genererPourCommandeVente()`), jamais une résolution divergente
    qui validerait ou exigerait un partage différent de celui réellement consommé.
  - **Véhicule parrainé (21/10/2026, ADR 0035)** : le barème reste celui de `logistique_transfert`,
    mais le PARTAGE d'équipe devient propre à la distribution (le parrain y est rémunéré, jamais sur
    un transfert entre sites) — cf. section « Part du parrain » plus bas.
  - `App\Support\Commission\CommissionProcessusFilter` (reporting Comptabilité) continue de
    distinguer les 3 codes — plus que jamais justifié : `distribution_client` reste un processus
    vivant et croissant, pas seulement un solde historique à réconcilier. Ne jamais aligner ce
    filtre sur `processusCodesDisponibles()`.
- **COMM-006** — Le transfert logistique interne (usine → dépôt ELM) ne porte jamais de client ni
  de facture, quelle que soit sa commission — `TransfertLogistique` reste inchangé dans son
  fonctionnement de stock.
- **COMM-007** (révisée le 03/09/2026 — la version précédente décrivait une bascule PAR
  ORGANISATION, retirée depuis) — Le moteur générique (`CommissionEnveloppeGenerator`) est
  désormais le SEUL moteur de commission logistique, pour toute organisation, sans exception.
  `CommissionTriggerService::estMigreVersMoteurGenerique()` et les méthodes de génération de
  `CommissionLogistiqueService` (`genererPourTransfert`/`genererAutomatique`/`genererDepuisChargement`)
  ont été retirés après vérification directe en production (`commission_logistique_parts` :
  0 ligne, aucun solde restant) qu'aucune commission legacy n'était en attente de paiement. Les
  tables `commissions_logistiques`/`commission_logistique_parts`/`versements_commission_logistique`
  ne reçoivent donc plus jamais de nouvelle ligne — conservées uniquement pour un éventuel
  historique antérieur (cf. section Historique/héritage).
  - **Retour au site source** (16/10/2026, [ADR 0029](adr/0029-retour-au-site-source-sur-transfert-logistique.md),
    cf. [retour-transfert.md](retour-transfert.md)) — COMM-007 maintenue : un retour ne recalcule ni
    n'annule jamais une commission de transfert. Sous `RECEPTION_EFFECTUEE`, la base (quantité reçue)
    est déjà nette des retours et un transfert `retourne` ne génère rien. Sous `CHARGEMENT_VALIDE`,
    la commission générée au départ sur la quantité chargée **reste due, même si toute la
    marchandise revient** — conséquence assumée par le propriétaire du produit, provisoire. Le
    monitoring traite `retourne` comme `annule` (aucune génération manquante relancée).
- **COMM-023** (27/10/2026) — La commission Livreurs d'une vente va à l'**équipe qui a chargé**,
  figée sur la commande (`commandes_ventes.equipe_livraison_id`), même si l'équipe du véhicule est
  remplacée ou supprimée avant le calcul. Cf. section « Équipe figée au chargement » plus bas. Même
  règle pour un **transfert logistique** depuis le 02/01/2027, avec l'équipe du départ (ADR 0084,
  TRL-010).
- **COMM-024** (08/12/2026, [ADR 0078](adr/0078-commission-des-transferts-reservee-aux-produits-fabricables.md))
  — Sur un **transfert logistique**, seules les lignes de produits **Fabricable** ouvrent droit à
  commission, pour **tous** les bénéficiaires (propriétaire, équipe de livraison et parrain, site,
  consultant). Les autres lignes (matériel, service, achat/vente, matière de production) sont
  écartées **avant le calcul**, même face à une règle globale
  (`App\Support\Commission\EligibiliteCommissionTransfert`).
  - Transfert mixte : commission sur les lignes Fabricable seulement, calcul inchangé.
  - Lignes écartées tracées dans la tentative (`detail_erreur.lignes_exclues`, motif « produit non
    Fabricable »), qui reste en succès.
  - Transfert sans aucune ligne Fabricable : aucune enveloppe, aucune alerte « commission
    manquante », aucune anomalie au monitoring. Un transfert Fabricable sans barème reste signalé.
  - Le partage des livreurs n'est exigé à la création que pour les catégories des lignes Fabricable.
  - **Transport hors flotte** (ADR 0084, lot 2) : aucune commission, pour aucun bénéficiaire, même sur
    des produits Fabricable ; lignes tracées avec le motif « transport hors flotte », sans anomalie au
    monitoring.
  - Non rétroactive : les enveloppes déjà générées ne sont ni recalculées ni annulées. Les ventes
    (distribution client et transfert grossiste compris) ne sont pas concernées.

## Modèle

```
CommandeVente.nature_operation (vente_standard | distribution_client)
        │
        ▼
CommissionProcessus D'IDENTITÉ (vente | distribution_client | logistique_transfert)
        │   — tague la CommissionEnveloppe générée (reporting/historique), jamais fusionné
        ▼
CommissionProcessusDefaults::processusResolutionBareme()
        │   — distribution_client SANS CommissionRegle propre retombe sur logistique_transfert ;
        │     vente et logistique_transfert sont toujours leur propre source de barème
        ▼
CommissionProcessus DE BARÈME (peut différer de l'identité, uniquement pour distribution_client)
        │
        ▼
CommissionRegle — COMBIEN (par catégorie/produit/variante, exceptions par type de véhicule)
        │
        ▼
CommissionEnveloppeGenerator — génération (CommissionEnveloppe.processus_id = IDENTITÉ,
                                            règles/partages lus sur le processus de BARÈME)
```

`CommissionEnveloppeGenerator` est généralisé via `CommissionOperationContext` (contexte
générique : organisation, source, véhicule, site, lignes, quantité) — la résolution de règles et
la répartition d'équipe restent une seule implémentation, partagée par `CommandeVente` et
`TransfertLogistique`.

## Champs / fichiers clés

| Élément | Rôle |
|---|---|
| `commandes_ventes.nature_operation` | Colonne ajoutée par [`add_nature_operation_to_commandes_ventes_table`](../database/migrations/2026_08_30_090000_add_nature_operation_to_commandes_ventes_table.php). |
| `App\Enums\NatureOperation` | `deriverParDefaut()` = seule source de vérité de la dérivation par défaut. |
| `equipe_livraison_partages_categorie.processus_id` | Ajouté par [`add_processus_id_to_equipe_livraison_partages_categorie_table`](../database/migrations/2026_08_30_090100_add_processus_id_to_equipe_livraison_partages_categorie_table.php) — le partage GNF fixe entre livreurs d'une équipe peut désormais différer par processus sur la même catégorie. |
| `App\Services\Commission\CommissionOperationContext` | Contexte générique consommé par le générateur. |
| `App\Services\Commission\CommissionProcessusDefaults` | Valeurs par défaut (libellé/déclencheur/ancrage) par code processus — évite la duplication entre le générateur, le contrôleur de paramétrage et les services équipe. |
| `App\Services\Commission\CommissionPartageLivraisonCategorieChecker` | Source unique de la résolution "enveloppe équipe_livraison > 0 + partage actif ?" — partagée par le générateur, la validation de saisie de l'équipe et les garde-fous préventifs à la création (voir ci-dessous). |
| Paramètres > Commissions (`Settings\CommissionRegleController`) | Un seul écran, 2 onglets (`?processus=vente\|logistique_transfert`) — `distribution_client` reste un processus réel côté génération/reporting mais sans onglet dédié, cf. COMM-005 (repli automatique du barème sur `logistique_transfert` tant qu'il n'a pas sa propre configuration). |
| `Commercial > Ventes` / `Commercial > Distribution` | Même liste (`Ventes\IndexCommandeVenteController`), filtrée par nom de route (`ventes.index` / `distributions.index`), jamais un paramètre modifiable côté client. |

## Historique / héritage

- Depuis le 03/09/2026 (cf. COMM-007), le moteur logistique legacy (`CommissionLogistique`/
  `CommissionLogistiquePart`, `CommissionLogistiqueService`) ne génère plus AUCUNE nouvelle
  commission — vérifié sans solde restant en production avant ce retrait. `CommissionLogistiqueService`
  ne survit que pour son unique méthode `verser()` (paiement d'un éventuel solde déjà existant) ;
  ses méthodes de génération ont été supprimées avec le switch.
- `Comptabilite\CommissionLogistiqueController` (écran Comptabilité > Commissions > Logistique)
  reste en place mais n'interroge que `CommissionLogistique`/`CommissionLogistiquePart`, jamais
  `CommissionEnveloppePart` — il ne recevra donc plus jamais de nouvelle ligne pour aucune
  organisation. Conservé volontairement (pas de suppression de table dans cette PR, cf. plan de
  retrait) : à retirer dans une PR séparée une fois confirmé qu'aucune organisation n'a de solde
  historique à régler via cet écran. Toutes les commissions de transfert logistique, désormais et
  pour toujours, apparaissent dans les écrans Commission vente/sites/propriétaires/consultants
  (cible Livreur/Site/Propriétaire/Consultant), via le sélecteur Processus décrit ci-dessous.
- Deux contrôleurs orphelins (aucune route ou aucun appelant frontend restant) ont été supprimés
  le 03/09/2026 dans le cadre de ce retrait : `App\Http\Controllers\CommissionLogistiqueController`
  (génération manuelle d'une commission par transfert, route `logistique/{transfert}/commission` —
  la dernière brèche capable de créer une ligne legacy après le retrait du switch) et
  `App\Http\Controllers\CommissionLogistiqueValidationController` (stub sans route enregistrée).
  Le formulaire frontend correspondant (`Logistique/Show.vue`, dialog "Générer la commission")
  était déjà mort (aucun bouton ne l'ouvrait) et a été retiré avec elles. Le champ `montant_par_pack`
  (saisie manuelle admin à la validation de réception) a également été retiré de
  `ReceptionValidationAdminController`/`Api\Backoffice\Logistique\ValidationAdminController` : le
  montant est désormais TOUJOURS résolu par `CommissionRegle`, plus aucune saisie manuelle par
  transfert n'est possible.
- Le paramètre `montant_defaut_commission_logistique_par_pack` (Paramètres > Ventes,
  `Parametre::getMontantDefautCommissionLogistiquePack()`) reste exposé dans les Paramètres mais
  n'est plus lu par aucun code de génération — laissé en l'état (hors périmètre de ce retrait),
  puisqu'il s'agit d'un champ de configuration UI distinct, pas d'un mécanisme de génération.
- **04/09/2026** — `App\Http\Controllers\CommissionVehiculeController` (écran
  `/backoffice/logistique/commissions`, paiement DIRECT par livreur/véhicule) et
  `App\Http\Controllers\CommissionPaymentController` (ses deux routes POST) ont été **retirés**
  (routes, contrôleurs, pages `resources/js/pages/Logistique/Commissions/*.vue` et tests dédiés),
  contrairement à `Comptabilite\CommissionLogistiqueController` ci-dessus qui reste en place le
  temps d'une PR de retrait séparée. Différence assumée : cet écran n'avait plus aucun point
  d'entrée dans la navigation (aucun lien de menu, aucun lien restant depuis
  `Logistique/Show.vue`) — un simple `git grep` sur `logistique.commissions.` le confirme — alors
  que l'écran Comptabilité reste, lui, atteignable depuis son propre menu. `LivreurController::show()`
  (`commissions_url` de la fiche livreur, ex-`route('logistique.commissions.livreur', ...)`)
  pointe désormais vers `route('comptabilite.commissions.vente.livreur', ...)` sans filtre
  processus (« Tous les processus » — Vente/Distribution client/Transfert logistique confondus).
  Corrigé le 30/09/2026 : le nom de route était écrit sans le préfixe `comptabilite.` du groupe,
  d'où une `RouteNotFoundException` (500) à chaque ouverture de la fiche livreur par un
  utilisateur staff en production (Sentry PHP-LARAVEL-71) ; couvert par `LivreurTest`.
- **04/09/2026** — corrigé dans la foulée (même cause racine, détecté par les tests E2E
  `logistique-flow.spec.ts`) : le badge "Commission" de `Logistique/Index.vue` et l'étape
  "Commission" du stepper de `Logistique/Show.vue` (libellé Impayée/Partiellement payée/Payée
  **et** progression done/current du marqueur) lisaient encore `$t->commission` — la relation
  legacy ci-dessus, jamais peuplée pour une commission générée après le 03/09/2026. Recalculé à
  la volée dans `TransfertLogistiqueController::commissionStatutGenerique()` depuis
  `CommissionEnveloppePart` (même règle d'agrégation que l'ancien
  `CommissionLogistique::recalculStatutGlobal()`) et exposé sous les mêmes clés
  `commission_statut`/`commission_statut_label` qu'avant — aucun changement frontend nécessaire
  pour la liste, seule `Logistique/Show.vue` (stepper) a été mise à jour pour les consommer à la
  place de `commission?.statut_label`/`commission?.is_versee`.
- **04/09/2026 — fermé** (fait suite au point ouvert ci-dessus) : l'onglet "Commission
  logistique" de `Logistique/Show.vue` expose désormais un détail par livreur raccordé au moteur
  générique — `TransfertLogistiqueController::mapCommissionLivreursGeneriques()` filtre les
  `CommissionEnveloppePart` de toutes les enveloppes du transfert sur
  `beneficiaire_type = CommissionEnveloppePart::TYPE_LIVREUR` (jamais propriétaire/site/consultant)
  et expose `commission_generique_livreurs` (nom résolu via `Livreur::libelleAffichage()`,
  `montant_unitaire` = `montant_unitaire_snapshot`, `montant` = `montant_a_payer`). Le tableau
  affiché (Livreur / Part unitaire / Montant total gagné) est volontairement distinct du total
  global `commission_generique_montant_total` (qui agrège TOUTES les cibles — propriétaire, site,
  consultant, équipe de livraison) : les deux totaux sont étiquetés séparément dans la vue pour
  qu'un écart entre eux (dû aux autres cibles) ne soit jamais interprété comme une incohérence de
  calcul (cf. `mapCommissionLivreursGeneriques()`, docblock). Détail complet des autres
  bénéficiaires toujours via Commissions des livreurs (filtre Processus = Transfert logistique)
  pour la part livreur, ou en base pour les autres cibles — aucun écran dédié propriétaire/
  site/consultant à ce jour. `livreurParts`/`aggregateParts` (legacy, `transfert.commission?.parts`)
  restent en place uniquement pour l'historique pré-03/09/2026, inchangés.
  - Limite assumée et documentée dans le code (pas corrigée, pas un bug) :
    `montant_unitaire_snapshot` est un instantané de la DERNIÈRE catégorie de produit traitée par
    `CommissionEnveloppeGenerator` pour ce livreur — si un transfert mélange plusieurs catégories
    à part unitaire différente pour le même livreur, la « part unitaire » affichée ne représente
    qu'une des catégories, jamais recalculée côté frontend (montant / quantité ne serait pas
    fiable dans ce cas) ; le montant total, lui, reste exact car il vient de `montant_a_payer`.
  - Testé par `CommissionTriggerLogistiqueTest::test_reception_effectuee_expose_le_detail_par_livreur_sur_la_page_transfert()`
    (répartition 60/40 correcte, total livreurs = total enveloppe quand seule la cible équipe de
    livraison est configurée) et
    `::test_transfert_sans_bareme_livreur_expose_une_liste_livreurs_vide()` (commission générée
    pour une autre cible, sans barème livreur → liste vide, jamais un bénéficiaire inventé).
- **04/09/2026** — Le sous-menu `Comptabilité > Commissions > Logistique` a été retiré de la
  navigation (`AppSidebar.vue`) : l'écran `Comptabilite\CommissionVenteController` (route
  `commissions/vente`, inchangée) est renommé `Livreurs` dans le menu et devient le point d'entrée
  unique pour consulter les commissions d'un livreur, tous processus confondus (Vente/Distribution
  client/Transfert logistique, cf. section Reporting ci-dessous) — libellés alignés en conséquence
  (`CommissionVente/Index.vue` : "Commissions des livreurs" ; `CommissionVente/Livreur/Show.vue` :
  breadcrumb "Commissions des livreurs"). `Comptabilite\CommissionLogistiqueController` (écran
  historique décrit ci-dessus) n'est pas modifié — routes, contrôleur et pages Vue inchangés,
  tables toujours vérifiées à 0 ligne (`commission_logistique_parts`/`commissions_logistiques`/
  `versements_commission_logistique`) — mais n'a plus aucun point d'entrée dans l'UI, exactement la
  situation qui a justifié le retrait complet de `CommissionVehiculeController` le même jour
  ci-dessus. Il reste donc, comme documenté plus haut, candidat à la PR de retrait séparée
  (suppression contrôleur/routes/pages/tests) une fois cette absence de solde reconfirmée avant
  suppression effective.

## Partage Livreur par processus (équipe véhicule)

- Clé métier : `organisation + equipe + categorie + processus + livreur` — un même équipage peut
  avoir des montants fixes différents en Vente, Transfert logistique ET Transfert grossiste sur la
  même catégorie (3 processus configurables depuis le 05/09/2026, cf. COMM-005 et COMM-011).
  `distribution_client` n'a pas de partage propre tant qu'il n'a pas sa propre configuration : le
  partage effectivement consulté pour une distribution est alors celui de `logistique_transfert`,
  par le même mécanisme de repli que le barème (`CommissionProcessusDefaults::processusResolutionBareme()`)
  — `transfert_grossiste`, lui, n'a JAMAIS ce repli (cf. COMM-012).
- `EquipeLivraisonController::store()`/`update()` exigent `processus_code` (whitelist des 3 codes
  configurables, `Settings\CommissionRegleController::processusCodesDisponibles()`) — aucun repli
  implicite à la saisie. `CommissionProcessus::CODE_DISTRIBUTION_CLIENT` est explicitement refusé
  comme valeur de `processus_code` ici (pas d'onglet de configuration dédié), quel que soit l'usage
  du véhicule (cf. tests dédiés dans `VehiculeProcessusApplicablesParUsageTest`) — cela n'empêche
  pas `distribution_client` de rester la valeur réellement écrite sur chaque `CommissionEnveloppe`
  de distribution générée (identité, cf. COMM-005).
- **« Processus disponible » ≠ « processus obligatoire »** (révisé le 31/08/2026, incident : la
  fiche d'un Tricycle Vente-only affichait Distribution client comme « à faire », alors qu'aucune
  donnée métier ne l'autorise à exercer ce processus). Les processus pertinents pour un véhicule
  dépendent de ses usages : `vente` ↔ `livraison_vente = true` ; `logistique_transfert` ↔
  `livraison_logistique = true` ; `transfert_grossiste` ↔ `livraison_grossiste = true` (usage
  propre depuis le 09/10/2026, ADR 0023 — rattaché à `livraison_logistique` du 05/09 au 09/10/2026)
  (source unique :
  `CommissionProcessusDefaults::codesApplicablesPourVehicule()`) — un véhicule expose donc au
  maximum 3 onglets (1 pour Vente + 2 pour la logistique), jamais 4.
  - `EquipeLivraisonController::rules()` restreint le whitelist `processus_code` à ce sous-ensemble
    — une requête forgée avec un `processus_code` non applicable à l'usage du véhicule est rejetée
    (422), jamais uniquement filtrée côté UI.
  - `VehiculeController::show()` filtre `processus_options` (tabs) et `statuts_partage_commission`
    au même sous-ensemble : un processus non applicable n'apparaît ni comme onglet, ni comme
    colonne « à faire »/« non requis » dans le tableau des commissions par catégorie — il
    disparaît simplement de l'écran, plutôt qu'un badge trompeur.
  - Un changement d'usage (ex: un véhicule Vente-only devient mixte) ne supprime ni ne clôture
    jamais un partage déjà enregistré pour un processus redevenu/devenu non applicable — la ligne
    reste en base, simplement non affichée/non exigée tant que l'usage correspondant est désactivé.
- `Settings\CommissionRegleController` (Paramètres > Commissions, écran de configuration globale
  de l'organisation) n'est PAS concerné par ce filtrage par USAGE véhicule : ses 3 onglets restent
  toujours tous visibles, un barème pouvant légitimement être préparé pour un processus avant même
  qu'un véhicule compatible existe.
- `Vehicules/Show.vue` / `EquipeStepperModal.vue` (configuration) portent un sélecteur
  `SelectButton` Processus (`?processus=...`), alimenté par `processus_options` — chaque onglet
  affiche/édite exclusivement le partage de ce processus, les autres restant inchangés.
- Si aucun partage n'existe pour le processus demandé au moment de la génération, la commission
  Livreur correspondante est marquée « À régulariser » (jamais un montant à 0 silencieux, jamais un
  repli sur le partage d'un autre processus) — cf. `CommissionMoteurGeneriqueMultiProcessusTest::
  transfert_migre_avec_bareme_mais_sans_partage_equipe_est_marque_a_regulariser_jamais_zero_silencieux`.
- **Garde-fou préventif à la création** (30/08/2026, cf. incident CMD-300826-007 : commande
  facturée et payée le jour même de l'ajout de `processus_id` ci-dessus, bloquée « à régulariser »
  faute de partage migré pour `distribution_client`) — `Ventes\StoreCommandeVenteController` et
  `TransfertLogistiqueController::store()` refusent désormais la création (`ValidationException`
  sur `vehicule_id`, jamais un simple avertissement) si le partage de l'équipe du véhicule
  sélectionné n'est pas **conforme** pour une catégorie vendue/transférée dont l'enveloppe
  équipe_livraison est positive sur le processus résolu, via
  `CommissionPartageLivraisonCategorieChecker::nonConformites()` — **révisé le 24/09/2026**
  (COMM-015) : « conforme » = somme exactement égale au barème ET chaque membre actif présent,
  plus seulement « un partage existe ». Ce contrôle :
  - rejoue exactement la même résolution que la génération (même enveloppe, même notion de
    partage actif) — jamais une règle divergente ;
  - ne s'applique jamais à une vente sans véhicule, ni à un véhicule non éligible aux commissions
    (`livraison_vente = false`) — s'applique en revanche à toute organisation côté transfert
    depuis le 03/09/2026 (retrait de la bascule par organisation, cf. COMM-007) ;
  - reste un contrôle **préventif**, pas une garantie : le filet de sécurité de la génération
    (ci-dessus) reste seul responsable au moment réel de la génération, la configuration pouvant
    encore changer entre la création et le déclencheur (chargement/encaissement/réception) —
    d'où le second contrôle au chargement ajouté le 24/09/2026 (COMM-016).

## Membres d'équipe — téléphone chauffeur/convoyeur (révisé le 01/09/2026)

- **Chauffeur** : téléphone obligatoire et unique dans l'organisation (identifie le responsable
  légal du trajet). **Convoyeur** : téléphone facultatif ; s'il est renseigné, il reste unique dans
  l'organisation au même titre que celui d'un chauffeur — `personnes.telephone`/`telephone_normalise`
  sont nullable en base précisément pour ce cas (cf. migration
  `0001_01_01_000003_z_create_personnes_table.php`), et l'index unique
  `personnes_organization_id_telephone_normalise_unique` autorise nativement plusieurs `NULL` pour
  la même organisation (jamais considérés comme des doublons entre eux).
  - Contrôlé par `EquipeLivraisonController::rules()` (règle `ImplicitRule` sur
    `membres.*.telephone` — obligatoire uniquement si `role === 'chauffeur'`, jamais un
    `required` inconditionnel) et répercuté côté formulaire (`EquipeStepperModal.vue`,
    `validateStep1()`).
  - Avant cette révision, le téléphone était obligatoire pour tous les rôles : en pratique, les
    convoyeurs sans téléphone personnel se voyaient attribuer des numéros fictifs ou réutilisés
    pour satisfaire la validation, ce qui provoquait des collisions avec de vrais numéros déjà
    enregistrés (cf. incident ci-dessous).
- **Incident Sentry PHP-LARAVEL-66** (production, 01/09/2026, réapparu le 02/09/2026) :
  `UniqueConstraintViolationException` sur `personnes_organization_id_telephone_normalise_unique`
  lors de la mise à jour d'une équipe. Cause racine, dans
  `EquipeLivraisonController::detecterConflitTelephone()` (logique historiquement inline dans
  `validateMembresExclusivite()`) — le garde-fou n'excluait du contrôle « déjà affecté à une autre
  équipe » que l'ÉQUIPE en cours d'édition (`equipe_id <> $equipeIdCourant`), jamais le LIVREUR édité
  lui-même. Un membre identifié par `livreur_id` pouvait donc se voir attribuer, dans la même
  soumission, le numéro d'un AUTRE membre de la MÊME équipe (ou de tout autre livreur non affecté à
  une équipe active) sans être bloqué en amont — la requête `UPDATE personnes SET
  telephone_normalise = ...` finissait alors en violation de contrainte SQL brute (500), au lieu
  d'un 422 propre.
  - Premier correctif (01/09/2026) limité à la seule table `livreurs` (`Livreur::where(...)`),
    laissant passer un conflit avec un numéro déjà détenu par une Personne d'un AUTRE rôle
    (Propriétaire, Employé, User, Client...) — le téléphone est unique par organisation sur TOUTE la
    table `personnes`, jamais seulement entre livreurs. Réapparu en production le 02/09/2026 pour
    cette raison précise (numéro déjà détenu par un Propriétaire).
  - Correctif définitif : la recherche du conflit porte sur `Personne` (pas `Livreur`), puis
    distingue deux cas — (1) `livreur_id` explicite (membre déjà identifié) dont le téléphone soumis
    appartient à une AUTRE Personne déjà en base → conflit d'identité direct, **peu importe l'équipe
    ET peu importe le rôle de cette autre Personne** (message « Ce numéro appartient à {nom du
    livreur trouvé}. » si cette Personne est elle-même un livreur, sinon « Ce numéro de téléphone
    est déjà utilisé par un autre contact de l'organisation. ») ; (2) `livreur_id` absent (nouveau
    membre, ou membre ré-identifié uniquement par téléphone — `resolveOrCreateLivreur()` réutilise
    alors la Personne existante via `Personne::resoudreOuCreer()`, aucun risque de collision SQL) →
    seule règle applicable : le Livreur trouvé ne doit pas être déjà affecté à une équipe active
    **différente** de celle en cours d'édition (message « Ce numéro appartient à {nom du livreur}
    (déjà affecté au véhicule "{nom du véhicule} ({immatriculation})"). », double affectation
    interdite — l'immatriculation lève l'ambiguïté quand plusieurs véhicules portent un nom proche).
  - **Contrôle live côté formulaire** (révisé le 02/09/2026) : ce conflit n'est plus découvert
    seulement à la soumission finale du stepper (`EquipeStepperModal.vue`), après que l'utilisateur
    a déjà rempli les étapes 2/3 — `GET equipes-livraison/verifier-telephone`
    (`EquipeLivraisonController::verifierTelephone()`, réservée aux permissions
    `equipes-livraison.create`/`.update`) rejoue exactement `detecterConflitTelephone()` (source
    unique, jamais de logique dupliquée entre validation finale et contrôle live) et est appelée au
    blur de chaque champ téléphone (avec un filet de sécurité si le debounce n'a pas eu le temps de
    se déclencher). Le bouton « Suivant » de l'étape 1 reste désactivé tant qu'une vérification est
    en cours ou qu'un conflit est signalé — le problème est donc réglé **en amont**, avant même
    d'atteindre l'étape de répartition.
  - Tests de non-régression : `EquipeLivraisonTest::
    test_update_echoue_proprement_si_telephone_deja_detenu_par_autre_membre_de_la_meme_equipe`,
    `test_update_echoue_proprement_si_telephone_deja_detenu_par_un_proprietaire` (réapparition du
    02/09/2026), `test_verifier_telephone_signale_conflit_avec_livreur_autre_equipe` /
    `test_verifier_telephone_sans_conflit` / `test_verifier_telephone_ignore_le_conflit_avec_soi_meme`
    / `test_verifier_telephone_refuse_sans_permission` (contrôle live), et
    `test_store_echoue_si_chauffeur_sans_telephone` / `test_store_autorise_convoyeur_sans_telephone`
    / `test_store_autorise_plusieurs_convoyeurs_sans_telephone` (règle chauffeur/convoyeur).

## Transfert de véhicule d'un livreur (changement d'équipe) — décision AMOA du 02/09/2026

Un livreur n'appartient qu'à une seule équipe active à la fois (contrainte DB
`equipe_livreurs.livreur_id` unique), elle-même rattachée à un seul véhicule
(`equipes_livraison.vehicule_id` unique). « Changer de véhicule » déplace donc le livreur
d'une équipe à une autre — jusqu'ici, cela obligeait à rouvrir le stepper de l'équipe de
départ (retirer le membre, tout re-soumettre) puis celui de l'équipe d'arrivée (l'ajouter,
tout re-soumettre), sans lien entre les deux opérations.

`EquipeLivraisonController::transferer()` (routes `equipes-livraison/transfert-livreur/{livreur}`)
exécute ce déplacement comme une opération unique :

- **Répartition obligatoirement refaite des deux côtés, jamais reprise automatiquement.**
  Le partage étant par catégorie ET par processus (Vente / Transfert logistique, cf. section
  ci-dessus), le transfert boucle sur **chaque processus ayant un partage actif** pour l'équipe
  concernée — un véhicule avec `livraison_vente` et `livraison_logistique` actifs simultanément
  exige donc de refaire les deux, pas un seul écran générique. Un processus jamais configuré pour
  l'équipe reste "non configuré" (même règle que partout ailleurs) : le transfert ne force jamais
  à configurer ce qui ne l'était pas avant.
- **Équipe de départ vidée par le transfert** (le livreur en était le dernier membre) : dissoute
  automatiquement (soft-delete + désactivation du véhicule, même code que `destroy()`), aucune
  répartition n'est demandée dans ce cas. Les ventes déjà chargées par cette équipe lui restent
  acquises (COMM-023).
- **Équipe d'arrivée inexistante** (véhicule cible sans équipe) : créée à la volée avec le seul
  livreur transféré, sans forcer de partage (même logique que ci-dessus).
- **Une seule transaction DB, commit unique** : rien n'est écrit en base tant que les
  répartitions départ ET arrivée n'ont pas été validées (`CommissionPartageLivraisonValidator`,
  même contrôle strict que `store()`/`update()`). Abandonner le wizard en cours de route ne laisse
  donc aucune trace — le véhicule cible n'est activé qu'au moment où le transfert est
  effectivement validé. Un modèle en deux temps (déplacement immédiat + véhicule désactivé en
  attendant la configuration du partage) a été envisagé puis écarté : il aurait réintroduit
  exactement l'état intermédiaire incohérent que le commit unique évite.
- Réutilise directement `validatePartagesCategorie()`/`syncPartagesCategorie()` (aucune logique
  de partage dupliquée) — les parts du payload de transfert sont identifiées par `livreur_id`
  (tous des livreurs déjà résolus, jamais de nouveau membre créé par ce flux) au lieu de
  `membre_ordre`, converties en interne avant d'appeler ces deux méthodes partagées avec
  `store()`/`update()`.
- Tests : `EquipeLivraisonTransfertLivreurTest` (transfert simple, dissolution de l'équipe de
  départ, création d'équipe à l'arrivée, double processus Vente + Logistique, rollback total si
  une répartition est invalide, permission).

## Reporting Comptabilité — cloisonnement par processus

**Tableau de bord** (Tableau de bord → Stat-Commissions, 22/11/2026) : vue consolidée, tous
processus et tous bénéficiaires confondus, avec les mêmes compartiments (`CommissionKpiBuckets`) et
les mêmes périmètres d'agence que les écrans ci-dessous — cf.
[tableau-de-bord-commissions.md](tableau-de-bord-commissions.md).

Les 4 écrans bénéficiaires (`Comptabilite\CommissionVenteController` + Site/Proprietaire/Consultant)
partagent le même risque : leur source `CommissionEnveloppePart` est interrogée par
`beneficiaire_type` seul, qui ne distingue pas Vente/Distribution client/Transfert logistique (les
trois processus peuvent produire des parts pour le même bénéficiaire).

Le sélecteur Processus garde ses 3 options (Vente/Distribution client/Transfert logistique) même
après COMM-005 : `distribution_client` y désigne un processus VIVANT (nouvelles commissions
générées en continu, cf. COMM-005), pas seulement un solde historique — retirer une option
masquerait une activité réelle et courante, restée consolidable dans `commission_summary` et
tracée par bénéficiaire via la colonne « Origine » de `commission_details`.

### Listes (Index) — revu le 02/09/2026 (incident : sélection multiple silencieusement réduite au premier processus)

- **Défaut : "Tous les processus"**, jamais un repli implicite sur `vente` — aucune sélection
  explicite consolide les 3 processus, sur les 4 écrans
  (`CommissionProcessusFilter::normaliserCodes()` renvoie un tableau vide, `appliquer()` n'ajoute
  alors aucune clause `WHERE`).
- **Case à cocher multiple avec union réelle**, jamais un simple choix unique : le champ
  `processus` de `DataFilters` est de type `multi-select` (jamais `select`, qui ne retient que la
  première valeur cochée — régression identifiée le 02/09/2026 : cocher Vente + Transfert
  logistique renvoyait silencieusement `?processus=vente` seul, masquant sans indication le reste
  de la sélection). Plusieurs codes cochés s'unissent côté backend (`whereIn`, jamais une
  intersection) ; cocher les 3 revient exactement au même qu'aucune sélection (les deux envoient
  un tableau vide/omis, cf. `DataFilters.vue::buildParams()`).
- **Colonne "Processus" toujours visible** dans le détail par bénéficiaire (Livreur/Site/
  Propriétaire/Consultant), quel que soit le nombre de processus actuellement filtrés — liste les
  libellés des processus ayant réellement contribué au montant de cette ligne
  (`CommissionProcessusFilter::labelsPresents()`), pour que deux montants identiques restent
  distinguables par leur origine sans devoir rouvrir le filtre (ex : 5 000 GNF de Transfert
  logistique et 5 000 GNF de Distribution client pour le même livreur restent deux informations
  visibles, jamais fondues silencieusement en une seule ligne ambiguë).
- **Exports Excel/PDF** — reprennent le même filtre (tableau de codes) que l'écran Index dont ils
  sont issus.
- **Jamais filtrées par processus** — `PeriodeCalculatorService`,
  `CommissionEnveloppePartAllocationService` et tout le pipeline de validation/paiement de période :
  une période comptable doit couvrir la totalité des commissions d'un bénéficiaire, quel que soit
  leur processus d'origine. Les paiements réels (`PaiementFichePaiement`, historique affiché sur la
  fiche détail) ne sont eux non plus jamais ventilés par processus — l'argent versé à un bénéficiaire
  ne « sait » pas de quel processus il provenait.

### Listes (Index) — Statut et Période à choix multiple (18/10/2026)

Sur les quatre listes Livreurs, Propriétaires, Agences et Consultants, les filtres **Statut** et
**Période** du drawer « Filtres » sont désormais des cases à cocher multiples (`multi-select`,
recherche dans la liste des périodes). L'écran historique Commission logistique (retiré du menu)
garde un choix unique.

- **Union, jamais intersection** : un bénéficiaire est affiché si son statut global est l'un des
  statuts cochés (`CommissionStatutFilter`) — sauf sur l'écran **Livreurs**, où le statut s'applique
  commission par commission (section suivante) ; une commission est retenue si sa date (`earned_at`)
  tombe dans l'une des périodes cochées (`CommissionPeriodeFilter`). Aucune case cochée = tous les
  statuts / toutes les périodes — sauf la période sur l'écran **Livreurs** : quinzaine en cours et
  quinzaines non soldées, « Toutes les périodes » étant un choix explicite (section dédiée plus bas).
- **Même filtre Période sur les quatre listes** (15/12/2026) : « Toutes les périodes » (code
  `toutes`, `CommissionPeriodeFilter::TOUTES`) est le premier choix sur Livreurs, Propriétaires,
  Agences et Consultants ; il l'emporte sur les périodes cochées avec lui et reste coché au retour
  de la page. Hors Livreurs, il équivaut à aucune case cochée. Les périodes sont proposées du plus
  récent au plus ancien : quinzaines (« P1 du 01 au 15 Décembre 2026 ») pour livreurs, agences et
  consultants, mois (« Décembre 2026 ») pour les propriétaires, payés au mois (décision du
  15/12/2026 : pas de quinzaine sur l'écran Propriétaires).
- **Fiches de règlement** (Comptabilité > Paiements livreurs / propriétaires / salariés /
  parrains, 15/12/2026) : le filtre Période affiche le même libellé (`PaiementPeriode::libelle()`),
  et non plus la référence `PAY-…` ; il filtre toujours sur la période choisie (`periode_id`). La page suit
  l'en-tête standard (Exporter, Filtres) ; l'Agence est le champ `site_id` du tiroir.
- **Même périmètre partout** : les dépenses déduites (`date_depense`), la fiche proposée au bouton
  Payer (`FichePayableResolver`) et les exports Excel/PDF utilisent exactement les mêmes périodes
  que la liste.
- **Une période unique seulement pour ce qui n'a de sens que pour une période** : le badge de
  statut de période de l'en-tête et le lien « Répartir » ne s'affichent / ne transmettent la
  période que si une seule est cochée. L'en-tête affiche « Toutes les périodes », le libellé de la
  période, deux libellés joints, ou « N périodes sélectionnées » au-delà.
- **Compatibilité** : un lien ou une vue enregistrée avec une valeur unique (`?statut=impaye`,
  `?periode=2026-09-P1`) reste accepté ; une valeur inconnue ou un code de période mal formé est
  écarté. Les props Inertia sont `filtre_statuts` et `selected_periodes` (tableaux).
- Les fiches détail (Show) gardent leur sélecteur de période unique.

### Commissions des livreurs — le filtre Statut s'applique aux montants (18/10/2026)

**Constat** : avec « Impayé », la liste retenait les livreurs dont le statut *global* était
« Impayé », mais leurs montants additionnaient toutes leurs commissions actives, y compris celles
encore à valider. Et un livreur déjà payé en partie (statut global « Partiel ») disparaissait de la
vue « Impayé » même avec d'autres commissions validées non payées.

**Règle** (écran Livreurs, liste et exports Excel/PDF) :

- Le filtre Statut porte sur le **statut de chaque commission** (`CommissionEnveloppePart.statut`),
  jamais sur le statut global du livreur : `creee` = à valider (période non validée), `impaye` =
  validée, rien versé, `partiel` = validée, versée en partie, `paye` = soldée. Plusieurs statuts
  cochés s'unissent.
- Un livreur est listé dès qu'il a au moins une commission retenue. Toutes ses colonnes (Généré,
  Brut, Dépenses, Net à payer, Déjà payé, Reste à payer), le bouton Valider (parts à valider
  retenues) et les cartes du haut ne cumulent que ces commissions.
- **Dépenses** : seules les dépenses validées datées dans une période de paie (quinzaine) où le
  livreur a au moins une commission retenue sont déduites — même rattachement par date que la fiche
  de paie (`CommissionVenteCalculatorService::fraisDepensesSurPeriodesDesParts()`). Une dépense
  n'est déduite qu'une fois, même si plusieurs statuts sont cochés.
- « Partiel » : Déjà payé = sommes versées sur ces commissions, Reste à payer = Net − Déjà payé ;
  rien n'est recompté.
- Sans filtre Statut, rien ne change : toutes les commissions actives (à valider incluses) et
  toutes les dépenses des périodes sélectionnées (décision du 29/08/2026).
- Le badge Statut de la ligne est recalculé sur les commissions retenues ; les règles de
  validation et de paiement (fiche, bouton Payer) sont inchangées.
- La recherche serveur (`?search=`) ne fait plus correspondre toutes les lignes quand le texte
  ne contient aucun chiffre (même garde que l'export).
- Test : `tests/Feature/Comptabilite/CommissionVenteFiltreStatutMontantsTest.php`.

### Commissions des livreurs — le filtre Agence ne filtre pas les dépenses (04/12/2026)

**Constat** (agence Cba, P2 novembre 2026) : filtrés sur une agence, les exports Excel et PDF et la
fiche détail ne déduisaient que les dépenses **saisies par cette agence** (`depenses.site_id`).
Les dépenses d'un livreur de Cba saisies à Matoto disparaissaient : colonne Dépenses vide, net et
reste à payer surévalués (export : 130 000 GNF de dépenses contre 3 460 000 GNF à l'écran).

**Règle** : une agence peut saisir la dépense d'un livreur rattaché à une autre ; la dépense compte
pour l'agence de rattachement du livreur. Le filtre Agence choisit les **livreurs** (agence de
paiement, site du véhicule — ADR 0020), jamais leurs dépenses : toutes les dépenses validées du
livreur sur les périodes retenues sont déduites, quelle que soit l'agence de saisie. Écran, exports
Excel/PDF, fiche détail (montant et liste « Dépenses ») et fiche de paie
(`PeriodeCalculatorService::calculerLivreurs()`) appliquent la même règle. Les fonctions de calcul
(`CommissionVenteCalculatorService::fraisDepenses*`, `PerimetreParDefautLivreurs::fraisDepenses()`)
n'acceptent plus de filtre d'agence.

Test : `CommissionExportVenteTest::export_vente_filtre_agence_deduit_les_depenses_saisies_par_une_autre_agence`.

**Calcul de l'écran (22/11/2026, performance)** : l'écran ne charge plus chaque commission avec sa
vente ou son transfert et son véhicule. Les montants et compartiments de chaque livreur sont
calculés par la base (`CommissionKpiBuckets::sommesParBeneficiaire()`), ses véhicules, agences,
processus, nombre de commandes, première échéance et dates de commission sont lus en lignes légères
(`App\Support\Commission\SyntheseCommissionsLivreurs`) ; seules les commissions encore « Créée »
(bouton Valider, statut de validation) sont chargées. Mêmes règles qu'avant, résultat identique
(comparé sur tous les filtres Statut) : agence = site du véhicule, sinon site de la vente ou site
de départ du transfert ; dépenses avec un filtre Statut via
`CommissionVenteCalculatorService::fraisDepensesSurPeriodes()`. Les exports ne changent pas.

**Écrans Propriétaires et Sites (22/11/2026, performance, lot 9)** : même principe. Les parts sont
lues en lignes légères (`App\Support\Commission\LecturePartsCommission`, partagée avec l'écran
Livreurs) au lieu d'être chargées avec leur vente, leur véhicule, leur site et, pour les sites,
toutes les lignes de leur commission. Les montants sont additionnés en PHP dans le même ordre
qu'avant (`CommissionKpiBuckets::calculerLignes()`), donc identiques à l'octet près ; véhicules et
sites des ventes, agences, processus et catégories (catégorie supprimée exclue) suivent les mêmes
règles que les relations des modèles. Aucune règle de calcul, de dépense, de statut, de filtre ou
de paiement ne change ; « Toutes les périodes » reste la vue par défaut de ces deux écrans. Les
exports de ces écrans ne changent pas. Test :
`tests/Feature/Performance/CommissionsProprietairesSitesTest.php`.

**Nom des exports Livreurs (22/11/2026)** : l'écran couvre tous les processus depuis le
02/09/2026 ; ses exports s'appellent `commissions-livreurs-AAAA-MM-JJ.csv` / `.pdf` (au lieu de
`commissions-vente-…`) et le PDF est titré « Commissions des livreurs ». L'URL historique
`/comptabilite/commissions/vente` et les noms internes (`CommissionVenteController`,
`CommissionVente/Index`) sont conservés pour ne casser ni favoris ni liens.

### Commissions des livreurs — vue par défaut : quinzaine en cours et quinzaines non soldées (22/11/2026)

**Constat** : l'écran s'ouvrait sur tout l'historique de chaque livreur, quinzaines soldées
comprises. Décision produit du 22/11/2026 (« option B ») : ouvrir sur ce qui reste à traiter.

**Règle** (écran Livreurs, liste, cartes et exports Excel/PDF ; les trois autres listes ne
changent pas) :

- **Sans période cochée** : la quinzaine en cours, plus, pour chaque livreur, ses quinzaines
  antérieures **non soldées** (`App\Support\Commission\PerimetreParDefautLivreurs`). L'en-tête
  affiche « Quinzaine en cours et quinzaines non soldées ».
- **Quinzaine non soldée** pour un livreur : il y reste une commission « Créée » (à valider), ou son
  solde n'est pas nul — commissions retenues (`montant_actuel` sinon `montant_net`) − dépenses
  validées de la quinzaine − déjà versé. Toutes les commissions de la quinzaine sont alors
  affichées, payées comprises, comme sur la fiche de paie. Une quinzaine sort de la vue seulement
  quand ce solde est nul.
- **Pourquoi le solde et pas le statut des commissions** : un paiement de fiche est versé net des
  dépenses, réparti FIFO sur les commissions (`CommissionEnveloppePartAllocationService`). Une
  quinzaine payée garde donc une commission « Partielle » à hauteur des dépenses : son solde est
  nul, elle sort de la vue et ses dépenses ne sont pas déduites une deuxième fois. Une dépense
  validée après le paiement donne un solde négatif (reporté sur la fiche suivante) : la quinzaine
  reste affichée, sinon la quinzaine qui porte le report afficherait ce report comme encore dû.
- **Dépenses déduites** sans filtre Statut : celles de la quinzaine en cours et des quinzaines non
  soldées du livreur (`PerimetreParDefautLivreurs::fraisDepenses()`), chacune une seule fois. Avec
  un filtre Statut, la règle de la section précédente s'applique aux commissions retenues.
- **Garantie** : seules des quinzaines de solde nul sortent de la vue, donc le reste à payer de
  chaque livreur est identique à celui de « Toutes les périodes ». Brut, dépenses et déjà payé ne
  portent que sur les quinzaines affichées.
- **« Toutes les périodes »** : premier choix du filtre Période (code `toutes`, prop
  `selected_periodes = ['toutes']`), qui l'emporte sur les quinzaines cochées avec lui ; il donne
  l'ancien affichage de tout l'historique. Une ou plusieurs quinzaines cochées gardent leur sens.
- **Exports** : mêmes paramètres que l'écran, donc même périmètre ; colonne Période « Quinzaine en
  cours et quinzaines non soldées » ou « Toutes périodes ».
- **Vues enregistrées** : une vue sans période ouvre la vue par défaut ; `periode = toutes` est
  accepté (`SavedFilterScopes`, écran Livreurs).
- La recherche du tableau porte sur les lignes chargées : un livreur sans quinzaine non soldée ni
  activité dans la quinzaine en cours ne se trouve qu'avec « Toutes les périodes ».
- Test : `tests/Feature/Comptabilite/CommissionsLivreursVueParDefautTest.php` (reste à payer
  quinzaine par quinzaine, dépense d'une quinzaine soldée, dépense validée après paiement, égalité
  avec « Toutes les périodes », exports, filtre Statut, recherche, vue enregistrée).

### Détail (Show) — indépendance vis-à-vis du filtre Index généralisée le 02/09/2026

**Historique** : jusqu'au 31/08/2026, la fiche détail héritait du même filtre `processus` que
l'Index sur les 4 écrans, propagé via le lien « Voir détail » (`?processus=...`) et préservé à
travers tout changement de période/véhicule/agence sur la page. Défaut observé en usage réel : un
bénéficiaire dont la commission Distribution/Transfert n'apparaissait jamais nulle part sur sa
fiche personnelle, sans sélecteur visible pour la faire apparaître — la fiche semblait alors
« oublier » une partie réelle de sa situation financière.

Le 31/08/2026, `Comptabilite\CommissionVenteController::showLivreur()` a été le premier écran à
casser ce lien : sa fiche affiche par défaut **Tous les processus** confondus
(`filtre_processus === ''`), indépendamment du filtre actif sur l'Index. Le 02/09/2026, en
généralisant l'Index lui-même à une case à cocher multiple (cf. section ci-dessus), les 3 autres
écrans (Site/Proprietaire/Consultant) ont cessé à leur tour de transmettre `?processus=...` dans
leur lien vers la fiche — une sélection MULTIPLE sur l'Index n'a de toute façon pas de sens à
propager vers un sélecteur à choix unique sur la fiche. Les 4 écrans partagent donc désormais la
même garantie structurelle : **la fiche détail garde toujours son propre état de filtre, jamais
hérité ni partagé avec l'Index d'où l'on vient.**

Seule différence restante entre écrans (signalée, non corrigée le 02/09/2026) : le DÉFAUT propre à
chaque fiche diffère toujours —

- `CommissionVenteController::showLivreur()` : défaut **Tous les processus**, sélecteur dédié sur
  la fiche elle-même (`CommissionGlobalFilters.vue`), colonne « Origine » sur `commission_details`
  (détail ci-dessous, inchangé depuis le 31/08/2026).
- `CommissionSiteController::show()` / `CommissionProprietaireController::show()` /
  `CommissionConsultantController::show()` : défaut **Vente** (`CODE_VENTE`), sans sélecteur dédié
  pour changer cette vue depuis la fiche elle-même — un utilisateur souhaitant y voir une
  commission Distribution/Transfert doit encore construire l'URL manuellement
  (`?processus=distribution_client` ou `?processus=logistique_transfert`). Candidat naturel à la
  même généralisation que `showLivreur()` si demandée.

Détail du comportement `showLivreur()` (inchangé depuis le 31/08/2026) :

- Un sélecteur Processus est visible sur la fiche elle-même (`CommissionGlobalFilters.vue`, prop
  optionnelle `processusOptions` — n'affecte aucun autre écran qui ne la fournit pas), avec un
  choix « Tous les processus » en tête (`CommissionProcessusFilter::optionsAvecTous()`).
- Chaque ligne du détail par commande (`commission_details`) porte son origine
  (`processus`/`processus_label`) — affichée par `CommissionDetailTable.vue` (colonne « Origine »,
  visible uniquement si au moins une ligne la fournit) : jamais de montants de processus différents
  mélangés sans indication, y compris en vue consolidée.
- Les montants eux-mêmes (net à payer/reste à payer/`en_attente_periode`/`payable`) restent calculés
  exactement comme avant sur l'ensemble des parts effectivement affichées (toutes si « tous », un
  seul processus si filtré) — aucun changement de la logique financière, seulement de ce qui est
  montré par défaut et de la transparence sur l'origine.
- **Commission annulée (25/09/2026)** — fiches Livreur (`showLivreur()`) et Propriétaire (`show()`) :
  une part `annulee` reste listée dans le détail par commande (traçabilité, point rouge, montant
  d'origine barré), mais avec `reste = 0` et `annulee = true`. Elle est exclue de tous les montants :
  KPI (net validé, reste à payer, déjà payé), stats de période et ligne TOTAL du tableau
  (`CommissionDetailTable.vue`). Même règle que la liste, les exports et `CommissionKpiBuckets` :
  une part annulée ne représente plus de créance réelle.

## Vente directe sans véhicule — mouvement de stock (correctif du 30/08/2026)

`CommandeVenteService::creerFactureDirecte()` (vente directe, sans véhicule ni étape de chargement)
émettait jusqu'ici une facture sans jamais toucher au stock — ni réservation, ni sortie physique.
Corrigé par `decrementerStockDirect()` (sortie physique immédiate via
`MouvementStockService::sortirStock()`, même garde-fou anti-survente et même politique
`Parametre::isVentesAutoriseesSansStock()` que le chemin véhicule) et
`MouvementStockService::annulerSortieStock()` (réintègre le stock si la vente directe est annulée
avant tout encaissement). Non lié à la distinction Vente/Distribution — un bug préexistant, corrigé
dans ce même chantier à la demande explicite de l'utilisateur (voir tests
`tests/Feature/CommandeVenteDirecteStockTest.php`).

## Grossiste — commission consultant indépendante du mode de remise (05/09/2026)

Cf. `docs/grossiste.md` pour la règle métier complète (nature client, tarification catégorie ×
mode). Cette section couvre uniquement l'impact sur le moteur de commission.

- **COMM-008** (revue le 05/09/2026 par COMM-011, cf. section « Transfert grossiste » plus bas —
  le point ci-dessous sur la Livraison est OBSOLÈTE, conservé pour l'historique de la décision
  initiale, ne plus s'y fier) — Pour un client `ClientType::GROSSISTE`, deux logiques de commission
  sont indépendantes l'une de l'autre :
  - **Commission de transfert logistique** (cibles `CODE_PROPRIETAIRE`/`CODE_EQUIPE_LIVRAISON`) —
    dépend du mode de remise : **Livraison** (véhicule de flotte) → ~~générée selon les règles
    actuelles, comme n'importe quelle vente standard avec véhicule~~ générée sous un processus
    dédié `CODE_TRANSFERT_GROSSISTE`, jamais le barème Vente (cf. COMM-011). **Enlèvement** (aucun
    véhicule, le client retire lui-même) → jamais générée, il n'y a ni propriétaire ni équipe à
    commissionner — ce point-là reste inchangé.
  - **Commission consultant** (cible `CODE_CONSULTANT`, indépendante de toute donnée de l'opération
    par conception, cf. section « Consultant » plus haut) — générée si une règle active existe,
    **que le Grossiste soit en Enlèvement ou en Livraison**. Une commande Grossiste + Enlèvement ne
    doit jamais priver le consultant d'une commission à laquelle il a droit par ailleurs.
- Avant ce correctif, `CommissionEnveloppeGenerator::genererPourCommandeVente()` retournait
  immédiatement dès que `commission_eligible_snapshot` était faux (dérivé de l'absence de véhicule,
  cf. `VehiculeCommandeContextResolver`) — un verrou global qui aurait aussi supprimé la commission
  consultant. Correctif strictement scopé à Grossiste (`$estGrossisteSansVehicule` dans
  `genererPourCommandeVente()`) : pour tout autre type de client (Externe/Revendeur/Distributeur),
  l'absence de véhicule continue de bloquer **toutes** les cibles, comportement historique
  inchangé — voir `tests/Feature/CommandeVenteGrossisteCommissionTest.php`, notamment le test de
  non-régression sur un Externe en vente directe.
- `genererDepuisContexte()` n'exige plus systématiquement un véhicule : les cibles
  `CODE_PROPRIETAIRE`/`CODE_EQUIPE_LIVRAISON` ne sont ajoutées à la liste des cibles que si un
  véhicule est présent ; `CODE_SITE` (si site) et `CODE_CONSULTANT` (toujours) restent inconditionnelles,
  cohérent avec leur conception déjà indépendante du véhicule.
- **Déclenchement** — un Enlèvement passe par `CommandeVenteService::creerFactureDirecte()` (pas
  d'étape de chargement). `CommissionTriggerService::onVenteDirecteFacturee()` (nouveau, appelé
  depuis `creerFactureDirecte()`) déclenche la génération de commission pour ce chemin,
  inconditionnellement (comme `onReceptionDistributionValidee()` pour la distribution client) —
  sans effet pour tout client non-Grossiste (le garde-fou scopé ci-dessus s'applique toujours).
- `CommandeVente::commissionsPretesPourCloture()` ne conclut plus "rien n'est dû" sur la seule
  valeur de `commission_eligible_snapshot` : si des enveloppes existent réellement (cas Grossiste +
  Enlèvement avec consultant généré), la clôture automatique attend leur paiement comme pour toute
  commande éligible.
- **Chantier 2A (fait le 05/09/2026)** — voir section « Indépendance des cibles de commission »
  ci-dessous : le correctif Grossiste ci-dessus a été généralisé à tous les types de client.
  L'exception `$estGrossisteSansVehicule` n'existe plus dans le code — son comportement est
  désormais le cas général.

## Indépendance des cibles de commission (chantier 2A, 05/09/2026)

Généralise le correctif Grossiste ci-dessus (COMM-008) à tous les types de client, et révise deux
décisions AMOA antérieures au chantier Grossiste.

- **COMM-009** — Le véhicule n'est plus un verrou global de la génération de commission. Il ne
  conditionne que les cibles qui en dépendent structurellement :
  - `CODE_PROPRIETAIRE`/`CODE_EQUIPE_LIVRAISON` exigent un véhicule **éligible** pour l'usage
    réellement concerné par l'opération (`CommissionOperationContext::$vehiculeEligibleCommission`,
    alimenté par `commission_eligible_snapshot` pour une `CommandeVente` — champ inchangé,
    toujours dérivé de `Vehicule::livraison_vente`/`livraison_logistique`/`livraison_grossiste` via
    `VehiculeCommandeContextResolver`, mais dont le RÔLE est désormais scopé à ces deux seules
    cibles, plus jamais un verrou d'entrée global). Toujours `true` pour un `TransfertLogistique`
    (véhicule structurellement obligatoire, comportement inchangé).
  - `CODE_SITE` (si un site est présent) et `CODE_CONSULTANT` (toujours candidate) restent
    inconditionnelles, pour **tout** type de client — l'ancienne exception scopée à
    `ClientType::GROSSISTE` (`$estGrossisteSansVehicule` dans
    `CommissionEnveloppeGenerator::genererPourCommandeVente()`) a été retirée : son comportement
    est désormais le cas général, plus une exception ponctuelle. Une commande Externe/Revendeur/
    Distributeur sans véhicule peut donc désormais générer une commission Consultant/Site si sa
    propre règle est active et résolvable — changement de comportement assumé (auparavant : aucune
    commission, quelle que soit la cible, cf. `tests/Feature/CommandeVenteGrossisteCommissionTest.php`
    avant révision). PROPRIETAIRE/EQUIPE_LIVRAISON restent structurellement impossibles sans
    véhicule, pour n'importe quel type de client — ce garde-fou est inchangé.
- **COMM-010** (révise l'ancienne décision AMOA #4 « tout-ou-rien ») — Une cible dont le
  bénéficiaire n'a pas pu être résolu (consultant non désigné/inactif, véhicule sans propriétaire,
  équipe sans partage configuré) n'annule plus les cibles correctement résolues de la même
  opération. `CommissionEnveloppeGenerator::genererDepuisContexte()` ne lève plus d'exception pour
  ces cas connus — elle retourne la liste des messages d'erreur par cible, persistée
  indépendamment de la réussite des autres cibles. Exemple : Propriétaire et Livreur correctement
  configurés + Consultant orphelin ⇒ Propriétaire et Livreur reçoivent leur enveloppe, Consultant
  reste absent et marqué à régulariser — jamais l'inverse (tout annulé faute du seul Consultant).
  - Nouveau statut `CommissionGenerationStatut::PARTIEL` (`app/Enums/CommissionGenerationStatut.php`)
    — ajout purement additif sur la colonne `commission_generation_attempts.statut` (varchar déjà
    existant), **aucune migration nécessaire**. Une tentative devient `PARTIEL` quand au moins une
    cible a réussi et au moins une autre a échoué ; `ERREUR` reste réservé au cas où AUCUNE cible
    n'a pu être générée ; `SUCCES` couvre à la fois « tout généré » et « aucun barème nulle part »
    (silence légitime, décision AMOA #4 inchangée sur ce point précis).
  - `CommandeVenteCommissionStatus::getCommissionGenerationStatut()` expose désormais `ERREUR` et
    `PARTIEL` (plus seulement `ERREUR`) et ne filtre plus sur `commission_eligible_snapshot` — une
    commande sans véhicule peut avoir une vraie tentative à exposer. `relancerCommissions()`
    distingue les deux dans le message flash.
  - `commissions:auditer-ventes` (`CommissionsAuditerVentesCommand`) ne filtre plus sur
    `commission_eligible_snapshot = true` : une commande sans véhicule ayant atteint son
    déclencheur (facture directe créée) est désormais auditée au même titre qu'une commande avec
    véhicule — sinon l'angle mort qui existait pour Grossiste + Enlèvement avant COMM-009 se serait
    simplement généralisé à tout client sans véhicule.
  - Restitution visuelle (`Ventes/Show.vue`, `Distributions/Show.vue`) : `PARTIEL` est affiché en
    orange (`StatusDot`, `STATUS_COLOR_MAP['partiel']` déjà existant) et l'alerte persistante de la
    fiche n'utilise le variant `destructive` (rouge) que pour `ERREUR` — `PARTIEL` reste un variant
    neutre avec un accent orange, conformément à la sémantique WARNING/DANGER du projet (une
    commande PARTIEL a bien des commissions payables, ce n'est jamais une opération bloquée).
- **Hors périmètre de ce chantier (2B, à faire)** — le cycle de vie post-génération (quand une
  commission `CREEE` devient payable) reste uniforme pour tous les bénéficiaires
  (`CommissionAdjustmentService::activerCommissionsCreees()`, à la validation de la période) : ce
  chantier ne touche ni `PaiementPeriode`, ni `PaiementFiche`, ni les règles d'encaissement client.
  Une éventuelle règle « Livreur payable dès réception, Consultant payable après encaissement
  client » resterait à concevoir séparément.

## Correctif — commission Consultant/Site à 0 GNF sur toute vente directe (13/09/2026)

Incident découvert en usage (écran Comptabilité > Commissions > Consultants, fiche d'un
consultant : deux commandes affichaient 0 GNF alors qu'un barème actif existait).

- **Cause** — `CommissionEnveloppeGenerator::genererDepuisContexte()` calcule le montant
  PAR_UNITE_VENDUE comme `quantite × regle->montant`, où `quantite` est lue directement sur
  `quantite_chargee` pour toute commande `vente_standard` (cf. `contexteDepuisCommandeVente()`).
  Or une **vente directe** (`CommandeVenteService::creerFactureDirecte()`, commande créée sans
  `vehicule_id` — cf. `StoreCommandeVenteController::store()`, qui bascule sur ce chemin dès que
  `vehicule_id` est vide, pour **tout type de client**, pas seulement Grossiste) ne comporte
  **structurellement aucune étape de chargement** : `quantite_chargee` y reste `null` à vie. Résultat :
  toute vente directe généraient un montant Consultant/Site systématiquement nul, quel que soit le
  barème configuré — contredisant COMM-008/COMM-009 ci-dessus, qui garantissent ces deux cibles
  pour tout type de client, avec ou sans véhicule.
- **Correctif** — repli explicite sur `quantite_demandee` quand `quantite_chargee` est `null` ET
  qu'aucun véhicule n'est présent (même convention que `CommandeVenteService::
  decrementerStockDirect()`, qui applique déjà `quantite_chargee ?? quantite_demandee` pour le
  décrément de stock). Jamais appliqué à `quantite_livree` (réception explicite) : là, `null`
  signifie légitimement « pas encore réceptionné » (COMM-004) — un repli y créerait une commission
  prématurée sur une quantité pas encore acceptée par le client.
- **Régularisation des données existantes** — `commissions:regulariser-ventes-directes`
  (`--organization=*`, `--apply`) recalcule les enveloppes déjà générées à 0 GNF avant ce correctif
  (cible Consultant/Site, `montant_total = 0`, `statut = CREEE`, commande sans véhicule), en
  réutilisant le `CommissionRegle` déjà résolu et stocké à la génération — jamais une nouvelle
  résolution qui pourrait diverger si le barème a changé depuis. Ignore explicitement tout 0 GNF
  dont la commande a un véhicule (autre cause, hors périmètre — cf. VTE-080926-001 en local, laissé
  en l'état) et tout 0 GNF réellement légitime (barème à 0). Exécutée une fois en environnement de
  développement le 13/09/2026 (4 enveloppes régularisées).
- Tests : `CommandeVenteGrossisteCommissionTest` (assertions de montant ajoutées aux scénarios
  Grossiste + Enlèvement et Externe vente directe, jusqu'ici seulement vérifiés sur la présence de
  l'enveloppe, jamais son montant) et `CommissionsRegulariserVentesDirectesCommandTest` (dry-run,
  application, non-régression véhicule présent, non-régression barème réellement nul).

## Transfert grossiste — troisième processus de commission (05/09/2026)

Corrige COMM-008 : un Grossiste livré par un véhicule de flotte n'est PAS un « transfert
logistique » — `TransfertLogistique` reste une entité séparée, réservée aux mouvements de stock
internes usine → dépôt, qui ne porte jamais de client ni de facture (COMM-006, inchangé). Une
livraison Grossiste reste une `CommandeVente` de bout en bout ; c'est uniquement le PROCESSUS DE
COMMISSION qui change.

- **COMM-011** — `CommissionProcessus::CODE_TRANSFERT_GROSSISTE` (`transfert_grossiste`) est un
  processus indépendant, ni Vente ni Transfert logistique — ses bénéficiaires diffèrent des deux
  (notamment `CODE_SITE`, jamais commissionné sur un transfert logistique interne, cf. barème
  configuré pour ce processus). Routage (`CommissionProcessusDefaults::identiteCodePourVente()`,
  source unique partagée par `CommissionEnveloppeGenerator::genererPourCommandeVente()` ET
  `CommandeVenteFormBuilder::ensurePartageLivraisonCategorieConfigure()`) :
  - `nature_operation = distribution_client` → `CODE_DISTRIBUTION_CLIENT`, priorité, inchangé.
  - nature du client **de la commande** `= GROSSISTE` **ET** `mode_remise_grossiste = LIVRAISON` →
    `CODE_TRANSFERT_GROSSISTE`. Depuis le 09/11/2026 (référentiel Contacts, lot 7c, D12 à D14 —
    [contacts.md](contacts.md), CONTACT-042), la nature lue est `commandes_ventes.nature_client`,
    enregistrée à la création de la commande (`CommandeVente::natureClient()`), et non plus la
    nature actuelle du client : une commission générée ou relancée après un changement de nature du
    client garde le processus de la commande. Commandes antérieures (colonne vide) : repli sur la
    nature actuelle du client, comportement d'avant inchangé (D13). Même lecture pour le suivi des
    commissions non générées, la liste et l'export des ventes, l'écran de modification et les
    précommandes.
  - **Grossiste + Enlèvement reste sur `CODE_VENTE`**, décision produit explicite du 05/09/2026 :
    Transfert grossiste ne s'applique qu'aux véhicules d'usage Grossiste — un Enlèvement
    n'a structurellement aucun véhicule/équipe, la question ne se pose donc pas. Ne pas généraliser.
  - Tout le reste (Externe/Revendeur/Distributeur, avec ou sans véhicule) → `CODE_VENTE`, inchangé.
  - Usage véhicule requis pour ce processus : `livraison_grossiste` — usage propre depuis le
    09/10/2026 (ADR 0023, remplace `livraison_logistique`). Seuls ces véhicules sont proposés et
    acceptés pour livrer un grossiste, et seuls eux exposent l'onglet « Transferts grossistes ». Un
    véhicule Logistique + Grossiste expose les deux onglets logistiques, et son équipe peut avoir
    des montants fixes différents pour chacun sur la même catégorie
    (`equipe_livraison_partages_categorie.processus_id`, mécanique déjà générique).
- **COMM-012** — Contrairement à `distribution_client`, `transfert_grossiste` n'a **aucun repli de
  barème** (`CommissionProcessusDefaults::processusResolutionBareme()` ne le concerne pas — décision
  produit explicite : les bénéficiaires étant différents de `logistique_transfert`, hériter de son
  barème serait incorrect, pas seulement provisoire). Pour éviter qu'une organisation n'ayant encore
  rien configuré ne voie sa première livraison Grossiste générer silencieusement 0 commission sur
  toutes les cibles, `CommandeVenteFormBuilder::ensureTransfertGrossisteBaremeConfigure()` **bloque
  la création** de la commande (`ValidationException` sur `vehicule_id`) tant qu'aucune
  `CommissionRegle` active n'existe pour ce processus — contrôle volontairement grossier (« au
  moins une règle existe-t-elle ? »), jamais un contrôle par catégorie/cible : un barème
  PARTIELLEMENT configuré (ex : Site seul) ne bloque jamais, cohérent avec l'indépendance des
  cibles (chantier 2A). S'applique à `store()` **et** `update()` (corrigé le 05/09/2026 : sans
  l'appel dans `update()`, éditer un brouillon Grossiste + Enlèvement en lui affectant un véhicule
  — le faisant basculer en Livraison — contournait entièrement ce garde-fou, la commande n'étant
  jamais recréée) — `update()` recalcule désormais `mode_remise_grossiste` avant d'appeler le même
  `ensurePartageLivraisonCategorieConfigure()` que `store()`, exactement la même résolution
  d'identité (`CommissionProcessusDefaults::identiteCodePourVente()`).
- Onglet dédié dans Paramètres > Commissions (`Settings\CommissionRegleController::processusCodesDisponibles()`,
  libellé « Transferts grossistes ») — contrairement à `distribution_client`, cet onglet est
  indispensable dès la création du processus (pas d'ajout différé possible, faute de repli).
- Reporting (`App\Support\Commission\CommissionProcessusFilter`) : 4ᵉ option ajoutée, même
  mécanique que les 3 existantes (filtre multi-sélection, jamais un repli implicite sur Vente).
- **Rétrocompatibilité** : aucune migration de données. Les commandes déjà générées avant ce
  chantier restent taguées `vente` (jamais recalculées) ; seules les nouvelles ventes Grossiste +
  Livraison, à partir du déploiement, utilisent le nouveau processus — ce qui implique qu'une
  organisation doit configurer l'onglet « Transferts grossistes » AVANT sa prochaine livraison
  Grossiste, sous peine d'être bloquée par COMM-012 (comportement voulu, pas un bug).
- Tests : `tests/Feature/CommandeVenteGrossisteCommissionTest.php` (routage vers le nouveau
  processus, non-régression Enlèvement/Externe, garde-fou bloquant/débloquant),
  `tests/Feature/VehiculeProcessusApplicablesParUsageTest.php` et
  `tests/Feature/VehiculeBaremesCommissionCategoriesTest.php` (un véhicule logistique expose
  désormais 2 ou 3 onglets processus, plus jamais 1 ou 2 comme avant ce chantier).

## Accès en lecture aux écrans Commissions — permission dédiée (corrigé le 07/09/2026)

Incident production/preprod (Sentry) : le rôle Commercial avait la permission `commissions.read`
cochée dans la matrice `/backoffice/roles`, mais tous les contrôleurs Commission (Vente/Livreurs,
Propriétaires, Sites, Consultants, Logistique) ne vérifiaient que `comptabilite.read` — une
permission différente et plus large (couvre aussi Dépenses, Trésorerie, Salaires, Journal
financier), jamais accordée au rôle Commercial. Résultat : 403 systématique quelle que soit la
combinaison Lire/Créer/Modifier/Supprimer cochée sur « Commissions » dans la matrice, la ligne
étant de fait vestigiale (aucune vérification nulle part dans le code).

- **Règle actuelle** : l'accès en LECTURE à un écran Commission (Index/Show/Export) est accordé si
  l'utilisateur a `comptabilite.read` **OU** `commissions.read` — centralisé dans
  `User::canReadCommissions()`, utilisé par les 5 contrôleurs concernés. Les deux permissions
  restent indépendantes : un rôle avec seulement `commissions.read` voit les écrans Commissions
  mais pas Dépenses/Trésorerie/Salaires/Journal financier (toujours exclusivement sous
  `comptabilite.read`).
- Les actions d'ÉCRITURE ne changent pas : payer une commission reste sous `comptabilite.payer`
  (jamais `commissions.read`), et l'export Sites/Consultants exige toujours en plus
  `commissions.exporter`.
- `/commissions/cashback` avait un problème différent, découvert au même moment : sa policy
  (`CashbackTransactionPolicy::viewAny()`) ignorait totalement les permissions Spatie et
  vérifiait une liste de rôles codée en dur (`super_admin`, `admin_entreprise`, `manager`,
  `comptable`) — seule policy du projet à ne pas suivre la convention `can('<resource>.read')`.
  Corrigée pour vérifier `cashback.read`, alignée sur toutes les autres policies `viewAny()`.
- Tests : `tests/Feature/Comptabilite/CommissionsReadPermissionTest.php`.

## Approbation admin de la réception — rendue optionnelle (ajouté le 07/09/2026)

Jusqu'ici, sous le déclencheur `RECEPTION_EFFECTUEE` (défaut, cf. COMM-007), l'approbation admin
d'une réception (`validation_reception = accord`) était **systématiquement obligatoire** avant que
`CommissionTriggerService::onTransfertReceptionEffectuee()` ne soit invoqué — aucun moyen de s'en
passer. Une organisation peut désormais désactiver ce contrôle si elle ne le juge pas nécessaire.

- **Nouveau paramètre** : `Parametre::isApprobationReceptionLogistiqueObligatoire($orgId)` (clé
  `logistique_approbation_reception_obligatoire`, booléen). **Défaut `true`** — comportement
  historique inchangé pour toute organisation n'ayant jamais explicitement configuré ce paramètre.
  Réglable depuis **`Paramètres > Logistique`** (`LogistiqueParametrageController`, page dédiée —
  pas `Settings\CommissionRegleController`, qui ne gère que les barèmes). Ce paramètre vit aux
  côtés de `declencheur_commission_logistique`, déplacé le même jour depuis `Paramètres > Ventes`
  (`VenteParametrageController`) où il avait atterri par réutilisation de contrôleur plutôt que
  par cohérence métier — ce sont des réglages logistiques, pas des réglages de vente. La clé
  `Parametre` et sa valeur ne changent pas, seul l'écran d'édition change.
- **Retiré le même jour** : `montant_defaut_commission_logistique_par_pack`
  (`Parametre::getMontantDefautCommissionLogistiquePack()`/`setMontantDefautCommissionLogistiquePack()`,
  clé `ventes_montant_defaut_commission_logistique_par_pack`) était exposé dans ce même écran
  mais n'était lu par AUCUN code de génération depuis le retrait de `CommissionLogistiqueService`
  (COMM-007) — un vestige suggérant une seconde source de vérité du montant, jamais réellement
  consommée. Supprimé entièrement (constante, accesseurs, exposition Settings, UI) : `Paramètres >
  Commissions > Transferts logistiques` (`CommissionRegleController`) reste la SEULE source de
  vérité du montant/partage d'une commission logistique. Une organisation ayant déjà enregistré
  une valeur pour cette clé garde sa ligne `parametres` orpheline en base (jamais nettoyée
  automatiquement, aucune donnée métier n'en dépendait).
- **Si `true` (défaut)** : rien ne change — un utilisateur qui a `logistique.approuver_reception`
  (`admin_entreprise` par défaut, ADR 0084) doit toujours cliquer explicitement « Approuver la réception » (`ReceptionValidationAdminController`
  / `Api\Backoffice\Logistique\ValidationAdminController::handleAccord()`).
- **Si `false`** : `TransfertLogistiqueService::avancerStatut()` — point d'entrée UNIQUE des
  transitions de statut, partagé par le contrôleur web (`TransfertStatutController`) et l'API
  mobile (`Api\Backoffice\Logistique\ValiderReceptionController`) — auto-approuve la réception dès
  la transition TRANSIT → RECEPTION : `validation_reception` passe directement à `'accord'`
  (`validated_by` laissé `null` pour distinguer cette auto-approbation d'une décision humaine) et
  `CommissionTriggerService::onTransfertReceptionEffectuee()` est invoqué immédiatement, dans la
  même transaction que l'entrée de stock destination. Le bouton « Approuver la réception »
  disparaît alors de lui-même côté UI (condition déjà existante :
  `transfert.validation_reception !== 'accord'`), sans changement de `Logistique/Show.vue`.
- **Sans effet sous `CHARGEMENT_VALIDE`** : `onTransfertReceptionEffectuee()` y reste un no-op (la
  commission est déjà née au départ) — ce paramètre ne fait que sauter l'étape manuelle
  d'approbation, il ne modifie jamais QUAND ni QUOI la commission calcule (aucune règle de calcul
  touchée).
- **Idempotence inchangée** : que l'accord soit automatique ou manuel, la génération reste portée
  par `CommissionEnveloppeGenerator` (contrainte unique sur `source_id` + vérification d'existence)
  — un accord manuel rejoué après une auto-approbation ne crée jamais de seconde enveloppe.
- Tests : `tests/Feature/CommissionTriggerLogistiqueTest.php` (section « Approbation admin
  optionnelle »), `tests/Feature/Settings/LogistiqueParametrageTest.php` (persistance du
  paramètre — déplacé de `VenteParametrageTest.php` avec le contrôleur le même jour).

## Approbation admin de la réception — dérogation par site (ajouté le 07/09/2026, même jour)

`Parametre::isApprobationReceptionLogistiqueObligatoire()` (ci-dessus) n'est plus qu'un DÉFAUT
organisation : un site peut désormais s'en écarter individuellement.

- **Nouvelle colonne** : `sites.approbation_reception_logistique_obligatoire` (booléen NULLABLE,
  migration `2026_09_07_150000_add_approbation_reception_logistique_to_sites_table`). `null` =
  aucune dérogation, hérite du réglage organisation ; `true`/`false` = dérogation explicite de CE
  site. Même architecture que `Vehicule::derogation_impayes_autorisee`/`seuil_derogation_impayes`
  et son symétrique `Client` (cf. `SolvabiliteService::resoudrePlafondVehicule()`/
  `resoudrePlafondClient()`), mais SANS second flag "dérogation activée" à côté : un booléen
  nullable n'a pas l'ambiguïté d'un entier (`0` vs "jamais configuré"), `null` suffit seul à
  distinguer les deux cas.
- **Résolution** : `Site::approbationReceptionObligatoireEffective()` — dérogation du site si non
  null, sinon `Parametre::isApprobationReceptionLogistiqueObligatoire()`. Le site déterminant est
  le **SITE DESTINATION** du transfert (`TransfertLogistique::site_destination_id`) — c'est là que
  la réception a physiquement lieu, cohérent avec `TransfertLogistiqueService::
  approbationReceptionObligatoire()`, seul point d'appel (même hook, même transition TRANSIT →
  RECEPTION que ci-dessus — aucun second point de lecture ajouté).
- **UX** : tableau récapitulatif dans `Paramètres > Logistique` (carte « Dérogation par site »,
  `resources/js/pages/settings/Logistique.vue`) — un menu déroulant par site (Hérite / Obligatoire
  / Non requise), chaque ligne s'enregistrant indépendamment (`PATCH settings/logistique/sites/
  {site}`, `LogistiqueParametrageController::updateSite()`). Choisi plutôt qu'un champ sur la
  fiche Site (`SiteController`, pattern véhicule/client) : le nombre de sites d'une organisation
  reste en pratique bien plus restreint que son nombre de véhicules/clients, une vue d'ensemble
  éditable en un seul écran est donc plus praticable ici qu'une dérogation configurée site par
  site sur des fiches séparées.
- **Isolation multi-tenant** : `updateSite()` vérifie explicitement `site->organization_id ===
  auth()->user()->organization_id` avant toute écriture — `{site}` est lié par route sans scope
  organisation implicite (contrairement à `update()`, qui n'agit que sur l'organisation de
  l'acteur courant).
- **Non-rétroactivité inchangée** : la dérogation du site, comme le paramètre organisation, n'est
  lue qu'au moment de la transition TRANSIT → RECEPTION — la modifier après coup n'a jamais
  d'effet sur un transfert déjà réceptionné en attente d'approbation (le bouton « Approuver la
  réception » reste disponible pour lui, exactement comme pour un changement du paramètre
  organisation).
- Sites d'une organisation n'ayant jamais configuré de dérogation : colonne `null` pour tous
  (migration additive, aucun backfill) — comportement strictement identique à avant cette
  fonctionnalité.
- Tests : `tests/Feature/CommissionTriggerLogistiqueTest.php` (section « Dérogation par site »),
  `tests/Feature/Settings/LogistiqueParametrageTest.php` (exposition des sites, `updateSite()`,
  isolation multi-tenant).

## Activation des commissions par site — cible SITE uniquement (ajouté le 13/09/2026)

Un site peut désormais être explicitement exclu de la génération de commission, sans passer par
son `statut` opérationnel (active/inactive/suspendue, qui régit d'autres flux et n'était jusqu'ici
câblé nulle part côté commission).

- **COMM-013** — Nouvelle colonne `sites.commissions_active` (booléen **NON nullable**, défaut
  `true` — contrairement à `approbation_reception_logistique_obligatoire`, ce flag n'hérite d'aucun
  réglage organisation, c'est un interrupteur direct par site, migration
  `2026_09_13_180000_add_commissions_active_to_sites_table`). Résolu par
  `Site::commissionsActives()`.
  - **Portée volontairement limitée à la cible `CommissionCibleType::CODE_SITE`** (décision produit
    du 13/09/2026) : quand `commissions_active = false`, seule la part du site lui-même n'est plus
    générée. Les cibles `CODE_EQUIPE_LIVRAISON`/`CODE_PROPRIETAIRE`/`CODE_CONSULTANT` de la même
    opération continuent de générer normalement — ce réglage ne prive jamais un livreur, un
    propriétaire de véhicule ou un consultant d'une commission à laquelle il a droit pour son
    propre travail, indépendant du site où l'opération a eu lieu.
  - **Point de contrôle unique** : `CommissionEnveloppeGenerator::genererDepuisContexte()`, au
    moment de la construction de la liste des cibles candidates (`$cibles`) — `CODE_SITE` n'est
    ajoutée que si `$ctx->site && $ctx->site->commissionsActives()`. Un site désactivé est donc
    traité EXACTEMENT comme un site absent : la cible n'est jamais tentée, jamais un `$erreurs`,
    jamais `CommissionGenerationStatut::PARTIEL`. Aucun autre point de génération n'existe dans le
    code (moteur unique, cf. tête de ce document) — impossible à contourner via un contrôleur/API.
  - **Correctif (13/09/2026, même jour, découvert en test manuel)** — la première version plaçait
    ce contrôle DANS le bloc `CODE_SITE`, comme une résolution ratée (`$erreurs[] = "commissions
    désactivées..."; continue`), sur le même modèle que le consultant inactif (COMM-010). Erreur de
    conception : `CommandeVente::commissionsPretesPourCloture()` n'autorise la clôture que sous
    `CommissionGenerationStatut::SUCCES`, jamais `PARTIEL` — un site désactivé étant une
    configuration délibérée et **permanente** (contrairement à un consultant inactif, anomalie
    ponctuelle destinée à être corrigée), chaque commande de ce site restait indéfiniment bloquée
    « à régulariser », avec un bouton « Relancer la génération » voué à échouer pour toujours tant
    que le site restait désactivé. Corrigé en excluant `CODE_SITE` de `$cibles` dès le départ plutôt
    qu'en la faisant échouer — même traitement que « site absent », qui suivait déjà cette
    mécanique. Aucune commande affectée par le bug n'a besoin de correction manuelle : un nouveau
    « Relancer la génération » après ce correctif régularise normalement (nouvelle tentative
    `SUCCES`, plus aucune part SITE, clôture débloquée).
  - **S'applique à tous les processus qui commissionnent la cible SITE** (Vente, Transfert
    grossiste, Distribution client) sans duplication de logique, puisqu'ils partagent tous le même
    `genererDepuisContexte()`. Sans effet sur un transfert logistique interne, qui ne commissionne
    déjà jamais la cible SITE (COMM-011, inchangé).
  - **Non-rétroactif** : une commission déjà générée avant la désactivation n'est jamais supprimée
    ni annulée — le réglage n'est lu qu'au moment de la génération, jamais après coup (même
    principe que la dérogation d'approbation logistique ci-dessus).
  - **Réactivation** : un site réactivé (`commissions_active = true`) recommence à générer sa part
    dès la prochaine opération déclenchante — rien à rejouer manuellement pour les opérations
    passées pendant qu'il était désactivé (elles restent définitivement sans part SITE, aucune
    régularisation automatique).
  - **UI** : champ sur la fiche Site (`Sites/Create.vue`, `Sites/Edit.vue` via
    `SiteForm.vue` — composant `Switch`, même composant que la dérogation impayés véhicule/client),
    affiché en lecture sur `Sites/Show.vue` (ligne « Commissions », `StatusDot`). Choisi directement
    sur la fiche Site (pattern véhicule/client), à la différence de
    la dérogation d'approbation logistique ci-dessus qui centralise ses réglages dans `Paramètres >
    Logistique` — ici il n'y a pas de réglage organisation par défaut à faire apparaître en regard,
    donc pas la même justification à un tableau récapitulatif centralisé.
  - Validation : `commissions_active` optionnel (`sometimes|boolean`) sur `StoreSiteController`/
    `UpdateSiteController` — omis, le site créé garde le défaut `true` (colonne), et un update sans
    ce champ laisse la valeur existante inchangée.
- Tests : `tests/Feature/CommissionEnveloppeGeneratorSiteTest.php` (site désactivé → aucune
  enveloppe SITE générée, autres cibles inchangées ; réactivation ; non-rétroactivité sur une
  enveloppe déjà générée), `tests/Feature/SiteTest.php` (persistance du champ via
  `StoreSiteController`/`UpdateSiteController`), `tests/e2e/site-flow.spec.ts` (toggle visible et
  fonctionnel sur le formulaire).

## Retour de livraison avant encaissement — commission réajustée (23/09/2026)

Cf. [retour-commande.md](retour-commande.md) et [ADR 0003](adr/0003-retour-de-livraison-avant-encaissement.md).

- **COMM-014** — La commission d'une **vente standard** (sans réception explicite) est calculée sur la
  **quantité facturée** : la quantité chargée **nette des retours de livraison**
  (`CommandeVenteLigne::quantite_nette_chargee = quantite_chargee − quantite_retournee`, lue par
  `CommissionEnveloppeGenerator::contexteDepuisCommandeVente()`). Elle est identique à
  `quantite_chargee` tant qu'aucun retour n'a eu lieu.
  - **Révise** la règle antérieure « quantités chargées figées, jamais recalculées plus tard » : un
    **retour de livraison avant encaissement** réajuste la commission
    (`CommissionTriggerService::onRetourEnregistre()`). Aucun autre événement ne recalcule une
    commission déjà générée : un paramètre d'organisation modifié, un écart constaté ailleurs ou une
    modification ultérieure du barème restent **non rétroactifs** (COMM-013, principe inchangé).
  - **Retour partiel** : les enveloppes `creee` de la commande sont supprimées puis régénérées sur les
    quantités nettes (mêmes barèmes, partage Livreur, cibles Site/Consultant), **avec leur date de gain
    d'origine** — donc le barème en vigueur à cette date (garanti depuis COMM-017 : avant le
    24/09/2026, un barème remplacé depuis n'était plus retrouvé et la cible tombait à 0) et la même
    période de paiement. Une nouvelle
    tentative de génération est tracée (`commission_generation_attempts`, `declenchee_par = systeme`).
  - **Retour total** : parts et enveloppes `annulee`, sans régénération (une part déjà payée n'est
    jamais reprise — elle ne peut pas exister ici, voir le garde-fou).
  - **Aucune commission encore générée** (déclencheur `FACTURE_ENCAISSEE`, ou génération en échec) :
    rien à réajuster ; la génération à venir (encaissement complet, ou « Relancer la génération »)
    utilise déjà la quantité nette.
  - **Garde-fou** : le retour est refusé si une part de la commande est sortie de `creee`, a un montant
    ajusté, est validée ou a un montant versé
    (`CommissionTriggerService::raisonCommissionsNonRegularisables()`).
  - **Ne concerne pas** les commandes à réception explicite (COMM-004 : commission sur `quantite_livree`
    à la validation de réception) ni les transferts logistiques (COMM-007/008 : montant figé au
    déclencheur, écart de réception jamais rétroactif).
- Tests : `tests/Feature/CommandeVenteRetourTest.php` (recalcul sur 7 packs après retour de 3 sur 10 ;
  date de gain conservée ; retour total → `annulee` ; retour refusé si commission validée/ajustée ;
  déclencheur `FACTURE_ENCAISSEE`).

## Suppression de l'encaissement déclencheur — commissions annulées (incident du 26/08/2026)

- **Règle** : sous le déclencheur `FACTURE_ENCAISSEE`, supprimer un encaissement qui fait repasser la
  facture sous `payee` retire le fait générateur de la commission.
  `FactureVente::recalculStatut()` appelle alors `CommissionTriggerService::onFactureVenteEncaissementRetire()`
  (symétrique de `onFactureVenteEncaissee()`), qui passe en `annulee` toutes les enveloppes et parts de
  la commande **non encore payées**. Elles restent listées pour la traçabilité, mais ne sont plus
  payables. Une part déjà `paye` n'est jamais reprise.
- **Sans effet** sous `CHARGEMENT_VALIDE` (commission indépendante de l'encaissement) et pour les
  commandes à réception explicite.
- **Suppression** d'un encaissement : permission `ventes.annuler_exceptionnel` exigée depuis le
  24/09/2026 (`Ventes\DestroyEncaissementVenteController`).
- Tests : `CommissionTriggerVenteTest::test_facture_encaissee_suppression_de_lencaissement_declencheur_devrait_invalider_la_commission`
  (Feature), `tests/e2e/commissions/commission-regression-encaissement-supprime.spec.ts` (E2E).

## Changement de barème Livreur et partage d'équipe — lot 1 (24/09/2026)

Cf. [ADR 0006](adr/0006-partage-livreur-conforme-et-regularisation.md). Contexte : un changement de
barème Livreur (ex. 800 → 1 000 GNF/pack) laissait les partages d'équipe à 800 ; la commande était
acceptée, la cible Livreur échouait à la génération (PARTIEL) et « Relancer » ne pouvait jamais la
rattraper.

- **COMM-015 — Partage conforme obligatoire, bloquant avant l'opération.** Pour chaque catégorie
  **présente dans l'opération** dont le barème Livreur est positif, le partage de l'équipe du
  véhicule doit être conforme : somme **exactement** égale au barème en vigueur, et **chaque membre
  actif** de l'équipe (livreur `is_active`) a une ligne — **0 GNF est une ligne valide**, seule
  l'absence de ligne est refusée. Barème à 0 ou absent : rien n'est exigé.
  - Juge unique : `CommissionPartageLivraisonValidator::valider($membres, $bareme, $membresRequis)`,
    appelé via `CommissionPartageLivraisonCategorieChecker::nonConformites()` — message unique
    `libelleNonConformite()` (catégorie, barème, total configuré, écart, membres sans part).
  - Appliqué à : création/modification de commande (`vehicule_id`), création de transfert
    logistique, **enregistrement de l'équipe** (`EquipeLivraisonController::store()/update()/transferer()`,
    y compris un membre tout juste ajouté — HTTP 422). Le véhicule reste sélectionnable : seule la
    commande qui contient une catégorie non conforme est refusée. Aperçu dans le formulaire de
    création (`GET ventes/check-partage-commission`, même contrôle, purement informatif).
  - La génération elle-même ne vérifie que ce qui détermine les montants (somme exacte) : un
    membre sans ligne n'y change rien, la génération ne doit jamais échouer pour une raison sans
    effet financier.
  - Fiche véhicule : « fait » / « à faire » suit exactement la même règle.
  - Liste des véhicules (25/09/2026) : colonne « Partages » — un état par processus exercé par le
    véhicule (Vente, Logistique, Grossiste) : Fait, À faire, Sans équipe (barème Livreur positif
    mais aucune équipe), Non requis (aucun barème Livreur positif) ; un processus que l'usage du
    véhicule n'exerce pas n'est pas affiché. Filtre « Partages commission » (au moins un à faire /
    tous faits). Calcul groupé : `PartageConformiteVehiculesService`, même juge que la commande.
    Liste paginée (12/11/2026) : états calculés pour les 20 véhicules affichés, ou pour tous quand
    le filtre « Partages commission » est actif (cf. docs/filters.md).
    Barèmes Livreur (11/11/2026) : lus en une seule requête pour tous les processus
    (`ReglesCommissionPrechargees`), puis résolus en mémoire avec les mêmes filtres, le même ordre
    et la même cascade que `CommissionRegleResolver` — aucune règle ne change ; si deux règles du
    niveau décisif sont à égalité de date d'effet et de création, le résolveur SQL tranche.
- **COMM-016 — Contrôle de sécurité au chargement.** `AvancerStatutVenteController` rejoue le même
  contrôle avant CHARGEMENT_EN_COURS → LIVRAISON_EN_COURS (erreur `partage_commission`), sur les
  seules catégories réellement chargées (> 0) et les instantanés figés de la commande
  (`nature_operation`, `commission_eligible_snapshot`, `mode_remise_grossiste`). **Jamais à
  l'encaissement** : un défaut de configuration de commission ne bloque jamais l'argent du client
  (sous le déclencheur `FACTURE_ENCAISSEE`, un PARTIEL reste donc possible si le partage change
  entre chargement et encaissement — régularisable par COMM-018).
- **COMM-017 — Barème résolu par date, même remplacé (R1).** `CommissionRegleResolver` applique une
  règle `remplacee` sur sa propre fenêtre `[effective_from, effective_to]` (comparaison par jour,
  `whereDate`) ; seul un `brouillon` n'est jamais applicable. Corrige la régénération à une date
  passée (retour partiel COMM-014, relance, réception logistique validée après coup), qui résolvait
  auparavant **0** dès que le barème avait changé depuis.
- **COMM-018 — Régularisation d'une génération PARTIELLE (R3 + option A).**
  - « Relancer la génération » sur une opération dont la **dernière tentative est PARTIEL** génère
    **uniquement les cibles sans enveloppe** (clé `cible_type`, et `consultant:{id}` pour le
    Consultant), à la **date de gain d'origine** (celle des enveloppes existantes) : barème et
    partage résolus à cette date, jamais la configuration du jour. Aucune enveloppe existante n'est
    recréée ni modifiée ; seules les parts créées sont notifiées ; la période couvrant la date est
    recalculée si elle est encore calculable. Tentative finale `succes` si plus rien ne manque.
  - Pas de complétion (no-op, comme avant) si la dernière tentative est `succes`, ou si une
    enveloppe de l'opération est `annulee` (retour total, annulation).
  - Cible manquante dont la **période de paiement de son type** (livreur, propriétaire, site,
    consultant) couvrant la date d'origine est **clôturée** : non créée, reste à régulariser avec
    un motif explicite (référence de la période).
  - **Révisé le 30/09/2026** (auparavant : refusée aussi sur une période seulement validée, ce qui
    rendait irrégularisable toute part manquante d'une période déjà payée). Période **validée**,
    même déjà payée : la part est créée à sa date d'origine, la période est rouverte
    automatiquement et la part va sur une **fiche complémentaire** (ADR 0010, point 4) — la fiche
    déjà payée reste intacte. Une part Livreur doit ensuite être validée ; la période repasse
    « Validée » dès que toutes ses commissions le sont, et la fiche complémentaire devient
    payable.
  - **Option A — date d'effet d'une correction de partage.** Quand une nouvelle version de partage
    remplace une version **non conforme au barème en vigueur** (somme ≠ barème), elle prend effet à
    la **date d'effet de ce barème** (jamais avant le début de la version remplacée, qui est bornée
    à cette date) — `CommissionPartageLivraisonCategorieChecker::dateEffetNouvelleVersion()`. Une
    vente PARTIELLE née entre ces deux dates retrouve ainsi une configuration valide à sa date
    d'origine. Dans tous les autres cas (version conforme remplacée par choix, première
    configuration, barème à 0, simple ajout d'un membre) : effet immédiat, comme avant — un
    historique conforme n'est jamais réécrit.
  - Une relance après échec total (`erreur`, aucune enveloppe) garde son comportement antérieur :
    génération complète à la date du jour.
- **Diagnostic pré-déploiement** : `php artisan commissions:diagnostiquer-partages
  [--organization=…] [--csv=fichier.csv]` liste, en lecture seule, chaque équipe/processus/catégorie
  non conforme (même juge que la commande) — à exécuter avant la mise en production de COMM-015
  pour corriger les équipes à l'avance.
- Tests : `tests/Feature/CommissionPartageLivreurConformiteTest.php`,
  `tests/Unit/CommissionPartageLivraisonValidatorTest.php`, `tests/Unit/CommissionRegleResolverTest.php`.

## Changement de barème Livreur — brouillon, reconfiguration groupée, publication (lot 2, 25/09/2026)

Cf. [ADR 0006](adr/0006-partage-livreur-conforme-et-regularisation.md).

- **COMM-019 — Un barème qui rend des partages non conformes n'est jamais appliqué directement.**
  À l'enregistrement de Paramètres → Commissions (`CommissionRegleController::storeConfiguration()`
  → `ReconfigurationPartagesService::enregistrerConfiguration()`) :
  - aucune (équipe, catégorie) concernée → configuration appliquée tout de suite (comportement
    historique, `CommissionBaremeConfigurationService::appliquer()`) ;
  - sinon → versée dans le **brouillon** du processus (`commission_bareme_brouillons`, un seul en
    cours par organisation et processus) ; barème et partages en vigueur restent ceux des commandes
    et de la génération. Pendant un brouillon, l'écran Paramètres affiche SA configuration (bandeau
    « Nouveau barème en préparation ») et toute nouvelle saisie s'y ajoute.
  - Aperçu avant confirmation : `POST settings/commissions/impact` (nombre de partages et d'équipes
    concernés, par catégorie), sans écriture.
- **Équipe concernée** : barème Livreur que le brouillon appliquerait au type de son véhicule > 0,
  **différent** du barème en vigueur, et partage réel non conforme à ce nouveau barème (même juge
  que COMM-015 : somme exacte + chaque membre actif). Une catégorie inchangée n'est jamais
  concernée (ses éventuels partages déjà non conformes relèvent de COMM-015 et du diagnostic).
  Seules les équipes actives dont le véhicule exerce le processus sont examinées.
- **Équipe à un seul livreur actif (25/09/2026)** : aucune répartition à décider — sa part est
  alignée **automatiquement** sur le nouveau barème (nouvelle version de partage, même date d'effet
  que le barème), au moment où le barème est appliqué (directement, ou à la publication du
  brouillon). Elle n'apparaît jamais dans la grille et ne déclenche jamais, seule, un brouillon ;
  l'aperçu l'annonce (« N équipe(s) n'ont qu'un seul livreur… »). Un membre désactivé n'est pas
  compté. Les équipes à **plusieurs** livreurs actifs gardent un partage explicite obligatoire
  (grille, proposition jamais appliquée seule). **Exception (21/10/2026, ADR 0035)** : une équipe
  dont le véhicule a un parrain n'est jamais alignée automatiquement, même avec un seul livreur et
  une part de parrain à 0 GNF — elle passe par la grille, le parrain y étant un membre requis.
  - **Équipes examinées** : toute équipe rattachée à un véhicule, **quel que soit
    `equipes_livraison.is_active`** (drapeau lu seulement par le contrôle des distributions, jamais
    par la vente, COMM-015 ni la génération). Correctif du 25/09/2026 : filtrer sur ce drapeau
    excluait des équipes en service (76 sur 78 en base de dev) — le compteur annonçait 2 équipes et
    seules ces 2 étaient ajustées.
  - **Signalées, jamais ajustées ni bloquantes** : équipe **sans** livreur actif (non conforme,
    refusée à la commande) ; véhicule **inactif** à plusieurs livreurs (partage à revoir avant sa
    remise en service, refusé à la commande tant qu'il n'est pas corrigé). L'aperçu les compte.
  - Tous les compteurs de l'aperçu (en équipes) et toutes les écritures viennent du même calcul
    (`ReconfigurationPartagesService::analyser()`).
  - **Rattrapage** d'un barème appliqué avant cette règle :
    `php artisan commissions:diagnostiquer-partages --aligner-livreur-unique` (seule option qui
    écrit) aligne les équipes à un seul livreur actif restées non conformes, en version datée selon
    l'option A ; les équipes à plusieurs livreurs ne sont jamais modifiées. **Idempotente** : une
    équipe alignée devient conforme, une seconde exécution ne crée aucune version. Chaque
    (équipe, processus, catégorie) est écrite dans sa propre transaction.
  - **Procédure recommandée** : 1) diagnostic sans option (lecture seule, résumé : équipes
    analysées, conformes, non conformes dont sans membre actif / plusieurs membres / un seul membre
    alignable) ; 2) `--aligner-livreur-unique` ; 3) nouveau diagnostic pour vérifier qu'il ne reste
    plus d'équipe à un seul membre non conforme ; 4) corriger les équipes à plusieurs membres (fiche
    véhicule ou grille lors du prochain changement de barème).
- **Membres exigés** (précision du 25/09/2026) : tout membre de l'équipe — chauffeur **et**
  convoyeur (`equipe_livreurs.role`) — dont le livreur est actif doit avoir une ligne (0 GNF
  accepté). Une équipe **sans aucun membre actif** est non conforme dès qu'un barème Livreur positif
  s'applique, même si d'anciennes lignes (livreurs désactivés) totalisent le barème.
- **Reconfiguration groupée** (`settings/commissions/brouillons/{id}`, page
  `settings/CommissionRegles/Reconfiguration.vue`) : une ligne par membre, groupée par
  (véhicule, catégorie), avec rôle, montant actuel, nouveau montant éditable, proposition, total /
  barème et écart en temps réel ; clavier type tableur (Entrée/↓/↑), collage d'une colonne copiée
  depuis un tableur, sélection multiple, « Proposer (proportionnel) », « Appliquer par rôle »
  (chauffeur/convoyeur), « Recopier la première », annulation ; filtres `DataFilters`
  (statut, recherche, catégorie, agence, type de véhicule). Les saisies non enregistrées survivent
  aux filtres et aux pages (filtrage et pagination côté navigateur, seules les équipes concernées
  sont chargées).
  - **Proposition** : proportionnelle au partage réel, arrondie au GNF inférieur, reliquat au
    premier chauffeur (à défaut au premier membre) ; aucune proposition sans partage réel (total 0).
    Jamais appliquée sans action explicite, jamais enregistrée sans « Enregistrer ».
  - **Enregistrement** (`PUT …/partages`) **atomique** : une seule saisie non conforme (somme,
    membre actif sans part, livreur hors équipe, équipe plus concernée) → rien n'est enregistré,
    erreur rendue par (véhicule, catégorie). Les parts préparées (`commission_bareme_brouillon_partages`)
    portent une empreinte de l'équipe (membres actifs + partage réel).
- **Publication** (`POST …/publier`) — **une transaction** : barème appliqué et partages versionnés
  (`PartageLivraisonVersionService`) **à la même date d'effet (aujourd'hui)**, ou rien. Refusée si :
  une (équipe, catégorie) concernée n'est pas « conforme » (non préparée, somme fausse, membre sans
  part) ; l'équipe a changé depuis la préparation (statut « à revalider » : composition ou partage
  réel modifiés par le formulaire normal, qui reste utilisable pendant un brouillon et se valide
  contre le barème en vigueur) ; ou les règles actives ont changé par un autre chemin depuis la
  préparation (empreinte `regles_signature`). Les commissions déjà générées ne changent jamais.
- **Abandon** (`DELETE …`) : barème en vigueur inchangé, brouillon conservé en statut `abandonne`.
- **Autorisations** : consulter `parametres.read` ; préparer des partages `equipes-livraison.update` ;
  publier `parametres.update` ET `equipes-livraison.update` ; abandonner `parametres.update`. Les
  boutons de Paramètres → Commissions (ajouter, modifier, retirer, enregistrer) ne sont affichés
  qu'avec `parametres.update`.
- Tests : `tests/Feature/ReconfigurationPartagesTest.php`, E2E
  `tests/e2e/commissions/reconfiguration-partages.spec.ts` (fixture e2e-only
  `POST e2e/fixtures/partages-livreur`).

## Badge « Statut » de l'écran Commissions des livreurs après « Valider » (corrigé le 27/09/2026)

- Le bouton **Valider** d'une ligne pré-valide les parts encore `CREEE` (`validated_at`) sans
  toucher leur statut : elles ne deviennent payables (`IMPAYE`) qu'à la validation de la période de
  paiement.
- Bug corrigé : un livreur dont toutes les parts sont encore `CREEE` n'a pas de période résolue, et
  `CommissionStatusResolver` renvoyait toujours « À valider » dans ce cas, même après le clic sur
  Valider (bouton disparu, badge inchangé).
- Règle actuelle : sans période résolue, le statut de validation est lu sur les parts `CREEE` du
  livreur (`CommissionAdjustmentService::statutValidationPourParts`). Si toutes sont pré-validées,
  le badge affiche **« Validée — période en attente »** (point bleu, `repartition_validee`), sinon
  « À valider ». Toujours non payable (`can_pay = false`). S'applique à la liste et à la fiche du livreur.
- Le filtre Statut « À valider » (`statut=creee`) reste basé sur le statut brut `CREEE` : il liste aussi
  les lignes déjà pré-validées en attente de période.
- Tests : `tests/Unit/CommissionStatusResolverTest.php`,
  `tests/Feature/Comptabilite/CommissionValidationDirecteTest.php`.

## Détail d'une période livreur/propriétaire — validation directe et en masse des véhicules (27/09/2026)

- Deux niveaux de validation distincts, désormais nommés sans ambiguïté sur l'écran
  Comptabilité > Périodes > détail :
  - **Valider** (ligne) / **Valider les véhicules (N)** (sélection multiple, case à cocher en
    première colonne) : valide toutes les parts (vente + logistique) du ou des véhicules
    (`validated_at`), exactement comme « Valider le véhicule » de l'écran d'ajustement. Quand la
    dernière commission de la période est validée, la période passe elle-même à « Validée »
    (validation automatique, ADR 0008).
  - **Valider la période** (en-tête, anciennement « Valider la période de paiement ») : fait passer la
    période `CALCULEE → VALIDEE`, fige les montants et rend les commissions payables. Toujours
    refusée tant qu'une part n'est pas validée ou qu'un véhicule n'est pas équilibré. Depuis
    l'ADR 0008, rarement nécessaire : la période se valide seule dès que tout est validé.
- « Ajuster » reste l'action séparée des cas de correction (absence, remplaçant, redistribution).
  Un véhicule non équilibré (reste à répartir) ne peut pas être validé directement : bouton et
  case désactivés, refus garanti côté backend.
- Validation en masse : `POST comptabilite/periodes/{periode}/ajustements/valider-vehicules`
  (`CommissionAjustementController::validerVehicules`). Chaque véhicule est traité
  indépendamment : un véhicule déséquilibré est refusé et listé dans le message, sans bloquer les
  autres. Une entrée d'audit par véhicule validé.
- Seule une période `CALCULEE` accepte la validation de véhicules — vérifié aussi dans le
  contrôleur (et plus seulement par la policy `ajuster`), car le super administrateur court-circuite
  les policies (`Gate::before`). Même garde ajoutée sur `validerVehicule`.
- **Ajustement (07/11/2026)** : même garde sur toutes les actions d'ajustement liées à une période
  (écran d'ajustement d'un véhicule → 403 ; `ajusterGroupe`, `ajusterMultiple`, `absenceGroupe`,
  `remplacant`, `validerLot` → refus avec message). Avant, le super administrateur voyait encore
  « Ajuster » sur une période validée et pouvait y modifier des montants. `can.ajuster` de
  `PaiementPeriodeController::show()` exige désormais aussi une période calculée.
- Visibilité : cases et boutons affichés uniquement si `can.ajuster` et période calculée ; seules
  les lignes « À vérifier » / « À revérifier » équilibrées sont sélectionnables.
- Tests : `tests/Feature/Comptabilite/CommissionAjustementVenteTest.php`
  (`valider_vehicules_en_masse_*`, `ajuster_une_periode_validee_est_refuse_meme_pour_le_super_admin`).

### Validation d'une grande sélection (01/11/2026)

Aucune règle de validation ne change : seule la façon d'exécuter une grande sélection change.

- **Cause corrigée** : une ligne de Comptabilité > Commissions regroupe toutes les parts à valider
  d'un livreur. Une sélection de 30 lignes peut donc porter plusieurs centaines de parts, et chacune
  coûtait 3 requêtes, puis chaque période concernée rechargeait toutes ses parts. Le serveur coupait
  la requête avant la fin. Mesure sur 450 parts : 1 444 requêtes avant, 92 après.
- **Serveur** : `CommissionAdjustmentService::validerLotCombine()` valide vente et logistique en une
  seule transaction, en SQL groupé, puis traite une seule fois les périodes concernées. Le contrôle
  « période complète » compte en SQL (`nombrePartsNonValidees()`, `periodeADesCommissions()`) sans
  recharger la période. `updated_at` reste inchangé, donc pas de recalcul des fiches.
- **Écran Commissions** : la sélection part en lots successifs de 200 parts (plafond serveur :
  `CommissionAjustementController::VALIDATION_LOT_MAX`, 500), avec progression sur le bouton. Au
  premier échec, l'envoi s'arrête, les lots passés restent validés et un message l'indique. Fermer la
  page arrête aussi l'envoi, avec le même résultat. Relancer ne traite que le reste : une part déjà
  validée garde son validateur d'origine, et n'ajoute rien à l'historique du bénéficiaire.
- **Reprise** : vente et logistique d'un même lot sont validées ensemble ou pas du tout. Le traitement
  de la période vient ensuite, hors de cette transaction : s'il échoue, les parts restent validées et
  renvoyer le lot termine la période. Si plus aucune part n'est à valider sur l'écran, le bouton
  « Valider la période de paiement » prend le relais.
- **Détail d'une période** : « Valider les véhicules » reste une seule requête, qui bénéficie du
  même traitement groupé. Vente et logistique ne peuvent plus être validées à moitié.
- **`valider-lot`** : le droit sur la période ne suffit pas. Chaque part reçue doit appartenir à
  l'organisation de l'utilisateur et figurer sur les fiches de cette période, sinon tout le lot est
  refusé (403). Même plafond de 500 parts.
- **Mesure sur 2 400 parts, 150 fiches (SQLite local, à confirmer sur MySQL)** : 58 requêtes par lot, et
  3 102 pour le dernier lot, celui qui valide la période. Ce surcoût vient surtout de la comptabilisation
  des fiches (environ 20 requêtes par fiche).
- Pas de file d'attente : l'hébergement mutualisé n'offre pas de worker permanent
  (`DEPLOY-HOSTINGER-CICD.md`) et un lot reste assez court pour une requête web. Si le dernier lot
  dépassait le délai du serveur, c'est la comptabilisation des fiches qu'il faudrait différer.
- Tests : `tests/Feature/Comptabilite/CommissionValidationMasseTest.php`,
  `resources/js/lib/__tests__/traiterParLots.spec.ts`.

### Bouton « Valider la période de paiement » après validation (27/09/2026)

- Visible pour qui a le droit de valider (policy `gererValidation` : administrateur de
  l'organisation), mais **désactivé** hors période `CALCULEE`, avec une infobulle :
  « Période déjà validée — aucune nouvelle commission à valider. » (ou « La période doit d'abord
  être calculée. » pour un brouillon). `PaiementPeriodeController::valider()` refuse aussi toute
  période non calculée, super administrateur compris (qui court-circuite la policy) : revalider
  réactiverait/recomptabiliserait sans rien intégrer de nouveau.
- **Commissions arrivées après la validation** : une commande encaissée tard mais datée dans une
  période déjà validée génère une commission qui ne figure sur aucune fiche (les fiches d'une
  période validée ne sont jamais recalculées, cf. `needsRecalcul`). Elle n'est donc jamais payée
  en l'état. `PeriodeCalculatorService::commissionsHorsFiches()` les détecte (même périmètre que
  le calcul livreur/propriétaire/site/consultant).
- **Traitement (ADR 0008, révisé le 30/09/2026 par ADR 0010 point 4)** : la période est
  **rouverte automatiquement** (repasse « Calculée », fiches non figées recalculées), **même si un
  paiement existe déjà** : une fiche figée (paiement reçu) n'est jamais recalculée, la commission
  tardive va sur une fiche complémentaire du bénéficiaire (ou sur sa propre fiche s'il n'en avait
  pas). Seules les fiches non figées dont le contenu change sont remplacées et voient leur pièce
  « fiche validée » contrepassée ; une fiche inchangée garde son identifiant et sa pièce (correctif
  du 12/11/2026). L'alerte
  orange (nombre, montant) ne subsiste que sur une période **clôturée** ou dont la réouverture a
  échoué (contrepassation impossible, journalisée).
- Une commission **annulée** portée par une fiche figée ne déclenche pas de réouverture (le
  recalcul ne pourrait pas la retirer) ; retour et annulation restent de toute façon refusés sur
  une période payée.
- **Dépenses validées après la validation** (révision du 03/11/2026) : même traitement.
  `PeriodeCalculatorService::depensesHorsFiches()` compte les dépenses validées datées dans la
  période, absentes de ses fiches, dont le bénéficiaire (ou, pour une dépense véhicule, son
  propriétaire actuel) a déjà une fiche dans la période et modifiées depuis `validated_at`. La
  période est rouverte, la dépense retenue (sur une fiche complémentaire reportée si la fiche est
  payée). Une dépense dévalidée encore portée par une fiche non figée rouvre aussi la période
  (`lignesObsoletes`). La dépense (dé)validée déclenche le traitement immédiatement
  (`DepenseObserver`, bénéficiaires livreur, propriétaire, véhicule, prestataire, parrain).
  Tests : `PaiementPeriodeTest::test_depense_*`.
- Tests : `tests/Feature/Comptabilite/PaiementPeriodeTest.php` (`test_bouton_valider_*`,
  `test_commission_arrivee_apres_validation_*`, `test_revalider_*`).

### Colonnes « Membres » et « Équipe » du détail de période (27/09/2026)

- **Membres** (`nb_membres`) : bénéficiaires ayant une commission sur la période pour ce véhicule.
- **Équipe** (`taille_equipe`) : nombre de membres de l'équipe **active** du véhicule
  (`EquipeLivraison` + `EquipeLivreur`), composition **actuelle** — l'équipe n'est pas historisée,
  un changement d'équipe après la période s'y reflète. `—` sans véhicule ou sans équipe active.
- Un écart (Équipe > Membres) signale un membre de l'équipe sans commission sur la période.
- Conteneur étroit (< 1000px) : la taille d'équipe passe sous le nom du véhicule.
- Test : `CommissionAjustementVenteTest::periode_show_distingue_la_taille_de_l_equipe_des_membres_commissionnes`.

### Filtre « État » du détail de période : choix multiple (18/10/2026)

- Le filtre **État** (drawer « Filtres ») accepte plusieurs valeurs : une ligne est affichée si
  son état fait partie de la sélection (ex. « À vérifier » + « À revérifier »). Véhicules
  (livreur/propriétaire) : `a_verifier`, `validee`, `a_reverifier`, `payee` ; bénéficiaires
  (autres types) : statut de la fiche.
- Paramètre `etat[]` ; une valeur unique `etat=…` (anciens liens) reste acceptée. Tout cocher
  revient à ne pas filtrer.
- Test : `CommissionAjustementVenteTest::periode_show_filtre_les_vehicules_sur_plusieurs_etats`.

### Cartes, « Déjà payé » et colonne Propriétaire du détail de période (09/10/2026)

- **Cartes (Reste à payer / Net à payer / Déjà payé)** : sans filtre, totaux des fiches de la
  période. **Avec un filtre actif** (état, livreur, propriétaire, type, véhicule, nombre de
  livreurs, bénéficiaire), elles additionnent les **lignes affichées** — remplace l'ancienne
  règle « totaux de la période conservés quel que soit le filtre », qui montrait par exemple
  39 M GNF pour un propriétaire dont les deux véhicules filtrés totalisaient 412 400 GNF. Le reste
  de toute la période reste rappelé sous la carte (`stats.reste_periode`).
  Véhicules : brut = `theorique`, net = `ajuste`, payé = `deja_paye`, reste = `reste`.
- **Déjà payé d'un véhicule** = somme des `montant_verse` de ses parts de commission (alimenté
  par l'allocation FIFO des paiements de fiche), et non plus le total payé de la fiche de chaque
  bénéficiaire : un propriétaire de plusieurs véhicules voyait sinon son paiement compté en
  entier sur chacun d'eux (reste à payer faussé à 0 dès un paiement partiel).
- **Colonne Propriétaire** : propriétaire **actuel** du véhicule (`nom_affichage` : raison sociale
  pour une entreprise) et son téléphone. Un changement de propriétaire après la période s'y
  reflète ; le bénéficiaire réellement payé reste celui de la fiche.
- Tests : `CommissionAjustementVenteTest::periode_show_deja_paye_par_vehicule_vient_des_parts_et_les_cartes_suivent_les_filtres`,
  `periode_show_affiche_le_proprietaire_du_vehicule_avec_son_telephone`,
  `periode_show_affiche_et_filtre_le_type_en_conservant_la_recherche`.

## Bouton « Payer » sur les écrans Commissions (27/09/2026)

Révise la règle antérieure « jamais de paiement depuis les écrans Commissions, uniquement via
Comptabilité > Fiches de paiement » : les liens de menu vers les fiches avaient été retirés
(16/06/2026), rendant le paiement inaccessible depuis l'interface.

- **Écrans concernés** : listes Livreurs, Propriétaires, Sites, Consultants
  (`Comptabilite/Commission*/Index`). Bouton **Payer** à côté du statut + entrée du menu ⋮.
- **Une seule chaîne de paiement** : le bouton ouvre le dialogue de paiement et **poste sur la fiche**
  de la période (`POST /comptabilite/fiches/{fiche}/paiements`, `PaiementFichePaiementController`),
  qui alloue le paiement aux `CommissionEnveloppePart` (`CommissionEnveloppePartAllocationService`).
  Aucun endpoint de paiement propre aux écrans Commissions.
- **Fiche retenue** (`FichePayableResolver`) : fiche du bénéficiaire (même `beneficiaire_type` :
  `livreur`, `proprietaire`, `site`, `prestataire`) dont la période est **validée**, avec un
  **reste à payer > 0**, chevauchant au moins une des périodes cochées sur l'écran, et que
  l'utilisateur peut payer (`PaiementFichePolicy::payer` : `comptabilite.payer` + agence de la
  fiche, sauf admin). Sans filtre de période, ou si plusieurs périodes chevauchent une fiche due,
  la **plus ancienne** fiche due est proposée ; les suivantes se paient une par une.
- **Pas de bouton** si : période non validée (À valider, Validée — période en attente, clôturée),
  reste à payer nul, aucune fiche générée pour la période, ou utilisateur sans droit.
- Le montant proposé est le **reste de la fiche** (plafond serveur `max:montant_restant`), la date
  de paiement est celle du jour.
- Les pages détail (fiche commission d'un livreur/propriétaire) restent sans paiement direct.
- Tests : `FichePayableResolverTest`, `CommissionEnveloppeFichePaymentTest::lecran_commission_*_expose_le_paiement_via_la_fiche_de_la_periode`,
  `sans_permission_payer_lecran_commission_vente_ne_propose_pas_payer`.

### Paiement = décaissement réel depuis un support de trésorerie (28/09/2026, ADR 0009)

Voir [ADR 0009](adr/0009-paiement-de-fiche-decaissement-tresorerie.md). S'applique à tout paiement de
fiche de commission (écrans Commissions et écran de la fiche, même point d'entrée).

- **Fiche salarié : jamais payable par la fiche** — refus serveur « Les salaires se paient depuis
  Comptabilité > Paiement salaire. », sans aucun effet, et pas de bouton Payer (fiche consultable et
  imprimable). La fiche salarié repose sur la même `PaieLigne` que le circuit Paie : la payer ici
  permettait un double paiement non comptabilisé.

- **D'où sort l'argent** : espèces → caisse dédiée active **du payeur** ; Mobile Money / virement /
  chèque → support actif choisi. Uniquement les moyens de **l'agence de la fiche** — ou du **site
  central de trésorerie** (ADR 0017) pour une fiche sans agence (consultant). Aucun site central →
  paiement bloqué.
- **Mêmes moyens et même fenêtre que l'encaissement** (`PaymentCard`, mode `decaissement`) : titre
  « Payer une commission livreur/propriétaire/site/consultant », Bénéficiaire, Période (« 16–30
  septembre 2026 (P2) »), Référence, Montant dû, Déjà payé, bloc « Reste à payer ». Solde disponible
  du moyen choisi affiché ; « Confirmer » désactivé s'il est insuffisant.
- **Solde insuffisant = refus serveur** sous verrou (`TresorerieDisponibiliteService::garantirSoldeSuffisant()`),
  message « Solde insuffisant : X GNF disponible dans « … » pour un paiement de Y GNF. » — aucun
  effet (ni paiement, ni allocation, ni écriture, ni notification). Depuis le 20/11/2026, le solde
  est relu hors de la transaction, après le verrou du support (ADR 0069, point 9) : deux sorties
  simultanées d'un même support ne peuvent plus passer toutes les deux sur un solde qui n'en couvre
  qu'une, et deux agences qui paient en même temps depuis le même compte comptable ne se bloquent
  pas.
- **Référence de transaction** obligatoire pour le Mobile Money seulement ; aucune référence en
  espèces, virement ou chèque (mêmes règles que l'encaissement, décision du 17/10/2026).
- **Comptabilité** : crédit du compte du support débité ; paiements antérieurs non reclassés.
- Code : `DecaissementFicheResolver`, `PaiementFichePaiementController::store()`,
  `FicheComptabilisationService::comptabiliserPaiementFiche()`, `usePaiementFiche`.
- Tests : `PaiementFicheDecaissementTest` (espèces, Mobile Money, virement, solde insuffisant sans
  effet, relecture du solde, autre agence, référence, espèces sans caisse, autre organisation, siège
  principal, absence de siège), `PaymentCard.spec.ts` (bloc « décaissement »).

### Paiement groupé — « Marquer comme payés » (19/11/2026, ADR 0068)

Voir [ADR 0068](adr/0068-paiement-groupe-des-fiches-de-commission.md). Pour les bénéficiaires payés
hors de l'application (dépôts Orange Money le plus souvent) : la comptabilité fait les paiements, puis
marque tous les bénéficiaires payés en une fois au lieu de les payer un par un. Le paiement groupé est
le miroir du bouton Payer : mêmes moyens, mêmes contrôles, même enregistrement et même écriture
comptable pour chaque fiche.

- **Écran** : Commissions des livreurs. Une ligne se coche si elle a des parts à valider **ou** une
  fiche due que l'utilisateur peut payer (mêmes conditions que le bouton Payer). La barre de
  sélection affiche **Marquer comme payés (n)** pour les lignes payables et **Valider la sélection**
  pour les lignes à valider.
- **Fenêtre** : nombre de bénéficiaires et total, mode de paiement, date de paiement (aujourd'hui par défaut, jamais dans le futur), référence
  commune, puis une ligne par bénéficiaire (période, reste à payer, référence propre facultative).
  Confirmer est désactivé si le solde ne couvre pas le total ou s'il manque une référence exigée.
- **Modes de paiement** : la même liste que le bouton Payer, avec le solde disponible de chaque
  compte :
  - **Espèces** : la caisse dédiée de l'utilisateur dans l'agence qui paie ; indisponible sans caisse
    active.
  - **Mobile Money** : chaque compte Mobile Money actif de l'agence, quel que soit l'opérateur
    (Orange Money, MoMo, Kulu, Soutra Money, PayCard).
  - **Virement** et **Chèque** : chaque compte bancaire actif de l'agence.

  Le compte débité est celui du moyen choisi. Le serveur refuse un compte qui ne correspond pas au
  mode, par exemple un virement depuis un compte Orange Money.
- **Ce qui est payé** : pour chaque ligne, la fiche proposée par le bouton Payer (la plus ancienne
  fiche due, `FichePayableResolver`), pour **son reste entier**. Un paiement partiel reste un
  paiement unitaire.
- **Un seul compte** : toutes les fiches doivent être payées par la même agence. Sinon, message
  « La sélection est payée par plusieurs agences… » : filtrer par agence, puis payer agence par
  agence.
- **Référence** : la règle du bouton Payer. Elle est obligatoire en Mobile Money, et chaque fiche doit
  alors en avoir une. Elle n'est demandée ni en espèces ni en virement ou chèque (décision du
  17/10/2026 : aucune référence bancaire saisie). La référence propre d'une ligne prime sur la
  référence commune.
- **Contrôles serveur** (`POST /comptabilite/fiches/paiements/lot`, `PaiementFicheLotController`) :
  organisation, droit de payer chaque fiche (`PaiementFichePolicy::payer`), période validée, fiche
  salarié refusée, une seule agence payeuse, support de cette agence, référence, reste affiché égal au
  reste réel, solde du support pour le total. Tout se vérifie sous verrou et **un refus annule tout le
  lot**.
- **Lots** : l'écran envoie des lots de 20 fiches, 50 au plus côté serveur. Un lot passé reste
  enregistré. Si un lot échoue, le message indique le pourcentage atteint et ce qui est déjà payé.
  Une fiche déjà soldée est ignorée (« déjà payée »), donc relancer est sans risque.
- **Effets** : identiques au bouton Payer pour chaque fiche (paiement, allocation aux parts, écriture
  comptable, statut de la fiche), avec notification du bénéficiaire et ligne d'historique « (paiement
  groupé) » après validation. Le code partagé est dans `PaiementFicheService`.
- Tests : `PaiementFicheLotTest`, `PaiementGroupeDialog.spec.ts`, `usePaiementGroupe.spec.ts`.

### Idempotence des paiements (20/11/2026, ADR 0069)

Voir [ADR 0069](adr/0069-idempotence-des-paiements-de-fiche.md). Un même paiement voulu n'est
enregistré qu'une fois, quel que soit le nombre d'envois (double clic, coupure réseau, nouvelle
tentative, deux onglets). La règle vaut pour le bouton Payer, paiements partiels compris, et pour le
paiement groupé, sur toutes les fiches (livreurs, propriétaires, sites, consultants).

- **Clé d'opération** : l'écran génère une clé à l'ouverture de la fenêtre et l'envoie dans l'en-tête
  `Idempotency-Key`. Il garde la même tant que les choix ne changent pas, et en crée une nouvelle à
  chaque correction et à chaque ouverture. En paiement groupé, chaque lot a la sienne. Sans clé, le
  serveur refuse le paiement : « Clé d'opération absente ou invalide : rechargez la page… ».
- **Même clé, mêmes paramètres** : le serveur restitue le paiement ou le lot d'origine. Rien n'est
  enregistré une seconde fois : ni paiement, ni écriture comptable, ni sortie de trésorerie, ni
  historique, ni notification. Le rejeu réussit même si la fiche est désormais soldée.
- **Même clé, autres paramètres** (montant, fiche donc bénéficiaire, mode, compte, référence, date,
  note, ou fiches d'un lot) : refus, « Cette opération a déjà servi pour un paiement différent… ».
- **Deux clés différentes** : ce sont deux paiements voulus. Ils passent l'un après l'autre sous
  verrou, et le second est refusé s'il dépasse le reste à payer ou le solde du compte.
- **Stockage** : colonnes `operation_id` et `operation_empreinte` de `paiement_fiche_paiements`, avec
  une contrainte unique `(fiche_id, operation_id)`. Les paiements antérieurs n'ont pas de clé et
  restent inchangés.
- **Coupure après l'enregistrement** (délai dépassé, réponse perdue) : la nouvelle tentative porte
  la même clé et restitue le paiement déjà enregistré.
- **Suppression d'un paiement** : tout ou rien, sous le verrou de la fiche. La contrepassation de la
  pièce, la suppression, la désallocation des parts et l'historique « Paiement annulé » sont écrits
  ensemble. Si la contrepassation échoue, rien n'est supprimé : « Paiement non supprimé : … ». Deux
  suppressions simultanées du même paiement ne contrepassent et n'historisent qu'une fois.
- **Paiement annulé** : la suppression archive le paiement dans `paiement_fiche_paiements_annules`
  (même identifiant, donc même `source_id` que sa pièce contrepassée) avec sa clé, son empreinte,
  son détail, l'auteur et la date d'annulation. Sa clé ne recrée jamais de paiement : un renvoi,
  avec les mêmes paramètres ou d'autres, est refusé (« Le paiement de cette opération a été annulé
  depuis… »), et un lot dont l'un des paiements a été annulé n'est pas rejoué non plus. Un nouveau
  paiement de la fiche reste possible : c'est une nouvelle opération, avec une nouvelle clé.
- Tests : `PaiementFicheIdempotenceTest` (SQLite), `PaiementFicheConcurrenceTest` (MySQL réel,
  requêtes simultanées), `cleOperation.spec.ts`, `useDecaissement.spec.ts`,
  `usePaiementGroupe.spec.ts`.

## Validation automatique des commissions et des périodes (27/09/2026, ADR 0008)

- **Parts propriétaire, site, consultant** : validées d'office à la génération (`validated_at`,
  `validated_by` vide = système), statut toujours `creee` — rien n'est payable avant la validation de
  la période. Les **parts livreur** restent en validation manuelle. Le **cashback** n'est pas concerné.
- **Période** (livreur, propriétaire, site, consultant) : passe seule à « Validée » dès que toutes ses
  commissions sont validées, immédiatement, même en cours de quinzaine
  (`PeriodeValidationService::validerSiComplete`, mêmes contrôles et mêmes effets que le bouton :
  activation `creee → impaye`, comptabilisation des fiches). Déclenchée après toute validation de
  commission, tout calcul de période et toute génération. Jamais pour une période sans commission.
- **Réouverture automatique** d'une période validée quand ses fiches ne reflètent plus les
  commissions ou les dépenses (nouvelle commission datée dans la période, commission
  annulée/supprimée sur une fiche non figée, dépense validée ou dévalidée après la validation —
  révision du 03/11/2026) : recalcul dans la même transaction, contrepassation des pièces « fiche
  validée » des seules fiches non figées qui changent, puis revalidation si tout est validé. Une
  fiche inchangée est conservée avec sa pièce : avant le correctif du 12/11/2026, chaque commission
  d'une période en cours contrepassait et recomptabilisait toutes ses fiches (environ 310 000 paires
  de pièces en un mois en production). Depuis le 30/09/2026, une période déjà payée en partie est
  aussi rouverte : ses fiches payées restent intactes et la nouvelle commission va sur une fiche
  complémentaire (ADR 0010, point 4). Une période clôturée n'est jamais rouverte.
- **Retour de livraison / annulation exceptionnelle** : seule une décision humaine ou une période
  payée/clôturée bloque (cf. [retour-commande.md](retour-commande.md)).
- **Rattrapage** de l'existant : `php artisan commissions:valider-beneficiaire-unique --dry-run`, puis
  sans `--dry-run`.
- Tests : `tests/Feature/Comptabilite/CommissionSiteTest.php` (validation automatique, réouverture,
  rattrapage), `CommissionAjustementVenteTest`, `CommissionAjustementTest`, `PaiementPeriodeTest`.

### Validation atomique et validation en masse sans 504 (19/10/2026)

- **Incident du 17/10/2026** : `PAY-202610-P1-LIV` est passée « Validée » mais seules 109 de ses
  2 367 commissions livreur ont été activées. La requête de validation en masse des véhicules a été
  interrompue (délai serveur, 504) en pleine activation : 2 258 commissions (116 619 175 GNF) sont
  restées « À valider », non payables, et les fiches n'ont pas été comptabilisées.
- **Validation tout-ou-rien** : passage « Validée », activation `creee → impaye` et audit s'exécutent
  dans une seule transaction (`PeriodeValidationService::valider`). Une interruption laisse la
  période « Calculée » et ses commissions intactes, jamais une période validée à moitié activée. La
  comptabilisation des fiches reste en aval, hors transaction (elle n'a jamais fait échouer la
  validation). La période est relue sous verrou (`lockForUpdate`) dans la transaction : deux
  validations simultanées (clic et validation automatique, deux onglets) ne la valident et ne
  l'auditent qu'une fois.
- **Activation part par part** : chaque part `creee` est activée pour elle-même, même si son
  enveloppe (ou sa commission logistique) est déjà sortie de `creee`, en SQL groupé.
- **Une validation ne relance plus le calcul** : poser `validated_at` ne modifie plus `updated_at`
  (qui entre dans l'empreinte de calcul) — une validation ne change aucun montant de fiche. Avant,
  chaque validation recalculait toutes les fiches de toutes les périodes couvrant la date.
- **Validation en masse des véhicules** : la période est lue une seule fois et les parts de tous les
  véhicules retenus sont validées en un seul lot (au lieu d'une relecture complète de la période et
  d'un traitement par véhicule). Même règle d'équilibre par véhicule, même audit par véhicule.
- **Rattrapage** : `php artisan commissions:activer-periodes-validees` (aperçu : période, nombre et
  montant des commissions « À valider » ; `--periode=PAY-…` pour cibler une période), puis avec
  `--appliquer` (transaction + audit par période, idempotent). Ensuite
  `php artisan comptabilite:rattraper --type=fiche --type=paiement-fiche --dry-run`, puis sans
  `--dry-run`, pour les pièces « fiche validée » manquantes (et les paiements éventuellement faits
  entre-temps). Un paiement fait avant le rattrapage reste juste : il est réparti sur toutes les
  parts de la fiche, y compris celles restées « À valider », qui passent « Payé » et que le
  rattrapage ignore ensuite.
- Tests : `CommissionAjustementVenteTest` (`valider_un_vehicule_ne_relance_pas_le_calcul_de_la_periode`,
  `une_validation_sur_une_periode_deja_validee_entre_temps_est_refusee`,
  `la_validation_active_une_part_restee_creee_derriere_une_enveloppe_deja_activee`,
  `une_validation_interrompue_laisse_la_periode_calculee_et_les_commissions_a_valider`,
  `la_commande_de_rattrapage_active_les_commissions_d_une_periode_deja_validee`).

## Fiche figée, fiche complémentaire et report de déduction (28/09/2026, ADR 0010 lot 1)

- **Fiche figée** (`PaiementFiche::estFigee()`) : fiche ayant reçu au moins un paiement, même
  partiel, ou portant une déduction reportée. Jamais supprimée ni recréée — garanti en base (clé
  étrangère des paiements en suppression interdite), dans le modèle (suppression et modification
  des montants refusées, lignes intouchables) et dans le recalcul.
- **Recalcul** : seules les fiches non figées sont reconstruites. Une ligne déjà portée par une
  fiche figée n'est jamais reprise ; le reste des lignes d'un bénéficiaire forme une **fiche
  complémentaire** de la même période (`rang` 2, 3…, `fiche_origine_id` = fiche initiale).
- **Report de déduction** : une fiche complémentaire (ou imputant un report) dont les déductions
  dépassent les gains n'est pas due (montant net 0) et reporte le solde (`report_a_deduire`) sur la
  prochaine fiche du bénéficiaire, dans la même période si possible, sinon la suivante (ligne
  « Report de déduction »). Jamais imputé deux fois.
- **Net négatif d'une fiche ordinaire** (18/12/2026, ADR 0079 STK-066) : même report, posé à la
  **validation de la période** (la fiche reste recalculable tant que la période est ouverte) ; la
  fiche passe « Payée » sans rien à payer. Paie des salariés non concernée.
- **Écriture de la fiche validée** : D charge = brut ; C dette = net (ligne omise si le net est
  nul) ; C avance (467130 pour un propriétaire) = **déductions appliquées** (brut − net). La part
  reportée reste au débit de l'avance jusqu'à la fiche qui l'impute. Une fiche sans gain ni net
  n'écrit aucune pièce. Avant, une fiche dont les déductions atteignaient le brut produisait une
  pièce déséquilibrée, refusée (fiche validée sans écriture).
- **Retour de pièce après une retenue figée** (19/12/2026, ADR 0079 STK-065,
  [stock-sorties.md](stock-sorties.md) SOR-027) : ligne « Retour de sortie de stock », positive,
  qui **réduit les déductions** sans entrer dans le brut. Si les retours l'emportent, les
  déductions sont négatives, le net dépasse le brut et l'écriture **débite** l'avance de la
  différence (aucune charge si le brut est nul) ; même règle pour la régularisation de clôture.
- Les fiches des périodes déjà validées ont reçu `validated_at` = validation de leur période
  (reprise non destructive).
- Tests : `tests/Feature/Comptabilite/FicheFigeeEtComplementaireTest.php`.

## Monitoring des commissions non générées (30/09/2026, ADR 0013)

Écran **Comptabilité → Commissions → Monitoring** (`/backoffice/comptabilite/commissions/monitoring`).
Il liste les commissions **attendues mais non générées**. Avant cet écran, l'email « Commission non
générée » en était la seule trace.

- **COMM-020 — Une anomalie par cible manquante, dérivée, jamais stockée.** Une anomalie correspond
  à une opération (commande ou transfert), un processus et une cible : `cible_type`, ou
  `consultant:<id>` pour la cible Consultant. C'est le grain d'une enveloppe du moteur. Elle est
  calculée à la lecture par `CommissionMonitoringService` à partir de
  `commission_generation_attempts` et des enveloppes existantes. Il n'y a ni table ni statut
  stocké, comme pour le statut de génération. Toute génération en échec, historique comprise,
  y apparaît sans reprise de données.
- **Statuts** (`CommissionAnomalieStatut`) :
  - **Non générée** : la dernière tentative échoue encore sur cette cible.
  - **Échec récurrent** : même cas, à partir de 3 tentatives en échec.
  - **Régularisée** : l'enveloppe de la cible existe désormais.
  - **Sans objet** : l'opération est annulée ou retournée, sa commission a été annulée, ou la
    dernière génération ne trouve plus rien à verser pour cette cible.

  Il n'y a pas de statut « en cours » : la relance est synchrone, sous verrou de l'opération.
- **Erreur imprévue pendant la génération** (27/10/2026, incident TRF-271026-016) : toute exception,
  pas seulement une erreur métier, est enregistrée comme tentative ERREUR (motif technique, envoyée
  à Sentry) et apparaît donc ici, relançable. Avant, elle annulait la tentative sans trace, alors
  que l'approbation web de la réception restait enregistrée : transfert approuvé, bouton
  « Approuver » disparu, aucune commission, rien au monitoring. L'approbation web et la génération
  sont désormais dans une seule transaction, comme l'API mobile.
- **Jamais une anomalie** : absence de barème, barème à 0, site aux commissions désactivées
  (COMM-013), cible non applicable (véhicule non éligible, pas de site). Aucune commission n'est
  due dans ces cas, et le moteur ne les trace pas comme des erreurs (décision AMOA #4).
- **Opérations sans aucune tentative** (COMM-020 étendue le 28/10/2026, incident TRF-271026-016) :
  une opération dont le fait générateur est passé sans tentative **ni** commission est une anomalie
  « Non générée », motif « Calcul jamais lancé » (`AUCUNE_TENTATIVE`), colonne « Aucune tentative »
  (`CommissionMonitoringService::anomaliesSansTentative()`). Fait générateur, selon le déclencheur
  **actuel** de l'organisation :
  - transfert : réception approuvée (`RECEPTION_EFFECTUEE`) ou transfert parti, en livraison,
    réceptionné ou clôturé (`CHARGEMENT_VALIDE`) ;
  - vente : réception validée (distribution, Grossiste livré) ; sinon chargement validé
    (`CHARGEMENT_VALIDE`) ou facture payée (`FACTURE_ENCAISSEE`).

  Exclus : opérations créées avant le 03/09/2026 (moteur générique seul, COMM-007 ; avant, pas de
  tentative), annulées, retournées. Limite : une vente directe sans véhicule sous
  `CHARGEMENT_VALIDE` n'est pas couverte (rien ne la distingue sûrement d'une vente comptoir, qui
  n'est jamais déclenchée dans ce cas). La relance passe par le moteur officiel (verrou de
  l'opération, idempotence par cible : jamais de doublon), sans retoucher le statut métier de
  l'opération ; elle laisse une tentative, l'anomalie disparaît donc de la liste et le bilan de
  relance dit « régularisée », « sans objet » (aucun barème) ou l'échec rencontré.
- **Motif structuré.** Depuis ce chantier, chaque erreur de cible est aussi enregistrée dans
  `detail_erreur.cibles[]` avec :
  - un `code` (`CommissionMotifNonGeneration` : partage Livreur non conforme ou manquant, équipe,
    propriétaire, catégorie, consultant non désigné ou inactif, site, période figée, erreur
    technique) ;
  - le `montant_attendu` ;
  - un `contexte` : catégorie, quantité, barème Livreur, total des parts, écart, parts par livreur,
    consultant, période.

  Le texte de `motif_erreur` est inchangé. Les tentatives antérieures, qui n'ont que le texte, sont
  classées à la lecture à partir de leur message.
- **Relance** (unitaire, depuis la ligne ou le détail, ou multiple) : elle passe par le moteur
  officiel (`CommissionEnveloppeGenerator`), une fois par opération, chacune isolée. Un succès
  partiel est rapporté tel quel. Le comportement est celui de COMM-018 : seules les cibles
  manquantes d'un PARTIEL sont générées, à la date de gain d'origine ; une relance après échec
  total (`erreur`) reste à la date du jour (ADR 0006, inchangé). La relance est idempotente : double
  clic, anomalie déjà régularisée ou relances concurrentes ne créent jamais de seconde enveloppe.
  Une vente relancée tente aussi sa clôture (`cloturerSiComplete()`), comme la relance depuis la
  fiche commande.
- **Relance multiple par lots** (03/10/2026, incident 504 sur une relance de 50 anomalies) :
  l'écran envoie la sélection par lots de 10, l'un après l'autre (« Relance 20/50… »), puis affiche
  un seul bilan cumulé. Le serveur refuse un lot de plus de 25 anomalies
  (`RelancerCommissionMonitoringController::LOT_MAX`). Ainsi aucune requête ne dépasse le délai
  nginx, quelle que soit la taille de la sélection. Une relance ne corrige pas la configuration :
  tant que le partage Livreur dépasse le barème du jour, elle échoue de nouveau et ajoute une
  tentative (3 tentatives = « Échec récurrent »). Il faut corriger le partage avant de relancer.
- **Motif « période figée »** : depuis le 30/09/2026, seule une période **clôturée** bloque encore
  la relance. Une anomalie historique dont le message cite une période « validée » se régularise
  en relançant : la période est rouverte et la part va sur une fiche complémentaire.
- **Permissions.** La lecture suit la même règle que les autres écrans Commissions
  (`comptabilite.read` ou `commissions.read`). La relance exige `commissions.update`, et son bouton
  est masqué sans cette permission. Un utilisateur non administrateur ne voit que les anomalies de
  ses agences (site de la commande, site source du transfert). Isolation par `organization_id`.
- **Fiche commande.** L'alerte « Commission à régulariser / partiellement générée » propose aussi
  « Voir dans le monitoring ».
- **Email.** L'email « Commission non générée » est conservé. En cas d'échec, il renvoie vers
  l'anomalie dans le monitoring. Depuis le 03/10/2026 :
  - il part **au premier échec** (génération automatique : chargement, réception, encaissement) ;
  - une **relance manuelle** (Monitoring ou fiche commande) qui échoue encore ne renvoie **aucun
    email** : la notification reste dans l'application, et l'auteur voit déjà le résultat à
    l'écran ;
  - les notifications (alerte et « commission générée ») partent **après la validation en base**
    de la génération, jamais pendant le verrou de l'opération. Si l'opération appelante est
    annulée, rien n'est envoyé ;
  - le délai SMTP est limité à 10 s (`MAIL_TIMEOUT`) : un serveur mail saturé ne bloque plus la
    requête.
- **Console.** `php artisan commissions:diagnostiquer-manquantes [--organization=…] [--tous]` :
  même liste, en lecture seule. Elle ne crée jamais de commission.
- Tests : `tests/Feature/Comptabilite/CommissionMonitoringTest.php` ;
  E2E `tests/e2e/commissions/monitoring-commissions.spec.ts`.

## Historique des modifications de barème (03/10/2026)

Contexte : le barème Livreur « Vente – Bouteille d'eau » est passé de 950 à 800 GNF le 23/09/2026,
mais rien dans l'application ne permettait de voir quand, ni par qui. Il a fallu interroger la
base pour comprendre les commissions non générées qui ont suivi.

- **COMM-021 — Historique affiché sous les règles, dans Paramètres → Commissions.** Il porte
  sur l'onglet (processus) affiché et classe les enregistrements du plus récent au plus ancien.
  Pour chacun, il donne la date et l'heure de saisie, l'auteur et le détail des changements :
  - **Ajout** : un bénéficiaire reçoit un barème pour une catégorie, ou pour une exception par
    type de véhicule.
  - **Modification** : ancien montant → nouveau montant, et changement de consultant le cas
    échéant.
  - **Retrait** : le barème n'est plus appliqué.

  Chaque ligne indique aussi la date à partir de laquelle le changement s'applique aux
  opérations : « Appliqué dès le », ou « Plus appliqué dès le » pour un retrait.
- **Dérivé, jamais stocké.** Un enregistrement de barème crée toujours une nouvelle version de
  `commission_regles` (`remplace_regle_id`) et clôt l'ancienne. L'historique est reconstitué à
  partir de ces versions par `CommissionBaremeHistoriqueService`. Il couvre donc tout le passé
  sans reprise de données.
  - Les changements d'un même enregistrement (même auteur, moins d'une minute d'écart) sont
    regroupés.
  - Un montant inchangé ne crée pas de version, donc n'apparaît pas.
  - Un enregistrement issu de la publication d'un brouillon (COMM-019) est signalé comme tel.
- **Auteur d'un retrait.** Il est enregistré depuis le 03/10/2026 dans `commission_regles.closed_by`.
  Un retrait antérieur s'affiche avec l'auteur de l'enregistrement dont il fait partie, ou
  « Auteur non enregistré » s'il était seul. L'auteur n'est jamais deviné autrement.
- **Accès.** L'historique est visible par toute personne qui peut ouvrir l'écran. Il est en
  lecture seule et isolé par organisation et par processus.
- **Hors périmètre.** Les changements de partage des équipes (fiche véhicule) ne figurent pas
  dans cet historique : ils sont versionnés séparément dans `equipe_livraison_partages_categorie`.
- Tests : `tests/Feature/Settings/CommissionBaremeHistoriqueTest.php`.

## Agence qui paie une commission livreur/propriétaire : site actuel du véhicule (06/10/2026, ADR 0020)

Voir [ADR 0020](adr/0020-agence-de-paiement-des-commissions-site-du-vehicule.md). Constat en
production : Diaraye (rattaché à Matoto) vend à Cba, Lambanyi, Matoto, Sonfonia et Tombolia ; ses
commissions apparaissaient sous l'agence de chaque vente (« Cba » pour le manager de Cba) et sa
fiche de paiement partait vers le site majoritaire des ventes de la quinzaine.

- **Règle** : l'agence qui paie est le **site actuel du véhicule**, quel que soit le site où la
  commission a été générée (vente ou transfert logistique). Véhicule sans site → site de la vente
  (agence source pour un transfert).
- **Jamais figée** : tant que la fiche n'est pas entièrement payée, elle suit le véhicule réaffecté
  — même après la période, la validation ou un paiement partiel. Une fiche payée ne bouge plus ;
  un paiement déjà fait garde son site. Si la fiche est déjà constatée en comptabilité, son reste
  dû et la charge correspondante passent aussi dans la nouvelle agence (pièces
  `fiche_reaffectee_sortie` / `fiche_reaffectee_entree`, cf. ADR 0020).
- **Écrans Livreurs et Propriétaires** : la colonne **Agence**, le filtre Agence et le périmètre
  d'un non-administrateur (et leurs exports) portent sur cette agence. Un manager voit les
  commissions des véhicules de son agence, et ne voit plus celles des ventes faites chez lui par
  un véhicule d'une autre agence. Le site de chaque vente reste visible dans le détail d'un bénéficiaire et
  dans les sites contributeurs d'un véhicule (écran Propriétaires).
- **Hors règle** : les commissions de la cible **Site** restent dues au site de la vente (bénéficiaire) ;
  leur agence payeuse suit la politique de l'ADR 0061.
- **Rattrapage** : `php artisan commissions:realigner-sites-fiches` liste les fiches non payées
  calculées avant la règle dont l'agence doit changer ; `--appliquer` les corrige.
- Tests : `tests/Feature/Comptabilite/CommissionSiteResponsableVehiculeTest.php`.

> **Amendé le 07/11/2026 (ADR 0061)** : le site du véhicule est désormais l'agence de
> **rattachement** de la fiche. L'agence qui **paie** suit la politique de paiement ci-dessous ; par
> défaut, seuls les livreurs restent payés par l'agence du véhicule.

## Agences payeuses des commissions — politique configurable (07/11/2026, ADR 0061)

Voir [ADR 0061](adr/0061-agences-payeuses-des-commissions.md). Décision : Matoto (trésorerie
principale) paie tous les bénéficiaires sauf les livreurs, réglable dans **Paramètres → Agences
payeuses** (permission `commissions.configurer_agences_payeuses`, super administrateur par défaut).

| Bénéficiaire | Règle par défaut | Agence payeuse par défaut |
| ------------ | ---------------- | ------------------------- |
| Propriétaire | Agence centralisée | Trésorerie principale (Matoto) |
| Consultant | Agence centralisée | Trésorerie principale (Matoto) |
| Parrain | Agence centralisée | Trésorerie principale (Matoto) |
| Site | Agence centralisée | Trésorerie principale (Matoto) |
| Livreur | Agence de rattachement | Agence du véhicule |

- **Règles possibles par catégorie** : agence centralisée (une seule agence commune ; vide = la
  trésorerie principale), agence de rattachement (véhicule ; site bénéficiaire pour une commission
  Site ; aucune pour un consultant), ou une autre agence choisie.
- **Deux agences par fiche** : l'agence qui paie (`site_id`) et l'agence de rattachement
  (`site_rattachement_id`). La colonne **Agence** des écrans Livreurs et Propriétaires reste
  l'agence de rattachement (agence du véhicule).
- **Lecture / paiement** : l'agence de rattachement lit les commissions et les fiches ; seule l'agence
  payeuse (ou un compte « toutes agences ») voit **Payer**. Les responsables de l'agence qui paie
  une catégorie entière voient toutes ses commissions (écrans Propriétaires, Livreurs, Sites).
- **Changement de politique** : les fiches non entièrement payées passent aussitôt à la nouvelle
  agence payeuse (reste dû et charge déplacés en comptabilité si la fiche est constatée) ; les fiches
  payées et les paiements faits ne bougent pas. Chaque changement est historisé.
- **Véhicule réaffecté** : l'agence de rattachement suit le véhicule ; l'agence payeuse ne change que
  pour une catégorie réglée sur « agence de rattachement ».
- **Financement / Remises** : le besoin des catégories centralisées est compté à l'agence centralisée.
- **Bascule des fiches existantes** : `php artisan commissions:realigner-sites-fiches` (aperçu), puis
  `--appliquer`.
- Tests : `tests/Feature/Comptabilite/AgencesPayeusesCommissionsTest.php`.

## Part du parrain dans l'enveloppe Livreur (21/10/2026, ADR 0035)

Cf. [ADR 0035](adr/0035-part-du-parrain-dans-lenveloppe-livreur.md) et
[parrainage-vehicule.md](parrainage-vehicule.md) (règles PARRAIN-007 à PARRAIN-015).

- **COMM-022 — Le parrain partage l'enveloppe Livreur, sans l'augmenter.** Le parrain du véhicule
  est une ligne du partage d'équipe (`parrain_id`), avec un montant fixe en GNF par pack, par
  catégorie et par processus. La somme livreurs + parrain doit égaler exactement le barème Livreur
  (même juge) : l'enveloppe de l'équipe reste quantité × barème, sa part sort de celle des
  livreurs. Part `CommissionEnveloppePart::TYPE_PARRAIN`, validée d'office.
- **Opérations** : vente, transfert grossiste et distribution client
  (`CommissionProcessusDefaults::PROCESSUS_REMUNERANT_LE_PARRAIN`) ; jamais le transfert logistique
  entre sites. La distribution d'un véhicule parrainé a donc son propre partage, avec le barème
  Logistique (COMM-005 maintenue pour le barème).
- **Garde-fous** : ligne du parrain obligatoire (0 GNF accepté) dès que le véhicule a un parrain ;
  toute nouvelle version de partage sans elle est refusée par le serveur
  (`PartageLivraisonVersionService::versionner()`), jamais complétée ; ligne d'un autre parrain =
  partage non conforme.
- **Changement de parrain** (`PartageParrainService`) : effet le jour même ; lignes à 0 GNF à
  l'ajout ; une part nulle suit le parrain ; une part positive impose de joindre la nouvelle
  répartition complète, enregistrée avec le changement dans une seule transaction (parcours
  « Nouvelle répartition » de l'onglet Parrain ; droit `equipes-livraison.update` en plus).
- **Changement de barème** : équipe parrainée toujours dans la grille (cf. COMM-019, exception du
  21/10/2026) ; un brouillon Logistique fait aussi reconfigurer le partage Distribution.
- **Paiement** : fiche « Parrain » à la quinzaine (période `parrain`, P1/P2), validée d'office, sans
  déduction, payée par l'agence du véhicule ; charge 622500, dette 467210 (PARRAIN-017 à 020).
- Tests : `tests/Feature/ParrainPartageCommissionTest.php`,
  `tests/Feature/Comptabilite/ParrainFichePaiementTest.php`.

## Équipe figée au chargement (27/10/2026, COMM-023)

Incident VTE-231026-150 : chargée le 23/10 à 14:36 par l'équipe de MAMADOU SAMBA DIALLO, dont
l'équipe a été supprimée à 16:37 ; la commission, calculée à l'encaissement (20:31), n'a trouvé
aucune équipe sur le véhicule. La relance ne pouvait pas aboutir : la nouvelle équipe (24/10) n'a
de partage qu'à partir de sa création, et une relance partielle se fait à la date d'origine
(COMM-018).

- **Règle.** La validation du chargement (`CommandeVenteService::validerChargement()`) et la vente
  comptoir (`PdvCheckoutService`, chargée dès sa création) figent l'équipe actuelle du véhicule
  dans `commandes_ventes.equipe_livraison_id`. La commission Livreurs est calculée sur cette équipe
  (`CommandeVente::equipeLivraisonPourCommission()`), même supprimée depuis : son partage
  (`equipe_livraison_partages_categorie`) est conservé et versionné, il est lu à la date de gain
  comme d'habitude.
- **Repli.** Équipe figée absente (commande chargée avant le 27/10/2026, ou véhicule sans équipe au
  chargement) ou n'appartenant pas au véhicule de la commande : équipe actuelle du véhicule,
  comportement antérieur. Aucune reprise automatique de l'historique.
- **Groupe de commission.** Le `CommissionGroupe` du véhicule reste la cible ; ses membres ne sont
  resynchronisés que depuis l'équipe actuelle, jamais depuis une ancienne équipe figée
  (`CommissionGroupeSyncService::groupeEquipeLivraisonVehicule()`).
- **Transferts logistiques** (02/01/2027, [ADR 0084](adr/0084-circuit-unique-de-transfert-entre-sites.md),
  TRL-010). Le départ fige l'équipe du véhicule (`transferts_logistiques.equipe_livraison_id`,
  `equipe_figee_at`) ; la commission est calculée sur elle
  (`TransfertLogistique::equipeLivraisonPourCommission()`), même supprimée ou passée à un autre
  véhicule. Transfert parti avant cette règle, ou véhicule sans équipe au départ : équipe actuelle
  du véhicule.
- **Clôture d'un transfert.** Le dernier versement d'une commission clôture le transfert approuvé
  dont aucun écart n'attend de traitement (TRL-026 à TRL-029, `ClotureTransfertService`). Jamais pour
  un transfert approuvé avant cette règle.
- **Hors périmètre.** Affichage du livreur sur la fiche commande (toujours l'équipe actuelle du
  véhicule).
- **Régularisation d'une commande antérieure.** Renseigner `equipe_livraison_id` avec l'équipe
  qui a chargé (équipe dont `created_at` ≤ `chargement_valide_at` < `deleted_at`), puis « Relancer
  la génération » depuis la fiche commande : la part Livreurs est créée à la date d'origine.
- Tests : `tests/Feature/CommissionTriggerVenteTest.php` (section COMM-023).

## Régularisation d'une vente après encaissement — recalcul immédiat (30/10/2026, ADR 0043)

Une baisse de quantité sur une vente déjà encaissée (cf. [regularisation-vente.md](regularisation-vente.md))
recalcule **immédiatement** sa commission, avec le moteur officiel, à la date de gain d'origine
(`CommissionEnveloppeGenerator::simulerPourCommandeVente()`, sans écriture, puis
`RegularisationCommissionService`) :

- part **non engagée** : remplacée par la part recalculée, période rouverte et recalculée (mécanisme
  commun : ligne obsolète / commission hors fiche) ;
- part **engagée** (versement, fiche figée, période clôturée) : conservée avec ses paiements, montant
  théorique recalculé en place, écart `versé − recalculé` enregistré dans
  `commission_ecarts_regularisation` (trop-perçu ou complément, « À régulariser ») ;
- jamais de commission négative ni de compensation entre bénéficiaires ; le reste à payer d'une
  fiche figée est ramené au montant recalculé (`paiement_fiches.reduction_regularisation`, montants
  figés intacts) : un complément se paie par la fiche et se solde seul, un trop-perçu est constaté
  par « Marquer régularisé » (fiche commande, commentaire obligatoire) ;
- `CommissionEnveloppePart::recalculStatut()` : versé ≥ montant dû (même ramené à 0) = « payée ».

Révise, pour ce seul cas, « une commission n'est jamais recalculée après une décision humaine » :
le retour de livraison et l'annulation exceptionnelle gardent leur refus.

