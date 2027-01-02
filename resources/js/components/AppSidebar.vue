<script setup lang="ts">
import NavFooter from '@/components/NavFooter.vue';
import NavMain from '@/components/NavMain.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { usePermissions } from '@/composables/usePermissions';
import { home } from '@/routes';
import {
    type NavItem,
    type PermissionKey,
    type TableauDeBordKey,
} from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import {
    Briefcase,
    Building2,
    Calculator,
    Car,
    ChartColumn,
    ChartPie,
    Contact,
    Layers,
    LayoutGrid,
    MessageSquare,
    Package,
    PackageCheck,
    PackageMinus,
    Receipt,
    ShoppingCart,
    Truck,
    UsersRound,
    Wallet,
} from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from './AppLogo.vue';

const { can } = usePermissions();
const page = usePage();
const isSuperAdmin = computed(() =>
    (page.props as any).auth?.roles?.includes('super_admin'),
);
const stockAlertes = computed(
    () => (page.props as any).stock_alertes ?? { total: 0 },
);
const moduleFlags = computed(
    () => ((page.props as any).module_flags as Record<string, boolean>) ?? {},
);
const moduleActive = (key: string): boolean => moduleFlags.value[key] !== false;
// Strict, contrairement aux modules : un tableau de bord n'apparaît que si le serveur le dit
// activé (la plupart sont désactivés par défaut, ADR 0071).
const tableauxDeBord = computed(
    () =>
        ((page.props as any).tableaux_de_bord as Partial<
            Record<TableauDeBordKey, boolean>
        >) ?? {},
);
const tableauDeBordActif = (key: TableauDeBordKey): boolean =>
    tableauxDeBord.value[key] === true;
const transfertsAReceptionner = computed(
    () => ((page.props as any).transferts_a_receptionner as number) ?? 0,
);
const mouvementsFondsAConfirmer = computed(
    () => ((page.props as any).mouvements_fonds_a_confirmer as number) ?? 0,
);
// Contrôle des encaissements (ADR 0036) : anomalies « Nouvelle » du périmètre de l'utilisateur.
const anomaliesEncaissementATraiter = computed(
    () =>
        ((page.props as any).anomalies_encaissement?.a_traiter as number) ?? 0,
);
// Espèces remises à l'agent, en attente de SA confirmation (ADR 0018) : badge sur « Ma situation ».
const approvisionnementsAConfirmer = computed(
    () => ((page.props as any).approvisionnements_a_confirmer as number) ?? 0,
);

/** Guard combiné permission + module actif */
const canSee = (permission: PermissionKey, module: string): boolean =>
    can(permission) && moduleActive(module);

/**
 * Tiers regroupés sous Contacts : le référentiel (Entreprises, Personnes physiques — ADR 0060,
 * lot 2), puis les écrans par fonction, conservés jusqu'à la bascule du lot 8.
 */
const contactsItems = computed((): NavItem[] => {
    const sub: NavItem[] = [];
    if (can('contacts.read')) {
        sub.push({
            title: 'Entreprises',
            href: '/backoffice/contacts/entreprises',
        });
        sub.push({
            title: 'Personnes physiques',
            href: '/backoffice/contacts/personnes',
        });
    }
    // Lot 8 (ADR 0060) : écrans métier de chaque fonction sous l'intertitre « Par fonction »,
    // avec leurs permissions et modules inchangés.
    const PAR_FONCTION = 'Par fonction';
    if (can('clients.read'))
        sub.push({
            title: 'Clients',
            href: '/backoffice/clients',
            group: PAR_FONCTION,
        });
    // Les routes fournisseurs sont dans le groupe module:achats : sans le module, le lien
    // mènerait à un refus.
    if (canSee('fournisseurs.read', 'achats'))
        sub.push({
            title: 'Fournisseurs',
            href: '/backoffice/fournisseurs',
            group: PAR_FONCTION,
        });
    if (canSee('prestataires.read', 'prestataires'))
        sub.push({
            title: 'Prestataires',
            href: '/backoffice/prestataires',
            group: PAR_FONCTION,
        });
    if (canSee('proprietaires.read', 'vehicules'))
        sub.push({
            title: 'Propriétaires',
            href: '/backoffice/proprietaires',
            group: PAR_FONCTION,
        });
    if (canSee('parrains.read', 'vehicules'))
        sub.push({
            title: 'Parrains',
            href: '/backoffice/parrains',
            group: PAR_FONCTION,
        });
    // Lot 6a (ADR 0060) : paramétrage du référentiel, distinct des catégories de produits.
    if (can('contacts.gerer_categories'))
        sub.push({
            title: 'Catégories de contacts',
            href: '/backoffice/contacts/categories',
            group: 'Paramétrage',
        });
    return sub;
});

const rhItems = computed((): NavItem[] => {
    if (!moduleActive('rh')) return [];
    const sub: NavItem[] = [];
    if (can('rh-employes.read'))
        sub.push({ title: 'Employés', href: '/backoffice/employes' });
    if (can('rh-contrats.read'))
        sub.push({ title: 'Contrats', href: '/backoffice/contrats' });
    if (can('rh-absences.read'))
        sub.push({ title: 'Absences', href: '/backoffice/absences' });
    if (can('rh-transmissions-paie.read'))
        sub.push({
            title: 'Transmission de paie',
            href: '/backoffice/transmissions-paie',
        });
    if (can('rh-soldes-paie.read'))
        sub.push({
            title: 'Soldes de retenues',
            href: '/backoffice/soldes-retenues-paie',
        });
    return sub;
});

/** Sous-items Véhicules (calculés séparément pour limiter la complexité) */
const propositionsATraiter = computed(
    () => ((page.props as any).propositions_a_traiter as number) ?? 0,
);

const vehiculesItems = computed((): NavItem[] => {
    if (!moduleActive('vehicules')) return [];
    const sub: NavItem[] = [];
    if (can('vehicules.read'))
        sub.push({
            title: 'Liste de véhicules',
            href: '/backoffice/vehicules',
        });
    if (can('equipes-livraison.read'))
        sub.push({
            title: 'Équipes de livraison',
            href: '/backoffice/equipes-livraison',
        });
    if (can('type-vehicules.read'))
        sub.push({
            title: 'Types de véhicules',
            href: '/backoffice/type-vehicules',
        });
    if (can('propositions.read'))
        sub.push({
            title: 'Propositions',
            href: '/backoffice/vehicules/propositions',
            badge:
                propositionsATraiter.value > 0
                    ? propositionsATraiter.value
                    : undefined,
        });
    return sub;
});

/**
 * Sous-menu « Autres stats » (02/01/2027) : Stat-Ventes et Stat-Dépenses restent visibles d'emblée,
 * tous les autres tableaux de bord sont ici, avec leurs conditions d'activation et de permission.
 */
const autresStatsItems = computed((): NavItem[] => {
    const sub: NavItem[] = [];
    if (
        tableauDeBordActif('commissions') &&
        moduleActive('comptabilite') &&
        (can('comptabilite.read') || can('commissions.read'))
    )
        sub.push({
            title: 'Stat-Commissions',
            href: '/backoffice/tableau-de-bord/commissions',
        });

    // Même droit et même module que la page Stock (docs/tableau-de-bord-stock.md).
    if (tableauDeBordActif('stock') && canSee('produits.read', 'produits'))
        sub.push({
            title: 'Stat-Stock',
            href: '/backoffice/tableau-de-bord/stock',
        });

    // Même droit et même module que les transferts (docs/tableau-de-bord-ecarts.md).
    if (tableauDeBordActif('ecarts') && canSee('logistique.read', 'logistique'))
        sub.push({
            title: 'Stat-Écarts',
            href: '/backoffice/tableau-de-bord/ecarts',
        });

    // Ouvert à qui consulte une des listes RH (Employés, Contrats, Absences, Transmission de paie,
    // Paiement salaire) ; chaque bloc suit la permission de sa liste (docs/tableau-de-bord-rh.md).
    if (
        tableauDeBordActif('rh') &&
        moduleActive('rh') &&
        (can('rh-employes.read') ||
            can('rh-contrats.read') ||
            can('rh-absences.read') ||
            can('rh-transmissions-paie.read') ||
            can('rh-paie.read'))
    )
        sub.push({
            title: 'Stat-RH',
            href: '/backoffice/tableau-de-bord/rh',
        });

    // Même droit et même module que la liste des véhicules ; chaque bloc d'activité ou de
    // dépenses suit la permission de sa source (docs/tableau-de-bord-vehicules.md).
    if (
        tableauDeBordActif('vehicules') &&
        canSee('vehicules.read', 'vehicules')
    )
        sub.push({
            title: 'Stat-Véhicules',
            href: '/backoffice/tableau-de-bord/vehicules',
        });

    // Même droit et même module que la liste des dépenses (docs/tableau-de-bord-carburant-pneus.md).
    if (
        tableauDeBordActif('carburant_pneus') &&
        canSee('depenses.read', 'depenses')
    )
        sub.push({
            title: 'Stat-Carburant & Pneus',
            href: '/backoffice/tableau-de-bord/carburant-pneus',
        });

    return sub;
});

const mainNavItems = computed((): NavItem[] => {
    const items: NavItem[] = [];

    // Chaque entrée « Stat- » exige en plus que l'organisation ait activé ce tableau de bord
    // (Paramètres → Tableaux de bord, ADR 0071). Aucune entrée activée : le groupe disparaît.
    // Stat-Ventes désactivé : /backoffice/dashboard reste l'accueil, sans ses indicateurs.
    if (tableauDeBordActif('ventes'))
        items.push({
            // Chemin relatif comme les autres entrées : l'URL Wayfinder est absolue et ne serait
            // jamais reconnue comme page active par NavMainItem.
            // Convention : toute vue statistique du groupe « Tableau de bord » est préfixée
            // « Stat- », pour ne jamais être confondue avec le module métier homonyme.
            title: 'Stat-Ventes',
            href: '/backoffice/dashboard',
            icon: LayoutGrid,
            group: 'Tableau de bord',
        });

    // Même droit et même module que la liste des dépenses (docs/tableau-de-bord-depenses.md).
    if (tableauDeBordActif('depenses') && canSee('depenses.read', 'depenses'))
        items.push({
            title: 'Stat-Dépenses',
            href: '/backoffice/tableau-de-bord/depenses',
            icon: Wallet,
            group: 'Tableau de bord',
        });

    if (autresStatsItems.value.length > 0)
        items.push({
            title: 'Autres stats',
            href: autresStatsItems.value[0].href,
            icon: ChartPie,
            items: autresStatsItems.value,
            group: 'Tableau de bord',
        });

    if (canSee('ventes.read', 'ventes')) {
        const ventesSubItems = [
            { title: 'Commandes', href: '/backoffice/ventes' },
            // Suivi des précommandes (ADR 0019) : même permission de lecture que les commandes.
            { title: 'Précommandes', href: '/backoffice/precommandes' },
            {
                title: 'Distribution',
                href: '/backoffice/distributions',
            },
        ];
        if (canSee('pdv.read', 'pdv')) {
            ventesSubItems.push({ title: 'PDV', href: '/backoffice/pdv' });
        }
        ventesSubItems.push({
            title: 'Factures',
            href: '/backoffice/factures',
        });
        items.push({
            title: 'Ventes',
            href: '/backoffice/ventes',
            icon: ShoppingCart,
            items: ventesSubItems,
            group: 'Commercial',
        });
    }

    const achatsSousItems: NavItem[] = [];
    if (canSee('achats.read', 'achats'))
        achatsSousItems.push({
            title: 'Bons de commande',
            href: '/backoffice/achats',
        });
    if (canSee('factures-fournisseurs.read', 'achats'))
        achatsSousItems.push({
            title: 'Factures d’achat',
            href: '/backoffice/achats/factures',
        });
    if (achatsSousItems.length > 0) {
        items.push({
            title: 'Achats',
            href: achatsSousItems[0].href,
            icon: PackageCheck,
            group: 'Commercial',
            items: achatsSousItems.length > 1 ? achatsSousItems : undefined,
        });
    }

    if (contactsItems.value.length > 0) {
        items.push({
            title: 'Contacts',
            href: contactsItems.value[0].href,
            icon: Contact,
            items: contactsItems.value,
            group: 'Commercial',
        });
    }

    if (canSee('packings.read', 'packings'))
        items.push({
            title: 'Packings',
            href: '/backoffice/packings',
            icon: Layers,
            group: 'Opérations',
        });

    if (vehiculesItems.value.length > 0) {
        items.push({
            title: 'Véhicules',
            href: vehiculesItems.value[0].href,
            icon: Car,
            items: vehiculesItems.value,
            group: 'Opérations',
        });
    }

    if (canSee('produits.read', 'produits')) {
        const produitsSousItems = [];
        produitsSousItems.push({
            title: 'Tous les produits',
            href: '/backoffice/produits',
        });
        produitsSousItems.push({
            title: 'Stock',
            href: '/backoffice/produits/stock',
            badge:
                stockAlertes.value.total > 0
                    ? stockAlertes.value.total
                    : undefined,
        });
        // Bons de sortie de pièces vers un véhicule ou un usage interne (ADR 0079). Demander suffit :
        // la liste se limite alors à ses propres demandes (serveur, 25/12/2026).
        if (can('sorties-stock.read') || can('sorties-stock.create')) {
            produitsSousItems.push({
                title: 'Sorties de stock',
                href: '/backoffice/stock/sorties',
            });
        }
        // Transferts de stock entre sites (ADR 0079, lot 5), indépendants du circuit des sorties.
        if (can('transferts-stock.read')) {
            produitsSousItems.push({
                title: 'Transferts de stock',
                href: '/backoffice/stock/transferts',
            });
        }
        if (can('categories.read')) {
            produitsSousItems.push({
                title: 'Catégories',
                href: '/backoffice/produits/categories',
            });
        }
        if (can('options.read')) {
            produitsSousItems.push({
                title: 'Options',
                href: '/backoffice/produits/options',
            });
        }
        if (can('type-produits.read')) {
            produitsSousItems.push({
                title: 'Types',
                href: '/backoffice/produits/types',
            });
        }

        items.push({
            title: 'Produits',
            href: '/backoffice/produits',
            icon: Package,
            badge:
                stockAlertes.value.total > 0
                    ? stockAlertes.value.total
                    : undefined,
            items: produitsSousItems.length > 0 ? produitsSousItems : undefined,
            group: 'Opérations',
        });
    } else if (
        moduleActive('produits') &&
        (can('sorties-stock.read') || can('sorties-stock.create'))
    ) {
        // Sans accès au catalogue (25/12/2026) : « Sorties de stock » seul, en entrée de premier
        // niveau, pour ne montrer aucun lien vers les produits ou le stock.
        items.push({
            title: 'Sorties de stock',
            href: '/backoffice/stock/sorties',
            icon: PackageMinus,
            group: 'Opérations',
        });
    }

    // Réceptions des bons de commande fournisseurs (ADR 0021) : rattachées au module Achats,
    // affichées sous Logistique même quand le module Logistique est désactivé.
    const receptionsFournisseurs = canSee('receptions.read', 'achats');

    if (moduleActive('logistique') && can('logistique.read')) {
        items.push({
            title: 'Logistique',
            href: '/backoffice/logistique/transferts',
            icon: Truck,
            group: 'Opérations',
            items: [
                {
                    title: 'Transferts',
                    href: '/backoffice/logistique/transferts',
                },
                {
                    title: 'Réceptions',
                    href: '/backoffice/logistique/receptions',
                    badge:
                        transfertsAReceptionner.value > 0
                            ? transfertsAReceptionner.value
                            : undefined,
                },
            ],
        });
    } else if (receptionsFournisseurs) {
        items.push({
            title: 'Logistique',
            href: '/backoffice/logistique/receptions-fournisseurs',
            icon: Truck,
            group: 'Opérations',
            items: [
                {
                    title: 'Réceptions',
                    href: '/backoffice/logistique/receptions-fournisseurs',
                },
            ],
        });
    }

    if (canSee('depenses.read', 'depenses')) {
        const depensesSousItems: NavItem[] = [
            { title: 'Liste des dépenses', href: '/backoffice/depenses' },
        ];
        if (can('parametres.read')) {
            depensesSousItems.push({
                title: 'Types de dépense',
                href: '/backoffice/depenses/types',
            });
        }
        items.push({
            title: 'Dépenses',
            href: '/backoffice/depenses',
            icon: Receipt,
            items: depensesSousItems.length > 1 ? depensesSousItems : undefined,
            group: 'Finance',
        });
    }

    if (canSee('comptabilite.read', 'comptabilite')) {
        const commissionsSousItems: NavItem[] = [
            {
                title: 'Livreurs',
                href: '/backoffice/comptabilite/commissions/vente',
            },
            {
                title: 'Propriétaires',
                href: '/backoffice/comptabilite/commissions/proprietaires',
            },
            {
                title: 'Sites',
                href: '/backoffice/comptabilite/commissions/sites',
            },
            {
                title: 'Consultants',
                href: '/backoffice/comptabilite/commissions/consultants',
            },
            {
                // Fiches de paiement des parrains de véhicule (ADR 0035).
                title: 'Parrains',
                href: '/backoffice/comptabilite/fiches/parrains',
            },
            {
                title: 'Monitoring',
                href: '/backoffice/comptabilite/commissions/monitoring',
            },
        ];

        if (moduleActive('cashback')) {
            commissionsSousItems.push({
                title: 'Cashback clients',
                href: '/backoffice/comptabilite/commissions/cashback',
            });
        }

        items.push({
            title: 'Comptabilité',
            href: '/backoffice/comptabilite/tresorerie/financement',
            icon: Calculator,
            group: 'Finance',
            items: [
                {
                    title: 'Trésorerie',
                    href: '/backoffice/comptabilite/tresorerie/financement',
                    // Libellés courts : le parent porte déjà « Trésorerie » et les
                    // libellés longs sont tronqués au 3e niveau de la sidebar. Les
                    // titres de page gardent leur libellé complet.
                    items: [
                        {
                            title: 'Situation',
                            href: '/backoffice/comptabilite/tresorerie/situation',
                        },
                        {
                            title: 'Financement',
                            href: '/backoffice/comptabilite/tresorerie/financement',
                        },
                        {
                            title: 'Mouvements',
                            href: '/backoffice/comptabilite/tresorerie/mouvements',
                            badge:
                                mouvementsFondsAConfirmer.value > 0
                                    ? mouvementsFondsAConfirmer.value
                                    : undefined,
                        },
                        {
                            title: 'Supports',
                            href: '/backoffice/comptabilite/tresorerie/supports',
                        },
                        ...(can('tresorerie.read')
                            ? [
                                  {
                                      title: 'Inter-agences',
                                      href: '/backoffice/comptabilite/tresorerie/inter-agences',
                                  },
                                  {
                                      title: 'Remises des agences',
                                      href: '/backoffice/comptabilite/tresorerie/remises',
                                  },
                              ]
                            : []),
                        ...(can('encaissements.surveiller')
                            ? [
                                  {
                                      title: 'Contrôle encaissements',
                                      href: '/backoffice/comptabilite/tresorerie/controle-encaissements',
                                      badge:
                                          anomaliesEncaissementATraiter.value >
                                          0
                                              ? anomaliesEncaissementATraiter.value
                                              : undefined,
                                  },
                              ]
                            : []),
                    ],
                },
                {
                    title: 'Commissions',
                    href: '/backoffice/comptabilite/commissions/vente',
                    items: commissionsSousItems,
                },
                {
                    title: 'Périodes',
                    href: '/backoffice/comptabilite/periodes',
                },
                {
                    title: 'Paiement salaire',
                    href: '/backoffice/comptabilite/salaires',
                },
                {
                    title: 'Journal financier',
                    href: '/backoffice/comptabilite/journal',
                },
            ],
        });
    } else if (can('encaissements.surveiller')) {
        // Contrôle des encaissements (ADR 0036) sans le reste de la comptabilité : une personne
        // chargée du suivi (ex. assistante de direction) n'y voit que cette entrée.
        items.push({
            title: 'Comptabilité',
            href: '/backoffice/comptabilite/tresorerie/controle-encaissements',
            icon: Calculator,
            group: 'Finance',
            items: [
                {
                    title: 'Trésorerie',
                    href: '/backoffice/comptabilite/tresorerie/controle-encaissements',
                    items: [
                        {
                            title: 'Contrôle encaissements',
                            href: '/backoffice/comptabilite/tresorerie/controle-encaissements',
                            badge:
                                anomaliesEncaissementATraiter.value > 0
                                    ? anomaliesEncaissementATraiter.value
                                    : undefined,
                        },
                    ],
                },
            ],
        });
    }

    if (canSee('sites.read', 'sites'))
        items.push({
            title: 'Sites',
            href: '/backoffice/sites',
            icon: Building2,
            group: 'Organisation',
        });

    if (rhItems.value.length > 0) {
        items.push({
            title: 'RH',
            href: rhItems.value[0].href,
            icon: Briefcase,
            items: rhItems.value,
            group: 'Organisation',
        });
    }

    if (isSuperAdmin.value || canSee('users.read', 'utilisateurs'))
        items.push({
            title: 'Comptes',
            href: '/backoffice/comptes',
            icon: UsersRound,
            group: 'Organisation',
        });

    if (can('communications.read'))
        items.push({
            title: 'Communications',
            href: '/backoffice/communications',
            icon: MessageSquare,
            group: 'Organisation',
        });

    // Rapports (docs/rapports.md) : « Ma situation » (agent imposé), le rapport d'activité et le
    // rapport par agence ; Stock, Achats et Dépenses viendront s'ajouter ici (lot 2).
    const rapportsSousItems: NavItem[] = [];
    if (can('rapports.read_own'))
        rapportsSousItems.push({
            title: 'Ma situation',
            href: '/backoffice/ma-situation',
            badge:
                approvisionnementsAConfirmer.value > 0
                    ? approvisionnementsAConfirmer.value
                    : undefined,
        });
    if (can('rapports.read'))
        rapportsSousItems.push(
            {
                title: "Rapport d'activité",
                href: '/backoffice/rapports/activite',
            },
            {
                title: 'Rapport par agence',
                href: '/backoffice/rapports/agences',
            },
        );
    if (rapportsSousItems.length > 0)
        items.push({
            title: 'Rapports',
            href: rapportsSousItems[0].href,
            icon: ChartColumn,
            group: 'Pilotage',
            items: rapportsSousItems,
        });

    return items;
});

const footerNavItems: NavItem[] = [];
</script>

<template>
    <Sidebar collapsible="icon" variant="sidebar">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="home()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <!-- Compte utilisateur : dans la barre supérieure (AppTopbarProfile), plus ici. La
             navigation occupe toute la hauteur et défile jusqu'en bas. -->
        <SidebarContent class="pb-4">
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter v-if="footerNavItems.length">
            <NavFooter :items="footerNavItems" />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
