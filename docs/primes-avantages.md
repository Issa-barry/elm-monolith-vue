# Primes et avantages — référentiel et affectations aux salariés

Décisions : [ADR 0038](adr/0038-referentiel-primes-et-avantages.md) (référentiel, lot 2, 28/10/2026)
et [ADR 0039](adr/0039-affectations-primes-salaries.md) (affectations datées, lot 3, 29/10/2026) ;
gestion depuis la fiche salarié : [ADR 0052](adr/0052-primes-gerees-depuis-la-fiche-salarie.md)
(03/11/2026).
Conception RH ↔ Comptabilité : [paie.md](paie.md). La transmission mensuelle qui reprend ces
affectations : [transmission-paie.md](transmission-paie.md).

Écrans :
- *Paramètres → RH → Primes et avantages* (`/backoffice/types-remuneration`) : le référentiel des types ;
- **fiche salarié** (*RH → Employés → un salarié*), carte *Primes et avantages* : **seul écran de
  gestion des primes d'un salarié**. Les primes en cours, à venir ou à valider sont affichées ; les
  terminées et annulées sont repliées sous « Voir les anciennes primes » ;
- *RH → Employés* : bandeau « N primes attendent une validation » et filtre *Primes : À valider*,
  pour retrouver les fiches concernées (AFF-015) ;
- *Tableau de bord → Stat-RH*, bloc *Primes* (29/11/2026, lecture seule) : montants du mois par
  type, provisoires dès qu'une prime est attribuée et validée, figés à la validation de la paie par
  les RH ([tableau-de-bord-rh.md](tableau-de-bord-rh.md#primes-et-paie-lot-r2)).

La page « Primes des salariés » est supprimée depuis le 03/11/2026 (ADR 0052).

Le **salaire de base reste porté par le contrat** : il n'est jamais une affectation de prime.

## Un type

| Champ | Règle |
|---|---|
| Libellé | Obligatoire, 100 caractères, unique dans l'organisation (sans tenir compte de la casse) |
| Code | Unique dans l'organisation, types inactifs compris. Proposé depuis le libellé (« Prime de transport » → `PRIME_DE_TRANSPORT`, suffixe `_2`… si pris) ; saisi, il est normalisé (majuscules, chiffres, `_`, 30 caractères) |
| Description | Facultative (conditions d'attribution, observations) |
| Catégorie | **Plus saisie depuis le 31/10/2026 (ADR 0046)** : tout type créé est une **prime**, versée en argent. La catégorie d'un type existant (indemnité, allocation, avantage en nature) est conservée et ne change jamais ; un **avantage en nature reste valorisé** (valeur estimée, jamais versée dans le net à payer), indemnités et allocations sont versées comme une prime. Dans la transmission de paie, primes et avantages en nature sont totalisés ensemble dans « Primes et avantages » (TRANS-008, ADR 0067) |
| Mode de calcul | Montant fixe, ou pourcentage du salaire de base |
| Valeur par défaut | Facultative : montant (> 0) pour un montant fixe, taux (> 0, ≤ 100 %) pour un pourcentage. Proposée à l'attribution, jamais imposée |
| Périodicité | Mensuelle, ponctuelle (un seul mois) ou **Tous les 2 semaines** (une fois par quinzaine de paie, seulement à la paie deux fois par mois : PRIME-011) |
| Nature du montant | Fixe (fixé à l'attribution) ou variable (saisi chaque mois) |
| Proratisable | Réduit au prorata des jours de droit dans le mois |
| Cumul autorisé | Un salarié peut recevoir plusieurs affectations simultanées du type |
| Période d'application | Début et fin facultatifs ; fin ≥ début |
| Statut, auteurs, dates | Créé par, modifié par, validé par et le, date de désactivation, dates de création et de modification |

## Formulaire simplifié (31/10/2026, ADR 0046)

Le responsable RH donne le **nom de la prime**, le mode de calcul, la périodicité, la valeur par
défaut et une description facultative. Code, nature du montant, période d'application, prorata et
cumul sont regroupés dans **Options avancées** (repliées, ouvertes d'office si l'une est en
erreur). Aucune catégorie n'est demandée ni acceptée par le serveur. Un type enregistré avant la
simplification affiche sa catégorie d'origine à la modification ; un avantage en nature porte le
repère « Avantage en nature · non versé » dans les listes. Le filtre par catégorie est retiré.

## Règles du référentiel

- **PRIME-001** — Un type créé est **« À valider »**. Il n'est attribuable qu'une fois validé.
- **PRIME-002** — Valider, fermer, désactiver et réactiver exigent `rh-types-remuneration.valider`,
  accordée par défaut au **seul super administrateur** et délégable dans *Rôles*. Le contrôle est
  fait par le serveur (`TypeRemunerationService`), pas seulement par l'écran : une requête directe
  sans ce droit est refusée (403). Il n'y a pas de règle « valideur ≠ auteur » : le super
  administrateur peut « Créer et valider » en une étape (deux entrées au journal).
- **PRIME-003** — Cycle : *À valider* → **Actif** → *Fermé aux nouvelles attributions* ou
  *Inactif* → réactivation vers *Actif* (même code, même identifiant). Toute autre transition est
  refusée. Chaque transition se fait sous verrou du type.
- **PRIME-004** — **Attribuable** = statut *Actif* **et** date dans la période d'application. Un
  type à valider, fermé ou inactif n'accepte aucune nouvelle attribution.
- **PRIME-005** — Modification : un utilisateur avec `rh-types-remuneration.update` modifie un
  type **« À valider »**. Un type **déjà validé** ne se modifie qu'avec le droit de validation, et
  reste dans son statut (décision du 28/10/2026). Un code vide conserve le code actuel.
- **PRIME-006** — Suppression (`rh-types-remuneration.delete`) : possible **tant que le type n'a
  jamais été attribué** (décision du 28/10/2026) — une affectation, même annulée, compte ; sinon il
  se désactive. Un type déjà validé exige en plus le droit de validation.
- **PRIME-007** — Type déjà attribué (révision du 31/10/2026, remplace le gel total) :
  - le **code** ne change plus (il identifie les montants déjà transmis) ; la catégorie ne se
    modifie jamais (ADR 0046) ;
  - **ponctuelle → mensuelle** : toujours possible, sans effet sur les montants (une attribution
    ponctuelle couvre un mois complet, ses dates restent les mêmes) ; les nouvelles attributions
    suivent la périodicité mensuelle ;
  - **mensuelle → ponctuelle, nature du montant, mode de calcul** : possibles seulement si aucune
    attribution (hors annulées) ne porte sur un mois de paie encore ouvert (en cours, à venir, ou
    terminée après le dernier mois figé — `CalendrierPaieService`). Sinon refus expliqué : la prime
    continuerait d'être versée chaque mois, une attribution resterait sans montant (passage de
    variable à fixe), ou un montant changerait de calcul. Terminer ou annuler ces attributions, ou
    créer un nouveau type ;
  - **« Tous les 2 semaines » (30/11/2026, ADR 0073)** : le passage d'une autre périodicité à
    « Tous les 2 semaines », ou le retour, suit la même règle que mensuelle → ponctuelle (refus si
    une attribution porte sur un mois de paie encore ouvert : son montant serait versé à chaque
    quinzaine au lieu d'une fois par mois, ou l'inverse). Le passage vers « Tous les 2 semaines »
    respecte en plus PRIME-011 ;
  - les mois figés ne sont jamais recalculés (transmission copiée) : aucun montant transmis, aucun
    montant mensuel saisi ou validé n'est modifié ni dupliqué ;
  - libellé, description, valeurs par défaut, période d'application, prorata et cumul restent
    modifiables. Modifier un type validé exige toujours le droit de validation (PRIME-005).
- **PRIME-008** — *Fermer* maintient les bénéficiaires actuels (leurs affectations continuent, un
  changement de montant reste possible) et refuse toute nouvelle attribution, y compris la
  validation d'une proposition en attente. *Désactiver* exige une **date d'effet** dès qu'une
  affectation validée est en cours ou à venir (ADR 0039) : à cette date, plus rien n'est versé.
  Chaque affectation ouverte s'arrête la veille, une à une, avec le motif « Désactivation du type
  au … » ; une affectation qui n'aurait commencé qu'après, et toute proposition en attente, sont
  annulées. La date ne peut pas tomber dans un mois figé. Sans bénéficiaire, la désactivation prend
  effet le jour même. *Réactiver* ne fait rien reprendre : il faut attribuer à nouveau.
- **PRIME-009** — Organisation : chaque action vérifie explicitement l'organisation du type, y
  compris pour le super administrateur (le `Gate::before` ne la vérifie pas).
- **PRIME-010** — Journal (`AuditLogService`, module `rh_types_remuneration`) : création,
  modification (champs modifiés seulement), validation, changement de statut (avec la date de
  désactivation et le nombre d'affectations arrêtées), suppression.
- **PRIME-011 — « Tous les 2 semaines »** (30/11/2026, [ADR 0073](adr/0073-paie-deux-fois-par-mois.md)) :
  - le montant attribué est versé **dans chaque quinzaine de paie** : du 1er au 15, puis du 16 au
    dernier jour du mois (500 000 GNF attribués = 500 000 GNF par quinzaine) ;
  - **montant fixe uniquement** : ni pourcentage du salaire de base, ni montant saisi chaque mois
    (refus serveur ; l'écran fige ces deux champs) ;
  - **réservée à la paie deux fois par mois** : un type ne prend cette périodicité que si le rythme
    de paie de l'organisation est, ou sera, *Deux fois par mois* (Paramètres → RH → Rythme de paie ;
    l'option n'est pas proposée sinon). Une attribution ne peut commencer que sur un mois payé deux
    fois par mois, sans retour au mois programmé ensuite. Le retour au rythme mensuel est refusé tant
    qu'une telle prime (validée ou à valider) est versée ;
  - **prorata par quinzaine** (type proratisable) : montant × jours de droit / jours de la quinzaine
    (15, ou 13 à 16 pour la 2e) ; non proratisable : montant entier dès un jour de droit ;
  - **gel quinzaine par quinzaine** (AFF-009) ;
  - les primes mensuelles et ponctuelles ne changent pas : calculées au mois, versées en entier avec
    la 2e quinzaine.

## Une affectation

| Champ | Règle |
|---|---|
| Salarié | De l'organisation ; l'auteur doit être rattaché à son agence (sauf périmètre toutes agences) |
| Type | Validé et actif à la date de début, dans sa période d'application |
| Début d'effet | Obligatoire ; pour un type ponctuel, le mois de versement (du 1er au dernier jour du mois) |
| Fin d'effet | Facultative, ≥ début. Obligatoire si le type a une fin d'application (au plus tard celle-ci) |
| Montant ou taux | Selon le type : montant (> 0) pour un montant fixe, taux (> 0, ≤ 100 %) pour un pourcentage ; **aucun** pour un élément saisi chaque mois |
| Commentaire | Facultatif |
| Statut | À valider, validée, annulée. L'état affiché d'une affectation validée se déduit des dates : à venir, en cours, terminée |
| Auteurs, dates | Proposée par, validée par et le, fin demandée par, annulée par et le, dates de création et de modification |

## Règles des affectations

- **AFF-001** — Une affectation créée est **« À valider »** et ne produit aucun montant. La valider
  exige `rh-affectations-remuneration.valider` (super administrateur par défaut, délégable). Le
  serveur la refuse sans ce droit, même par requête directe ; « Enregistrer et valider » est
  possible pour qui a le droit.
- **AFF-002** — Seul un type **actif** à la date de début, **dans sa période d'application**,
  s'attribue. Un type à valider, fermé ou inactif est refusé. Les règles sont **revérifiées à la
  validation** : une proposition dont le type a été fermé entre-temps ne se valide plus.
- **AFF-003** — Dates : fin ≥ début ; les dates restent dans la période d'emploi du salarié (date
  d'embauche, date de sortie) ; un salarié sorti sans date de sortie ne reçoit rien.
- **AFF-004** — **Pas de chevauchement** : même salarié, même type, périodes qui se recouvrent →
  refusé, propositions à valider comprises, **sauf si le type autorise le cumul**. Contrôle en
  transaction, sous verrou du salarié, par une lecture verrouillante : deux attributions
  simultanées ne passent pas toutes les deux (vérifié sous MySQL).
- **AFF-004 bis (01/11/2026)** — Fenêtre « Ajouter une prime » de la fiche : la liste « Prime ou
  avantage » **ne propose plus les types que le salarié a déjà sur la période visée** (même règle
  qu'AFF-004 : mois choisi pour une prime ponctuelle, dates saisies — sinon aujourd'hui — pour une
  prime mensuelle) ; un type à cumul autorisé reste toujours proposé, et une prime terminée
  n'empêche pas d'en attribuer une nouvelle après sa fin. « Ce salarié possède déjà toutes les
  primes disponibles sur cette période » si plus rien n'est proposé. Simple aide à la saisie : le
  refus serveur d'AFF-004 reste l'autorité. Données : `primes_options.primes_occupees` de la fiche.
- **AFF-004 ter (01/11/2026)** — Liste **RH → Contrats**, colonne **« Primes »** (« 0 prime »,
  « 1 prime », « 3 primes ») : les primes **reprises dans le contrat PDF** — affectations du
  salarié, de l'organisation, **validées**, **en cours ou à venir** (scope commun
  `AffectationRemuneration::valideesEnCoursOuAVenir`, utilisé aussi par le PDF) — comptées
  **une fois par type** (`COUNT(DISTINCT type_remuneration_id)`). Un changement de montant
  (AFF-007) ou les montants mensuels (AFF-010) n'ajoutent rien ; propositions à valider,
  annulées et terminées exclues. Une seule requête pour toute la liste
  (`ContratListing::nombrePrimesParEmploye`). Colonne affichée seulement avec
  `rh-affectations-remuneration.read` (sinon `primes_count` = null).
  - **Écarts voulus** : les primes occupées de la fenêtre « Ajouter une prime » (AFF-004 bis)
    incluent aussi les propositions à valider, car elles servent à éviter un chevauchement (AFF-004) ; le PDF du
    contrat liste une ligne par affectation (un changement de montant à venir, ou un type à cumul
    autorisé, y figure deux fois) alors que la colonne compte des types de prime.
- **AFF-004 quater (01/11/2026)** — **Nouveau contrat** : des primes peuvent être ajoutées à la
  création du contrat, avec les droits d'attribuer **et** de valider. Elles sont toujours validées
  d'emblée et passent par `affecter()`, donc par les mêmes règles ; contrat et primes sont
  enregistrés ensemble ou pas du tout. Détail : [rh-contrat-pdf.md](rh-contrat-pdf.md).
- **AFF-004 quinquies (03/11/2026, ADR 0052)** — **La prime appartient au salarié, pas au contrat** :
  elle continue quel que soit le type de contrat, y compris après la fin d'un CDD et lors d'un
  passage en CDI, sans nouvelle attribution. Seuls l'arrêtent sa date de fin, la fin d'application
  de son type, une fin d'effet validée (AFF-008) ou le départ du salarié (la paie ne la reprend plus
  au-delà de la date de sortie). Si un CDD se termine sans contrat suivant ni départ, la paie du mois
  suivant est **bloquée** (`contrat_absent`) tant que les RH n'ont pas créé un contrat ou enregistré
  le départ. Les primes déjà créées gardent leur date de fin.
- **AFF-005** — Montants : la valeur par défaut du type est **proposée** dans le formulaire, jamais
  reprise d'office ; le montant attribué est toujours celui saisi. Un élément **saisi chaque mois**
  n'a pas de montant permanent : son montant vient des montants mensuels (AFF-010).
- **AFF-006** — Une affectation **validée ne se modifie plus** : on change son montant à partir
  d'une date, ou on y met fin. Une proposition à valider se modifie librement (dates, montant,
  commentaire) ; le salarié et le type ne changent pas (annuler et attribuer à nouveau).
- **AFF-007** — **Changement de montant** (type fixe, mensuel) : une nouvelle affectation « à
  valider » **succède** à l'actuelle à la date d'effet (après son début, au plus tard à sa fin).
  Tant qu'elle n'est pas validée, l'ancien montant s'applique ; à sa validation, l'ancienne
  s'arrête la veille. Les périodes écoulées gardent leur montant. Un seul changement en attente à la
  fois ; un montant identique est refusé. Possible sur un type fermé (bénéficiaire actuel).
- **AFF-008** — **Fin d'effet** (retrait individuel) : demandée avec une date et un motif, appliquée
  à sa validation ; elle ne peut qu'avancer la fin actuelle et ne peut pas précéder le début. Le type
  reste attribuable aux autres. La demande peut être retirée tant qu'elle n'est pas validée.
- **AFF-009** — **Mois figés** : aucun début d'effet, changement de montant, fin d'effet (sauf au
  dernier jour du dernier mois figé), annulation ni montant mensuel ne peut toucher un mois figé. Un
  mois est figé dès qu'une version de sa transmission est validée, ou que la Comptabilité a validé
  sa paie (`CalendrierPaieService`). Annuler la validation (ADR 0047) le rouvre si aucune autre
  version validée ne le fige. Le message indique la première date possible. **Paie deux fois par
  mois (ADR 0073)** : une 1re quinzaine figée ne fige pas les primes mensuelles et ponctuelles
  (versées avec la 2e) ; elle fige en revanche, du 1er au 15, les primes « Tous les 2 semaines »
  (PRIME-011), dont la 2e quinzaine reste modifiable.
- **AFF-010** — **Montants mensuels** (nature « saisi chaque mois ») : un montant (ou un taux) par
  mois, sur une affectation validée en vigueur ce mois-là ; « à valider » puis validé. Un montant
  validé ne se corrige ou ne se supprime qu'avec le droit de validation. Un mois sans montant validé
  n'est pas transmis (avertissement dans la transmission) ; un montant à valider bloque la
  transmission du mois. Montant 0 accepté (rien ce mois-là). **Préremplissage (31/10/2026)** :
  la fenêtre propose le premier mois de la période d'effet encore sans montant, et la valeur du
  dernier mois saisi, à défaut la valeur par défaut du type ; tout reste modifiable et suit la
  validation habituelle (« Enregistrer le montant » = à valider, « Enregistrer et valider » =
  validé tout de suite, réservé au droit de validation). Un type à montant **fixe** n'a jamais de
  saisie mensuelle : son montant d'attribution est repris chaque mois.
- **AFF-011** — **Avantage en nature** : attribué comme les autres, mais toujours **valorisé** —
  transmis à part, jamais dans le total versé.
- **AFF-012** — **Annulation** : une proposition s'annule avec `rh-affectations-remuneration.delete`.
  Une affectation validée ne s'annule qu'avec le droit de validation, si elle n'a **jamais été
  transmise** (sinon : y mettre fin), hors mois figé, et si aucun changement de montant ne lui
  succède. Annuler un changement de montant validé rétablit la fin d'origine de l'affectation
  précédente. L'affectation annulée reste dans l'historique.
- **AFF-013** — **Cloisonnement** : liste, fiche et historique limités aux salariés des agences
  consultables (vision 360° comprise, ADR 0025) ; toute écriture exige le rattachement à l'agence du
  salarié (administrateur et superviseur : toutes). Organisation toujours vérifiée, super
  administrateur compris.
- **AFF-014** — **Journal** (module `rh_affectations_remuneration`) : attribution, modification,
  changement de montant, fin demandée, fin validée (« Fin d'effet »), validation, annulation,
  montants mensuels saisis, corrigés, validés, supprimés, arrêts dus à une désactivation. Menu ⋮ →
  *Historique* de la ligne.
- **AFF-015 (révisé le 03/11/2026, ADR 0052)** — Plus de liste globale. *RH → Employés* signale les
  propositions à valider des salariés consultables (bandeau) et filtre les salariés concernés
  (`primes=a_valider`), avec `rh-affectations-remuneration.read` ; le filtre est ignoré sans ce droit.
  Les anomalies de la transmission mènent à la fiche du salarié (avec `rh-employes.read`).

- **AFF-016 (13/11/2026)** — **Rémunération mensuelle totale** de la fiche salarié : salaire de
  base du contrat en cours + primes récurrentes versées en argent, **en vigueur le jour de
  l'ouverture de la fiche**, recalculées par le serveur à chaque affichage
  (`RemunerationMensuelleService`, lecture seule). Retenues : affectations **validées** d'un type
  **mensuel** à **montant fixe** (montant attribué) ou en **pourcentage du salaire de base** (taux ×
  salaire du contrat en cours), ou **« Tous les 2 semaines »** (montant attribué × 2 quinzaines,
  détail « 500 000 GNF tous les 2 semaines (2 quinzaines par mois) », ADR 0073), type actif dans sa période d'application (mêmes règles que la paie,
  désactivation comprise), salarié dans sa période d'emploi. **Jamais additionnées**, et listées dans
  le détail avec leur raison : primes **ponctuelles**, montants **saisis chaque mois**, propositions
  **à valider** (un changement de montant à valider laisse compter l'ancien montant), pourcentage
  sans contrat en cours. Les **avantages en nature** sont totalisés **à part** (valorisés, hors net à
  payer). **Sans contrat en cours** : « Aucun contrat », aucun total n'est affiché (les primes
  restent totalisées) ; salarié sorti ou pas encore embauché : message seul. Un changement de
  montant validé ne compte jamais deux fois (l'ancienne affectation s'arrête la veille, AFF-007).
  Ce n'est **pas la paie du mois** : aucun prorata, aucun montant mensuel — la paie reste calculée
  par `CalculElementsPaieService` (docs/transmission-paie.md). Transmis seulement avec
  `rh-remunerations.read` **et** la lecture des primes (`rh-affectations-remuneration.read`, agence
  consultable) ; sinon `remuneration` = null et le bloc n'apparaît pas.

## Permissions

| Action | Permission | Par défaut |
|---|---|---|
| Référentiel : consulter | `rh-types-remuneration.read` | super_admin, admin_entreprise |
| Référentiel : créer, modifier une proposition, supprimer un type jamais attribué | `rh-types-remuneration.create` / `.update` / `.delete` | super_admin, admin_entreprise |
| Référentiel : valider, fermer, désactiver, réactiver ; modifier ou supprimer un type validé | **`rh-types-remuneration.valider`** | **super_admin seul** |
| Affectations : consulter (montants compris) et historique | `rh-affectations-remuneration.read` | super_admin, admin_entreprise |
| Attribuer, proposer un changement de montant, saisir un montant mensuel | `rh-affectations-remuneration.create` | super_admin, admin_entreprise |
| Modifier une proposition, demander ou retirer une fin d'effet | `rh-affectations-remuneration.update` | super_admin, admin_entreprise |
| Annuler une proposition | `rh-affectations-remuneration.delete` | super_admin, admin_entreprise |
| Valider une affectation, un changement de montant, une fin d'effet, un montant mensuel ; annuler une affectation validée ; corriger un montant validé | **`rh-affectations-remuneration.valider`** | **super_admin seul** |

Ouvrir la fiche exige aussi `rh-employes.read` (ADR 0052). Rattrapage des rôles existants
(ADR 0011), migrations additives et idempotentes :
`2026_10_28_100100_backfill_permissions_types_remuneration` et
`2026_10_29_110100_backfill_permissions_affectations_transmissions_paie`. Les boutons de l'écran
suivent ces permissions et l'agence du salarié (règle 3 des standards UI) ; le serveur revérifie
tout.

## Hors périmètre

- Le salaire de base reste porté par le contrat, sans date d'effet ni affectation (décision du
  29/10/2026 : pas de type système « Salaire de base »).
- Traitement social, fiscal et compte comptable d'un type : lots 5-6.
- Réattribution en masse des anciens bénéficiaires après réactivation, attribution groupée : non
  développées.
- Import et export Excel.

## Fichiers clés

- Référentiel : `app/Models/TypeRemuneration.php`, `app/Services/Rh/TypeRemunerationService.php`,
  `app/Policies/TypeRemunerationPolicy.php`, `app/Http/Requests/TypeRemunerationRequest.php`,
  `app/Http/Controllers/Rh/TypesRemuneration/`, `resources/js/pages/TypesRemuneration/Index.vue`.
- Affectations : `app/Models/AffectationRemuneration.php`, `app/Models/SaisieRemuneration.php`,
  `app/Services/Rh/AffectationRemunerationService.php` (seul point d'écriture),
  `app/Services/Rh/Paie/CalendrierPaieService.php` (mois figés),
  `app/Policies/AffectationRemunerationPolicy.php`, `app/Http/Requests/AffectationRemunerationRequest.php`,
  `app/Http/Controllers/Rh/AffectationRemunerationController.php`,
  `app/Http/Controllers/Rh/SaisieRemunerationController.php`,
  `app/Support/Rh/AffectationRemunerationPresenter.php`,
  `resources/js/pages/Employes/partials/PrimesSalarie.vue`.
- Rémunération mensuelle totale (AFF-016) : `app/Services/Rh/RemunerationMensuelleService.php`,
  `resources/js/pages/Employes/partials/RemunerationSalarie.vue`,
  `tests/Feature/RemunerationMensuelleTest.php`.
- Énumérations : `StatutTypeRemuneration`, `CategorieTypeRemuneration`, `ModeCalculRemuneration`,
  `PeriodiciteRemuneration`, `NatureMontantRemuneration`, `StatutAffectationRemuneration`,
  `StatutSaisieRemuneration`.
- Tests : `tests/Feature/TypeRemunerationTest.php`, `tests/Feature/AffectationRemunerationTest.php`,
  `tests/Feature/PrimeQuinzaineTest.php` (PRIME-011, ADR 0073).
