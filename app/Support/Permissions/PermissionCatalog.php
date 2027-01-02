<?php

namespace App\Support\Permissions;

/**
 * Source de vérité unique des ressources/actions CRUD et des permissions "standalone"
 * (hors matrice CRUD) de l'application. Remplace trois listes qui avaient divergé entre
 * elles : `RoleController::RESOURCES` (matrice éditable dans /backoffice/roles, 31
 * ressources), `RolesAndPermissionsSeeder::RESOURCES` (38 ressources, la plus complète —
 * base de cette classe) et `User::permissionsMap()` (37 ressources, sans `tresorerie`).
 *
 * Les contrôleurs `Role\*`, `RolesAndPermissionsSeeder` et `User::permissionsMap()` consomment
 * désormais tous cette classe — plus aucune de ces trois listes n'est dupliquée ailleurs.
 *
 * Convention de nommage (déjà en usage, figée ici) : `resource.action` en snake_case anglais
 * pour les 4 actions CRUD (RESOURCES × ACTIONS) ; `resource.verbe_metier` en français pour une
 * action de workflow sans équivalent CRUD (STANDALONE, ex. `depenses.valider`). Ne jamais
 * renommer une permission existante pour "corriger" une incohérence de convention : les rôles
 * déjà configurés en base la référencent par son nom exact.
 */
final class PermissionCatalog
{
    public const RESOURCES = [
        // Personnes
        'clients', 'prestataires', 'livreurs', 'proprietaires', 'pieces-identite',
        // Véhicules & logistique terrain
        'vehicules', 'type-vehicules', 'equipes-livraison', 'sites',
        // Commerce
        'produits', 'categories', 'options', 'type-produits', 'packings', 'ventes', 'achats', 'factures-fournisseurs', 'fournisseurs', 'factures', 'commissions', 'cashback', 'pdv',
        // Opérations
        'logistique', 'transferts', 'receptions',
        // Finances
        'depenses', 'comptabilite', 'journal-financier', 'tresorerie',
        // RH
        'rh-employes', 'rh-contrats', 'rh-paie', 'rh-types-remuneration', 'rh-affectations-remuneration',
        // Administration
        'users',
        // Paramètres
        'parametres', 'parametres-produits', 'parametres-depenses', 'parametres-ventes', 'parametres-systeme', 'modules-metier',
    ];

    public const ACTIONS = ['create', 'read', 'update', 'delete'];

    /**
     * Permissions "workflow" hors matrice CRUD standard, avec leur libellé humain — pour
     * que `Role\EditRoleController` puisse les afficher dans une section dédiée de la
     * matrice au lieu de les laisser invisibles/non-éditables (cf. audit § totalPerms).
     */
    public const STANDALONE = [
        'logistique.commission.verser' => 'Logistique — verser une commission',
        'ventes.qte.update' => 'Ventes — modifier une quantité déjà chargée',
        'ventes.prix.update' => 'Ventes — modifier un prix unitaire',
        'rh-paie.validate' => 'Paie — valider une période',
        // Plus vérifiée depuis le 26/10/2026 : payer un salaire exige `comptabilite.payer`
        // (PaiePolicy::pay). Conservée car des rôles en base la référencent.
        'rh-paie.pay' => 'Paie — payer une période (sans effet : remplacée par Comptabilité — payer)',
        'rh-paie.close' => 'Paie — clôturer une période',
        'rh-employes.donnees_sensibles' => 'Employés — voir et modifier les données sensibles (n° CNSS, coordonnées de paiement)',
        'rh-remunerations.read' => 'Employés — voir les salaires et rémunérations (contrats, fiche employé)',
        'rh-referentiels.gerer' => 'RH — gérer les fonctions, services et modèles de contrat',
        'imports-rh.create' => 'Import RH — mettre à jour les dossiers et contrats par fichier Excel',
        'imports-rh.read' => 'Import RH — consulter les imports',
        'rh-types-remuneration.valider' => 'Primes et avantages — valider, fermer, désactiver, réactiver un type (et modifier un type validé)',
        'rh-affectations-remuneration.valider' => "Primes des salariés — valider une affectation, un changement de montant, une fin d'effet ou un montant mensuel",
        'rh-transmissions-paie.read' => 'Transmission de paie — consulter les versions et leurs montants',
        'rh-transmissions-paie.preparer' => 'Transmission de paie — préparer, recalculer, abandonner un brouillon, ouvrir une nouvelle version',
        'rh-transmissions-paie.valider' => 'Transmission de paie — valider (figer) une version',
        'rh-transmissions-paie.transmettre' => 'Transmission de paie — transmettre une version validée à la Comptabilité',
        // Lecture seule (ADR 0075) : soldes de retenues à reporter et excédents non récupérés.
        'rh-soldes-paie.read' => 'Soldes de retenues — consulter les soldes à reporter, leur historique et les excédents non récupérés',
        // Absences des salariés (docs/rh-absences.md, ADR 0070). Hors matrice CRUD car une absence ne
        // se supprime jamais : elle s'annule. Limitées aux agences de rattachement (PerimetreEmploye).
        'rh-absences.read' => 'Absences — consulter les absences des salariés (ses agences, ou toutes avec la vision 360°)',
        'rh-absences.create' => 'Absences — enregistrer une absence pour un salarié de ses agences',
        'rh-absences.update' => 'Absences — modifier une absence (motif, dates, commentaire, justificatif)',
        'rh-absences.annuler' => 'Absences — annuler une absence (conservée avec le statut « Annulée »)',
        'imports-flotte.create' => 'Import flotte — lancer un import',
        'imports-flotte.read' => 'Import flotte — consulter les imports',
        'imports-vehicules-maj.create' => 'Import véhicules — lancer une mise à jour en masse',
        'imports-vehicules-maj.read' => 'Import véhicules — consulter les imports',
        'imports-produits.create' => 'Import produits — lancer un import',
        'imports-produits.read' => 'Import produits — consulter les imports',
        'clients.qualifier' => 'Clients — qualifier un client créé à l’inscription (choisir sa nature commerciale, il devient alors utilisable dans une vente)',
        'parrains.read' => 'Parrains — consulter la liste et les fiches',
        'rattachements-comptes.gerer' => 'Comptes — rattacher ou détacher un compte (parrain, consultant, interlocuteur) ; donne accès à ses commissions',
        // Référentiel Contacts (ADR 0060) : identité des fiches Personne et Entreprise. Hors
        // matrice CRUD car il n'existe pas de `contacts.delete` (une fiche se désactive).
        'contacts.read' => 'Contacts — consulter les fiches Personne et Entreprise',
        'contacts.create' => 'Contacts — créer une fiche Personne ou Entreprise',
        'contacts.update' => "Contacts — modifier l'identité d'une fiche (s'applique à toutes ses fonctions)",
        'contacts.gerer_categories' => 'Contacts — gérer les catégories et sous-catégories',
        'contacts.gerer_interlocuteurs' => "Contacts — ajouter, modifier ou désactiver les interlocuteurs d'une entreprise",
        // Lot 9b (F4) : attribuée à aucun rôle par défaut (super_admin la reçoit comme toute permission).
        'contacts.fusionner' => 'Contacts — fusionner deux fiches (personnes ou entreprises) et annuler une fusion',
        'communications.read' => 'Communications — consulter le journal des messages (SMS/WhatsApp)',
        'communications.manage' => 'Communications — configurer les règles de notification (SMS/WhatsApp)',
        'pieces-identite.download' => "Pièces d'identité — télécharger",
        'pieces-identite.valider' => "Pièces d'identité — valider",
        'pieces-identite.rejeter' => "Pièces d'identité — rejeter",
        'comptabilite.payer' => 'Comptabilité — payer',
        'comptabilite.annuler_paiement_salaire' => 'Comptabilité — annuler un paiement de salaire (motif obligatoire, inscrit au journal)',
        'tresorerie.envoyer' => "Trésorerie — envoyer un mouvement de fonds (entre agences, ou versement de la caisse d'un autre agent)",
        'tresorerie.recevoir' => 'Trésorerie — confirmer la réception (versements de caisse et mouvements entre agences)',
        'tresorerie.annuler' => 'Trésorerie — annuler un mouvement',
        'tresorerie.rejeter' => 'Trésorerie — contester un mouvement reçu',
        'tresorerie.confirmer_retour' => 'Trésorerie — confirmer un retour',
        'tresorerie.verser' => "Trésorerie — déclencher un versement de caisse vers l'agence",
        'tresorerie.gerer_soldes_ouverture' => "Trésorerie — gérer les soldes d'ouverture",
        'tresorerie.valider_supports' => 'Trésorerie — valider un support (caisse, banque, Mobile Money)',
        'tresorerie.supprimer_supports' => 'Trésorerie — supprimer un support resté en brouillon (jamais validé)',
        'tresorerie.designer_principale' => 'Trésorerie — désigner la trésorerie principale (site central des flux inter-agences)',
        'tresorerie.exporter' => 'Trésorerie — exporter',
        'encaissements.surveiller' => 'Contrôle des encaissements — consulter les anomalies et recevoir les alertes (doublons, surplus, incohérences)',
        'encaissements.traiter_anomalies' => 'Contrôle des encaissements — traiter une anomalie (prise en charge, résolution, fausse alerte)',
        'achats.valider' => 'Achats — valider un bon de commande (dans la limite du plafond du rôle, Paramètres → Achats)',
        'achats.annuler' => 'Achats — annuler un bon de commande ou clôturer son reliquat',
        'factures-fournisseurs.valider' => 'Factures d’achat — valider (constate la dette fournisseur)',
        'factures-fournisseurs.annuler' => 'Factures d’achat — annuler (contrepassation si validée)',
        'factures-fournisseurs.payer' => "Factures d’achat — payer (décaissement depuis la trésorerie de l'agence)",
        'depenses.soumettre' => 'Dépenses — soumettre',
        'depenses.valider' => 'Dépenses — valider',
        'depenses.rejeter' => 'Dépenses — rejeter',
        'depenses.annuler' => 'Dépenses — annuler',
        'depenses.lecture_toutes_agences' => 'Dépenses — consulter les dépenses de toutes les agences (sinon : ses agences de rattachement et celles où son rôle valide)',
        'produits.ajuster_stock' => 'Produits — ajuster le stock',
        'produits.ouvrir_valorisation' => 'Produits — ouvrir la valorisation du stock au coût moyen (coût déclaré du stock initial)',
        'sorties-stock.read' => 'Sorties de stock — consulter les bons de sortie',
        'sorties-stock.create' => 'Sorties de stock — demander une sortie',
        'sorties-stock.update' => 'Sorties de stock — modifier une demande non validée',
        'sorties-stock.valider' => 'Sorties de stock — valider une demande (selon la règle de validation du rôle)',
        'sorties-stock.remettre' => 'Sorties de stock — remettre une sortie validée (sortie physique du stock)',
        'sorties-stock.annuler' => 'Sorties de stock — annuler une sortie non remise',
        'sorties-stock.retour' => 'Sorties de stock — enregistrer le retour d’une pièce remise',
        'sorties-stock.activer' => 'Sorties de stock — activer le circuit des sorties pour l’organisation',
        'transferts-stock.read' => 'Transferts de stock — consulter les transferts entre sites',
        'transferts-stock.create' => 'Transferts de stock — demander un transfert (création fermée : sans effet)',
        'transferts-stock.update' => 'Transferts de stock — modifier une demande non validée',
        'transferts-stock.valider' => 'Transferts de stock — valider une demande (réserve le stock au site de départ)',
        'transferts-stock.expedier' => 'Transferts de stock — expédier un transfert validé (sortie du site de départ)',
        'transferts-stock.receptionner' => 'Transferts de stock — réceptionner un transfert au site destinataire de rattachement',
        'transferts-stock.annuler' => 'Transferts de stock — annuler un transfert non expédié',
        'transferts-stock.cloturer' => 'Transferts de stock — clore comme non reçu un transfert en transit (perte)',
        'ventes.confirmer' => 'Ventes — confirmer',
        'ventes.precommander' => 'Ventes — créer une précommande (acompte initial compris)',
        'ventes.preparer' => 'Ventes — lancer et valider la préparation d’une précommande',
        'ventes.valider_retrait' => 'Ventes — valider le retrait d’une précommande',
        'ventes.changer_mode_remise' => 'Ventes — changer le mode de remise d’une précommande (retrait ↔ livraison) avant le chargement',
        'ventes.rembourser' => 'Ventes — rembourser un client (trop-perçu, acomptes d’une précommande annulée)',
        'ventes.annuler_precommande' => 'Ventes — annuler une précommande avant sa préparation',
        'ventes.annuler_precommande_preparee' => 'Ventes — annuler une précommande en préparation ou préparée (procédure renforcée)',
        'ventes.annuler' => 'Ventes — annuler',
        'ventes.demarrer_chargement' => 'Ventes — démarrer le chargement',
        'ventes.valider_chargement' => 'Ventes — valider le chargement',
        'ventes.valider_reception' => 'Ventes — valider la réception',
        'ventes.enregistrer_retour' => 'Ventes — enregistrer un retour de livraison',
        'ventes.receptionner_retour' => 'Ventes — réceptionner un retour de livraison à l’agence (entrée en stock de la marchandise saine)',
        'ventes.annuler_exceptionnel' => 'Ventes — annulation exceptionnelle (commande saisie par erreur, même encaissée)',
        'ventes.regulariser_apres_encaissement' => 'Ventes — régulariser une vente déjà encaissée (quantité saisie en trop)',
        'ventes.exporter' => 'Ventes — exporter',
        'factures.encaisser' => 'Factures — encaisser',
        'factures.encaisser_autre_agence' => "Factures — encaisser dans son agence une commande d'une autre agence",
        'factures.annuler' => 'Factures — annuler',
        'commissions.payer' => 'Commissions — payer',
        'commissions.cloturer' => 'Commissions — clôturer',
        'commissions.exporter' => 'Commissions — exporter',
        'commissions.configurer_agences_payeuses' => 'Commissions — configurer les agences qui paient les commissions (Paramètres)',
        'logistique.valider_chargement' => 'Logistique — charger et expédier un transfert (site de départ)',
        'logistique.valider_reception' => 'Logistique — réceptionner un transfert (site destinataire)',
        'logistique.approuver_reception' => 'Logistique — approuver, refuser ou renvoyer une réception (site destinataire)',
        'logistique.annuler' => 'Logistique — annuler un transfert avant son départ (site de départ)',
        'logistique.enregistrer_retour' => 'Logistique — enregistrer un retour au site source',
        'logistique.changer_destination' => "Logistique — changer la destination d'un transfert parti",
        'logistique.regulariser_ecarts' => 'Logistique — régulariser un écart de réception (provenance confirmée, retrouvé au site source, classer sans suite)',
        'logistique.regulariser_ecarts_sans_provenance' => 'Logistique — régulariser un excédent de provenance inconnue (entrée en stock à destination)',
        'logistique.annuler_regularisation' => "Logistique — compenser (annuler) une régularisation d'écart",

        'rapports.read_own' => 'Rapports — consulter « Ma situation » (ses propres ventes, encaissements et caisse)',
        'rapports.read' => "Rapports — consulter le rapport d'activité de ses agences (tous les agents)",
        'sites.lecture_toutes_agences' => 'Agences — consulter les données de toutes les agences (lecture seule, là où le rôle a déjà « Lire »)',
    ];

    /**
     * Regroupement métier des ressources (matrice CRUD) et des permissions STANDALONE, utilisé
     * uniquement pour l'affichage de l'écran `/backoffice/roles/{role}/edit` (Role\EditRoleController
     * → Roles/Edit.vue). Un domaine rassemble ses paramètres dédiés (ex. `parametres-ventes`) avec
     * ses ressources et ses actions de workflow, pour que l'admin configure un métier au même
     * endroit plutôt que de le retrouver éclaté entre "Paramètres" et "Permissions spécifiques".
     * Ordre des clés calé sur le menu latéral de l'application (AppSidebar.vue) : Ventes → Achats
     * → Contacts → Véhicules → Produits → Imports → Logistique → Sites → Finance → Dépenses → RH
     * → Administration → Communications → Pièces d'identité.
     *
     * `standalone` regroupe chaque permission de workflow par sous-processus métier (ex. "Cycle de
     * vente" / "Facturation" dans le domaine Ventes) plutôt qu'en une liste plate — décision du
     * 13/09/2026 pour que la section "Actions spécifiques" reste lisible à mesure qu'elle grossit.
     * Jamais une seconde matrice créer/lire/modifier/supprimer : simplement des cases à cocher
     * réparties sous des intitulés de sous-groupe (Roles/Edit.vue masque l'intitulé quand un
     * domaine n'a qu'un seul sous-groupe, pour ne pas répéter le nom du domaine juste au-dessus).
     *
     * N'influence ni les noms de permissions ni les autorisations : `UpdateRoleController` valide
     * toujours contre `permissions.name` en base, indépendamment de ce regroupement. Chaque clé de
     * RESOURCES/STANDALONE doit apparaître dans exactement un domaine — couverture vérifiée par
     * `PermissionCatalogTest::test_domains_cover_every_resource_exactly_once()` et
     * `test_domains_cover_every_standalone_permission_exactly_once()`.
     */
    public const DOMAINS = [
        'ventes' => [
            'label' => 'Ventes',
            'resources' => ['parametres-ventes', 'ventes', 'factures', 'cashback', 'pdv'],
            'standalone' => [
                'Cycle de vente' => [
                    'ventes.confirmer', 'ventes.annuler', 'ventes.demarrer_chargement',
                    'ventes.valider_chargement', 'ventes.valider_reception', 'ventes.enregistrer_retour',
                    'ventes.receptionner_retour', 'ventes.annuler_exceptionnel', 'ventes.regulariser_apres_encaissement',
                    'ventes.qte.update', 'ventes.prix.update',
                ],
                'Précommandes' => [
                    'ventes.precommander', 'ventes.preparer', 'ventes.valider_retrait', 'ventes.changer_mode_remise', 'ventes.rembourser',
                    'ventes.annuler_precommande', 'ventes.annuler_precommande_preparee',
                ],
                'Facturation' => ['factures.encaisser', 'factures.encaisser_autre_agence', 'factures.annuler'],
                'Export' => ['ventes.exporter'],
            ],
        ],
        'achats' => [
            'label' => 'Achats & Fournisseurs',
            'resources' => ['achats', 'factures-fournisseurs', 'fournisseurs'],
            'standalone' => [
                'Bons de commande' => ['achats.valider', 'achats.annuler'],
                'Factures d’achat' => ['factures-fournisseurs.valider', 'factures-fournisseurs.annuler', 'factures-fournisseurs.payer'],
            ],
        ],
        'contacts' => [
            'label' => 'Clients & Contacts',
            'resources' => ['clients', 'prestataires', 'livreurs', 'proprietaires'],
            'standalone' => [
                'Clients' => ['clients.qualifier'],
                'Parrains' => ['parrains.read'],
                'Comptes' => ['rattachements-comptes.gerer'],
                'Référentiel Contacts' => [
                    'contacts.read', 'contacts.create', 'contacts.update',
                    'contacts.gerer_categories', 'contacts.gerer_interlocuteurs', 'contacts.fusionner',
                ],
            ],
        ],
        'vehicules' => [
            'label' => 'Véhicules & Flotte',
            'resources' => ['vehicules', 'type-vehicules'],
            'standalone' => [],
        ],
        'produits' => [
            'label' => 'Produits & Stock',
            'resources' => ['parametres-produits', 'produits', 'categories', 'options', 'type-produits', 'packings'],
            'standalone' => [
                'Stock' => ['produits.ajuster_stock', 'produits.ouvrir_valorisation'],
                'Sorties de stock' => [
                    'sorties-stock.read', 'sorties-stock.create', 'sorties-stock.update', 'sorties-stock.valider',
                    'sorties-stock.remettre', 'sorties-stock.annuler', 'sorties-stock.retour', 'sorties-stock.activer',
                ],
                'Transferts de stock' => [
                    'transferts-stock.read', 'transferts-stock.create', 'transferts-stock.update', 'transferts-stock.valider',
                    'transferts-stock.expedier', 'transferts-stock.receptionner', 'transferts-stock.annuler', 'transferts-stock.cloturer',
                ],
            ],
        ],
        'imports' => [
            'label' => 'Imports',
            'resources' => [],
            'standalone' => [
                'Flotte' => ['imports-flotte.create', 'imports-flotte.read'],
                'Véhicules' => ['imports-vehicules-maj.create', 'imports-vehicules-maj.read'],
                'Produits' => ['imports-produits.create', 'imports-produits.read'],
            ],
        ],
        'logistique' => [
            'label' => 'Logistique',
            'resources' => ['logistique', 'transferts', 'receptions', 'equipes-livraison'],
            'standalone' => [
                'Chargement / Réception' => ['logistique.valider_chargement', 'logistique.valider_reception', 'logistique.approuver_reception', 'logistique.annuler', 'logistique.enregistrer_retour', 'logistique.changer_destination'],
                'Écarts à régulariser' => ['logistique.regulariser_ecarts', 'logistique.regulariser_ecarts_sans_provenance', 'logistique.annuler_regularisation'],
                'Commissions' => ['logistique.commission.verser'],
            ],
        ],
        'sites' => [
            'label' => 'Sites',
            'resources' => ['sites'],
            'standalone' => [
                'Périmètre de consultation' => ['sites.lecture_toutes_agences'],
            ],
        ],
        'finance' => [
            'label' => 'Finance & Comptabilité',
            'resources' => ['comptabilite', 'journal-financier', 'tresorerie', 'commissions'],
            'standalone' => [
                // Libellés métier des clés historiques (décision du 27/09/2026) : envoyer / recevoir /
                // rejeter servent aussi aux mouvements entre agences — jamais renommées.
                'Versements et mouvements de fonds' => [
                    'tresorerie.verser', 'tresorerie.envoyer', 'tresorerie.recevoir', 'tresorerie.rejeter',
                    'tresorerie.annuler', 'tresorerie.confirmer_retour',
                ],
                'Trésorerie' => [
                    'tresorerie.gerer_soldes_ouverture', 'tresorerie.valider_supports', 'tresorerie.supprimer_supports',
                    'tresorerie.exporter', 'tresorerie.designer_principale',
                ],
                'Contrôle des encaissements' => ['encaissements.surveiller', 'encaissements.traiter_anomalies'],
                'Comptabilité' => ['comptabilite.payer', 'comptabilite.annuler_paiement_salaire'],
                'Commissions' => ['commissions.payer', 'commissions.cloturer', 'commissions.exporter', 'commissions.configurer_agences_payeuses'],
            ],
        ],
        'depenses' => [
            'label' => 'Dépenses',
            'resources' => ['parametres-depenses', 'depenses'],
            'standalone' => [
                'Dépenses' => ['depenses.soumettre', 'depenses.valider', 'depenses.rejeter', 'depenses.annuler'],
                'Périmètre de visibilité' => ['depenses.lecture_toutes_agences'],
            ],
        ],
        'rapports' => [
            'label' => 'Rapports',
            'resources' => [],
            'standalone' => [
                'Rapports' => ['rapports.read_own', 'rapports.read'],
            ],
        ],
        'rh' => [
            'label' => 'RH & Paie',
            'resources' => ['rh-employes', 'rh-contrats', 'rh-paie', 'rh-types-remuneration', 'rh-affectations-remuneration'],
            'standalone' => [
                'Dossier salarié' => ['rh-employes.donnees_sensibles', 'rh-remunerations.read', 'rh-referentiels.gerer'],
                'Primes et avantages' => ['rh-types-remuneration.valider', 'rh-affectations-remuneration.valider'],
                'Transmission de paie' => ['rh-transmissions-paie.read', 'rh-transmissions-paie.preparer', 'rh-transmissions-paie.valider', 'rh-transmissions-paie.transmettre'],
                'Soldes de retenues' => ['rh-soldes-paie.read'],
                'Absences' => ['rh-absences.read', 'rh-absences.create', 'rh-absences.update', 'rh-absences.annuler'],
                'Import RH' => ['imports-rh.create', 'imports-rh.read'],
                'Paie' => ['rh-paie.validate', 'rh-paie.pay', 'rh-paie.close'],
            ],
        ],
        'administration' => [
            'label' => 'Administration & Système',
            'resources' => ['users', 'parametres', 'parametres-systeme', 'modules-metier'],
            'standalone' => [],
        ],
        'communications' => [
            'label' => 'Communications',
            'resources' => [],
            'standalone' => [
                'Communications' => ['communications.read', 'communications.manage'],
            ],
        ],
        'pieces-identite' => [
            'label' => "Pièces d'identité",
            'resources' => ['pieces-identite'],
            'standalone' => [
                "Pièces d'identité" => ['pieces-identite.download', 'pieces-identite.valider', 'pieces-identite.rejeter'],
            ],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function crudPermissionNames(): array
    {
        $names = [];
        foreach (self::RESOURCES as $resource) {
            foreach (self::ACTIONS as $action) {
                $names[] = "{$resource}.{$action}";
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    public static function allPermissionNames(): array
    {
        return [...self::crudPermissionNames(), ...array_keys(self::STANDALONE)];
    }

    public static function totalCount(): int
    {
        return count(self::allPermissionNames());
    }

    /**
     * DOMAINS restreint aux ressources effectivement visibles pour l'acteur courant (ex. `users`
     * retiré pour un non-super-admin, cf. Role\EditRoleController) — les domaines qui se
     * retrouvent sans aucune ressource ni permission standalone sont supprimés du résultat.
     *
     * @param  list<string>  $visibleResources
     * @return array<string, array{label: string, resources: list<string>, standalone: array<string, list<string>>}>
     */
    public static function domainsFor(array $visibleResources): array
    {
        $domains = [];
        foreach (self::DOMAINS as $key => $domain) {
            $resources = array_values(array_intersect($domain['resources'], $visibleResources));
            if ($resources === [] && $domain['standalone'] === []) {
                continue;
            }
            $domains[$key] = [
                'label' => $domain['label'],
                'resources' => $resources,
                'standalone' => $domain['standalone'],
            ];
        }

        return $domains;
    }
}
