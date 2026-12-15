import DashboardCarburantPneus from '@/pages/DashboardCarburantPneus.vue';
import type { SectionCarburantPneus } from '@/types/dashboard-carburant-pneus';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

const page = vi.hoisted(() => ({
    url: '/backoffice/tableau-de-bord/carburant-pneus',
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { template: '<a><slot /></a>' },
    router: { get: vi.fn(), replace: vi.fn() },
    usePage: () => ({
        url: page.url,
        component: 'DashboardCarburantPneus',
        props: { auth: { permissions: {}, roles: [] } },
    }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const Passe = defineComponent({
    setup:
        (_, { slots }) =>
        () =>
            h('div', slots.default?.()),
});
const Vide = defineComponent({ setup: () => () => h('div') });
const SelecteurAgenceStub = defineComponent({
    name: 'SelecteurAgence',
    props: ['url', 'agences', 'agence', 'parametres'],
    setup: () => () => h('div', { 'data-testid': 'selecteur-agence' }),
});
const SelecteurVehiculeStub = defineComponent({
    name: 'SelecteurVehicule',
    props: ['url', 'vehicules', 'vehicule', 'parametres'],
    setup: () => () => h('div', { 'data-testid': 'selecteur-vehicule' }),
});
const SelecteurPeriodeStub = defineComponent({
    name: 'SelecteurPeriode',
    props: ['url', 'periode', 'parametres'],
    setup: () => () => h('div'),
});
const SectionStub = defineComponent({
    name: 'CarburantPneusSection',
    props: [
        'section',
        'historique',
        'url',
        'frequence',
        'frequenceIntervalles',
        'anomalies',
        'anomaliesDetail',
    ],
    setup: (props) => () =>
        h('div', { 'data-testid': 'section' }, props.section.cle),
});

function section(
    cle: 'carburant' | 'groupe' | 'pneus',
    parVehicule = true,
): SectionCarburantPneus {
    return {
        cle,
        titre: cle,
        par_vehicule: parVehicule,
        types_trouves: true,
        rubriques: [],
        validees: { montant: 0, nombre: 0 },
        en_attente: { montant: 0, nombre: 0 },
        evolution: { granularite: 'jour', tranches: [] },
        agences: [],
        vehicules: parVehicule ? [] : null,
    };
}

const historique = { lignes: [], page: 1, par_page: 20, total: 0 };

function monter(props: Record<string, unknown> = {}) {
    return mount(DashboardCarburantPneus, {
        props: {
            periode: {
                cle: 'ce_mois',
                date_debut: null,
                date_fin: null,
                options: [],
                libelle: 'Ce mois',
            },
            agences: [
                { value: 'm', label: 'Matoto' },
                { value: 'c', label: 'Cba' },
            ],
            agence: null,
            vehicules: [{ value: 'v1', label: 'MACKA · Q0898' }],
            vehicule: null,
            perimetre_limite: false,
            carburant: section('carburant'),
            groupe: section('groupe', false),
            pneus: section('pneus'),
            historique_carburant: historique,
            historique_groupe: historique,
            historique_pneus: historique,
            frequence: null,
            frequence_intervalles: null,
            anomalies: { etat: 'droits' },
            anomalies_detail: null,
            ...props,
        },
        global: {
            stubs: {
                AppLayout: Passe,
                Head: Vide,
                InfoTooltip: Passe,
                SelecteurAgence: SelecteurAgenceStub,
                SelecteurVehicule: SelecteurVehiculeStub,
                SelecteurPeriode: SelecteurPeriodeStub,
                CarburantPneusSection: SectionStub,
            },
        },
    });
}

describe('DashboardCarburantPneus', () => {
    beforeEach(() => {
        page.url = '/backoffice/tableau-de-bord/carburant-pneus';
    });

    it('ouvre l’onglet Carburant véhicules par défaut, avec les trois onglets', () => {
        const wrapper = monter();

        expect(wrapper.find('[data-testid="section"]').text()).toBe(
            'carburant',
        );
        expect(
            ['carburant', 'groupe', 'pneus'].map((o) =>
                wrapper.find(`[data-testid="onglet-${o}"]`).exists(),
            ),
        ).toEqual([true, true, true]);
    });

    it('lit l’onglet actif dans l’adresse', () => {
        page.url = '/backoffice/tableau-de-bord/carburant-pneus?tab=pneus';

        expect(monter().find('[data-testid="section"]').text()).toBe('pneus');
    });

    it('change de section au clic sur un onglet', async () => {
        const wrapper = monter();

        await wrapper.find('[data-testid="onglet-groupe"]').trigger('click');

        expect(wrapper.find('[data-testid="section"]').text()).toBe('groupe');
    });

    it('masque le filtre véhicule sur le groupe électrogène et le signale s’il est actif', async () => {
        const wrapper = monter({ vehicule: 'v1' });
        expect(
            wrapper.find('[data-testid="selecteur-vehicule"]').exists(),
        ).toBe(true);
        expect(
            wrapper
                .find('[data-testid="dashboard-carburant-pneus-vehicule"]')
                .text(),
        ).toContain('MACKA');

        await wrapper.find('[data-testid="onglet-groupe"]').trigger('click');

        expect(
            wrapper.find('[data-testid="selecteur-vehicule"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-testid="filtre-vehicule-sans-objet"]').exists(),
        ).toBe(true);
    });

    it('conserve période, véhicule et onglet quand l’agence change', () => {
        page.url = '/backoffice/tableau-de-bord/carburant-pneus?tab=pneus';
        const wrapper = monter({ vehicule: 'v1' });

        expect(
            wrapper.findComponent(SelecteurAgenceStub).props('parametres'),
        ).toEqual({ periode: 'ce_mois', vehicule_id: 'v1', tab: 'pneus' });
    });

    it('n’affiche le sélecteur d’agence qu’avec plusieurs agences', () => {
        expect(
            monter({ agences: [{ value: 'm', label: 'Matoto' }] })
                .find('[data-testid="selecteur-agence"]')
                .exists(),
        ).toBe(false);
    });

    it('ne transmet la fréquence de ravitaillement qu’à la section Carburant véhicules', async () => {
        const frequence = { etat: 'hors_perimetre' as const };
        const wrapper = monter({ vehicule: 'v1', frequence });

        expect(wrapper.findComponent(SectionStub).props('frequence')).toEqual(
            frequence,
        );

        await wrapper.find('[data-testid="onglet-pneus"]').trigger('click');

        expect(wrapper.findComponent(SectionStub).props('frequence')).toBe(
            null,
        );
    });

    it('ne transmet les anomalies de ravitaillement qu’à la section Carburant véhicules', async () => {
        const wrapper = monter();

        expect(wrapper.findComponent(SectionStub).props('anomalies')).toEqual({
            etat: 'droits',
        });

        await wrapper.find('[data-testid="onglet-groupe"]').trigger('click');

        expect(wrapper.findComponent(SectionStub).props('anomalies')).toBe(
            null,
        );
    });

    it('rappelle le périmètre limité de l’utilisateur', () => {
        const wrapper = monter({ perimetre_limite: true });

        expect(
            wrapper
                .find('[data-testid="dashboard-carburant-pneus-agences"]')
                .text(),
        ).toBe('· Vos agences : Matoto, Cba');
    });
});
