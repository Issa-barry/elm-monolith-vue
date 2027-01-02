import { InertiaLinkProps } from '@inertiajs/vue3';
import type { LucideIcon } from 'lucide-vue-next';
import type { SeoDefaults } from './seo';
import type { ThemeSharedProps } from './theme';

// ── RBAC ─────────────────────────────────────────────────────────────────────
export type Resource =
    | 'clients'
    | 'prestataires'
    | 'livreurs'
    | 'proprietaires'
    | 'vehicules'
    | 'type-vehicules'
    | 'equipes-livraison'
    | 'sites'
    | 'produits'
    | 'categories'
    | 'options'
    | 'type-produits'
    | 'packings'
    | 'ventes'
    | 'achats'
    | 'factures-fournisseurs'
    | 'fournisseurs'
    | 'pdv'
    | 'depenses'
    | 'users'
    | 'parametres'
    | 'logistique'
    | 'receptions'
    | 'comptabilite'
    | 'commissions'
    | 'tresorerie'
    | 'rh-employes'
    | 'rh-contrats'
    | 'rh-paie'
    | 'rh-types-remuneration'
    | 'rh-affectations-remuneration'
    | 'propositions'
    | 'pieces-identite'
    | 'factures'
    | 'cashback'
    | 'transferts'
    | 'journal-financier'
    | 'parametres-produits'
    | 'parametres-depenses'
    | 'parametres-ventes'
    | 'parametres-systeme'
    | 'modules-metier';
export type CrudAction = 'create' | 'read' | 'update' | 'delete';
export type StandalonePermission =
    | 'logistique.commission.verser'
    | 'ventes.qte.update'
    | 'ventes.prix.update'
    | 'ventes.exporter'
    | 'ventes.rembourser'
    | 'ventes.annuler_exceptionnel'
    | 'ventes.regulariser_apres_encaissement'
    | 'imports-flotte.create'
    | 'imports-flotte.read'
    | 'imports-produits.create'
    | 'imports-produits.read'
    | 'imports-vehicules-maj.create'
    | 'imports-vehicules-maj.read'
    | 'communications.read'
    | 'communications.manage'
    | 'tresorerie.verser'
    | 'tresorerie.gerer_soldes_ouverture'
    | 'tresorerie.valider_supports'
    | 'tresorerie.supprimer_supports'
    | 'tresorerie.designer_principale'
    | 'commissions.configurer_agences_payeuses'
    | 'encaissements.surveiller'
    | 'encaissements.traiter_anomalies'
    | 'rapports.read_own'
    | 'rapports.read'
    | 'factures.encaisser'
    | 'factures.encaisser_autre_agence'
    | 'achats.valider'
    | 'achats.annuler'
    | 'factures-fournisseurs.valider'
    | 'factures-fournisseurs.annuler'
    | 'factures-fournisseurs.payer'
    | 'sites.lecture_toutes_agences'
    | 'rh-employes.donnees_sensibles'
    | 'rh-remunerations.read'
    | 'rh-referentiels.gerer'
    | 'imports-rh.create'
    | 'imports-rh.read'
    | 'rh-types-remuneration.valider'
    | 'rh-affectations-remuneration.valider'
    | 'rh-transmissions-paie.read'
    | 'rh-transmissions-paie.preparer'
    | 'rh-transmissions-paie.valider'
    | 'rh-transmissions-paie.transmettre'
    | 'rh-soldes-paie.read'
    | 'rh-absences.read'
    | 'rh-absences.create'
    | 'rh-absences.update'
    | 'rh-absences.annuler'
    | 'clients.qualifier'
    | 'parrains.read'
    | 'rattachements-comptes.gerer'
    | 'contacts.read'
    | 'contacts.create'
    | 'contacts.update'
    | 'contacts.gerer_categories'
    | 'contacts.gerer_interlocuteurs'
    | 'contacts.fusionner'
    // Circuit des bons de sortie de stock (ADR 0079, lot 3).
    | 'sorties-stock.read'
    | 'sorties-stock.create'
    | 'sorties-stock.update'
    | 'sorties-stock.valider'
    | 'sorties-stock.remettre'
    | 'sorties-stock.annuler'
    | 'sorties-stock.retour'
    | 'sorties-stock.activer'
    // Transferts de stock entre sites (ADR 0079, lot 5).
    | 'transferts-stock.read'
    | 'transferts-stock.create'
    | 'transferts-stock.update'
    | 'transferts-stock.valider'
    | 'transferts-stock.expedier'
    | 'transferts-stock.receptionner'
    | 'transferts-stock.annuler'
    | 'transferts-stock.cloturer'
    // Actions métier du catalogue serveur (PermissionCatalog::STANDALONE), gardées alignées par
    // tests/Unit/Architecture/PermissionsFrontTypesTest.php.
    | 'rh-paie.validate'
    | 'rh-paie.pay'
    | 'rh-paie.close'
    | 'pieces-identite.download'
    | 'pieces-identite.valider'
    | 'pieces-identite.rejeter'
    | 'comptabilite.payer'
    | 'comptabilite.annuler_paiement_salaire'
    | 'tresorerie.envoyer'
    | 'tresorerie.recevoir'
    | 'tresorerie.annuler'
    | 'tresorerie.rejeter'
    | 'tresorerie.confirmer_retour'
    | 'tresorerie.exporter'
    | 'depenses.soumettre'
    | 'depenses.valider'
    | 'depenses.rejeter'
    | 'depenses.annuler'
    | 'depenses.lecture_toutes_agences'
    | 'produits.ajuster_stock'
    | 'produits.ouvrir_valorisation'
    | 'ventes.confirmer'
    | 'ventes.precommander'
    | 'ventes.preparer'
    | 'ventes.valider_retrait'
    | 'ventes.changer_mode_remise'
    | 'ventes.annuler_precommande'
    | 'ventes.annuler_precommande_preparee'
    | 'ventes.annuler'
    | 'ventes.demarrer_chargement'
    | 'ventes.valider_chargement'
    | 'ventes.valider_reception'
    | 'ventes.enregistrer_retour'
    | 'ventes.receptionner_retour'
    | 'factures.annuler'
    | 'commissions.payer'
    | 'commissions.cloturer'
    | 'commissions.exporter'
    | 'logistique.valider_chargement'
    | 'logistique.valider_reception'
    | 'logistique.approuver_reception'
    | 'logistique.annuler'
    | 'logistique.enregistrer_retour'
    | 'logistique.changer_destination'
    | 'logistique.regulariser_ecarts'
    | 'logistique.regulariser_ecarts_sans_provenance'
    | 'logistique.annuler_regularisation';
export type PermissionKey = `${Resource}.${CrudAction}` | StandalonePermission;
export type PermissionsMap = Partial<Record<PermissionKey, boolean>>;
/**
 * Nom technique d'un rôle — chaîne libre, pas une union fermée : depuis la refonte
 * rôles/permissions du 2026-09-06, une organisation peut créer des rôles personnalisés
 * (cf. /backoffice/roles), donc `roles`/`role_labels` (Auth ci-dessous) ne se limitent plus aux
 * 8 rôles historiques. Utiliser `roleLabel()` (composables/usePermissions.ts) pour son libellé
 * humain plutôt qu'un dictionnaire local — cf. Auth.role_labels.
 */
export type AppRole = string;

export interface AuthSite {
    id: number;
    nom: string;
    type: string;
    type_label: string;
    /** "{Type} de {Nom}" calculé côté serveur (Site::getLabelAttribute()) — à afficher tel quel. */
    label: string;
}

export interface Auth {
    user: User;
    permissions: PermissionsMap;
    roles: AppRole[];
    /**
     * Libellé humain de chaque rôle visible par l'organisation courante, par nom technique
     * (cf. HandleInertiaRequests::roleLabels()) — source unique remplaçant les dictionnaires
     * ROLE_LABELS locaux ; utiliser `roleLabel()` (usePermissions.ts) plutôt que d'y accéder
     * directement, pour bénéficier du fallback sur le nom technique.
     */
    role_labels: Record<string, string>;
    default_site: AuthSite | null;
    /**
     * Périmètre de CONSULTATION : l'utilisateur voit les données de toutes les agences
     * (administrateur, superviseur — ADR 0034 — ou permission `sites.lecture_toutes_agences`,
     * ADR 0025). Ne jamais s'en
     * servir pour afficher une action d'écriture.
     */
    voit_toutes_agences: boolean;
}

export interface BreadcrumbItem {
    title: string;
    href?: string;
}

export interface NavItem {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon;
    isActive?: boolean;
    badge?: number;
    items?: NavItem[];
    /**
     * Groupe fonctionnel affiché comme label de section : dans la sidebar pour un lien de premier
     * niveau, comme intertitre du sous-menu pour un sous-lien (ex. « Par fonction », lot 8 Contacts).
     */
    group?: string;
}

export type ModuleFlagKey =
    | 'ventes'
    | 'achats'
    | 'depenses'
    | 'packings'
    | 'prestataires'
    | 'vehicules'
    | 'produits'
    | 'sites'
    | 'utilisateurs'
    | 'inscription'
    | 'cashback'
    | 'logistique';

/** Clés courtes de TableauDeBordFeature (ADR 0071), dans l'ordre du menu « Tableau de bord ». */
export type TableauDeBordKey =
    | 'ventes'
    | 'commissions'
    | 'depenses'
    | 'stock'
    | 'ecarts'
    | 'rh'
    | 'vehicules'
    | 'carburant_pneus';

export type AppPageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    name: string;
    pwaName: string;
    appVersion: string;
    appVersionLabel: string;
    quote: { message: string; author: string };
    auth: Auth;
    sidebarOpen: boolean;
    stock_alertes: { ruptures: number; faibles: number; total: number };
    transferts_a_receptionner: number;
    mouvements_fonds_a_confirmer: number;
    approvisionnements_a_confirmer: number;
    module_flags: Partial<Record<ModuleFlagKey, boolean>>;
    /** Tableaux de bord « Stat- » activés pour l'organisation (ADR 0071). */
    tableaux_de_bord: Partial<Record<TableauDeBordKey, boolean>>;
    /** Choix standard du champ « Période » (Periode::options(), ADR 0057). */
    periodes?: { value: string; label: string }[];
    seoDefaults: SeoDefaults;
    theme: ThemeSharedProps;
};

export interface Organization {
    id: number;
    name: string;
    slug: string;
    logo_url: string | null;
}

export interface User {
    id: number;
    prenom: string;
    nom: string;
    name: string;
    email: string | null;
    telephone: string | null;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    organization: Organization | null;
}

export type BreadcrumbItemType = BreadcrumbItem;
