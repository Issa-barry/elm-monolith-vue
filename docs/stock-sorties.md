# Sorties de stock (bons de sortie)

> **Statut** : codé, non déployé (lot 3 de l'[ADR 0079](adr/0079-moteur-commun-de-stock-et-sorties.md))
> · **Dernière vérification** : 25/12/2026, d'après `SortieStockService`, `SortieStockPolicy`,
> `tests/Feature/Stock/SortiesStockCircuitTest.php` et `tests/e2e/sorties-stock-plafond.spec.ts`

Un **bon de sortie** fait sortir des pièces du stock d'un site vers un **véhicule** (retenue sur
son propriétaire) ou vers un **usage interne** (charge d'un site de l'organisation). Il passe par
une demande, une validation qui réserve les quantités, puis une remise qui diminue le stock au coût
moyen du moment. Les produits concernés sont ceux dont la catégorie autorise la destination
([stock-destinations-sortie.md](stock-destinations-sortie.md)).

Le circuit ne s'applique qu'aux organisations qui l'ont **activé** (DST-009). Avant, aucune sortie
ne peut être demandée et les ajustements gardent tous leurs motifs.

## Circuit

```
Demandée ──valider──► Validée (quantités réservées) ──remettre──► Remise ──retour──► entrée au site
   │                     │      └─ montant > plafond de la validation ──► retour à « Demandée »
   └──── annuler ────────┴──► Annulée (réservations libérées)
```

## Règles

| Code | Règle |
|---|---|
| SOR-001 | **Demande** (STK-040, STK-041) : site de sortie dans le périmètre d'écriture du demandeur, destination `vehicule` (véhicule de l'organisation, non supprimé, **avec propriétaire**) ou `interne` (site bénéficiaire de l'organisation), motif, date d'intervention (jamais dans le futur), observations facultatives, au moins une ligne (produit, quantité ≥ 1, n° de série et repère facultatifs). Un produit n'apparaît qu'une fois. **Disponible contrôlé** (19/12/2026) : à la demande et à chaque modification, la quantité de chaque ligne ne dépasse pas le disponible de la variante au site de sortie (stock − réservé) ; sinon refus « Stock insuffisant à Lambanyi : 0 disponible, 1 demandé. ». La demande ne réserve rien : deux demandes peuvent viser le même stock, la validation les départage (SOR-007). Numéro `BS-JJMMAA-NNN`. |
| SOR-002 | **Motifs** (P-MOT, validé le 18/12/2026) : Remplacement (usure), Crevaison ou dommage, Équipement initial, Autre (précision obligatoire). Le motif est enregistré avec la sortie et ne change plus après la validation. |
| SOR-003 | **Destination de chaque ligne** (STK-042) : la catégorie du produit doit autoriser la destination de la sortie. Contrôlé à la demande, à la validation et à la remise, sous verrou ; aucune dérogation. |
| SOR-004 | **Valorisation** (STK-024) : vers un véhicule, une variante sans valorisation ouverte est refusée dès la demande. Vers un usage interne, elle est acceptée ; la valeur reste inconnue et le montant de la sortie vide. |
| SOR-005 | **Modification** : seule une demande (pas encore validée) se modifie ; l'auteur et la date de la dernière modification sont enregistrés. |
| SOR-006 | **Validation** (P-DEF V1, validé le 18/12/2026 ; STK-044) : permission `sorties-stock.valider` **et** règle de validation du rôle pour le domaine `sorties_stock`. Par défaut, la seule règle est celle du **super administrateur** : tous les sites, sans limite. **Cette règle est fixe** (décision du 25/12/2026) : elle ne se décoche ni ne se restreint dans Paramètres › Sorties de stock ; le serveur refuse toute autre valeur (« La règle du super administrateur est fixe… ») et la rétablit à chaque enregistrement de l'écran, et la migration `2026_12_25_120000` la rétablit dans chaque organisation (avec la permission `sorties-stock.valider` du rôle). Le moteur de validation ne fait toujours aucune exception de rôle : c'est cette règle, toujours présente, qui donne le droit. Depuis le 20/12/2026, les règles des autres rôles se règlent dans **Paramètres › Sorties de stock** (agences couvertes et plafond par sortie, voir Écrans) ; un rôle sans règle ne valide pas, même avec la permission, et une règle ne donne rien sans la permission. **Validation de sa propre demande** (décision du 20/12/2026, qui remplace « sans auto-validation » du 18/12) : le demandeur et le dernier modificateur valident comme tout autre détenteur de la permission ; l'identité de l'auteur n'est jamais un blocage. Les contrôles de stock, de réservation, de destination et de plafond s'appliquent de la même façon. Le fait qu'il s'agissait de sa propre demande est figé avec la règle (`sa_propre_demande`), et chaque étape garde son auteur et son heure (SOR-012). La règle appliquée (rôle, plafond, sites) et le montant estimé au coût moyen sont figés sur la sortie. |
| SOR-007 | **Réservation** (STK-045) : la validation réserve les quantités au site, une réservation par ligne ; la disponibilité (stock − réservé) est relue sous verrou. Stock insuffisant (stock baissé ou réservé par une autre sortie depuis la demande) : validation refusée, la sortie reste « Demandée ». |
| SOR-008 | **Remise** (STK-046) : sortie validée, site dans le périmètre d'écriture, date de remise jamais dans le futur **ni antérieure au jour de la validation** (décision du 25/12/2026 : le stock ne sort jamais avant l'accord ; refus « La date de remise ne peut pas précéder la validation du jj/mm/aaaa. », la fenêtre ne propose pas ces jours). Les remises enregistrées avant cette règle gardent leur date. Destinations, bénéficiaire et coût moyen sont relus sous verrou. Si la règle figée a un plafond et que le montant du jour le dépasse (ou devient inconnu), la remise est refusée et la sortie **revient à « Demandée »** (réservations libérées, validation effacée) ; la nouvelle validation réactive la réservation. Sinon : mouvement de sortie daté de la remise, valeur au coût moyen, réservation consommée. |
| SOR-009 | **Données figées à la remise** (STK-012, STK-043) : par ligne, libellé, référence, catégorie, destination résolue, valeur unitaire, montant et mouvement ; sur la sortie, site, immatriculation et catégorie du véhicule, propriétaire (identifiant et nom) ou site bénéficiaire, **imputation** (retenue sur le propriétaire ou charge interne, déduite par le serveur) et montant total. |
| SOR-010 | **Annulation** (STK-047) : une sortie demandée ou validée s'annule avec un motif ; les réservations sont libérées, rien ne sort. Une sortie remise ne s'annule pas : on enregistre un retour. |
| SOR-011 | **Retour** (STK-048) : sur une sortie remise, ligne par ligne, quantité au plus égale au reste non retourné, date ≥ date de remise (jamais dans le futur), motif obligatoire. Entrée au site de la sortie **à la valeur unitaire figée de la ligne**, quel que soit le coût moyen du jour. **Le statut reste « Remise »** (décision du 31/12/2026) : un retour n'est pas une étape du circuit. Une mention calculée sur les quantités s'y ajoute dans la liste, sur la fiche et sur le bon PDF : « Retour partiel » dès qu'une pièce est retournée, « Retour intégral » quand toutes le sont ; aucune mention sans retour. La valeur remise ne change pas ; la fiche donne à part la valeur retournée et le net après retours. Simple présentation : ni le coût moyen, ni les mouvements, ni les retenues ne changent. |
| SOR-012 | **Traçabilité** : demande, modification, validation, remise, annulation et retour sont inscrits au journal d'audit avec leur auteur, leur heure, le statut avant et après, et le détail de l'étape ; une modification garde les anciennes et les nouvelles valeurs des seuls champs changés (site, destination, bénéficiaire, motif, date d'intervention, observations, pièces). Ces entrées ne sont modifiables par aucun écran ni aucune route ; la fiche les affiche dans son **Historique** (voir Écrans). Dans l'historique d'un produit, les mouvements s'affichent « Sortie de stock — BS-… » et « Retour de sortie — BS-… ». |
| SOR-013 | **Périmètre** : consultation sur les agences visibles par l'utilisateur, plus les sorties qu'il a demandées ou validées. **Demandeur sans la permission de consulter** (décision du 25/12/2026, bons = documents sensibles) : avec la seule permission de demander, il ouvre le menu, le formulaire, la liste limitée à **ses propres demandes**, leur fiche et leur PDF ; jamais les bons des autres, même de son agence (403, y compris par l'adresse du PDF). Sans accès au catalogue, « Sorties de stock » est une entrée de premier niveau du menu, sans lien vers les produits ; le catalogue, le stock et les fiches produit restent refusés. **Trace** : chaque ouverture volontaire d'une fiche et chaque aperçu ou téléchargement du PDF est enregistré dans le journal d'audit du bon (utilisateur, date et heure, numéro, action), hors de l'historique de la fiche ; le retour automatique sur la fiche après une action (réussie ou refusée) n'est pas compté ; demande, modification, remise, annulation et retour sur les agences auxquelles il est rattaché (administrateur et superviseur : toutes). Aucun accès à une autre organisation, super administrateur compris (404). |
| SOR-014 | **Bon PDF** (STK-049) : modèle officiel, filigrane « NON VALIDÉ » tant que la sortie est demandée, « ANNULÉ » si elle est annulée ; valeurs estimées avant la remise, figées après. Bénéficiaire « Véhicule : nom — immatriculation », propriétaire et imputation ; « Date d’intervention » et « Date de remise » (date déclarée des pièces remises). Une fois remise (25/12/2026) : colonne « Retournée » par ligne, et chronologie de l’encadré complétée par « Remise enregistrée le … par … — pièces remises le … » puis chaque retour (quantité, pièce, date, date d’enregistrement, auteur, motif) ; sous le statut, une ligne « RETOURS » porte « Retour partiel » ou « Retour intégral » dès qu'un retour existe (31/12/2026, SOR-011). **Valeur par ligne** (26/12/2026) : sur tout bon non remis (demandé, validé ou annulé), chaque ligne affiche son prix unitaire et sa valeur estimés au coût moyen du jour (auparavant « — » alors que le total était estimé). Total estimé : somme des lignes, sauf pour une sortie validée, où il reprend le montant figé à la validation. Le bon d'une sortie **annulée** garde le filigrane « ANNULÉ », les quantités demandées et ces estimations (décision du 26/12/2026) : simple présentation, aucune sortie de stock, retenue ni écriture n'est créée ou rétablie. Remis : valeurs figées à la remise. Le bon reprend la fiche à l'identique (numéro, statut, dates, site, bénéficiaire, propriétaire, motif, demandeur, observations, pièces, références, quantités, montants) : contrôlé par `SortiesStockCircuitTest::test_le_bon_pdf_d_une_sortie_non_validee_porte_non_valide_et_reprend_la_demande`. |
| SOR-015 | **Pièces du véhicule** (STK-068, lot 4) : la fiche véhicule affiche, dans l'onglet « Pièces », les lignes des sorties **remises** vers ce véhicule : produit, quantité, quantité retournée, valeur et propriétaire figés à la remise, numéro du bon, date d'intervention, repère et n° de série. Période sur la date d'intervention (moteur des périodes), 20 lignes par page. Exige `vehicules.read` **et** `sorties-stock.read`, dans le périmètre de consultation de SOR-013 (une autre agence ne voit pas les sorties qu'elle ne peut pas consulter). Le statut de retenue s'y ajoutera avec les retenues sur les fiches. |
| SOR-029 | **Double envoi** (STK-052, 20/12/2026) : la demande, la validation, la remise, l'annulation et le retour portent la clé d'opération de l'ADR 0069 (en-tête `Idempotency-Key`, générée par l'écran, obligatoire). Le même envoi répété (double clic, nouvelle tentative après une coupure, deux envois simultanés) rend le résultat d'origine, sans message d'erreur : aucun second bon, aucune seconde réservation, aucune seconde sortie physique, aucun second mouvement de stock, aucune seconde réduction de la retenue, aucune seconde entrée au journal. **Même clé, même résultat initial**, même si la situation a changé depuis (plafond relevé, nouvelle validation, stock modifié) : une remise refusée pour dépassement du plafond (retour à « Demandée ») rejouée avec la même clé rend le même refus, sans second retour à « Demandée ». Une nouvelle tentative est une nouvelle opération, avec une nouvelle clé (nouvelle ouverture de la fenêtre). Une clé déjà utilisée pour une autre saisie (autre bon, autre étape, autre date, autre motif) est refusée (« rechargez la page »), une clé absente aussi ; deux saisies distinctes ont deux clés. L'écran garde la même clé tant que la fenêtre reste ouverte et la saisie inchangée, et en prend une nouvelle à chaque ouverture de fenêtre ou changement de saisie : deux onglets ont donc deux clés, et le second reçoit le refus lié au statut (« n'est pas en attente de validation », « Seule une sortie validée peut être remise », annulation refusée). Le rejeu reste soumis aux permissions et à l'organisation. Garantie serveur : relecture de la clé sous le verrou de la sortie (étapes et retour) ou avant la création (demande), puis index unique par organisation, qui refuse l'envoi simultané. |

## Retenues sur les fiches du propriétaire (lot 4)

| Code | Règle |
|---|---|
| SOR-020 | **File des retenues** (STK-060 à STK-064) : une sortie **remise** vers un véhicule, imputée « retenue sur le propriétaire », est retenue sur une fiche Propriétaire du **propriétaire figé à la remise** (jamais le propriétaire actuel du véhicule), en ligne « Retenue sortie de stock » (`SORTIE_STOCK`, montant négatif, libellé « Sortie BS-… — immatriculation »). |
| SOR-021 | **Comptabilisée d'abord** (STK-071) : seule une sortie comptabilisée (`comptabilisee_at`) entre dans la file. **La comptabilisation des retenues est désactivée tant que le compte de contrepartie n'est pas validé par le comptable (P-CPT)** : aucune sortie n'est donc retenue aujourd'hui, et la fiche de la sortie affiche « Non comptabilisée : retenue en attente du paramétrage comptable ». |
| SOR-022 | **Période** (P-PER) : la retenue entre sur la **première période Propriétaire non validée dont la date de fin couvre la date d'intervention** ; une période validée ou clôturée n'est jamais rouverte, la retenue passe sur la période ouverte suivante. |
| SOR-023 | **Fiche créée au besoin** (P-HF) : un propriétaire sans commission sur la période reçoit une fiche pour sa retenue ; si les déductions dépassent les gains, l'excédent est reporté sur sa fiche suivante à la validation de la période (P-NEG, [commissions.md](commissions.md)). |
| SOR-024 | **Une seule fiche par sortie** (STK-062) : une sortie portée par une fiche d'une autre période n'est jamais reprise ; la validation d'une période est refusée, sous verrou, si l'un de ses bons figure aussi sur une autre fiche. |
| SOR-025 | **Retours avant que la retenue soit figée** : un retour enregistré tant que la fiche qui porte la retenue est recalculable réduit la retenue (valeur de la sortie moins valeur des retours). |
| SOR-026 | **Statut de retenue** affiché sur la fiche de la sortie et dans l'onglet « Pièces » du véhicule : non comptabilisée, en attente de retenue, ou retenue sur la fiche FICHE-…. |
| SOR-027 | **Retours après une retenue figée** (STK-065) : quand la fiche qui porte la retenue est figée (période validée ou clôturée, fiche payée ou portant un report), chaque retour qu'elle n'a pas déduit reçoit sa propre ligne « Retour de sortie de stock » (`SORTIE_STOCK_RETOUR`, montant **positif**, libellé « Retour sortie BS-… — immatriculation ») sur la **première période Propriétaire non validée dont la date de fin couvre la date du retour**. La ligne **réduit les déductions, jamais le brut** ; les déductions d'une fiche peuvent devenir négatives et son net dépasser son brut (le propriétaire est remboursé). Retours déduits par la retenue figée : les premiers retours enregistrés dont la somme égale la valeur de la sortie moins le montant retenu ; une validation faite sur un calcul périmé est donc rattrapée. Un retour n'est compensé qu'une fois : la validation est refusée, sous verrou, s'il figure aussi sur une autre fiche. |
| SOR-028 | **Espace client** (STK-067) : le propriétaire voit ses pièces remises (`GET /v1/mobile/sorties-stock/mine`, [contrat](api-espace-client-contract.md)) : sorties remises dont il est le propriétaire figé, produits, quantités, retours, montant retenu et statut de retenue (« À retenir sur une prochaine fiche » ou « Retenue sur la fiche … »). Période sur la date d'intervention. |
| SOR-029 | **Liste des dépenses** ([ADR 0083](adr/0083-depenses-vue-consolidee-imputations-stock.md), lot 1 serveur, 01/01/2027) : les sorties **remises** et imputées au propriétaire s'affichent, à la demande (origine « Issues du stock » ou « Toutes »), dans Finance › Dépenses, lues depuis le bon, en lecture seule, sans créer de dépense ni d'écriture. Net imputable = valeur figée − retours ; propriétaire figé ; date de remise ; statut de retenue de SOR-026. Exige `sorties-stock.read`, dans le périmètre de SOR-013. Même recherche que la liste des bons. |

**Écriture de la fiche** : quand les retours l'emportent sur les déductions (net supérieur au brut),
la validation de la fiche **débite** l'avance du propriétaire (467130) de la différence au lieu de la
créditer ; la régularisation de clôture d'une fiche non validée suit la même règle. **Affichage** :
la fiche et son PDF montrent alors le total des déductions comme un ajout (« +1 000 GNF », en vert),
et chaque ligne de retour avec un « + ». Sans effet tant qu'aucune sortie n'est comptabilisée
(SOR-021).

Les écritures comptables des sorties (STK-070 à STK-072) restent à livrer : elles attendent P-CPT.

## Permissions

Accordées au seul super administrateur par la migration ; les autres rôles les reçoivent depuis
« Rôles et permissions ».

| Permission | Action |
|---|---|
| `sorties-stock.read` | Consulter la liste, la fiche et le bon PDF |
| `sorties-stock.create` | Demander une sortie |
| `sorties-stock.update` | Modifier une demande non validée |
| `sorties-stock.valider` | Valider (avec une règle de validation pour son rôle) |
| `sorties-stock.remettre` | Remettre les pièces |
| `sorties-stock.annuler` | Annuler une sortie non remise |
| `sorties-stock.retour` | Enregistrer un retour |
| `sorties-stock.activer` | Activer le circuit pour l'organisation |

## Écrans

- **Produits › Sorties de stock** : liste filtrée par Agence, Statut, Recherche (numéro, nom ou immatriculation du véhicule,
  propriétaire des sorties remises, site utilisateur, nom de la pièce, n° de série), Période (date
  d’intervention) et Destination ; bouton « Nouvelle sortie ». Colonnes (20/12/2026) : Bon, Date
  (date et heure de la demande), Produit (libellé et variante × quantité, deux lignes puis « + N
  autres produits »), Site, Bénéficiaire (véhicule « nom — immatriculation », jamais le
  propriétaire, ou site utilisateur), Motif, Statut, Valeur, Demandé par, Validé par (« — » tant
  que la sortie n'est pas validée, sinon le nom et l'heure), Actions. Sous le statut d'une sortie
  remise avec retour : « Retour partiel » ou « Retour intégral », suivi des quantités retournées /
  remises (31/12/2026, SOR-011) ; la Valeur reste la valeur remise. Un clic sur le numéro ou
  sur la ligne ouvre la fiche. Le menu **Actions** (⋮, comme les listes Achats et Clients) ne
  propose que les actions permises par l'état et les droits, calculées par le serveur : Voir les
  détails, Modifier, Valider, Remettre les pièces, Enregistrer un retour, Bon PDF, Annuler. Les
  actions qui demandent une saisie ouvrent la fiche avec leur fenêtre (`?action=valider`,
  `remettre`, `retour`, `annuler`) ; la fenêtre ne s'ouvre que si l'action reste permise, et le
  serveur recontrôle tout. Sans activation : explication et bouton d'activation (si permission).
- **Dates et heures** : chaque étape (demande, modification, validation, remise, annulation)
  s'affiche « 19/12/2026 à 22:40 » (24 heures) dans la liste, le journal de la fiche et le bon
  PDF, qui porte aussi « Demandée le … par … ». Heures du serveur : fuseau `UTC` de
  l'application, qui est l'heure de Conakry ; aucune heure n'est inventée pour une étape non
  enregistrée.
- **Formulaire de demande** : seuls les produits gérés en stock dont la catégorie autorise la
  destination choisie sont proposés, une fois le site de sortie choisi, avec leur disponible à ce
  site ; sans stock disponible, le produit reste visible mais grisé (« Stock indisponible »). Un
  changement de site ou de destination vide les lignes dont le produit n'y est plus proposé.
  « Enregistrer la demande » reste désactivé tant que la saisie est incomplète (standards A14) :
  la liste de ce qui manque est affichée au-dessus du bouton, et une quantité au-delà du
  disponible est signalée sous la ligne. Le serveur recontrôle tout.
  Les champs obligatoires, Produit et Quantité de chaque ligne compris, portent l'astérisque rouge
  (standard A13) ; sur ordinateur, les libellés de la première ligne servent d'en-têtes de colonnes.
  Les véhicules (ceux qui ont un propriétaire) sont proposés par nom puis immatriculation
  (« Abarry — AI3462 ») et se recherchent par l'un ou l'autre. En usage interne, le champ
  « Site utilisateur » désigne le site qui consomme la pièce (charge interne) : la pièce n'entre
  pas dans son stock. Pour déplacer du stock entre sites, faire un transfert de stock.
- **Fiche** : statut, bénéficiaire, motif, valeur (estimée au coût moyen du jour tant que la sortie
  n'est pas remise, annulée comprise comme sur son bon PDF depuis le 26/12/2026, puis figée à la
  remise ; libellée « Valeur remise » une fois remise, avec dessous « Retournée : … · net après
  retours : … » s'il y a des retours), mention « Retour partiel » ou « Retour intégral » à côté du
  statut (31/12/2026, SOR-011), journal des étapes, lignes,
  retours ; boutons selon les permissions et l'état (Modifier, Valider, Remettre, Annuler,
  Enregistrer un retour, Bon PDF). Si l'utilisateur ne peut pas valider, la raison est affichée.
  Fenêtres Remettre, Annuler et Enregistrer un retour (21/12/2026, standards A13 et A14) : champs
  obligatoires marqués de l'astérisque rouge ; le bouton reste désactivé, avec la liste de ce qui
  manque, tant que la date est vide ou future (ou, pour la remise, antérieure au jour de la validation), le motif vide ou de plus de 500 caractères, la pièce
  non choisie, ou la quantité inférieure à 1 ou supérieure au retournable. Le serveur recontrôle
  tout, et lui seul refuse un retour daté d'avant la remise.
  Fenêtre **Enregistrer un retour** (25/12/2026) : elle nomme le site où la pièce revient (site de
  la sortie) ; une seule pièce retournable est affichée sans liste à ouvrir ; un récapitulatif
  donne, pour la pièce choisie, la quantité remise, déjà retournée et encore retournable ; la
  quantité se règle avec des boutons − et + bornés entre 1 et l'encore retournable, « Maximum
  autorisé : N pièces » passe en rouge si une saisie le dépasse ; motif avec un exemple de saisie.
  Un retour reste facultatif : « encore retournable » n'est jamais une quantité due.
  Section **Historique** (20/12/2026) : chronologie de la sortie, du plus récent au plus ancien
  (Date et heure, Utilisateur, Action, Statut « avant → après », Détail : pièces et trajet à la
  création, « champ : ancien → nouveau » à la modification, valeur estimée à la validation, date
  et valeur de la remise, quantité et motif d'un retour, motif d'une annulation, et pour un retour
  à « Demandée » à la remise : la valeur du jour et le plafond, ou « Une partie des produits n'a
  plus de valeur connue »). Elle ne montre que les entrées du journal d'audit de cette sortie, en
  lecture seule. Les entrées antérieures au 20/12/2026 n'ont pas le détail des valeurs : elles
  s'affichent « Demande créée », « Demande modifiée » ou « Validation à refaire », sans statut
  avant quand il ne se déduit pas de l'étape (annulation d'une demande ou d'une sortie validée).
- **Paramètres › Sorties de stock** (`/settings/sorties-stock`, permission `parametres.update`,
  20/12/2026) : sur le modèle des Paramètres Achats, une ligne par rôle visible : case « valide
  les sorties », agences couvertes (toutes, son agence, agences choisies), plafond par sortie ou
  « Sans limite ». Un rôle coché part sur « Ses agences (rattachement) » ; « Toutes les agences »
  ne vient que d'un choix explicite et couvre chaque agence, même sans y être rattaché ; seule la
  règle fixe du super administrateur l'a. Hors de ses agences de rattachement, l'utilisateur
  ne voit (et donc n'ouvre pour la valider) une sortie qu'avec le droit « consulter les données de
  toutes les agences » (`sites.lecture_toutes_agences`, ADR 0025) ; la ligne du rôle le rappelle
  pour « Toutes les agences » et « Agences choisies ». La ligne indique en orange
  si le rôle n'a pas la permission
  `sorties-stock.valider` (la règle reste sans effet tant que la permission n'est pas accordée
  dans Rôles et permissions). « Enregistrer » reste désactivé tant qu'une ligne est incomplète
  (agences choisies sans agence, plafond vide sans « Sans limite » — 25/12/2026, plafond négatif) ;
  le serveur refuse aussi ces saisies et les
  rôles inconnus. Décocher un rôle retire sa règle. La ligne du **super administrateur** est
  verrouillée (cadenas, « Toutes les agences », « Sans limite », sans case ni champ) : sa règle est
  fixe et le serveur refuse de la modifier (SOR-006, décision du 25/12/2026). Le plafond se saisit
  avec les séparateurs de milliers (« 1 000 000 », champ montant partagé) et reste un nombre.
- **Fiche véhicule › onglet « Pièces »** (`?tab=pieces`) : voir SOR-015 ; onglet visible avec
  `sorties-stock.read`.

## Points d'entrée

| Route | Rôle |
|---|---|
| `GET /backoffice/stock/sorties` | Liste |
| `POST /backoffice/stock/sorties/activer` | Activation du circuit |
| `GET /backoffice/stock/sorties/create` · `POST /backoffice/stock/sorties` | Demande (en-tête `Idempotency-Key` obligatoire, SOR-029) |
| `GET /backoffice/stock/sorties/{sortie}` | Fiche (`?action=` valant `valider`, `remettre`, `retour` ou `annuler` ouvre la fenêtre de l'action si elle est permise) |
| `GET /backoffice/stock/sorties/{sortie}/edit` · `PUT /backoffice/stock/sorties/{sortie}` | Modification |
| `PATCH /backoffice/stock/sorties/{sortie}/valider` | Validation (en-tête `Idempotency-Key` obligatoire, SOR-029) |
| `PATCH /backoffice/stock/sorties/{sortie}/remettre` | Remise (`date_remise` ; en-tête `Idempotency-Key` obligatoire, SOR-029) |
| `PATCH /backoffice/stock/sorties/{sortie}/annuler` | Annulation (`motif` ; en-tête `Idempotency-Key` obligatoire, SOR-029) |
| `POST /backoffice/stock/sorties/{sortie}/retours` | Retour (`ligne_id`, `quantite`, `date`, `motif` ; en-tête `Idempotency-Key` obligatoire, SOR-029) |
| `GET /backoffice/stock/sorties/{sortie}/pdf` | Bon PDF |
| `GET /settings/sorties-stock` · `PUT /settings/sorties-stock/validation` | Règles de validation par rôle (`regles[]` : `role_name`, `valide`, `perimetre`, `sites`, `sans_limite`, `plafond`) |
| `GET /backoffice/vehicules/{vehicule}/pieces` | Pièces remises vers le véhicule (JSON, `periode` ou `date_debut` + `date_fin`, `page`) |

## Données

Tables `sorties_stock`, `sortie_stock_lignes` et `sortie_stock_retours` ; colonne
`regles_validation_roles.peut_valider_ses_propres_sorties` (faux par défaut, sans écran ; n'est plus lu depuis le 20/12/2026, colonne conservée).
Colonnes `operation_id` et `operation_empreinte` sur `sorties_stock` et `sortie_stock_retours`
(migration `2026_12_20_160000`, SOR-029), avec un index unique par organisation ; nulles pour les
bons et retours antérieurs. Table `sortie_stock_operations` (même migration) : une ligne par
validation, remise ou annulation envoyée avec sa clé (`action`, `operation_id`,
`operation_empreinte`, `refus` pour une remise refusée au plafond, auteur, date), index unique par
organisation ; effacée avec son bon (ON DELETE CASCADE). Aucune ligne pour les étapes antérieures.
La migration de données crée les permissions et la règle du super administrateur pour chaque
organisation ; elle n'active aucune organisation.

**Purge des transactions** (`php artisan transactions:purge`, environnement de formation) : les
bons de sortie sont effacés avec les ventes et les achats. Les réservations encore actives sont
libérées, puis les bons, leurs lignes, leurs retours et leurs mouvements de stock sont supprimés.
Les lignes de fiche qui les retenaient restent, comme celles des commissions effacées. L'activation
du circuit et les destinations de sortie des catégories, qui sont du paramétrage, sont conservées.
