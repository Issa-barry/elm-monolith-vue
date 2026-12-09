import CarburantPneusHistoriqueWidget from '@/components/dashboard/carburant-pneus/CarburantPneusHistoriqueWidget.vue';
import CarburantPneusSection from '@/components/dashboard/carburant-pneus/CarburantPneusSection.vue';
import CarburantPneusVehiculesWidget from '@/components/dashboard/carburant-pneus/CarburantPneusVehiculesWidget.vue';
import { dateFr } from '@/components/dashboard/carburant-pneus/format';
import type {
    HistoriqueCarburantPneus,
    RubriqueCarburantPneus,
    SectionCarburantPneus,
    VehiculeCarburantPneus,
} from '@/types/dashboard-carburant-pneus';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

const etat = vi.hoisted(() => ({
    permissions: {} as Record<string, boolean>,
    url: '/backoffice/tableau-de-bord/carburant-pneus?tab=pneus&periode=ce_mois',
    get: vi.fn(),
}));

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            props: ['href'],
            setup:
                (props, { slots, attrs }) =>
                () =>
                    h('a', { href: props.href, ...attrs }, slots.default?.()),
        }),
        router: { get: etat.get },
        usePage: () => ({
            url: etat.url,
            props: { auth: { permissions: etat.permissions, roles: [] } },
        }),
    };
});

const texte = (s: string) => s.replace(/\s+/g, ' ').trim();
const Vide = defineComponent({ setup: () => () => h('div') });
const global = {
    plugins: [PrimeVue],
    // Graphiques (thème Chart.js) hors du périmètre de ces tests.
    stubs: {
        Chart: Vide,
        CarburantPneusEvolutionWidget: Vide,
        DepensesBarresWidget: Vide,
    },
};

const rubrique = (
    cle: string,
    libelle: string,
    montant: number,
    nombre: number,
    types: string[] = [libelle.toUpperCase()],
): RubriqueCarburantPneus => ({ cle, libelle, montant, nombre, types });

function section(
    champs: Partial<SectionCarburantPneus> = {},
): SectionCarburantPneus {
    return {
        cle: 'pneus',
        titre: 'Pneumatiques',
        par_vehicule: true,
        types_trouves: true,
        rubriques: [
            rubrique('pneus', 'Achats de pneus', 820_000, 2, ['PNEUS']),
            rubrique('pneumatique', 'Pneumatique', 60_000, 1, ['PNEUMATIQUE']),
        ],
        validees: { montant: 880_000, nombre: 3 },
        en_attente: { montant: 50_000, nombre: 1 },
        evolution: { granularite: 'jour', tranches: [] },
        agences: [],
        vehicules: [],
        ...champs,
    };
}

const historiqueVide: HistoriqueCarburantPneus = {
    lignes: [],
    page: 1,
    par_page: 20,
    total: 0,
};

beforeEach(() => {
    etat.permissions = {};
    etat.get.mockReset();
});

describe('format', () => {
    it('affiche une date du serveur au format français', () => {
        expect(dateFr('2026-11-05')).toBe('05/11/2026');
        expect(dateFr(null)).toBe('—');
    });
});

describe('CarburantPneusSection', () => {
    it('affiche une carte par rubrique, jamais additionnées, et les dépenses en attente à part', () => {
        const wrapper = mount(CarburantPneusSection, {
            props: {
                section: section(),
                historique: historiqueVide,
                url: '/x',
            },
            global,
        });

        const pneus = wrapper.find('[data-testid="kpi-pneus-pneus"]');
        expect(texte(pneus.text())).toContain('Achats de pneus');
        expect(texte(pneus.find('[data-slot="detail"]').text())).toBe(
            '820 000 GNF · 2 dépenses',
        );
        const pneumatique = wrapper.find(
            '[data-testid="kpi-pneus-pneumatique"]',
        );
        expect(texte(pneumatique.find('[data-slot="detail"]').text())).toBe(
            '60 000 GNF · 1 dépense',
        );
        expect(pneumatique.find('span[title]').attributes('title')).toContain(
            'pas assimilées à des achats de pneus',
        );
        const attente = wrapper.find('[data-testid="kpi-pneus-en-attente"]');
        expect(texte(attente.find('[data-slot="valeur"]').text())).toBe('1');
        expect(texte(attente.find('[data-slot="detail"]').text())).toBe(
            '50 000 GNF',
        );
        expect(wrapper.find('[data-testid="kpi-pneus-montant"]').exists()).toBe(
            false,
        );
    });

    it('affiche montant et nombre validés pour une section à une rubrique, sans classement des véhicules pour le groupe', () => {
        const wrapper = mount(CarburantPneusSection, {
            props: {
                section: section({
                    cle: 'groupe',
                    titre: 'Carburant groupe électrogène',
                    par_vehicule: false,
                    rubriques: [
                        rubrique(
                            'carburant_groupe',
                            'Carburant groupe électrogène',
                            9_000_000,
                            1,
                            ['CARBURANT GROUPE'],
                        ),
                    ],
                    validees: { montant: 9_000_000, nombre: 1 },
                    vehicules: null,
                }),
                historique: historiqueVide,
                url: '/x',
            },
            global,
        });

        expect(
            texte(
                wrapper
                    .find(
                        '[data-testid="kpi-groupe-montant"] [data-slot="detail"]',
                    )
                    .text(),
            ),
        ).toBe('9 000 000 GNF · 1 dépense');
        expect(
            texte(
                wrapper
                    .find(
                        '[data-testid="kpi-groupe-nombre"] [data-slot="valeur"]',
                    )
                    .text(),
            ),
        ).toBe('1');
        expect(wrapper.find('[data-testid="groupe-vehicules"]').exists()).toBe(
            false,
        );
    });

    it('signale une section sans type de dépense suivi', () => {
        const wrapper = mount(CarburantPneusSection, {
            props: {
                section: section({ types_trouves: false }),
                historique: historiqueVide,
                url: '/x',
            },
            global,
        });

        expect(wrapper.find('[data-testid="pneus-sans-type"]').exists()).toBe(
            true,
        );
    });
});

describe('CarburantPneusVehiculesWidget', () => {
    const vehicule = (
        champs: Partial<VehiculeCarburantPneus> = {},
    ): VehiculeCarburantPneus => ({
        id: 'v1',
        nom: 'MACKA',
        immatriculation: 'Q0898',
        supprime: false,
        montant: 460_000,
        nombre: 2,
        dernier: '2026-11-15',
        rubriques: {
            pneus: { montant: 400_000, nombre: 1, dernier: '2026-11-03' },
            pneumatique: { montant: 60_000, nombre: 1, dernier: '2026-11-15' },
        },
        ...champs,
    });

    it('sépare les rubriques en colonnes et lie la fiche avec vehicules.read', () => {
        etat.permissions = { 'vehicules.read': true };
        const wrapper = mount(CarburantPneusVehiculesWidget, {
            props: {
                vehicules: [
                    vehicule(),
                    vehicule({ id: 'v2', nom: 'PETTY', supprime: true }),
                ],
                rubriques: section().rubriques,
                total: 920_000,
                prefixe: 'pneus',
            },
            global,
        });

        const entetes = wrapper.findAll('th').map((th) => texte(th.text()));
        expect(entetes).toEqual([
            'Véhicule',
            'Achats de pneus',
            'Pneumatique',
            'Total',
            'Part',
            'Dépenses',
            'Dernière dépense',
        ]);
        const lignes = wrapper.findAll('tbody tr');
        expect(lignes[0].findAll('td').map((td) => texte(td.text()))).toEqual([
            'MACKA· Q0898',
            '400 000 GNF',
            '60 000 GNF',
            '460 000 GNF',
            '50,0 %',
            '2',
            '15/11/2026',
        ]);
        expect(lignes[0].find('a').attributes('href')).toBe(
            '/backoffice/vehicules/v1',
        );
        // Véhicule supprimé : pas de lien.
        expect(lignes[1].find('a').exists()).toBe(false);
    });

    it('n’affiche aucun lien vers la fiche sans vehicules.read', () => {
        const wrapper = mount(CarburantPneusVehiculesWidget, {
            props: {
                vehicules: [vehicule()],
                rubriques: [
                    rubrique('carburant', 'Carburant véhicules', 460_000, 2),
                ],
                total: 460_000,
                prefixe: 'carburant',
            },
            global,
        });

        expect(wrapper.find('tbody a').exists()).toBe(false);
        expect(wrapper.findAll('th').map((th) => texte(th.text()))).toContain(
            'Montant validé',
        );
    });
});

describe('CarburantPneusHistoriqueWidget', () => {
    const historique: HistoriqueCarburantPneus = {
        lignes: [
            {
                id: 'd1',
                date: '2026-11-20',
                rubrique: 'carburant',
                type: 'CARBURANT',
                vehicule: {
                    id: 'v1',
                    nom: 'MACKA',
                    immatriculation: 'Q0898',
                    supprime: false,
                },
                agence: 'Matoto',
                montant: 240_000,
                statut: 'soumis',
                statut_label: 'Soumis',
                commande: 'VTE-201126-004',
                commentaire: '20l',
            },
        ],
        page: 1,
        par_page: 20,
        total: 45,
    };

    it('renvoie chaque ligne à sa dépense et affiche la commande de référence', () => {
        const wrapper = mount(CarburantPneusHistoriqueWidget, {
            props: {
                section: 'carburant',
                historique,
                url: '/backoffice/tableau-de-bord/carburant-pneus',
                avecType: false,
                avecVehicule: true,
                avecCommande: true,
            },
            global,
        });

        expect(
            wrapper.find('[data-testid="depense-fiche"]').attributes('href'),
        ).toBe('/backoffice/depenses/d1');
        const cellules = wrapper
            .findAll('tbody tr td')
            .map((td) => texte(td.text()));
        expect(cellules).toEqual([
            '20/11/2026',
            'MACKA· Q0898',
            'Matoto',
            'VTE-201126-004',
            '20l',
            'Soumis',
            '240 000 GNF',
        ]);
        expect(texte(wrapper.text())).toContain('45 dépenses');
    });

    it('change de page en ne rechargeant que son historique, sans perdre les autres paramètres', async () => {
        const wrapper = mount(CarburantPneusHistoriqueWidget, {
            props: {
                section: 'pneus',
                historique,
                url: '/backoffice/tableau-de-bord/carburant-pneus',
                avecType: true,
                avecVehicule: true,
                avecCommande: false,
            },
            global,
        });

        wrapper
            .findComponent({ name: 'DataTable' })
            .vm.$emit('page', { page: 1, first: 20, rows: 20 });

        expect(etat.get).toHaveBeenCalledWith(
            '/backoffice/tableau-de-bord/carburant-pneus',
            { tab: 'pneus', periode: 'ce_mois', page_pneus: '2' },
            expect.objectContaining({
                only: ['historique_pneus'],
                preserveState: true,
            }),
        );
    });
});
