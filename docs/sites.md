# Sites

Un site est un lieu physique d'une organisation : agence, usine, dépôt, boutique… Chaque site
appartient à une seule organisation (`organization_id`). Décisions structurantes : ADR 0017.

## Quatre notions distinctes

| Notion | Champ | Répond à | Règle métier aujourd'hui |
|---|---|---|---|
| Type | `type` | Qu'est-ce que ce site ? | Libellé, suggestions à l'installation |
| Trésorerie principale | `is_central_tresorerie` | Vers où remontent les fonds ? | Oui (trésorerie) |
| Parent | `parent_id` | De quelle structure dépend-il ? | Aucune (affichage, blocage de suppression) |
| Désignation (siège national, régional…) | — | Quel rang administratif ? | N'existe pas encore |

### Type

`agence`, `usine` (couvre aussi « atelier »), `depot` (couvre aussi « entrepôt »), `boutique`,
`restaurant`, `autre`. Le type `siege` n'existe plus (ADR 0017) : les anciens sièges ont été
reclassés en `autre` et prennent leur vrai type depuis *Sites → Modifier*.

Libellé d'affichage (`Site::label`) : « {Type} de {Nom} » (« Agence de Matoto »), sauf si le nom
commence déjà par le type, et sauf pour le type `autre`, affiché sous son seul nom.

### Trésorerie principale

Libellé affiché depuis le 2026-10-02 : « Trésorerie principale » (badge sur la fiche et dans
la liste des sites). Les noms techniques gardent `central` (`is_central_tresorerie`,
`SiteCentralTresorerieResolver`) : seul le libellé a changé.

- **Au plus un par organisation**, garanti par `Site::saving()` : en désigner un retire le rôle à
  l'ancien.
- **Indépendant du type** : une agence peut être la trésorerie principale.
- **Désignation** : le premier site créé à l'installation devient la trésorerie principale. Aucune autre
  création de site ne la désigne automatiquement.
- **Changement** : interrupteur « Trésorerie principale » du formulaire Site (création et
  modification), réservé à `tresorerie.designer_principale` (par défaut : super administrateur).
  L'activer sur un autre site transfère le rôle, après confirmation. On ne la retire jamais en la
  décochant : l'interrupteur est verrouillé sur la trésorerie principale actuelle.
- **Utilisation** (`SiteCentralTresorerieResolver`) :
  - paiement d'une fiche sans agence (ADR 0009) ;
  - agence centralisée par défaut des commissions (Paramètres → Agences payeuses, ADR 0061) : elle
    paie les propriétaires, consultants, parrains et sites tant qu'aucune autre agence n'est choisie.
    Transférer la trésorerie principale déplace donc aussi ce paiement (fiches non payées comprises),
    sauf agence centralisée choisie explicitement ;
  - détenteur proposé par défaut pour un compte de trésorerie commun (ADR 0016) ;
  - destination unique des remises et des règlements inter-agences (ADR 0016).
- Sans trésorerie principale, ces opérations sont refusées avec un message explicite.

### Parent

`parent_id` pointe vers un autre site de l'organisation. Il se renseigne uniquement par l'import
CSV (colonne `site_parent_facultatif`, résolue par nom ou par code) et ne pilote ni les droits, ni la
trésorerie, ni les commissions. Un site qui a des enfants ne peut pas être supprimé.

## Autres champs

| Champ | Rôle |
|---|---|
| `nom` | Mis en casse titre |
| `code` | Généré automatiquement (`001`, `002`…), unique par organisation, modifiable en édition |
| `statut` | `active` (défaut), `inactive`, `suspendue` |
| `localisation`, `pays`, `ville`, `quartier`, `latitude`, `longitude` | Adresse (facultatif) |
| `telephone`, `email`, `description` | Contact (facultatif) |
| `commissions_active` | Si faux, la part de commission du site n'est plus générée (COMM-013) |
| `approbation_reception_logistique_obligatoire` | `null` = réglage de l'organisation |

## Rattachement des utilisateurs

`user_sites` : un utilisateur peut être rattaché à plusieurs sites, avec un `role` (`responsable`,
`employe`, sans effet applicatif aujourd'hui) et un site par défaut (`is_default`). Un non-admin ne
voit que les données de ses sites rattachés (`SiteScopeService`), sans héritage vers les sites
enfants.

### Périmètre de consultation et périmètre d'écriture (ADR 0025)

| Périmètre | Qui voit / agit sur toutes les agences | Source unique |
|---|---|---|
| **Consultation** (listes, détails, recherche, exports, statistiques) | administrateur, superviseur, **ou** rôle ayant la permission `sites.lecture_toutes_agences` | `User::voitToutesLesAgences()`, `SiteScopeService::accessibleSiteIds()` |
| **Écriture** (créer, modifier, supprimer, valider, payer, réceptionner…) | administrateur ou superviseur (ADR 0034) ; sinon agences de rattachement | `User::agitSurToutesLesAgences()`, `SiteScopeService::assignedSiteIds()`, policies |

- La permission se coche dans Rôles & Permissions → Sites → « Périmètre de consultation ». Elle
  n'ouvre aucun écran : « Lire » sur la ressource reste requis. Elle ne dépend ni du libellé ni du
  trinôme du rôle.
- Elle n'accorde aucune écriture : un rôle qui a aussi « Créer » ou « Modifier » continue d'agir
  uniquement dans ses agences de rattachement.
- Fiche produit (31/12/2026, recette AG-05) : stock par agence, stock par variante, total, mouvements,
  motifs et mises de côté limités aux agences consultables (`EtatStock::sitesConsultables()`), comme
  la page Stock et l'historique du produit. La fenêtre « Ajuster le stock » reçoit aussi le stock
  des agences où le rôle peut ajuster (droits d'ajustement). La valeur du stock au coût moyen reste
  celle de l'organisation (coût moyen par variante, ADR 0079).
- Tout nouvel écran de liste applique `voitToutesLesAgences()` pour la lecture et
  `agitSurToutesLesAgences()` pour choisir les agences d'une écriture — jamais `isAdmin()` pour
  décider de ce qui est affiché ou de l'agence où l'on agit. `isAdmin()` reste réservé aux
  fonctions d'administration (rôles, organisation, périodes de paie, annulation d'une vente…).

### Superviseur : toutes les agences, comme un administrateur (ADR 0034)

Le rôle de nom technique `superviseur` (libellé « SUPERVISEUR ») consulte **et** agit sur toutes
les agences de l'organisation, quelles que soient ses permissions, sans case à cocher. Codé sur le
rôle par décision de l'utilisateur.

- Ses **permissions** décident toujours de ce qu'il fait : sans « Lire » il n'accède pas au module,
  sans « Créer », « Modifier », « Valider », « Encaisser »… il ne fait pas l'action. Avec la
  permission, il la fait dans n'importe quelle agence.
- Il ne reçoit pas les fonctions réservées aux administrateurs (périodes de paie, annulation d'une
  vente, validation d'un cashback, validation administrative d'une réception, ajustements de
  commissions, rôles, organisation).
- Les modules qui ont leur propre réglage par rôle s'appliquent à lui comme à admin_entreprise :
  « Peut acheter pour », droits de création/validation des dépenses, droit d'ajustement de stock,
  plafonds de validation.
- Le libellé et le trinôme peuvent être renommés sans effet. Un rôle recréé sous un autre libellé
  (autre nom technique) n'en profite pas.

## Import CSV

Le type est reconnu par son libellé exact (« Agence », « Usine », « Dépôt »…). « Siège » reste
accepté comme alias historique et s'importe en `autre`, avec une normalisation signalée. L'import ne
désigne jamais de trésorerie principale.
