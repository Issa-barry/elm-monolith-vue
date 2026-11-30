# Contrats de travail générés (PDF)

Décisions : [ADR 0044](adr/0044-contrat-de-travail-genere-modele-versions.md) (modèle par type,
instantané figé, versions) et [ADR 0048](adr/0048-contrat-genere-automatiquement-pdg-signataire.md)
(génération automatique, PDG signataire). Le salarié, son contrat, le PDG et l'agence apportent les
données, le **modèle** apporte le texte, le PDF est produit dans le modèle officiel partagé
([documents-pdf.md](documents-pdf.md)). **Aucune saisie au moment de la génération, aucun bouton
« Générer »** : le PDF est produit dès la création du contrat et remis à jour à chaque modification.

## 1. PDG de l'organisation — RH → Employés → fiche → « Désigner comme PDG »

- Le PDG est un **employé RH actif**, désigné depuis sa fiche (permission `rh-referentiels.gerer`,
  bouton masqué sans elle). Il est le représentant de l'employeur et le **signataire de tous les
  contrats** ; qualité imprimée : « Président-directeur général ». Ce n'est ni un rôle ni une
  permission informatique.
- **Un seul PDG par organisation** (`organizations.pdg_employe_id`). Désigner un autre employé
  remplace le précédent (confirmation, journal d'audit). Un employé ne peut pas être PDG de deux
  organisations ; un employé d'une autre organisation ou sorti ne peut pas être désigné.
- Le départ ou la suppression du PDG retire la désignation : un successeur est à désigner.
- **Sans PDG** : « Nouveau contrat » affiche le message et la création est refusée par le serveur
  (« … Veuillez désigner un PDG dans le module RH (RH → Employés → fiche de la personne → « Désigner
  comme PDG ») »). Aucun autre salarié n'est jamais pris à sa place. Les dossiers des salariés
  restent consultables, modifiables et importables ; l'import Excel met les dossiers à jour mais
  ne crée aucun contrat (avertissement sur la ligne, [import-dossiers-rh.md](import-dossiers-rh.md)
  IMPRH-006 bis).

## 2. Créer un contrat — RH → Contrats → Nouveau contrat

L'utilisateur saisit seulement ce que l'application ne connaît pas :

| Champ | Règle (vérifiée par le serveur) |
|---|---|
| Employé, type (CDI/CDD), date de début, date de fin (CDD) | inchangés |
| Salaire de base | avec `rh-remunerations.read` seulement (ignoré sinon) |
| **Période d'essai** | deux champs : un **nombre entier ≥ 0** (pas de lettres, pas de négatif, pas de décimale, ≤ 99) et **Semaines / Mois** (obligatoire si le nombre > 0). **0 = aucune** : le contrat indique « aucune » |
| **Heures de travail par semaine** | nombre **> 0 et ≤ 168**, deux décimales au plus (37,5 accepté) ; l'unité « heures/semaine » est affichée, jamais saisie |
| **Motif du CDD** | CDD seulement |

- Période d'essai, heures et motif du CDD sont **obligatoires à la création**, facultatifs en
  modification (contrats antérieurs : le PDF signale alors ce qui manque).
- **Sans modèle actif du type choisi** (29/11/2026) : la saisie n'est pas permise. Dès
  l'ouverture de « Nouveau contrat » (CDI proposé par défaut) ou au choix du type, le message
  « Aucun modèle de CDI actif : un administrateur doit le relire et l'activer dans Paramètres →
  RH → Modèles de contrat. » s'affiche sous le type, avec le lien « Ouvrir les modèles de
  contrat » pour les détenteurs de `rh-referentiels.gerer` ; le reste du formulaire est masqué et
  « Créer le contrat » désactivé. Le serveur refuse la création (erreur sur `type_contrat`) :
  aucun contrat n'est enregistré. Un autre type dont le modèle est actif reste possible. L'import
  des dossiers RH n'est pas concerné (il ne produit pas de PDF).
- Le statut n'est plus proposé à la création : un nouveau contrat est toujours actif.
- **« Créer le contrat »** enregistre le contrat **puis produit le PDF** (version 1, « à signer »)
  et ouvre la page du contrat. Le PDF est associé au contrat et à son organisation.

### Primes ajoutées à la création (01/11/2026)

Section facultative **« Primes et avantages »**, bouton **« Ajouter une prime »**, autant de lignes
que nécessaire. Visible seulement avec `rh-affectations-remuneration.create` **et**
`rh-affectations-remuneration.valider` ; le serveur refuse (403) des lignes envoyées sans ces deux
droits. Le reste du contrat ne change pas pour les autres utilisateurs.

- **Uniquement des primes validées** (décision du 01/11/2026) : une prime créée ici est validée à
  l'enregistrement, jamais « à valider », et figure donc dans le PDF. Seuls les types actifs sont
  proposés.
- **Une ligne** : prime, montant (ou taux en % du salaire de base, ou rien pour un montant saisi
  chaque mois), date « À partir du » (ou mois de versement pour une prime ponctuelle). La périodicité
  est celle du type, affichée sans être choisie. Montant et taux par défaut du type sont proposés.
- **Date proposée** : le début du contrat, ou le premier jour modifiable si ce mois est figé ; le
  mois suivant pour une prime ponctuelle si le contrat commence en cours de mois (elle couvre le mois
  entier). Modifiable ; une date non modifiée suit celle du contrat.
- **Fin** : une prime mensuelle **ne s'arrête pas à la fin du CDD** (ADR 0052) : elle appartient au
  salarié et continue, par exemple lors d'un passage en CDI. Seule la fin d'application de son type
  lui impose une date. Refus si elle commence avant le contrat ou après la fin du CDD.
- **Doublons** : une prime déjà attribuée au salarié sur la période, ou déjà choisie sur une autre
  ligne, n'est pas proposée (`resources/js/lib/primesAttribuees.ts`). Le serveur applique les règles
  de `AffectationRemunerationService::affecter()` (AFF-002 à AFF-005, AFF-009).
- **Une seule opération** (`ContratService::creerAvecPrimes`) : si une ligne est refusée, ni le
  contrat ni aucune prime n'est enregistré, et l'erreur s'affiche sur la ligne concernée.
- **En modification** : pas de lignes de saisie. La page montre les primes reprises au contrat en
  lecture seule (droit `rh-affectations-remuneration.read`), avec un lien vers la fiche du salarié,
  qui garde l'historique des montants (AFF-006, AFF-007).

### Données reprises automatiquement

| Source | Variables |
|---|---|
| Organisation | `employeur.nom` |
| PDG désigné | `employeur.representant_nom`, `employeur.representant_qualite` (« Président-directeur général ») |
| Fiche du salarié | `salarie.civilite`, `salarie.nom_complet`, `salarie.prenom`, `salarie.nom`, `salarie.matricule`, `salarie.date_naissance`, `salarie.lieu_naissance`, `salarie.nationalite`, `salarie.adresse`, `salarie.date_embauche`, `poste.fonction`, `poste.service`, `poste.agence` |
| Agence du salarié | `poste.lieu_travail` (« Matoto, Conakry » : agence et sa ville) |
| Contrat | `contrat.type`, `contrat.date_debut`, `contrat.date_fin` (CDD), `contrat.salaire_base`, `contrat.periode_essai` (« 3 mois », « 2 semaines », « aucune »), `contrat.horaires` (« 40 heures par semaine »), `contrat.motif_cdd` (CDD) |
| Primes du salarié | `contrat.avantages` : **toutes** les affectations **validées** du salarié, en cours ou à venir (« Prime de transport (50 000 GNF par mois) », « Prime de repas (25 000 GNF tous les 2 semaines, du 1er au 15 et du 16 au dernier jour du mois) » pour une prime « Tous les 2 semaines » (ADR 0073), pourcentage du salaire de base, montant variable, avantage en nature avec sa valeur estimée, date de fin) ; « aucune prime ni aucun avantage » sinon. Jamais une proposition à valider, annulée, terminée ou d'un autre salarié |
| Document | `document.date` (date de génération), `document.lieu_signature` = **laissé en blanc** (« Fait à ……………………, ») : le lieu s'écrit à la main au moment de la signature |

### Information manquante

- Le contrat est **enregistré quand même** (la paie en dépend) ; le PDF ne l'est pas. Un message
  dit **quoi compléter et où** : « Informations manquantes pour le PDF : fonction (fiche du
  salarié : RH → Employés → Modifier) ; salaire de base mensuel (contrat : RH → Contrats →
  Modifier). » Même logique pour un contrat **déjà enregistré** dont le modèle n'est pas actif
  (contrat antérieur au 29/11/2026, importé, ou modèle désactivé depuis) : « un administrateur
  doit l'activer ». À la création, l'absence de modèle bloque la saisie (§ 2).
- Le PDF est produit dès que la correction est faite : à l'enregistrement du contrat, à
  l'ouverture de sa page ou de son PDF par un gestionnaire, ou par « Mettre à jour le PDF ».
- Un échec technique est signalé (« Réessayez avec « Mettre à jour le PDF » ») ; le contrat n'est
  jamais créé deux fois.

## 3. Modifier un contrat, versions et signature

- Chaque PDF est une **version** (`documents_contrat`) : fichier sur le disque privé `contrats_rh`
  (`storage/app/private/contrats-rh`, jamais public), empreinte SHA-256 et **instantané figé**
  (textes rendus, valeurs, primes, révision du modèle, pied de page officiel de l'organisation).
  Une version ne change jamais.
- **Pied de page officiel** (29/11/2026) : celui de Paramètres → Organisation
  ([documents-pdf.md](documents-pdf.md#pied-de-page-officiel)), figé dans l'instantané. Le saisir
  ou le modifier après coup rend le PDF « à mettre à jour ». Une version produite avant ce
  figement (instantané sans pied) reste « à jour » tant qu'aucun pied n'est saisi, et sa
  reconstruction reprend le pied actuel de l'organisation.
- **Jamais de doublon** : une nouvelle version n'est créée que si son contenu diffère de la
  dernière (valeurs, parties, primes et pied de page ; ni le numéro ni la date de génération), sous
  verrou du contrat — deux enregistrements simultanés ne produisent qu'une version.
- **Dernière version non signée** : à l'enregistrement d'une modification du contrat, à
  l'ouverture de la page du contrat ou de son PDF (gestionnaire), elle est remplacée par une
  version à jour si une information a changé (contrat, fiche du salarié, primes, PDG, modèle,
  pied de page officiel).
  L'ancienne passe « remplacée » et reste consultable. On n'ouvre jamais un ancien PDF d'un
  contrat modifié.
- **Dernière version signée** : conservée telle quelle, jamais remplacée. Si une **clause du
  contrat** est modifiée (type, dates, salaire, période d'essai, heures, motif, salarié), une
  nouvelle version **à faire signer** est préparée. Un changement hors contrat (fiche, primes, PDG)
  est seulement signalé (« La version N est signée … préparez une nouvelle version ») avec le
  bouton « Préparer une nouvelle version ».
- **Limite actuelle — pas d'avenant** : la nouvelle version après signature est un contrat
  **complet** à faire signer, pas un avenant (document court ne reprenant que la clause modifiée).
  La version signée et son PDF restent conservés. Un vrai processus d'avenant est probablement
  nécessaire ; il reste à décider (ADR 0048, « Hors périmètre »).
- **Marquer comme signé** : date de signature du papier (entre la date de génération et
  aujourd'hui), seulement sur la dernière version à signer. Générer le PDF ne vaut pas signature.
  La signature électronique et le dépôt du scan signé sont prévus en V2.
- Un contrat terminé ou rompu n'est plus mis à jour ; ses versions restent consultables.
- Nom du fichier : `CTR-{matricule}-{AAAAMMJJ début}-V{version}.pdf`. Si le fichier a disparu du
  disque, le PDF est reconstruit depuis l'instantané (incident journalisé).

## 4. Écrans

- **Page du contrat** (`GET /backoffice/contrats/{contrat}/document`, `contrats.document`),
  simplifiée le 29/11/2026 (affichage seulement, aucune règle ni permission modifiée) :
  - **En-tête** : nom du salarié, matricule, type, début (et fin d'un CDD), statut du contrat.
  - **Actions** : « Voir le PDF » (dernière version ; absent sans PDF). 30/11/2026 : plus de
    bouton « Télécharger », ni en tête ni sur les versions. « Voir » ouvre
    `…/pdf?preview=1` dans un **nouvel onglet** (`target="_blank"`, la page de l'application
    reste ouverte), servi en `Content-Type: application/pdf` et `Content-Disposition: inline` :
    le lecteur PDF du navigateur l'affiche et permet de télécharger et d'imprimer. Les routes
    sans `?preview` (téléchargement direct) restent disponibles pour les autres écrans.
    « Marquer comme signé » (30/11/2026 : en tête aussi, seulement quand la dernière version est
    à signer et pour un accès en écriture ; même fenêtre et même contrôle serveur que sur la ligne
    de la version), « Modifier » (accès en écriture, contrat actif).
  - **Bandeau d'état** affiché **seulement s'il y a quelque chose à savoir ou à faire** : orange
    « à mettre à jour » / « à produire » / « signé mais différent », rouge « à compléter » (avec
    ce qui manque et où le corriger), gris « contrat inactif ». Rien quand le PDF est à jour.
    « Mettre à jour le PDF » / « Préparer une nouvelle version »
    (`POST /backoffice/contrats/{contrat}/documents`) n'y apparaît que s'il y a quelque chose à
    faire et pour un accès en écriture.
  - **Conditions du contrat** (synthèse) : fonction, lieu de travail, salaire de base mensuel,
    période d'essai, temps de travail, nombre de primes et avantages, motif (CDD). Une valeur
    absente s'affiche « Non renseigné ». Le détail des informations reprises (employeur, PDG,
    état civil…) n'est plus listé : il se lit dans le PDF et se corrige à sa source.
  - **Versions du PDF** (la plus récente en premier) : numéro, statut, date de préparation et
    auteur, date de signature. Actions par version :

    | Statut de la version | Voir (nouvel onglet) | Marquer comme signé |
    |---|---|---|
    | À signer (dernière version) | oui | oui, accès en écriture |
    | Signée | oui | non (figée) |
    | Remplacée | oui | non |

    La note « le lieu de signature est laissé en blanc » est donnée dans la fenêtre « Marquer
    comme signé ».
- **Liste des contrats** : en-tête au standard `ListPageActions` + `DataFilters trigger-only`
  (29/11/2026 ; tiroir Filtres : Agence → Statut → Type). Colonne « Contrat de travail » (V2 · À
  signer, « PDF à préparer » pour un contrat actif sans PDF, ex. contrat importé) : **un clic
  ouvre la page du contrat** (mêmes conditions que le menu ⋮ ; texte simple sinon). Menu ⋮ : **Voir** (01/11/2026 : seule action
  de consultation, plus de « Télécharger le PDF » ; ouvre
  `GET /backoffice/contrats/{contrat}/pdf?preview=1` dans un nouvel onglet, servi en
  `Content-Disposition: inline` pour le lecteur PDF du navigateur, qui permet zoom, impression et
  téléchargement ; sans `?preview` la même route sert le fichier en `attachment` ; 404 sans
  version), **Fiche du contrat, signature**, **Préparer le PDF** (contrat actif sans PDF),
  Modifier, Supprimer. Colonne **« Primes »** : nombre de primes attribuées au salarié
  (docs/primes-avantages.md, AFF-004 ter).
- **Modèles de contrat** (Paramètres → RH, `rh-referentiels.gerer`) : inchangés (un modèle par
  type, brouillon → actif, révision, texte brut, variables `{{cle}}` refusées si inconnues ou
  réservées aux CDD). Toutes les variables sont désormais reprises automatiquement. Une variable
  utilisée et vide bloque le PDF : rien n'est jamais inventé.

## 5. Accès

| Action | Règle (serveur, `Rh\Contrats\VerifieAccesContrat`) |
|---|---|
| Consulter la page, voir/télécharger une version | `rh-contrats.read` + `rh-remunerations.read` (le PDF contient le salaire), même organisation, agence du salarié dans le périmètre de consultation (sauf vision toutes agences) |
| Mettre à jour le PDF, marquer signé | `rh-contrats.update` + `rh-remunerations.read`, même organisation, agence du salarié dans les agences de rattachement (sauf administrateur ou superviseur) |
| Créer / modifier le contrat (PDF produit automatiquement) | droits du contrat (`rh-contrats.create` / `.update`) et agence de rattachement ; la redirection mène à la page du contrat si l'utilisateur peut la consulter, sinon à la fiche du salarié |
| Désigner le PDG | `rh-referentiels.gerer`, même organisation, employé actif |
| Modèles de contrat | `rh-referentiels.gerer` |

- Organisation et agence vérifiées explicitement (le `Gate::before` du super administrateur
  court-circuite les policies). Le PDG d'une autre organisation n'est jamais repris.
- Les boutons sont masqués sans le droit réel (`peut_generer`, `peut_designer_pdg` calculés par
  le serveur).
- Données de paie : seuls le salaire de base et les primes validées figurent ; jamais de
  coordonnées de paiement ni de n° CNSS.

## 6. Tests

`tests/Feature/DocumentContratTest.php` (création avec PDF, PDG absent ou d'une autre organisation,
informations manquantes et où les compléter, validation période d'essai/heures, mise à jour sans
doublon, version signée conservée, primes validées, accès, isolation),
`tests/Feature/ContratPrimesTest.php` (primes à la création : une ou plusieurs, doublons, montants,
dates, tout ou rien, droits, isolation, modification, version signée),
`resources/js/lib/__tests__/primesAttribuees.spec.ts` (règle « déjà attribuée », dates proposées),
`tests/Feature/PdgOrganisationTest.php` (désignation, remplacement, permission, organisation,
départ et suppression), `tests/Feature/ModeleContratTest.php` (trame, variables, activation),
`tests/Feature/Documents/ModeleDocumentPdfTest.php` (rendu dans le modèle partagé, échappement).
