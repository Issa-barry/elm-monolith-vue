# Data dictionary — Comptabilité

Ce document distingue deux couches, volontairement séparées :

- **`compta_*`** = la comptabilité générale (SYSCOHADA) — **source comptable autoritaire
  unique** du projet. Aucun autre système ne tient de trace financière parallèle : l'ancien
  `journal_tresorerie` (registre de trésorerie opérationnel indépendant) a été entièrement
  supprimé le 2026-08-22 après raccordement de son dernier flux dépendant (cashback). Voir
  [`create_comptabilite_generale_tables.php`](../database/migrations/2026_08_12_000001_create_comptabilite_generale_tables.php)
  et [`create_tresorerie_tables.php`](../database/migrations/2026_08_22_100000_create_tresorerie_tables.php).
- **Données métier sources** (`depenses`, `commissions_ventes`, `commissions_logistiques`,
  `paiement_fiches` et sa famille, `factures_ventes`, `encaissements_ventes`,
  `paie_paiements`, `mouvements_fonds`, `commission_payments`, `cashback_versements`) : ce ne
  sont **pas** des tables de comptabilité générale. Ce sont les événements métier qui, une fois
  validés, *alimentent* la compta générale via les services
  `App\Services\Comptabilite\*ComptabilisationService`. Elles gardent leur nommage historique
  et ne sont pas renommées par ce document — la compta générale les consomme en aval, elle ne
  les remplace pas.

## Comptabilité générale (`compta_*`)

### `compta_comptes`
- **Rôle** : plan comptable (numéros SYSCOHADA), organisé en arbre via `parent_id`.
- **PK** : `id` (ULID).
- **FK** : `organization_id` → `organizations` ; `parent_id` → `compta_comptes` (auto-référence).
- **Organisation/site** : par organisation (`organization_id`), pas de notion de site.
- **Source métier** : aucune — table de paramétrage, provisionnée par
  `PlanComptableBootstrapService` (`php artisan comptabilite:bootstrap`), éditable ensuite par
  un expert-comptable. Les numéros de compte ci-dessous sont un point de départ raisonnable,
  **pas** une vérité gravée dans le marbre — à faire valider/ajuster par un expert-comptable
  SYSCOHADA (Guinée) avant mise en production réelle.
- **Usage BI** : dimension "compte" pour tout grand livre / balance / bilan.

### `compta_journaux`
- **Rôle** : journaux comptables (VE, AC, CA, BQ, MM, OD...).
- **PK** : `id`. **FK** : `organization_id`.
- **Source métier** : paramétrage, seedé par `PlanComptableBootstrapService`.
- **Usage BI** : dimension "journal" (filtrer un grand livre par journal).

### `compta_exercices`
- **Rôle** : exercices comptables (bornes annuelles), statut `ouvert`/`cloture`.
- **PK** : `id`. **FK** : `organization_id` ; `cloture_by` → `users`.
- **Usage BI** : dimension temporelle de haut niveau (reporting annuel).

### `compta_periodes`
- **Rôle** : découpage d'un exercice (ex: mensuel), statut `ouverte`/`cloturee`. Toute
  écriture dont la date tombe dans une période clôturée est bloquée (`PeriodeComptableClotureeException`),
  sauf reprise explicite d'une régularisation déjà comptabilisée (`ignorerVerrouPeriode`).
- **PK** : `id`. **FK** : `organization_id` ; `exercice_comptable_id` → `compta_exercices` ;
  `cloture_by` → `users`.
- **Usage BI** : dimension temporelle fine (reporting mensuel), point d'ancrage des clôtures.
- **À ne pas confondre avec** `paiement_periodes` (quinzaines de paie/commission, module RH —
  système de périodes totalement différent, non lié à `compta_periodes`).

### `compta_tiers`
- **Rôle** : comptes auxiliaires — rattache une entité métier (Proprietaire, Livreur, Site,
  Prestataire, Employe, Client, Fournisseur) à un compte collectif (ex: "Propriétaires à
  payer"). Un tiers comptable n'est jamais un compte à part entière, cf. commentaire dans
  `TiersComptable`.
- **PK** : `id`. **FK** : `organization_id` ; `compte_collectif_id` → `compta_comptes`.
- **Relation polymorphique** : `tiersable_type` / `tiersable_id` → `Proprietaire`, `Livreur`,
  `Site`, `Prestataire`, `Employe`, `Client`, `Fournisseur` selon `type`.
- **Usage BI** : dimension "tiers" pour un grand livre auxiliaire (qui doit combien à qui).

### `compta_mappings`
- **Rôle** : table de données pure — associe (événement, rôle, moyen de paiement) → (compte,
  journal). Aucun numéro de compte n'est codé en dur dans le moteur, tout passe par ici
  (résolu par `CompteMappingResolver`). Isolée par organisation.
- **PK** : `id`. **FK** : `organization_id` ; `compte_comptable_id` → `compta_comptes` ;
  `journal_comptable_id` → `compta_journaux` (nullable).
- **Événements** : catalogue fermé dans `App\Enums\EvenementComptable` — voir la table
  "Événements comptables" ci-dessous.
- **Usage BI** : référentiel de configuration, rarement interrogé directement en BI (sert au
  moteur, pas au reporting).

### `compta_pieces`
- **Rôle** : en-tête d'une pièce comptable (numéro, date, journal, période, événement source,
  statut `validee`/`contrepassee`).
- **PK** : `id`. **FK** : `journal_comptable_id` → `compta_journaux` ;
  `exercice_comptable_id` → `compta_exercices` ; `periode_comptable_id` → `compta_periodes` ;
  `piece_origine_id` → `compta_pieces` (auto-référence, pour les contrepassations) ;
  `created_by` → `users`.
- **Relation polymorphique** : `source_type` / `source_id` — remonte à l'entité métier qui a
  déclenché la pièce (`PaiementFiche`, `PaiementFichePaiement`, `Depense`, `EncaissementVente`,
  `PaiePaiement`, `MouvementFonds`, `SoldeOuvertureTresorerie`, `CommissionPayment`,
  `CashbackVersement`, `FactureVente`...). Contrainte d'idempotence
  `['organization_id','source_type','source_id','type_evenement']` : rejouer le même
  événement métier ne recrée jamais une deuxième pièce — `EcritureComptableService::comptabiliser()`
  retourne la pièce existante au lieu d'en créer une seconde.
- **Usage BI** : table de faits "pièce" — filtrage par période/journal/événement.

### `compta_ecritures`
- **Rôle** : lignes débit/crédit d'une pièce. `debit` et `credit` mutuellement exclusifs
  (contrainte CHECK en base + garde applicative dans `EcritureComptableService`).
- **PK** : `id`. **FK** : `piece_comptable_id` → `compta_pieces` ; `compte_comptable_id` →
  `compta_comptes` ; `tiers_comptable_id` → `compta_tiers` (nullable) ; `site_id` → `sites`
  (nullable).
- **Usage BI** : table de faits principale pour grand livre / balance / bilan — c'est ici que
  vit le "vrai" chiffre comptable, à la ligne. Le **Journal financier** (voir plus bas) et le
  calcul du **disponible de trésorerie** (`TresorerieDisponibiliteService`) lisent exclusivement
  cette table (filtrée aux lignes portant sur un compte de `compta_supports_tresorerie`).

### `compta_piece_sequences`
- **Rôle** : compteur de numérotation séquentielle sans trou, verrouillé en transaction
  (`SELECT ... FOR UPDATE`) par `PieceNumerotationService`. Volontairement séparé de
  `compta_pieces` pour ne jamais dépendre d'un `MAX(numero)+1` sur une table qui grossit.
- **Concurrence** (20/11/2026, prouvé sous MySQL par `SoldeSupportConcurrenceTest`) : la ligne est
  verrouillée **avant** toute insertion. Avant, un `INSERT IGNORE` systématique y posait un verrou
  partagé : deux pièces simultanées du même journal s'interbloquaient, et MySQL annulait l'une des
  deux opérations (« comptabilisation impossible »). La ligne n'est plus créée qu'à la première
  pièce du journal dans l'exercice. **Limite** : deux premières pièces simultanées d'un même
  journal dans un exercice peuvent encore s'interbloquer, soit une fois par journal et par an.
- **PK composite** : `['organization_id', 'journal_comptable_id', 'exercice_comptable_id']`.
- **FK** : `organization_id`, `journal_comptable_id` → `compta_journaux`,
  `exercice_comptable_id` → `compta_exercices`.
- **Usage BI** : table technique, aucun intérêt en reporting.

### `compta_supports_tresorerie`
- **Rôle** : support de trésorerie configurable par organisation — rattache un site à un compte
  du plan comptable (571000 Caisse, 521000 Banque, 561xxx Mobile Money...). Lève l'ambiguïté
  "où l'argent est réellement détenu" ; aucun opérateur/numéro codé en dur, cf. `CompteTresorerie`.
  Le type (Caisse/Banque/Mobile Money) et le compte comptable doivent être cohérents — déduit du
  `moyen_paiement` de `compta_mappings` (rôle `tresorerie`) via `SupportTresorerieTypeResolver`,
  vérifié à la création et à la modification (`CompteTresorerieController`). Type et compte
  deviennent figés dès qu'un solde d'ouverture existe.
- **`valide_le`** (timestamp nullable) et **`valide_par_id`** (`users`, `nullOnDelete`), depuis le
  2026-09-19 : **cycle de vie du support** (ADR [0002](adr/0002-cycle-de-vie-support-tresorerie.md)).
  Un support est créé en **brouillon** (`valide_le` NULL, `actif` = false), inutilisable partout,
  puis **validé** par un utilisateur habilité (`tresorerie.valider_supports`) : il devient **actif**
  (`valide_le` + `valide_par_id` renseignés, `actif` = true) et peut ensuite être désactivé puis
  réactivé. Le statut affiché (Brouillon / Actif / Inactif) est **dérivé** de `valide_le` et
  `actif`, jamais stocké ; `actif` reste l'unique verrou d'usage lu partout. Un support jamais
  validé ne peut pas devenir actif (garde du modèle). Tous les supports antérieurs au workflow ont
  été **repris comme validés à leur date de création** (`valide_par_id` NULL), avec leur état
  actif/inactif inchangé.
- **`agent_id`** (nullable, depuis le 2026-09-19) : agent auquel le support est **dédié**.
  `NULL` = support de l'agence (tous les supports historiques) ; renseigné = support dédié : sa
  **caisse en espèces** (type Caisse) ou, depuis le 2026-10-13, son **compte Mobile Money** (type
  Mobile Money, ADR 0027). La « nature » est **dérivée** de cette colonne, jamais stockée. Voir
  « Caisses dédiées à un agent » et « Compte Mobile Money dédié à un agent » ci-dessous.
- ~~**`numero`**~~ : **colonne supprimée le 2026-10-16 avec ses données** (ADR [0030](adr/0030-suppression-du-numero-des-supports-de-tresorerie.md)).
  Elle portait depuis le 2026-10-02 le numéro du compte (portefeuille Mobile Money, numéro
  marchand, numéro bancaire) ; c'est une donnée sensible que l'application ne demande ni ne
  conserve plus.
- **PK** : `id`. **FK** : `organization_id` ; `site_id` → `sites` ; `agent_id` → `users`
  (`nullOnDelete`) ; `compte_comptable_id` → `compta_comptes`.
- **Usage BI** : dimension "support de trésorerie" (caisse/banque/mobile money par site) et, pour
  les caisses dédiées, "argent détenu par agent".

### `compta_soldes_ouverture`
- **Rôle** : solde d'ouverture d'un support de trésorerie — au plus un par support (unique),
  brouillon puis validé. La validation seule produit une pièce comptable (débit compte du
  support / crédit `109000` — contrepartie technique), cf. `SoldeOuvertureTresorerieService`.
  Un montant de 0 est validé sans pièce (rien à comptabiliser).
- **PK** : `id`. **FK** : `organization_id` ; `compte_tresorerie_id` → `compta_supports_tresorerie`
  (unique) ; `piece_comptable_id` → `compta_pieces` (nullable) ; `created_by`/`valide_by` → `users`.

## Événements comptables (`App\Enums\EvenementComptable`)

| Événement | Déclencheur | Type | Comptes (rôles) |
|---|---|---|---|
| `vente_facturee` | Facture quitte le statut CREEE | Engagement, shadow (try/catch, ne bloque jamais la vente) | `client` (411) / `produit_vente` (701) |
| `vente_retour` | Retour de livraison avant encaissement (`CommandeVenteRetour`), cf. `retour-commande.md` | Régularisation de la facture déjà comptabilisée, shadow (try/catch, ne bloque jamais le retour) — une pièce par retour, écriture inverse de `vente_facturee` sur la valeur retournée ; échec tracé dans le journal d'activité de la commande, repris par `comptabilite:rattraper --type=retour`, contrôlé par `comptabilite:auditer` | `produit_vente` (701, débit) / `client` (411, crédit) — mêmes comptes que `vente_facturee` |
| `encaissement_vente_recu` | `EncaissementVente` créé | Règlement, **bloquant** | `client` (411) — ou `avance_client` (419100) pour un **acompte de précommande** (`est_acompte`, vente pas encore réalisée, ADR 0019) — / `tresorerie` — ou, pour des espèces encaissées par un agent qui a une caisse dédiée, son sous-compte imposé (option `journal_role`, cf. `encaissements.md`). Encaissement reçu par une **autre agence** que celle de la commande (ADR 0012) : pièce posée sur le site d'encaissement, `liaison` (181000, tiers = agence de la commande) au lieu de `client` |
| `acompte_precommande_impute` | Remise d'une précommande (retrait ou chargement validé), ADR 0019 | Imputation, **bloquant**, sans trésorerie | `avance_client` (419100, débit) / `client` (411000, crédit) — journal OD |
| `remboursement_client` | `RemboursementVente` créé (trop-perçu, précommande annulée), ADR 0019 | Règlement, **bloquant** | `avance_client` (419100) avant la remise ou `client` (411000) après / trésorerie (compte du support débité) |
| `fiche_reaffectee_sortie` / `fiche_reaffectee_entree` | Fiche livreur/propriétaire déjà constatée qui change d'agence (véhicule réaffecté), ADR 0020 | Reclassement entre agences, shadow, sans trésorerie | Origine : `dette_tiers_{type}` (467110/467120, débit) / `charge_commission_{type}` (622100/622200, crédit) ; destination : inverse — journal OD |
| `encaissement_vente_pour_compte` | `EncaissementVente` créé par une autre agence que celle de la commande (ADR 0012) | Règlement, **bloquant**, même transaction que `encaissement_vente_recu` | `liaison` (181000, débit, tiers = agence qui a encaissé) / `client` (411) — site de la commande |
| `fiche_proprietaire_validee` | `PaiementFiche` (proprietaire) validée | Engagement, shadow | `charge_commission` (622100) / `dette_tiers` (467110) / `avance_tiers_proprietaire` (467130) |
| `fiche_livreur_validee` | `PaiementFiche` (livreur) validée | Engagement, shadow | idem (622200 / 467120 / 467140) |
| `fiche_site_validee` | `PaiementFiche` (site) validée | Engagement, shadow | idem (622300 / 467170 / 467190) |
| `fiche_consultant_validee` | `PaiementFiche` (prestataire) validée | Engagement, shadow | idem (622400 / 467180 / 467200) |
| `paiement_proprietaire` | `PaiementFichePaiement` (proprietaire) créé | Règlement, **bloquant** | `dette_tiers` (467110) / `tresorerie` |
| `paiement_livreur` | idem (livreur) | Règlement, **bloquant** | `dette_tiers` (467120) / `tresorerie` |
| `paiement_site` | idem (site) | Règlement, **bloquant** | `dette_tiers` (467170) / `tresorerie` |
| `paiement_consultant` | idem (prestataire) | Règlement, **bloquant** | `dette_tiers` (467180) / `tresorerie` |
| `depense_interne_validee` | `Depense` (beneficiaire_type=null) validée | Charge + règlement combinés, **bloquant** | `charge`/`charge_defaut` (628800 ou compte du DepenseType) / `tresorerie` |
| `depense_avance_tiers_validee` | `Depense` (vehicule/proprietaire/livreur/parrain) validée | Avance récupérable, **bloquant** | `avance_tiers_{type}` (parrain : 467220) / `tresorerie` |
| `paiement_salaire` | `PaiePaiement` créé | Règlement, jambe trésorerie uniquement, **bloquant** | `charge_salaire` (661000) / `tresorerie` |
| `paiement_commission_logistique_direct` | `CommissionPayment` créé | Règlement, jambe trésorerie uniquement, **bloquant** | `charge_commission_{livreur\|proprietaire}` / `tresorerie` |
| `versement_cashback` | `CashbackVersement` créé | Règlement, jambe trésorerie uniquement, **bloquant** | `charge_cashback` (658100) / `tresorerie` |
| `mouvement_fonds_envoye` | `MouvementFonds` envoyé | Transfert interne, **bloquant** | `fonds_transit` (588000) / trésorerie origine (compte direct) — règlement inter-agences (`nature = reglement_agences`, ADR 0012) : `liaison` (181000, tiers = agence destinataire) au lieu du transit |
| `mouvement_fonds_recu` | `MouvementFonds` reçu | Transfert interne, **bloquant** | trésorerie destination (compte direct) / `fonds_transit` (588000) — règlement inter-agences : `liaison` (181000, tiers = agence d'origine) au lieu du transit |
| `solde_ouverture_tresorerie` | `SoldeOuvertureTresorerie` validé | Contrepartie technique, **bloquant** | compte du support / `contrepartie_ouverture` (109000) |
| `regularisation_cloture_fiche` | Clôture de période avec fiche non validée | Provision, reprise auto à la validation réelle | mêmes comptes que fiche_proprietaire/livreur_validee + comptes de provision (467150/467160) |

**Shadow vs bloquant** : "shadow" signifie que l'écriture est bien créée dans `compta_ecritures`
mais qu'un échec de comptabilisation (mapping manquant, période clôturée...) est seulement loggé
(`Log::error`) — il ne bloque jamais l'opération métier, réservé aux événements qui ne déplacent
pas de trésorerie réelle (engagement/reconnaissance, ex: `vente_facturee`, `fiche_*_validee`).
"Bloquant" signifie que l'échec de comptabilisation fait échouer toute la transaction métier
(règlement/décaissement/encaissement réel) — c'est la règle depuis la revue Codex du
2026-08-22 pour tout événement qui touche un compte de trésorerie : aucune trésorerie réelle ne
doit jamais bouger sans écriture comptable correspondante.

## Contrepassation (annulation sans suppression destructive)

Règle #29 : une pièce validée n'est **jamais** supprimée ni modifiée en place. Toute annulation
passe par `EcritureComptableService::contrepasser()` (débit/crédit inversés, mêmes comptes/tiers/
montants, nouvelle pièce datée du jour avec `piece_origine_id` vers l'originale ; l'originale
passe au statut `contrepassee`). Déclenché automatiquement :

- **Suppression** de la source métier : `EncaissementVente::deleted()`, `PaiementFichePaiement::deleted()`,
  `PaiePaiement::deleted()`, `DepenseObserver::deleted()`.
- **Dévalidation** d'une dépense déjà validée : `DepenseObserver::updated()` (transition
  VALIDE → autre statut).
- **Annulation d'une facture** déjà comptabilisée : `CommandeVenteService::contrepasserVenteFactureeSiExistante()`.
- **Retour confirmé** d'un mouvement de fonds (jamais une simple contestation) :
  `MouvementFondsService::confirmerRetour()`.
- **Reprise d'une régularisation de clôture** à la validation réelle de la fiche :
  `FicheComptabilisationService::reprendreRegularisationSiExistante()`.

`CommissionPayment` et `CashbackVersement` n'ont pas de route de suppression côté application —
aucune contrepassation automatique n'est nécessaire pour ces deux modèles.

## Source de calcul du disponible de trésorerie

`App\Services\Tresorerie\TresorerieDisponibiliteService::disponiblePourSite()` calcule le solde
réel d'un site **exclusivement** depuis `compta_ecritures`, filtré aux `compte_comptable_id`
appartenant aux `CompteTresorerie` actifs de ce site (`débit − crédit`). Il ne lit jamais
d'autre table — en particulier plus aucun registre parallèle depuis la suppression de
`journal_tresorerie`. Les fonds "en transit" (mouvements de fonds envoyés mais pas encore reçus)
sont ajoutés séparément via `MouvementFonds` (compte 58), avec un rattachement optionnel à une
échéance (`echeance_debut`/`echeance_fin`) pour éviter un double financement.

`TresorerieDisponibiliteService::situationParSupport()` (ajouté le 2026-09-13) calcule la même
chose à la granularité du **support** plutôt qu'agrégée par site — même requête `débit − crédit`
sur `compta_ecritures`, jamais une seconde logique de calcul. Attention : `compta_ecritures` ne
porte pas de `compte_tresorerie_id` (seulement `compte_comptable_id` + `site_id`) — si deux
supports d'un même site partagent le même compte comptable (cas rare, non empêché à la création),
leur solde renvoyé est identique (reflet exact du grand livre, pas un bug de ce calcul).

### Agence d'une fiche de paiement (besoin du Financement)

Le besoin « livreurs » / « propriétaires » d'une agence dans le Financement se lit sur
`paiement_fiches.site_id`. Depuis le 2026-10-06 ([ADR 0020](adr/0020-agence-de-paiement-des-commissions-site-du-vehicule.md)),
l'agence qui paie une commission est le **site actuel du véhicule** de l'opération, quel que soit le
site de la vente ou du transfert — `CommissionEnveloppe::siteResponsableId()` :

- vente → `vehicules.site_id` du véhicule de la commande ; repli sur `commandes_ventes.site_id` si le
  véhicule n'est rattaché à aucun site ;
- transfert logistique → `vehicules.site_id` du véhicule du transfert ; repli sur l'agence source
  (`site_source_id`) — `CommissionLogistiqueService::resolveSiteResponsable()`.

`paiement_fiches.site_id` est posé au calcul de la période (`PeriodeCalculatorService`) : site
majoritaire en montant parmi ces agences (cas d'un livreur passé sur deux véhicules d'agences
différentes). Il **n'est pas figé** : tant que la fiche n'est pas entièrement payée, tout changement de
site d'un de ses véhicules la réaligne (`Vehicule::booted()` → `FicheSiteResponsableService`), même
après la période, sa validation ou un paiement partiel. Les paiements déjà faits gardent leur propre
`paiement_fiche_paiements.site_id`. Une fiche déjà constatée en comptabilité emporte son reste dû
et la charge correspondante dans la nouvelle agence : une ligne `paiement_fiche_reaffectations`
(fiche, site d'origine, site de destination, montant) et deux pièces mono-site
`fiche_reaffectee_sortie` (origine : débit dette 467110/467120, crédit charge 622100/622200) et
`fiche_reaffectee_entree` (destination : écriture inverse) — jamais par la liaison 181. Les fiches
calculées avant cette règle se réalignent avec
`php artisan commissions:realigner-sites-fiches` (aperçu ; `--appliquer` pour écrire).

Une fiche sans aucune commission rattachable reste `site_id = null` et remonte dans la ligne
« Sans agence » (statut « Données incomplètes »). Avant le 2026-09-27, les commissions de transfert
n'étaient pas rattachées (lecture d'un `site_id` inexistant sur le transfert) : leurs fiches
tombaient à tort dans « Sans agence ».

## Situation de trésorerie — vue de lecture

L'écran "Situation de trésorerie" (`/backoffice/comptabilite/tresorerie/situation`,
`App\Http\Controllers\Comptabilite\SituationTresorerieController`) répond à « combien y a-t-il
actuellement dans chaque caisse/banque/mobile money de chaque agence ? » — un manque identifié
lors de la revue produit du 2026-09-13 (les écrans existants couvrent la configuration des
supports, l'historique des mouvements et les besoins de financement, mais pas le solde courant).
Vue de lecture pure sur `situationParSupport()` (donc sur `compta_ecritures`), agrégée par site et
par type de support sur l'écran liste, détaillée par support sur l'écran par agence (`show`).
Ne duplique jamais le détail entrées/sorties, déjà couvert par le Journal financier (lien direct
depuis l'écran détail). Isolation par organisation, et par site pour les non-admin
(`SiteScopeService`), même convention que les autres écrans du module.

**Situation = où est l'argent** : elle inclut les caisses dédiées aux agents (chacune avec son
solde propre, distinct de la caisse de l'agence du même site). Ce n'est **pas** le « disponible »
du Financement — cf. ci-dessous.

## Cycle de vie d'un support de trésorerie (Brouillon → Actif → Inactif)

Décision du 2026-09-19 (ADR [0002](adr/0002-cycle-de-vie-support-tresorerie.md)). **Tout** support —
caisse, banque, Mobile Money, caisse dédiée à un agent — suit le même cycle :

| Statut | Signification | Utilisable ? |
|---|---|---|
| **Brouillon** | Créé (écran Supports ou `CaisseAgentService::creer()`), jamais validé. | **Non**, nulle part. |
| **Actif** | Validé par un utilisateur habilité, en service. | Oui. |
| **Inactif** | Validé, puis désactivé (vide et sans mouvement en transit, cf. ci-dessous). Se réactive. | Non. |

Un **brouillon** se **supprime** définitivement ; un support **validé** (actif ou inactif) ne se
supprime jamais, il se désactive (ADR [0028](adr/0028-suppression-brouillon-et-desactivation-controlee-des-supports.md)).

- **Validation** (`SupportTresorerieValidationService::valider()`, route
  `POST comptabilite/tresorerie/supports/{support}/valider`) : brouillon → actif, avec la trace
  `valide_par_id` / `valide_le`. Permission dédiée **`tresorerie.valider_supports`**, distincte de
  `tresorerie.gerer_soldes_ouverture` (qui crée et modifie) : l'organisation peut confier la
  validation à un autre profil. **Portée** : même organisation, agence de l'utilisateur (les admins
  ont autorité sur toutes). Il n'y a **pas** de règle « créateur ≠ validateur » : la séparation se
  fait par l'attribution des permissions. Un support déjà validé ne se revalide pas (le
  `Gate::before` du super admin neutralise la policy : l'état est revérifié par le service et par
  l'indicateur `peut_valider` de l'écran).
- **Caisse dédiée** : à la validation, le service revérifie les conditions de la création — agent
  actif et rattaché à l'agence, **une seule caisse dédiée active par (agent, site)**. Créer un
  brouillon est refusé tant qu'une caisse active **ou un brouillon** existe pour le même (agent,
  site) — depuis le 2026-10-15 (ADR 0028) ; le message nomme le brouillon à valider ou supprimer.
  Même règle pour un compte Mobile Money d'agent, par opérateur.
- **Compte Mobile Money d'un agent** (ADR 0027) : même revérification à la validation — agent,
  **un seul compte actif par (agent, site, opérateur)**, numéro que ne porte aucun autre support.
- **Un brouillon ne s'active jamais par une simple modification** : `update` avec `actif = true`
  est refusé (erreur sur `actif`), et le modèle lève une `LogicException` en dernier recours. Sa
  modification (libellé, type, compte) reste possible.
- **Un brouillon est inutilisable** : hors Situation, hors disponible et position du Financement,
  hors listes des mouvements de fonds ; refusé côté serveur par `MouvementFondsService` (origine,
  destination, réception, versement) ; pas de solde d'ouverture avant validation
  (`SoldeOuvertureTresorerieService::enregistrer()`) ; ne reçoit aucun encaissement
  (`CaisseAgentResolver`, qui date la mise en service à `valide_le`, pas à la création).
- **Suppression d'un utilisateur** titulaire d'un support dédié (caisse ou compte Mobile Money) en
  **brouillon** ou actif : refusée (sinon la FK `nullOnDelete` le transformerait en support d'agence).
- **Reprise de l'existant** : la migration marque tout support existant comme validé à sa date de
  création. Aucun changement d'usage ni d'état pour l'existant. Un support créé directement actif
  par du code (hors écran, ex. tests) est réputé validé — les deux seuls points de création
  applicatifs créent explicitement en brouillon.
- **Permission `tresorerie.valider_supports`** (nouvelle, refusée par défaut — aucun backfill des
  rôles existants ; présente dans les préréglages `admin_entreprise` et `comptable` du seeder, les
  deux rôles qui gèrent les supports). Le super admin la possède implicitement.
- **Solde d'ouverture** : acte distinct, sans dépendance avec la validation du support. Il n'est
  proposé qu'à partir d'un support validé.
- **Suppression d'un brouillon** (depuis le 2026-10-15, ADR 0028 —
  `SupportTresorerieSuppressionService::supprimer()`, route
  `DELETE comptabilite/tresorerie/supports/{support}`) : définitive, réservée à la permission
  **`tresorerie.supprimer_supports`** (portée : organisation + agence de l'utilisateur, admins :
  toutes ; préréglages et rattrapage : `admin_entreprise`, `comptable`). Refusée pour un support
  validé (actif ou inactif) — super admin compris — et pour un brouillon que référencerait une
  opération (mouvement, encaissement, paiement de fiche ou fournisseur, remboursement, solde
  d'ouverture). Le **sous-compte propre** d'un support dédié est supprimé avec lui s'il ne porte
  aucune écriture et n'est référencé nulle part ; un compte partagé (571000…) n'est jamais touché.
  Trace `deleted` au journal d'audit : auteur, date, fiche du support, motif facultatif.
- **Désactivation** : un support dédié ne se désactive que vide et sans versement, transfert ou
  approvisionnement en transit (ADR 0001, 0018, 0027). **Depuis le 2026-10-15 (ADR 0028), un
  support d'agence aussi** (`SupportAgenceDesactivationService`) : aucun mouvement de fonds Envoyé
  ou Contesté qui en part ou y arrive, et solde nul au grand livre (positif ou négatif) — sauf si
  un autre support actif de la même agence porte le même compte comptable (solde indiscernable,
  resté visible sur l'autre). La réactivation n'est pas contrôlée côté solde. Désactivation et
  réactivation sont tracées (`status_changed` au journal d'audit).

**Écran** : une seule colonne **Statut** (`StatusDot` : Brouillon, Actif, Inactif) ; bouton
« Valider » (avec confirmation) sur un brouillon, pour qui a la permission dans le périmètre ;
« Supprimer le brouillon » dans le menu ⋮ (indicateur serveur `peut_supprimer`, fenêtre rappelant
support, agence, responsable et compte, motif facultatif) ; le
solde d'ouverture n'est plus un second statut dans la liste — il n'y apparaît qu'en **alerte
ambre** quand une action est requise sur un support actif d'agence (« à saisir », ou « à valider ·
montant · non compté dans le solde »), et son détail (montant, état) est en lecture seule dans
« Modifier le support », avec la trace « Validé le … par … ».

## Caisses dédiées à un agent (Trésorerie > Supports)

Décision du 2026-09-19 (ADR [0001](adr/0001-caisse-dediee-agent-sous-compte.md)), phase 1
livrée : modèle + écran Supports. Une caisse dédiée est un support de type **Caisse** rattaché à
un agent (`agent_id`) et à un site, destinée à recevoir les encaissements en espèces de cet agent.

**Règles garanties côté serveur** (`CaisseAgentService`, jamais seulement par l'interface) :

- **Un sous-compte comptable propre par caisse** (571001, 571002... sous le compte racine 571000),
  créé automatiquement à la création de la caisse, numéroté par organisation et jamais réattribué.
  C'est ce qui rend son solde distinguable de celui de la caisse de l'agence : `compta_ecritures`
  ne porte que compte + site, pas de support.
- L'agent doit appartenir à l'organisation, être actif et **rattaché au site** (`user_sites`).
  Aucune contrainte de rôle : un agent est un utilisateur, pas un rôle.
- Une caisse dédiée est créée en **brouillon** et validée comme tout support (cf. « Cycle de vie
  d'un support de trésorerie » ci-dessus) ; seule une caisse **active** est utilisable.
- **Une seule caisse dédiée active par (agent, site)** — nécessaire à la phase 2 (routage
  automatique des encaissements en espèces). Un agent rattaché à deux sites peut avoir une caisse
  par site. Un agent dont la caisse est désactivée peut en recevoir une nouvelle.
- Type (toujours Caisse), compte et agent sont **figés** après création : seuls le libellé et
  l'activation se modifient.
- Une caisse qui détient de l'argent (solde ≠ 0 au grand livre) **ne peut pas être désactivée** ;
  la réactivation est refusée si une autre caisse active existe pour le même (agent, site).
- **Pas de solde d'ouverture** : la caisse démarre à 0, et l'enregistrement d'un solde d'ouverture
  est refusé. L'argent y arrive par les encaissements en espèces de l'agent (phase 2) ou par un
  transfert depuis la caisse de l'agence (phase 3).
- **Sans caisse dédiée active sur le site de la facture, un encaissement en espèces est refusé**
  (règle du 2026-09-23, `CaisseAgentResolver::garantirCaissePourEspeces()`) : plus aucun espèce ne
  peut arriver sur le compte partagé 571000 sans responsable. Mobile Money, virement et chèque ne
  sont pas concernés. Les encaissements antérieurs ne sont pas reclassés — les lister avec
  `php artisan encaissements:diagnostiquer-destination` (lecture seule ; cf. `docs/encaissements.md`,
  « Espèces : caisse dédiée obligatoire »).
- La suppression d'un utilisateur qui est responsable d'une caisse dédiée **active ou en brouillon** est refusée
  (`DestroyUserController`) : sinon la FK `nullOnDelete` la transformerait silencieusement en
  support d'agence et son argent entrerait dans le disponible. Une caisse déjà désactivée (donc
  vide) ne bloque pas.

**Effets sur le reste de la trésorerie** :

| Vue | Caisses dédiées |
|---|---|
| **Situation** (`situationParSupport()`) | **Incluses** — c'est « où est l'argent ». |
| **Disponible du Financement** (`disponiblePourSite()`) | **Exclues** — l'argent d'un agent n'est utilisable par l'agence qu'une fois versé et réceptionné. Il ne réduit donc pas le « à financer par le siège ». |
| **Position fiable** (`FinancementAgenceService::positionFiable()`) | **Exclues** — une caisse dédiée sans solde d'ouverture ne rend jamais le site « non fiable ». |
| **Mouvements de fonds entre agences** | **Interdites** en origine comme en destination (`MouvementFondsService`, garde serveur ; les listes de l'écran les excluent aussi). Leur solde passera par un versement vers la caisse de l'agence (phase 3). |
| **Journal financier** | Incluses, filtrables par compte (chaque caisse a son sous-compte). |

**Écran** (`/backoffice/comptabilite/tresorerie/supports`) : liste Agence / Caisse / Compte (numéro
du compte comptable du support, colonne dédiée) / Nature / Responsable / Solde / Statut / Actions,
solde calculé depuis le grand livre (y compris pour un support désactivé),
filtres serveur (agence `site_ids[]`, statut, type, nature, agent) via `DataFilters` en
`trigger-only`, création dans un dialogue « Créer une caisse » avec choix de la nature dans une
liste déroulante (« Caisse de l'agence » ou « Dédié à un agent », ce dernier demandant ensuite le
type : caisse en espèces ou compte Mobile Money, ADR 0027). Depuis la phase 3,
**lecture ouverte à `tresorerie.read`**, limitée aux agences de l'utilisateur (admins : toutes) ;
création, modification et soldes d'ouverture restent sous `tresorerie.gerer_soldes_ouverture` (les
données de gestion — utilisateurs, comptes comptables — ne sont même pas envoyées à un simple
lecteur).

**Phase 2 (livrée le 2026-09-19) — routage des encaissements** : un encaissement en espèces
enregistré par un agent qui a une caisse dédiée active sur le site de la facture débite le
sous-compte de SA caisse au lieu de 571000 (`CaisseAgentResolver`, conditions et exceptions dans
[encaissements.md](encaissements.md), section « Comptabilisation : caisse dédiée de l'agent »).
L'argent y est visible dans la Situation, jamais dans le disponible du Financement.

**Phase 3 (livrée le 2026-09-19) — versement d'une caisse dédiée vers la caisse de l'agence** :
parcours Supports → caisse agent → « Verser à l'agence » → Envoyer, puis Mouvements → « Confirmer
réception ». C'est un `MouvementFonds` de **nature `interne_caisses`** (même table, même référence
`MVT-AAAA-NNNNN`, mêmes statuts et mêmes écritures via le compte de transit 588000 que les
mouvements entre agences).

- **Envoyé** (`MouvementFondsService::verserCaisseAgent()`, création + envoi en une opération, sans
  brouillon) : débit 588000 / crédit sous-compte de la caisse de l'agent — la caisse de l'agent
  baisse tout de suite, celle de l'agence n'augmente pas. **Reçu** : débit caisse de l'agence /
  crédit 588000, confirmé par un **autre utilisateur** ; le transit est alors soldé et l'argent
  redevient disponible pour l'agence. Aucun produit, charge ni encaissement client.
- **Contrôles serveur, sous verrou sur la caisse source** : source = caisse dédiée active ;
  destination = caisse (type Caisse) **d'agence** active, du **même site** et de la même
  organisation (jamais une banque, un compte Mobile Money ni la caisse d'un agent) ; montant > 0 et
  **au plus égal au solde de la caisse au grand livre** (deux versements successifs relisent le
  solde déjà diminué). La caisse de destination est fixée à l'envoi : la réception la confirme, elle
  ne la remplace pas, et exige qu'elle soit toujours active.
- **Confirmer / contester = permission du rôle** (révision du 27/09/2026, ADR 0001, qui remplace la
  séparation envoi/réception du 2026-09-19) : `tresorerie.recevoir` confirme la réception,
  `tresorerie.rejeter` conteste — **y compris le versement qu'on a soi-même envoyé**. Plus aucune
  dérogation propre au super admin. Traçabilité : `sent_by` et `received_by` sont enregistrés, et
  l'écran Mouvements affiche « Confirmé par l'expéditeur » quand ce sont la même personne
  (`MouvementFonds::confirmeParExpediteur()`), à titre d'information uniquement.
- **Contestation / retour** : réutilisés tels quels (Contesté → Reçu, ou → Retourné qui recrédite la
  caisse de l'agent). Pas d'annulation après l'envoi. Une caisse ne peut pas être désactivée tant
  qu'un de ses versements est Envoyé ou Contesté.
- **Permission `tresorerie.verser`** (nouvelle, refusée par défaut — aucun backfill des rôles
  existants ; présente dans les préréglages admin, manager et comptable du seeder). Portée : agence
  de l'utilisateur ; sans `tresorerie.envoyer` (hors responsable) on ne verse que **sa propre**
  caisse. La réception reste sous `tresorerie.recevoir`. Le `Gate::before` du super admin neutralise
  les policies : l'état de la caisse est donc revérifié par le service, et les
  indicateurs `peut_*` de l'écran Mouvements vérifient désormais l'état du mouvement explicitement
  (un super admin ne voit plus toutes les actions sur une ligne terminée).
- **Financement** : les versements internes sont exclus de « fonds en transit » et de « déjà
  financé » (`TresorerieDisponibiliteService`) — ce n'est pas un financement du siège. Pendant l'état
  Envoyé, l'argent n'est compté dans aucun solde (ni caisse de l'agent, ni disponible de l'agence) :
  il est au compte de transit 588000.
- **« En cours de versement »** (affichage, 2026-09-20) : pour que cet argent ne semble jamais
  disparaître, les écrans le signalent **à part**, sans jamais l'ajouter à un solde —
  **Solde ≠ en cours de versement ≠ reçu**. Le calcul est une simple lecture des mouvements
  (`TresorerieDisponibiliteService::versementsEnCours()`) : versements `interne_caisses` **Envoyé ou
  Contesté** (un litige non résolu laisse l'argent en transit), par caisse source, envoyés au plus tard
  à la date de situation. Aucune écriture, aucun solde ni workflow Envoyé → Reçu n'est modifié ; le
  grand livre reste la source de vérité. Où le voir :
  - **Supports** : 4ᵉ carte « En cours de versement » (montant + « N à confirmer », 0 GNF
    sans versement), et sous le solde de la caisse qui verse « En cours de versement : X GNF » —
    solde actuel + en cours = ce que la caisse détenait avant le versement. Les deux suivent les
    filtres, comme le solde total.
  - **Situation** (liste et fiche d'une agence) : bandeau « X GNF en cours de versement » et mention
    sous le total de l'agence / le solde de la caisse concernée, seulement quand un versement est en
    cours. Le total de la Situation n'est pas modifié. À une date passée, un versement reçu après
    cette date y est encore « en cours » ; un versement retourné depuis n'est pas retrouvé (le retour
    n'est pas daté sur le mouvement) — cas rare, sans effet à la date du jour.
  - **Mouvements** : « En attente de confirmation » sous le statut de tout versement Envoyé, visible
    de l'envoyeur comme du destinataire.
  Après la réception : la caisse de l'agence est créditée, « en cours de versement » retombe à 0.
- **Sens inverse — approvisionnement de la caisse d'un agent** (livré le 04/10/2026, [ADR
  0018](adr/0018-approvisionnement-caisse-agent.md)) : voir la section suivante.

### Approvisionnement de la caisse d'un agent (ADR 0018)

Une agence remet des espèces de **sa caisse** à la **caisse dédiée d'un agent** (même agence), par
exemple pour qu'il paie une commission en espèces (ADR 0009 : les espèces d'un paiement sortent de la
caisse dédiée du payeur).

- **Où** : Trésorerie → Supports, bouton « Approvisionner un agent » sur la ligne de la caisse de
  l'agence. On choisit l'agent (caisses dédiées actives de l'agence ; la sienne seulement si son
  rôle a `tresorerie.recevoir`), le montant
  (solde disponible affiché) et un motif facultatif. Nature du mouvement :
  `approvisionnement_caisse` (« Approvisionnement de caisse »), distincte du versement pour ne jamais
  mélanger les calculs qui supposent un versement agent → agence (en cours de versement, Financement,
  remises ADR 0016).
- **Aussi depuis Mouvements → Nouveau** (ajout du 12/10/2026, ADR 0018 point 9) : choisir la **même
  agence** en origine et en destination affiche « Support de trésorerie de destination » ; y choisir
  la **caisse d'un agent** (caisses d'agents actives de l'agence, mêmes règles de proposition que
  Supports, proposées seulement si le support d'origine est une caisse) envoie cet
  approvisionnement — bouton « Approvisionner la caisse », pas de brouillon ; la période de
  financement, le moyen de transfert, la référence externe et le justificatif ne s'appliquent pas
  (le commentaire devient le motif). Il faut `tresorerie.create` (accès à l'écran) **et**
  `tresorerie.envoyer` sur l'agence ; sans `tresorerie.envoyer`, l'agence d'origine n'est pas
  proposée en destination. La même liste propose aussi les **banques de l'agence** : c'est alors un
  dépôt en banque (section suivante). Si l'agence n'a ni banque ni caisse d'agent active, ou si le
  support d'origine est une banque, l'écran l'explique et bloque la validation. **Entre agences,
  rien ne change** : le support de destination est choisi par le destinataire à « Confirmer
  réception », et un support transmis à la création est ignoré (`MouvementFondsController::store()`).
- **Règles (serveur, `MouvementFondsService::approvisionnerCaisseAgent()`)** : source = caisse (type
  Caisse) **d'agence** active — jamais une banque, un Mobile Money ni la caisse d'un agent ;
  destination = caisse dédiée **active** du **même site** ; l'envoyeur n'approvisionne **sa propre
  caisse** que si son rôle a `tresorerie.recevoir` (sinon il ne pourrait pas confirmer et l'argent
  resterait bloqué en transit) ; montant > 0 et au plus égal au solde de la caisse source au grand livre (sous
  verrou). Création et envoi en une seule opération, comme le versement : pas de brouillon, donc pas
  d'annulation.
- **Droit d'envoyer** : `tresorerie.envoyer` + rattachement à l'agence (admins : toutes)
  — `CompteTresoreriePolicy::approvisionner()`. Ce droit ne donne jamais celui de confirmer pour un
  autre agent.
- **Réception par le titulaire** : **seul l'agent titulaire** de la caisse destinataire confirme
  (« J'ai reçu les espèces ») ou conteste — **aucune permission requise**, et ni un tiers, ni un
  administrateur, ni un super administrateur ne peuvent le faire à sa place
  (`MouvementFonds::receptionReserveeA()`, revérifiée par le service car le `Gate::before` du super
  admin court-circuite les policies).
- **Sa propre caisse (révision du 04/10/2026)** : un responsable (admin, manager…) gère à la fois sa
  caisse dédiée et celle de l'agence. Il peut s'approvisionner lui-même et confirmer lui-même la
  réception si son rôle a `tresorerie.recevoir` (contester : `tresorerie.rejeter`), comme pour un
  versement (ADR 0001). L'auto-confirmation est tracée (`sent_by` = `received_by`, « Confirmé par
  l'expéditeur » dans Mouvements). Sans ces permissions, sa caisse ne lui est pas proposée et le
  serveur refuse.
- **Contestation / retour** : l'agent conteste (« je n'ai rien reçu ») ; le retour est constaté
  **côté agence** (`tresorerie.confirmer_retour`), jamais par l'agent lui-même ; il contrepasse la
  pièce d'envoi et recrédite la caisse de l'agence. Un approvisionnement contesté reste confirmable
  par l'agent (l'argent a finalement été reçu).
- **Soldes et écritures** : mêmes pièces que tout mouvement — envoi : débit 588000 (transit) / crédit
  caisse de l'agence ; réception : débit sous-compte de la caisse de l'agent (571001…) / crédit 588000.
  Tant que l'agent n'a pas confirmé, le montant n'est dans **aucun** solde et n'est pas utilisable.
- **Traçabilité** : `sent_by` (remis par) et `received_by` (reçu par), avec l'**heure** de chaque
  étape (`sent_at`, `received_at`, ajoutés le 04/10/2026 pour tous les mouvements ; nuls pour les
  mouvements antérieurs). L'écran Mouvements affiche la date et l'heure quand elles sont connues.
- **Affichages** :
  - **Supports** : sous le solde de la caisse de l'agent, « À confirmer par l'agent : X GNF »
    (`TresorerieDisponibiliteService::approvisionnementsEnCours()`, lecture seule, jamais ajouté au
    solde).
  - **Mouvements** : affiché caisse → caisse, « À confirmer par <agent> » tant qu'Envoyé ou Contesté ;
    « Confirmer réception » et « Contester » n'apparaissent que chez l'agent bénéficiaire.
  - **Ma situation** (tous les rôles) : bloc « Espèces à confirmer » avec « Confirmer la réception »
    et « Contester » ; badge sur le menu « Ma situation ». L'agent n'a besoin d'aucun accès à la
    trésorerie.
  - **Fiche caisse** (onglet Caisse du rapport) : catégorie « Approvisionnements reçus de l'agence ».
- Une caisse d'agent ne peut pas être désactivée tant qu'un approvisionnement vers elle est Envoyé
  ou Contesté.
- **Non traité** : l'approvisionnement direct entre deux caisses d'agents (l'argent passe toujours
  par la caisse de l'agence). Le solde de la caisse source est contrôlé à l'envoi pour **toutes** les
  natures de mouvement (`MouvementFondsService::envoyer()`).

### Dépôt en banque (ADR 0026)

Une agence dépose sur **sa banque** les espèces de **sa caisse** ou le solde d'un de **ses comptes
Mobile Money** (livré le 13/10/2026, [ADR 0026](adr/0026-depot-en-banque-depuis-caisse-ou-mobile-money.md)).
Entre deux agences, rien de nouveau : caisse → banque y passait déjà par un mouvement ordinaire, la
banque étant choisie par le destinataire à la réception.

- **Où** : Mouvements → Nouveau, **même agence** en origine et en destination, puis une banque dans
  « Support de trésorerie de destination » (groupe « Banques de l'agence », au-dessus des « Caisses
  d'agents »). Bouton « Déposer en banque », pas de brouillon. La référence externe (n° de
  bordereau) et le justificatif sont proposés, facultatifs ; la période de financement et le moyen
  de transfert ne s'appliquent pas. Nature du mouvement : `depot_banque` (« Dépôt en banque »).
- **Règles (serveur, `MouvementFondsService::deposerEnBanque()`)** : source = caisse (type Caisse)
  ou Mobile Money **d'agence** actif — jamais une banque, jamais la caisse d'un agent (elle se verse
  d'abord à la caisse de l'agence) ; destination = banque **active** du **même site** ; montant > 0
  et au plus égal au solde du support source au grand livre (sous verrou). `moyen_transfert` est
  déduit de la source (`especes` ou `mobile_money`). Un Mobile Money n'approvisionne jamais la
  caisse d'un agent.
- **Droit d'envoyer** : `tresorerie.create` (accès à l'écran) et `tresorerie.envoyer` + rattachement
  à l'agence (admins : toutes) — `CompteTresoreriePolicy::deposerEnBanque()`.
- **Réception** : `tresorerie.recevoir` sur l'agence, **l'envoyeur compris** — même règle que le
  versement (ADR 0001), auto-confirmation tracée (« Confirmé par l'expéditeur »). La banque est
  fixée à l'envoi : « Confirmer réception » ne demande aucun choix et le service refuse tout autre
  support. Contestation (`tresorerie.rejeter`) et retour (`tresorerie.confirmer_retour`, qui
  recrédite le support source) : réutilisés tels quels.
- **Soldes et écritures** : envoi — débit 588000 (transit) / crédit compte du support source ;
  réception — débit compte de la banque (521000…) / crédit 588000. Tant que le dépôt n'est pas
  confirmé, le montant n'est dans **aucun** solde ; le disponible de l'agence (Financement) baisse
  d'autant jusqu'à la confirmation. Les frais éventuels ne sont pas saisis ici.
- **Affichages** : Mouvements — affiché support → support, « En attente de confirmation » tant
  qu'Envoyé ; compté dans le badge « mouvements à confirmer » (section suivante). Les calculs propres
  aux autres natures (en cours de versement, approvisionnements à confirmer, fonds en transit,
  remises) ne le comptent pas.
- **Non traité** : retrait banque → caisse, caisse ↔ Mobile Money, dépôt direct depuis la caisse
  d'un agent, bouton dédié sur l'écran Supports.

**Phase suivante (non livrée)** : 4) fiche caisse (encaissements, versements, solde, historique).
Le calcul existe depuis le 26/09/2026 : `FicheCaisseService` (tableau de caisse tiré du grand livre,
versements, écritures) et le composant `components/tresorerie/CaisseFiche.vue`, utilisés par l'onglet
Caisse du rapport d'activité ([rapports.md](rapports.md), RAP-008) — la fiche caisse doit les
réutiliser, pas recalculer.

## Compte Mobile Money dédié à un agent (ADR 0027)

ADR [0027](adr/0027-compte-mobile-money-dedie-agent.md). Lot 1 (2026-10-13) : le compte existe, se
crée, se valide et s'affiche. Lot 2 (2026-10-14) : il se transfère au Mobile Money de l'agence (cf.
« Transfert vers le Mobile Money de l'agence » ci-dessous). Lot 3 (2026-10-14) : **tout
encaissement Mobile Money arrive sur ce compte**, jamais directement sur celui de l'agence ; sans
compte actif pour l'opérateur, l'agent ne peut pas encaisser en Mobile Money (cf.
[encaissements.md](encaissements.md), « Mobile Money : sur le compte de l'agent »).

**Règles garanties côté serveur** (`CaisseAgentService::creerCompteMobileMoney()`) :

- Support de type **Mobile Money** rattaché à un agent (`agent_id`), une agence et un **opérateur**
  (`operateur_mobile_money`, hors « Autre »). **Aucun numéro de portefeuille** n'est demandé ni
  conservé (donnée sensible, ADR [0030](adr/0030-suppression-du-numero-des-supports-de-tresorerie.md), 2026-10-16).
- **Un seul compte actif par (agent, site, opérateur).** La caisse en espèces de l'agent est un
  support distinct : un agent peut avoir sa caisse **et** un compte par opérateur dans la même agence.
- ~~**Un portefeuille = un seul compte**~~ : règle **abandonnée le 2026-10-16** (ADR [0030](adr/0030-suppression-du-numero-des-supports-de-tresorerie.md)) —
  sans numéro, elle ne peut plus être contrôlée. Deux comptes d'agents peuvent donc représenter le
  même portefeuille réel sans que l'application le détecte.
- **À la création, aucun compte actif ou en brouillon** du même opérateur pour cet agent dans cette
  agence (ADR 0028).
- **Un sous-compte comptable propre**, créé automatiquement sous le compte de l'opérateur :
  numéro du compte de l'opérateur suivi de 3 chiffres (561100001, 561100002… sous 561100), soit
  999 comptes par opérateur et par organisation. Le compte de l'opérateur est lu dans
  `compta_mappings` (`mobile_money:<détail>`, rôle `tresorerie`) — jamais un numéro codé en dur ;
  sans paramétrage pour l'opérateur, la création est refusée.
- Créé en **brouillon**, validé comme tout support ; **aucune écriture** à la création, **pas de
  solde d'ouverture** (refusé) : il démarre à 0.
- Agent, agence, opérateur et sous-compte sont **figés**. Seuls le libellé et l'activation se
  modifient.
- Il ne se désactive que vide ; sa réactivation revérifie qu'aucun autre compte actif du même
  opérateur n'existe pour l'agent dans l'agence.
- **Créations simultanées** : la transaction prend ses verrous (agent, puis compte de l'opérateur)
  **avant toute lecture ordinaire**. Sous MySQL (`REPEATABLE READ`), une transaction fige ce qu'elle
  voit à sa première lecture non verrouillante : lue avant l'attente du verrou, elle ignorerait le
  compte qu'une création concurrente vient d'enregistrer. Les créations d'un même opérateur sont
  donc sérialisées, numérotées à la suite, et un même agent demandé deux fois au même instant
  (double clic) n'obtient qu'un compte. Filets de sécurité : la contrainte unique
  (`organization_id`, `numero`) de `compta_comptes` (numéro du sous-compte comptable), et la
  validation, qui refuse un second compte actif pour le même (agent, agence, opérateur).

**Étanchéité avec les caisses en espèces** — un support dédié de type Mobile Money n'est jamais
traité comme une caisse (`CompteTresorerie::caissesDediees()` / `isCaisseDediee()`, à utiliser pour
tout ce qui concerne les espèces d'un agent, au lieu de `dediees()` / `isDediee()`) :

| Sujet | Comportement |
|---|---|
| Routage et autorisation des espèces (`CaisseAgentResolver`) | Ignoré : sans caisse en espèces, l'agent ne peut toujours pas encaisser en espèces. |
| Versement vers la caisse de l'agence, approvisionnement, dépôt en banque | Refusé comme origine et comme destination ; aucun bouton « Verser ». |
| Mouvements de fonds entre agences | Interdit en origine comme en destination. |
| Encaissement (`MoyensEncaissementResolver::*PourEncaisseur`) | Depuis le lot 3 : seul support Mobile Money proposé et accepté à l'encaissement, et uniquement à son titulaire. |
| Paiements sortants (`MoyensEncaissementResolver::parSite()`, `DecaissementSupportResolver`) | Jamais proposé : on paie depuis les supports de l'agence. |
| « Mobile Money dû encore chez les agents » (ADR 0016, depuis le lot 3) | Le Mobile Money dû à d'autres agences et encore sur les comptes des agents n'est pas déduit une deuxième fois du disponible. |
| Disponible et position fiable du Financement | Exclu, comme tout support dédié. |
| « Espèces dues encore chez les agents » (ADR 0016) | Exclu : seules les caisses en espèces comptent. |
| Situation de trésorerie | Inclus, dans la colonne Mobile Money de son agence. |
| Rapport d'activité, onglet Caisse | Exclu : ce n'est pas une caisse. |
| Suppression de l'utilisateur titulaire | Refusée tant que le compte est actif ou en brouillon. |

**Écran** : Trésorerie → Supports → « Nouvelle caisse » → nature « Dédié à un agent » → type
« Compte Mobile Money » (opérateur, numéro, agent). Badge de nature « {Opérateur} dédié » ; la
carte « Caisses dédiées » ne compte que les caisses en espèces.

**Tests** : `CompteMobileMoneyAgentTest`, `CompteTresorerieMobileMoneyAgentControllerTest`,
`CompteTresorerieNumeroTest` (comparaison des numéros), les cas ajoutés à
`FinancementAgenceServiceTest` et `RapportActiviteTest`, le parcours E2E « créer le compte Mobile
Money dédié à un agent » (`tresorerie-financement-flow.spec.ts`) et
`CompteMobileMoneyAgentConcurrenceTest` — créations réellement simultanées, un processus PHP et une
connexion MySQL par création, sur une base temporaire propre au test, créée puis supprimée (il se
saute sans serveur MySQL, comme `VarianteStockConcurrenceTest`).

### Transfert vers le Mobile Money de l'agence (ADR 0027, lot 2)

L'agent a transféré, sur son téléphone, l'argent de son portefeuille vers celui de son agence.
L'application **constate** ce transfert : elle ne l'exécute pas et ne le vérifie pas auprès de
l'opérateur — la confirmation de réception par l'agence est le contrôle.

- **Mouvement de fonds de nature `transfert_mobile_money`** (« Transfert Mobile Money »), créé et
  envoyé en une seule action (`MouvementFondsService::transfererMobileMoneyAgent()`), même circuit
  que le versement de caisse : Envoyé → Reçu, ou Contesté → Retour confirmé.
- **Origine** : compte Mobile Money dédié **actif**. **Destination** : compte Mobile Money **de
  l'agence**, actif, de la même agence et du **même opérateur**, fixé à l'envoi (la réception le
  confirme sans le choisir).
- **Montant et frais** — une seule formulation, celle de l'ADR 0016 point 6 :

  | Champ | Sens |
  |---|---|
  | `montant` | ce que l'agence reçoit |
  | `frais` | frais de l'opérateur, **en sus**, charge de l'agence de l'agent |
  | sortie du compte de l'agent | `montant` + `frais` (`MouvementFonds::sortieTotale()`) |

  Les frais se saisissent **à chaque transfert** : 0 est accepté, l'absence de saisie est refusée.
  Le solde du compte de l'agent doit couvrir montant + frais (contrôle sous verrou, à l'envoi).
- **Référence de la transaction** obligatoire, normalisée (espaces retirés, majuscules) et **unique
  dans l'organisation** parmi les transferts : colonne technique
  `mouvements_fonds.cle_reference_transfert` (`organisation|RÉFÉRENCE`) + index unique, comme
  l'ADR 0014. Elle ne peut pas non plus être celle d'un encaissement Mobile Money déjà enregistré.
  Un transfert retourné garde sa référence : elle ne se réutilise pas.
- **Écritures** (site de l'agence) :

  | Moment | Pièce | Débit | Crédit |
  |---|---|---|---|
  | Envoi | `mouvement_fonds_envoye` | 588000 transit (montant) | sous-compte de l'agent (montant) |
  | Envoi, si frais > 0 | `frais_transfert_fonds` | charge `charge_frais_transfert` — 631800 (frais) | sous-compte de l'agent (frais) |
  | Réception | `mouvement_fonds_recu` | compte Mobile Money de l'agence (montant) | 588000 transit (montant) |

  Les frais ont leur **propre pièce** : un transfert contesté puis retourné contrepasse l'envoi (le
  montant revient sur le compte de l'agent), jamais les frais, qui restent une charge. Le compte
  631800 « Frais de transfert de fonds » est provisoire, à valider par le comptable ; il se
  reparamètre dans `compta_mappings` (événement `frais_transfert_fonds`, rôle
  `charge_frais_transfert`).
- **Droits**, ceux du versement de caisse : enregistrer = `tresorerie.verser` sur son propre
  compte, ou avec `tresorerie.envoyer` celui d'un autre agent de l'agence
  (`CompteTresoreriePolicy::transfererMobileMoney()`) ; confirmer = `tresorerie.recevoir` sur
  l'agence, l'envoyeur compris (« Confirmé par l'expéditeur ») ; contester = `tresorerie.rejeter` ;
  constater le retour = `tresorerie.confirmer_retour`.
- **Ne solde jamais une dette inter-agences** : aucun encaissement n'est rattaché au mouvement, et
  la contrepartie est le transit, jamais la liaison 181000.
- **Suivi** : tant qu'il n'est pas reçu, le montant est « En cours de transfert » sous le solde du
  compte de l'agent (jamais additionné au solde) et compte dans le badge « Mouvements à confirmer »
  de l'agence. Un compte ne se désactive pas pendant un transfert envoyé ou contesté.
- **Écran** : Trésorerie → Supports → « Transférer à l'agence » sur la ligne du compte (indicateur
  serveur `peut_transferer`) ; la liste des Mouvements affiche la référence et les frais.
- **Migrations** : `2026_10_14_100000` (colonnes `frais` et `cle_reference_transfert`, facultatives)
  et `2026_10_14_100100` (compte 631800 et mapping pour les organisations existantes).
- **Tests** : `TransfertMobileMoneyAgentTest`.

## Notification — mouvements de fonds à confirmer

Livré le 22/09/2026. Un mouvement de fonds **entre agences** (nature `inter_sites` — remise au
siège ou financement, jamais un versement `interne_caisses`, déjà signalé « En attente de
confirmation » sur l'écran Mouvements, cf. ci-dessus) passé à l'état **Envoyé** doit se voir sans
que le site destinataire ait à consulter la liste : mêmes deux surfaces que
`transferts_a_receptionner` (Logistique > Réceptions), réutilisées à l'identique plutôt qu'un
nouveau mécanisme de notification.

- **Calcul** : `HandleInertiaRequests::mouvementsFondsAConfirmer()` — compte les `MouvementFonds`
  `organization_id` de l'utilisateur, `nature = inter_sites`, `reglement_agences` (ADR 0012) ou
  `depot_banque` (ADR 0026, depuis le 13/10/2026 : la destination est alors l'agence elle-même),
  `statut = envoye`, pour un
  utilisateur ayant la permission **`tresorerie.recevoir`** (celle vérifiée par
  `MouvementFondsPolicy::recevoir()`). Un **admin** (`isAdmin()`) voit le compteur **org-wide**,
  sans filtre de site ; un **non-admin** ne voit que les mouvements dont `site_destination_id` est
  l'un de ses sites (`user_sites`). Partagé à chaque page via Inertia comme
  `mouvements_fonds_a_confirmer`.
- **Pas de notification persistée** : ce n'est ni une ligne en base ni un événement — un compteur
  live, relu à chaque navigation. Il n'y a donc rien à marquer « lu » : le badge disparaît de
  lui-même dès que le mouvement change de statut (confirmation `Envoyé → Reçu`, ou contestation).
- **Dérogation admin, contrairement à `transferts_a_receptionner`** : incident constaté le
  22/09/2026 — un super admin rattaché uniquement au Siège avait envoyé un mouvement vers une
  autre agence et ne voyait aucun badge, alors que l'écran Mouvements lui permettait déjà de
  cliquer « Confirmer réception » sur ce même mouvement (`MouvementFondsPolicy::recevoir()` laisse
  un admin agir même sans y être personnellement affecté, et `mouvementsVisibles()` lui montre déjà
  tous les mouvements de l'organisation). Sans la dérogation, un admin pouvait donc AGIR sur un
  mouvement sans jamais être PRÉVENU. Corrigé en alignant le compteur sur ces deux comportements
  admin déjà existants. `transferts_a_receptionner` (Logistique > Réceptions), lui, n'a **pas**
  cette dérogation — limite pré-existante, non corrigée ici (hors périmètre de ce chantier).
- **Affichage** :
  - Badge rouge sur le menu **Comptabilité > Trésorerie > Mouvements** (`AppSidebar.vue`),
    agrégé automatiquement vers les niveaux parents (« Trésorerie », « Comptabilité ») par
    `NavMainItem.vue::parentBadge()` — aucune logique d'agrégation propre à ajouter.
  - Bloc dédié dans la cloche de notifications (`AppSidebarHeader.vue`), même gabarit que les
    blocs « Rupture de stock » / « Messages contact » déjà présents, comptabilisé dans le total
    affiché sur l'icône. Le lien mène vers
    `/backoffice/comptabilite/tresorerie/mouvements?statut=envoye` (filtre `statut` déjà existant
    de l'écran Mouvements) ; la portée par agence de l'utilisateur reste appliquée côté serveur
    par `MouvementFondsController::mouvementsVisibles()`.
- **Exclusions explicites** : `interne_caisses` (a son propre affichage « En attente de
  confirmation »), tout statut autre qu'Envoyé (Brouillon, Reçu, Annulé, Contesté, Retourné —
  Contesté n'est volontairement pas compté ici : la destination a déjà agi en contestant, la
  balle est côté origine via `tresorerie.confirmer_retour`), et toute autre organisation.

## Journal financier — vue de lecture

L'écran "Journal financier" (`/backoffice/comptabilite/journal`,
`App\Http\Controllers\Comptabilite\JournalFinancierController`) est une **vue de lecture pure**
sur `compta_ecritures`/`compta_pieces`, restreinte aux lignes portant sur un compte de
`compta_supports_tresorerie` — aucune table parallèle, aucune duplication. "Entrée"/"sortie" est
dérivé du débit/crédit de la ligne (même logique que `TresorerieDisponibiliteService`), jamais
stocké séparément. Filtres : agence (`site_ids[]`, via `DataFilters.vue`), année/mois, journal,
événement, compte, sens, référence. Le drill-down vers les autres lignes de la même pièce est
intégré à chaque ligne (pas de navigation supplémentaire). Isolation stricte par organisation, et
par site pour les utilisateurs non-admin (`SiteScopeService`).

Remplace l'ancien `JournalTresorerieController`/`journal_tresorerie` (registre de trésorerie
opérationnel indépendant, supprimé le 2026-08-22 après avoir raccordé son dernier flux dépendant :
le versement de cashback, désormais comptabilisé via `CashbackComptabilisationService`).

## Données métier sources (en amont de la compta générale)

| Table | Rôle | Alimente `compta_pieces` via | Événement(s) |
|---|---|---|---|
| `depenses` | Dépenses (interne ou imputée à un tiers) | `DepenseComptabilisationService` | `depense_interne_validee`, `depense_avance_tiers_validee` |
| `paiement_fiches` + `paiement_fiche_lignes` + `paiement_fiche_paiements` | Fiches de paiement propriétaires/livreurs/sites/consultants (commissions à régler) | `FicheComptabilisationService` | `fiche_proprietaire_validee`, `fiche_livreur_validee`, `fiche_site_validee`, `fiche_consultant_validee`, `paiement_proprietaire`, `paiement_livreur`, `paiement_site`, `paiement_consultant`, `regularisation_cloture_fiche` |
| `paiement_fiche_paiements_annules` | Paiement de fiche supprimé (ADR 0069) : même identifiant que le paiement d'origine, donc `source_id` de sa pièce et de sa contrepassation ; clé d'opération, détail, `annule_par`, `annule_le`. Sa clé ne recrée jamais de paiement | — (la contrepassation est faite à la suppression) | — |
| `commissions_ventes` / `commissions_logistiques` + tables de parts/ajustements | Calcul des commissions par vehicule/livreur/site/consultant | Indirectement, via les fiches de paiement qui les agrègent | — |
| `factures_ventes` | Facturation client | `VenteComptabilisationService` | `vente_facturee` |
| `encaissements_ventes` | Encaissement client. `site_encaissement_id` = agence qui a réellement reçu l'argent (celle de la facture, sauf encaissement dans une autre agence — ADR 0012 ; historique repris avec le site de la facture) | `VenteComptabilisationService` | `encaissement_vente_recu`, `encaissement_vente_pour_compte` |
| `mouvement_fonds_encaissements` | Lignes d'un règlement inter-agences (ADR 0012) : encaissements précis reversés par un mouvement `reglement_agences`. `encaissement_actif_id` (unique, NULL une fois le règlement annulé/retourné) interdit en base qu'un encaissement soit dans deux règlements actifs | — (écritures portées par le mouvement) | — |
| `paie_paiements` | Paiement de salaire | `PaieComptabilisationService` (jambe trésorerie uniquement, pas d'engagement préalable) | `paiement_salaire` |
| `mouvements_fonds` | Mouvement de fonds interne agence ↔ siège (remise/financement), ou — `nature = interne_caisses` depuis le 2026-09-19 — versement d'une caisse dédiée à un agent vers une caisse de l'agence, au sein d'un même site (cf. « Caisses dédiées à un agent » ; `nature` vaut `inter_sites` pour tout l'existant), ou — `nature = reglement_agences` depuis le 2026-09-29 — règlement inter-agences lié à des encaissements précis (ADR 0012, contrepartie 181000 au lieu de 588000). Porte `echeance_debut`/`echeance_fin` (nullable) pour rattacher le mouvement à un besoin précis (P1/P2/mois) et éviter un double financement — cf. `FinancementAgenceService`. Workflow : brouillon → envoyé → (contesté ↔) reçu / retourné. Une contestation seule ne contrepasse jamais rien : seul le retour confirmé le fait. `compte_tresorerie_origine_id` est choisi à la création (l'émetteur sait d'où part l'argent) ; `compte_tresorerie_destination_id` est nullable et choisi par le destinataire au moment de `MouvementFondsService::recevoir()`, pas à la création — le site destinataire est connu à l'avance, mais pas forcément la caisse/wallet précis qui recevra réellement les fonds (revue produit du 2026-09-13). | `MouvementFondsComptabilisationService` — 2 pièces mono-site (émission + réception) via le compte 58 "virements internes" | `mouvement_fonds_envoye`, `mouvement_fonds_recu` |
| `commission_payments` | Paiement direct de commission logistique — circuit actif et distinct de `paiement_fiches` (verrouillé contre le double paiement par `PeriodePayabilityChecker::assertPartsNotClaimedByFiche`) | `CommissionPaymentComptabilisationService` (jambe trésorerie uniquement) | `paiement_commission_logistique_direct` |
| `cashback_versements` | Versement de cashback à un client | `CashbackComptabilisationService` (jambe trésorerie uniquement) | `versement_cashback` |

**Note pour la data/BI** : tous les flux qui déplacent réellement de la trésorerie sont
désormais comptabilisés et **bloquants** (jamais en mode shadow) : si la pièce comptable ne peut
pas être créée, l'opération métier est annulée dans son ensemble. Seuls les événements de pure
reconnaissance/engagement (`vente_facturee`, `fiche_*_validee`) restent en mode shadow — ils sont
bien comptabilisés, mais un échec de comptabilisation ne bloque jamais l'opération métier
correspondante puisqu'aucune trésorerie réelle n'est en jeu à ce stade.

**Limite comptable connue** : les dépenses de catégorie EMPLOYE (avance sur salaire) restent hors
périmètre de la comptabilité générale — gérées entièrement par le module Paie existant
(`PaieLigne`/`PaieVariable`), pas par `DepenseComptabilisationService`. `PaiementFiche.beneficiaire_type
= 'salarie'` n'est jamais généré en pratique (la paie suit son propre circuit
`PaieLigne`/`PaiePaiement`, jamais `PaiementFiche`).
