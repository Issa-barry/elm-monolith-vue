# Paie des salariés

Décision : [ADR 0037](adr/0037-paiement-des-salaires-par-la-comptabilite.md). État au 29/10/2026, après
le lot 0 (sécurisation du circuit existant), le lot 2 (référentiel des primes et avantages,
ADR 0038), le lot 3 (affectations datées aux salariés, ADR 0039 — [primes-avantages.md](primes-avantages.md))
le lot 4 (transmission mensuelle figée et versionnée, ADR 0040 —
[transmission-paie.md](transmission-paie.md)) et le lot 5 (reprise de la transmission par la
Comptabilité, [ADR 0041](adr/0041-reprise-transmission-paie-comptabilite.md)). **La paie de la
Comptabilité ne lit plus les contrats** : ses lignes viennent uniquement de la version transmise par
les RH, reprise sans recalcul.

## Responsabilités

- **RH** : salariés, contrats (salaire de base), référentiel des types de primes et avantages,
  affectations aux salariés, transmission du mois. Écrans *RH → Employés*, *RH → Contrats*,
  *RH → Transmission de paie* et *Paramètres → RH → Primes et avantages* ; les primes d'un salarié se
  gèrent sur sa fiche (ADR 0052).
- **Comptabilité** : reprise de la transmission, retenues (dépenses), validation de la période,
  paiement, écriture comptable. Écran
  *Comptabilité → Paiement salaire* (`/backoffice/comptabilite/salaires`). Une période validée ici
  fige aussi le mois côté RH : plus d'affectation ni de nouvelle version de transmission pour ce
  mois.

L'ancien écran *Paie* rangé sous RH (`/backoffice/paie`) est conservé (consultation et paiement,
par le même service que la Comptabilité) ; ses variables de paie sont limitées aux retenues depuis
le lot 5. Une retenue issue d'une dépense n'y est ni modifiable ni supprimable (29/11/2026, refus
serveur, mention « Dépense » à l'écran) : elle se corrige depuis la dépense, que la paie suit. Son
retrait (ADR 0037) reste à décider.

## Flux du mois

1. **RH** prépare, valide (fige) et transmet la version du mois (*RH → Transmission de paie*).
2. **Comptabilité → Paiement salaire**, mois choisi : un bandeau indique l'état de la transmission
   (aucune, version N à reprendre, version N reprise, version plus récente à reprendre). Sans mois
   choisi (01/11/2026), l'écran ouvre le **mois précédent tant qu'il reste un salarié à payer** dans
   le périmètre de l'utilisateur (reste à payer > 0, période non clôturée), sinon le mois en cours.
   Un mois précédent sans paie reprise n'a aucune ligne : l'écran ouvre alors le mois en cours.
3. **Reprendre la transmission RH** : les lignes de paie sont créées depuis la version validée par
   les RH (disponible dès sa validation, ADR 0047). Avant, l'écran montre l'étape de la paie du mois
   (aucune paie, brouillon provisoire, à recalculer, prête à valider côté RH, validée par les RH,
   reprise, validée par la Comptabilité, payée, clôturée) et le brouillon RH en lecture seule, jamais
   repris ni payé.
4. **Valider la période** : les salaires deviennent payables ; le mois est figé côté RH.
5. **Payer** : sortie réelle d'un support de trésorerie, même dialogue que les commissions
   ([ADR 0049](adr/0049-paiement-salaire-decaissement-reel.md), section *Paiement*).

## Période de paie

- Une période par organisation et par mois (`paie_periodes`), créée **vide** (« Brouillon ») à la
  première consultation du mois dans *Paiement salaire*. Aucune ligne n'est déduite des contrats.
- **PAIE-006 — Paie deux fois par mois** ([ADR 0073](adr/0073-paie-deux-fois-par-mois.md)) : au
  rythme « Deux fois par mois », une période par **quinzaine** (`paie_periodes.quinzaine` : 1 = du
  1er au 15, 2 = du 16 à la fin du mois ; 0 = mois entier au rythme mensuel). Chaque quinzaine a sa
  propre reprise (seulement la version transmise de la **même** quinzaine), sa validation, sa
  clôture et ses paiements : valider ou payer la 1re ne bloque ni ne modifie jamais la 2e. L'écran
  *Paiement salaire* propose le filtre **Quinzaine** pour un mois payé deux fois ; sans choix, il
  ouvre la période précédente tant qu'il y reste un salarié à payer, sinon la période en cours. Les
  exports CSV/PDF, y compris celui du menu ⋮ d'un salarié, suivent la quinzaine affichée. Les mois passés restent mensuels. Une prime
  « Tous les 2 semaines » est reprise dans les primes de **chaque** quinzaine ; les primes
  mensuelles et ponctuelles seulement dans la 2e ([primes-avantages.md](primes-avantages.md),
  PRIME-011).
- **PAIE-001 — Reprise** (bouton *Reprendre la transmission RH*, permission `rh-paie.update`,
  réservée à qui agit sur toutes les agences : la version couvre toute l'organisation). Une ligne
  par salarié de la version :
  - **salaire de base** = somme des lignes « contrat » (prorata déjà calculé par les RH) ;
  - **primes** = somme des autres éléments versés (primes, indemnités, allocations) ;
  - **avantages en nature** = somme des éléments valorisés, colonne à part, **jamais dans le brut
    ni le net** ;
  - **brut** = salaire de base + primes ; **net** = brut − retenues de la Comptabilité (dépenses
    validées, ci-dessous) ; jours = jours des contrats sur le mois.
  - Aucun recalcul : une donnée RH modifiée après la transmission n'a aucun effet. Le détail par
    élément (du / au, jours, calcul, montant) se consulte dans *Détail transmis par les RH*, lu dans
    la version figée. Statut de la période : « Calculé ».
- **PAIE-002 — Version reprise** : seulement la version transmise en vigueur du mois, celle
  affichée à l'écran. Refus explicites : brouillon ou version validée non transmise, version
  remplacée, version d'un autre mois ou d'une autre organisation, version déjà reprise (double
  clic, nouvelle tentative), contenu qui ne correspond plus à son empreinte, paie du mois déjà
  validée.
- **PAIE-003 — Une seule fois** : une version n'est reprise qu'une fois et n'alimente qu'une
  période. Reprise en une transaction (verrou sur l'organisation, le même que la transmission RH,
  puis sur la période) : en cas d'erreur, aucune ligne, aucune prise en charge, aucun journal. Après
  création des lignes, le nombre de salariés, le total versé et le total valorisé doivent être
  ceux de la version, sinon tout est annulé.
- **PAIE-004 — Nouvelle version avant validation** : la paie reste sur la version reprise, le
  bandeau demande de reprendre la nouvelle (validation refusée d'ici là). La reprise remplace les
  lignes ; la reprise de la version précédente reste tracée.
  - **Variables saisies à la main** (29/11/2026, sur l'ancien écran Paie) : conservées. Elles sont
    rattachées à la nouvelle ligne du même salarié, à l'identique (identifiant, type, libellé,
    montant, note, dates), avant le calcul du net. Les anciennes variables de gain restent sans
    effet sur le net, comme avant. Les retenues issues des dépenses sont recréées depuis les
    dépenses, une seule fois.
  - **Refus** si une variable saisie à la main concerne un salarié absent de la nouvelle version :
    rien n'est modifié (lignes, version reprise, prise en charge). Le comptable supprime ou reporte
    la retenue, puis reprend la transmission.
  - **Journal** de chaque reprise : nombre et total des retenues manuelles conservées, nombre
    d'anciennes variables de gain conservées.
- **PAIE-009 — Retenues saisies à la main** (01/12/2026, lot PAIE-1c ;
  `App\Services\Comptabilite\RetenueManuelleService`) : ajout, modification et suppression
  utilisent le verrou sur l'organisation de la reprise et de la validation, comme la prise en compte
  d'une dépense. La période, la ligne et la retenue sont relues sous ce verrou :
  - période validée entre-temps : refus, rien ne change ;
  - ligne remplacée par une reprise : refus avec demande de recharger la page, la saisie n'est jamais
    perdue en silence ; une retenue déjà enregistrée se corrige sur la nouvelle ligne ;
  - retenue issue d'une dépense, report d'un solde (PAIE-008) ou autre organisation : refus.
- **Valider la période** (bouton de l'écran, permission `rh-paie.validate`) : statut « Validé RH ».
  Les montants affichés deviennent définitifs (plus de variable de paie modifiable) et les salaires
  deviennent payables. Aucun recalcul n'est fait à la validation. Refus : période sans reprise ou
  dont la version a été remplacée entre-temps, période sans ligne, période déjà validée, autre
  organisation (contrôle explicite, y compris pour le super administrateur). Trace : événement
  `validated` (avec la version) dans l'historique de la période.
- La validation ne peut pas encore être annulée depuis l'écran.
- Journal de la reprise (module `salaires`) : version, nombre de salariés, totaux versé /
  avantages / net, version remplacée — pas de montant par salarié.

## Paiement

- Permission : **`comptabilite.payer`**, la même pour le bouton et pour le serveur, sur les trois
  chemins (ligne de paie, paiement global d'un salarié, ancienne route Paie RH). `rh-paie.pay` ne
  donne plus ce droit.
- Seuls les mois validés sont payables. La fiche d'un salarié propose le reste des seuls mois
  validés.
- **Agences** : consulter et exporter = agences consultables (vision 360° comprise, ADR 0025) ;
  payer = agences de rattachement (administrateur et superviseur : toutes). Un salarié sans agence
  n'est payable que par ces derniers.
- **Sécurité** (`App\Services\Comptabilite\PaiementSalaireService`) : transaction, ligne de paie
  verrouillée, reste à payer relu sous verrou à partir des paiements enregistrés. Deux paiements
  simultanés ne peuvent pas dépasser le net. Si l'écriture comptable échoue, rien n'est enregistré
  (y compris pour un paiement global réparti sur plusieurs mois).
- Paiement global d'un salarié : répartition de la période la plus ancienne à la plus récente (FIFO :
  mois, puis 1re et 2e quinzaine), refusée si le montant touche une période non validée.
- **PAIE-007 — Idempotence** (30/11/2026, ADR 0073 ; même mécanisme que l'[ADR 0069](adr/0069-idempotence-des-paiements-de-fiche.md)) :
  - chaque paiement porte la **clé d'opération** envoyée par l'écran (en-tête `Idempotency-Key`,
    obligatoire sur les trois chemins) et l'empreinte de ses paramètres (ligne ou salarié, montant,
    mode, compte, référence, date, note) ;
  - **double clic, requêtes simultanées, nouvelle tentative après une coupure** : la même clé rend le
    paiement d'origine, sans nouvelle sortie d'argent ni nouvelle écriture ni nouvel historique.
    Contrôle sous le verrou de la ligne (ou de toutes les lignes du salarié pour le paiement global),
    puis contrainte unique `(paie_ligne_id, operation_id)` en dernier filet ;
  - la même clé avec d'autres paramètres, ou sans clé valide : **refus**, rien n'est enregistré ;
  - un paiement supprimé est d'abord copié dans `paie_paiements_annules` (même identifiant, même clé,
    auteur, date et motif d'annulation) : sa clé ne recrée **jamais** de paiement ;
  - deux opérations différentes restent deux paiements partiels, départagés par les verrous (reste à
    payer et solde relus sous verrou). Preuve sous MySQL réel : `PaiementSalaireConcurrenceTest`.
- **Décaissement réel** (01/11/2026, [ADR 0049](adr/0049-paiement-salaire-decaissement-reel.md)) :
  payer un salaire sort l'argent d'un support de trésorerie, comme une commission (ADR 0009), sur les
  trois chemins.
  - **Agence** : celle du salarié ; salarié sans agence → site central de trésorerie (ADR 0017) ; sans
    site central, paiement impossible. Jamais l'agence de l'utilisateur, jamais un choix manuel.
  - **Moyens** : espèces = caisse dédiée active **du payeur** sur cette agence ; Mobile Money, virement,
    chèque = supports actifs de l'agence. Référence obligatoire en Mobile Money.
  - **Solde** : relu au grand livre, sous verrou du support, juste avant la sortie. Solde insuffisant =
    refus sans aucun effet. Paiement global : contrôlé sur le montant total.
  - **Écriture** : la ligne de trésorerie vise le compte du support débité, la pièce est rattachée à
    l'agence d'où sort l'argent. Annuler un paiement rend l'argent au support (contrepassation).
  - **Historique** : les paiements antérieurs (sans support) ne sont jamais reclassés.
- **PAIE-011 — Annulation d'un paiement** (02/12/2026, décision D9 de l'audit Paie du 29/11) :
  - permission dédiée `comptabilite.annuler_paiement_salaire` (*Rôles → Finance → Comptabilité*),
    jamais déduite de `comptabilite.payer`. Valeur de départ : accordée une fois aux rôles qui avaient
    `comptabilite.payer`, qui pouvaient jusqu'ici supprimer un paiement. Organisation contrôlée, et
    période encore payable ;
  - **motif obligatoire** (5 à 500 caractères), refusé sans aucun effet s'il manque. Il est archivé
    avec le paiement dans `paie_paiements_annules.motif` (vide pour les annulations antérieures au
    02/12/2026) ;
  - **journal** : événement `payment_cancelled` sur la période de paie (paiement, montant, mode,
    motif, auteur) ;
  - écran : seul l'ancien écran *Paie* propose l'annulation (bouton visible avec la permission),
    dans une fenêtre qui demande le motif, avec chargement et boutons verrouillés pendant la requête.
  - **Écran** : `PaymentCard` en mode décaissement (*Paiement salaire*, fiche du salarié, ancien écran
    *Paie*). Titre « Payer un salaire » ; Bénéficiaire, Période, Montant dû, Déjà payé ; bloc « Reste à
    payer » ; solde disponible du moyen choisi. Le paiement global n'affiche que le bénéficiaire et le
    reste des mois validés.

## Dépenses et paie

Seule une dépense **validée**, dont le bénéficiaire est un salarié et dont le type porte une
**retenue**, entre dans la paie du mois de la dépense (`PaieCalculService::importerDepenses`, appelé
à la reprise et à chaque (dé)validation d'une dépense). Elles s'appliquent au net repris de la
transmission RH, avec les retenues saisies à la main sur l'ancien écran Paie (PAIE-004).

- **PAIE-005 — Non-rétroactivité** : une période validée (« Validé RH », payée, clôturée) n'est
  plus jamais modifiée par une dépense. Une dépense validée **après** la validation de son mois est
  reprise en **régularisation** dans le premier mois suivant encore ouvert, à la reprise de ce mois
  (libellé « … (régularisation MM/AAAA) »), une seule fois.
- **Paie deux fois par mois** (ADR 0073) : la dépense est retenue dans la **quinzaine de sa date**
  (du 1er au 15, ou du 16 à la fin du mois). Validée après la validation de cette quinzaine, elle
  est régularisée dans la période suivante encore ouverte (libellé « … (régularisation JJ/MM/AAAA) »),
  une seule fois. Les périodes se suivent quel que soit leur rythme : la 2e quinzaine suit la 1re, et
  le mois ou la 1re quinzaine suit la fin du mois précédent.
- Une dépense **dévalidée** après la validation de sa paie reste retenue dans le mois validé : pas
  de régularisation automatique (point ouvert, ADR 0041).

- **PAIE-008 — Retenues supérieures au salaire** (01/12/2026,
  [ADR 0075](adr/0075-report-des-retenues-de-paie.md)) :
  - **Désactivé par défaut** (`PAIE_REPORT_RETENUES_ACTIF=false`) : le net ne descend pas sous zéro et
    la part des retenues supérieure au salaire n'est pas reprise. À n'activer qu'après vérification
    des plafonds légaux et accord explicite ; aucun plafond n'est codé.
  - **Réglage actif** : absences de la période d'abord, puis retenues les plus anciennes. À la
    validation, la part retenue et le solde de chaque retenue sont figés. Le solde passe dans la
    première période ouverte suivante où le salarié a une ligne sans paiement, sinon il attend.
    Libellé : « … (report de décembre 2026, 1re quinzaine (1er au 15)) ».
  - **Exemple** : salaire de 1 500 000 par quinzaine, avance de 2 000 000. 1re quinzaine : 1 500 000
    retenus, net 0, solde 500 000 ; 2e quinzaine : 500 000 retenus, net 1 000 000.
  - **Jamais reportés** : une absence, un ancien excédent (période validée alors que le réglage était
    inactif), le solde d'un salarié sorti ou d'une dépense qui n'est plus validée. Ces soldes restent
    enregistrés.
  - **Une seule fois** : un solde n'a qu'un report (index unique), replacé à chaque reprise,
    validation ou changement de statut d'une dépense. Une période validée n'est jamais modifiée et les
    paiements ne changent pas le suivi.
  - Si un report doit être corrigé au moment de valider, la validation est refusée une fois : les
    nouveaux montants se vérifient, puis la période se valide de nouveau.
  - Ancien écran *Paie* : mentions « Report » et « Reste à reporter » dans la liste des retenues.

- **PAIE-010 — Écran des soldes de retenues** (02/12/2026, ADR 0075) : *RH → Soldes de retenues*
  (`/backoffice/soldes-retenues-paie`), consultation seule, permission `rh-soldes-paie.read`
  (accordée au départ aux administrateurs et aux rôles qui lisent la transmission de paie ou la
  Comptabilité). Salariés limités aux agences de l'utilisateur, sauf vision de toutes les agences.
  - **Soldes à reporter** : la dernière retenue de chaque suite non soldée, avec le montant initial,
    le récupéré (parts retenues des périodes validées), le solde, la paie où il se trouve et sa
    situation : *Report en cours* (sur une paie ouverte), *En attente d'une paie ouverte*,
    *Suspendu : salarié sorti*, *Suspendu : dépense non validée*, *En attente : report désactivé*.
    Bouton *Historique* : chaque paie de la suite (demandé, retenu, reste ; « À la validation » pour
    une paie ouverte).
  - **Excédents non récupérés** : part d'une retenue d'une période validée ni retenue ni reportée
    (validée avant le report ou réglage désactivé). Pour une période validée avant le report, la part
    retenue est recalculée avec la même répartition qu'à la validation. Listés seulement : jamais
    prélevés automatiquement. Une absence n'y figure jamais.
  - Filtres serveur : Agence, Situation du solde, Salarié (nom, prénom ou matricule exact).

| Effet du type de dépense (`type_paie`) | Paie |
|---|---|
| `avance`, `retenue`, `absence`, `autre_deduction` | Retenu sur le salaire (avance, retenue…) |
| Aucun (« hors paie ») | Jamais repris : remboursement de frais, indemnité payée en caisse… |
| `prime`, `autre_gain` | Interdit depuis le 26/10/2026 ; un ancien type configuré ainsi n'est plus repris |

- Une prime ou un autre gain vient du référentiel RH et des affectations aux salariés
  ([primes-avantages.md](primes-avantages.md)), transmis chaque mois ([transmission-paie.md](transmission-paie.md)),
  jamais d'une dépense.
- Réglage : *Dépenses → Types*, champ **Effet sur la paie**, affiché pour un type « Employé »
  seulement (refusé côté serveur pour les autres catégories). Exemple : AVANCE SUR SALAIRE-SALARIE →
  « Retenu sur le salaire : Avance sur salaire » ; REMBOURSEMENT-SALARIE → « Aucun — hors paie ».

## Exports

CSV et PDF de *Paiement salaire* : mêmes filtres que l'écran (mois, année, statut, agences) et même
périmètre d'agences. Le CSV ajoute la colonne des avantages en nature (hors net).

## Prévision de trésorerie (financement des agences)

Besoin « salaires » d'un mois : reste à payer des lignes de paie reprises ; tant que rien n'est
repris, **estimation des RH** (version transmise, sinon calcul du moment), montants versés avant
retenues. La prévision n'écrit rien (elle ne crée plus de période ni de ligne).

Paie deux fois par mois (ADR 0073) : **deux échéances**. La colonne `salaires_p1` (échéance du 15)
porte la 1re quinzaine, la colonne `salaires` (fin de mois) le mois entier ou la 2e quinzaine.
Chaque période est lue ou estimée séparément. Au rythme mensuel, `salaires_p1` reste à zéro et
n'est pas affichée. Vue depuis la fin du mois, une 1re quinzaine impayée compte dans les impayés
échus de l'agence, comme les commissions de 1re quinzaine.

## Contrats (source du salaire de base, via la transmission RH)

- Un seul contrat actif par employé, contrôlé à la création **et** à la modification (activation
  d'un ancien contrat, rattachement à un autre employé). Contrôle sous verrou de l'employé.
  Écran « Nouveau contrat » (29/11/2026) : la liste des employés mentionne « Contrat actif », et
  le choix d'un tel employé affiche aussitôt le contrat en cours (type, date de début, lien
  « Ouvrir ce contrat » avec `rh-contrats.update`), masque le reste du formulaire et désactive
  « Créer le contrat ». Simple confort : le refus serveur reste la protection.
- L'employé d'un contrat appartient toujours à l'organisation du contrat (refus 404 sinon).
- Une modification sans statut conserve le statut actuel.

## Limites connues (lots suivants)

- Les fiches « salariés » de *Comptabilité → Périodes* existent toujours, non payables. Une seule
  fiche par salarié, même si plusieurs paies (deux quinzaines ou deux mois) ont été créées le même
  mois (correctif du 02/12/2026). Avant, le calcul échouait et pouvait bloquer une dépense ou une
  commission, car ces périodes sont recalculées ensemble. Quand le report des retenues est utilisé,
  la fiche déduit les montants réellement retenus : un solde n'y est jamais compté deux fois.
- Une période peut changer entre l'affichage et la validation (dépense validée, ou report issu d'une
  autre période validée au même moment). Les montants validés sont justes, mais ils ne sont pas
  comparés à ceux que l'utilisateur avait à l'écran.
- Pas d'écriture d'engagement (charge / dette) à la validation ; lot 6.
- L'écran des soldes (PAIE-010) ne permet aucune action : un solde de salarié sorti ou un ancien
  excédent se règle hors de l'application (accord, remise en caisse), puis se constate à la main.

Tests : `ReprisePaieTest` (reprise, lot 5), `ReportRetenuesTest` et `RetenuesPaieConcurrenceTest`
(PAIE-008 et PAIE-009, ADR 0075), `SoldesRetenuesTest` (PAIE-010), `FichesSalariesTest` (anciennes fiches), `SalaireValidationPeriodeTest`,
`SalaireDecaissementTest` (décaissement réel, ADR 0049), `SalairePaiementSecuriteTest`,
`SalairePayerLigneTest`, `SalaireEmployeDetailTest`, `PaieTest`,
`ContratTest`, `DepenseComptabiliteTest` (dépenses → paie), `DepenseTypeTest` (effet sur la paie),
`TypeRemunerationTest`, `AffectationRemunerationTest`, `TransmissionPaieTest` (référentiel,
affectations, transmission).
