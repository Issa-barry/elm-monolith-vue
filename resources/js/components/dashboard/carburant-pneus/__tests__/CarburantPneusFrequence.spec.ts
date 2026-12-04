import CarburantPneusFrequenceWidget from '@/components/dashboard/carburant-pneus/CarburantPneusFrequenceWidget.vue';
import CarburantPneusIntervallesWidget from '@/components/dashboard/carburant-pneus/CarburantPneusIntervallesWidget.vue';
import type { LigneIndicateurs } from '@/components/dashboard/shared/indicateurs';
import LignesIndicateursApollo from '@/components/dashboard/shared/LignesIndicateursApollo.vue';
import type {
    FrequenceRavitaillement,
    IntervallesRavitaillement,
} from '@/types/dashboard-carburant-pneus';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

const router = vi.hoisted(() => ({ get: vi.fn() }));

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
        router,
        usePage: () => ({
            url: '/backoffice/tableau-de-bord/carburant-pneus?vehicule_id=v1',
            props: {},
        }),
    };
});

vi.mock('@/composables/useChartTheme', async () => {
    const { computed, ref } = await import('vue');

    return {
        useChartTheme: () => ({
            getPrimary: computed(() => 'emerald'),
            getSurface: computed(() => 'slate'),
            isDarkTheme: ref(false),
        }),
    };
});

const ChartStub = defineComponent({
    name: 'ChartStub',
    props: ['type', 'data', 'options', 'height'],
    setup: () => () => h('canvas'),
});
const Passe = defineComponent({
    setup:
        (_, { slots }) =>
        () =>
            h('span', slots.default?.()),
});

function monterFrequence(frequence: FrequenceRavitaillement) {
    return mount(CarburantPneusFrequenceWidget, {
        props: { frequence },
        global: { stubs: { Chart: ChartStub, InfoTooltip: Passe } },
    });
}

const ok: FrequenceRavitaillement = {
    etat: 'ok',
    intervalles: 4,
    mediane: 2.5,
    moyenne: 6.4,
    repartition: [
        { voyages: 0, nombre: 1 },
        { voyages: 3, nombre: 2 },
        { voyages: 28, nombre: 1 },
    ],
    longs: 1,
    sans_voyage: 1,
    en_cours: { depuis: '2026-11-20', jours: 7, voyages: 3 },
    seuil_jours: 7,
};

describe('CarburantPneusFrequenceWidget', () => {
    it('met la médiane en avant, puis les intervalles et la moyenne', () => {
        const wrapper = monterFrequence(ok);

        const cartes = wrapper
            .findAll('[data-testid^="kpi-frequence-"]')
            .map((c) => c.attributes('data-testid'));
        expect(cartes).toEqual([
            'kpi-frequence-mediane',
            'kpi-frequence-intervalles',
            'kpi-frequence-moyenne',
        ]);
        expect(
            wrapper.find('[data-testid="kpi-frequence-mediane"]').text(),
        ).toContain('2,5');
        expect(
            wrapper.find('[data-testid="kpi-frequence-moyenne"]').text(),
        ).toContain('sensible aux longs écarts');
        // Détail sur une ligne ; la répartition des signalements est dans l'infobulle.
        const intervalles = wrapper
            .find('[data-testid="kpi-frequence-intervalles"]')
            .text();
        expect(intervalles).toContain('2 signalés dans l’historique');
        const [ligne] = wrapper
            .findComponent(LignesIndicateursApollo)
            .props('lignes') as LigneIndicateurs[];
        expect(ligne.cartes[1].definition).toContain(
            'Signalés, toujours comptés : 1 de plus de 7 jours, 1 sans voyage.',
        );
    });

    it('liste toutes les valeurs constatées avec leur part, sans en omettre', () => {
        const lignes = monterFrequence(ok)
            .find('[data-testid="frequence-repartition"]')
            .findAll('tbody tr')
            .map((tr) =>
                tr.findAll('td').map((td) => td.text().replace(/\s+/g, ' ')),
            );

        expect(lignes).toEqual([
            ['0 voyage', '1', '25,0 %'],
            ['3 voyages', '2', '50,0 %'],
            ['28 voyages', '1', '25,0 %'],
        ]);
    });

    it('distingue la fréquence des pleins enregistrés de la consommation', () => {
        expect(monterFrequence(ok).text()).toContain(
            'pas la consommation du véhicule',
        );
    });

    it('affiche l’intervalle en cours à part, sans le compter', () => {
        expect(
            monterFrequence(ok)
                .find('[data-testid="frequence-en-cours"]')
                .text(),
        ).toBe(
            'Depuis le dernier plein du 20/11/2026 : 3 voyages en 7 jours (intervalle en cours, non compté).',
        );
    });

    it('n’affiche qu’une explication hors périmètre ou sans les droits, aucun chiffre', () => {
        for (const etat of ['hors_perimetre', 'droits'] as const) {
            const wrapper = monterFrequence({ etat });

            expect(
                wrapper.find('[data-testid="frequence-message"]').exists(),
            ).toBe(true);
            expect(
                wrapper.find('[data-testid^="kpi-frequence-"]').exists(),
            ).toBe(false);
            expect(
                wrapper.find('[data-testid="frequence-repartition"]').exists(),
            ).toBe(false);
        }
    });

    it('explique qu’il faut deux jours de plein pour former un intervalle', () => {
        const wrapper = monterFrequence({
            ...ok,
            intervalles: 0,
            mediane: null,
            moyenne: null,
            repartition: [],
            longs: 0,
            sans_voyage: 0,
            en_cours: null,
        });

        expect(
            wrapper.find('[data-testid="frequence-message"]').text(),
        ).toContain('au moins deux');
        expect(wrapper.find('canvas').exists()).toBe(false);
    });
});

describe('CarburantPneusIntervallesWidget', () => {
    const intervalles: IntervallesRavitaillement = {
        lignes: [
            {
                precedent: {
                    date: '2026-11-10',
                    montant: 200_000,
                    nombre: 1,
                    depense_id: 'd10',
                },
                suivant: {
                    date: '2026-11-20',
                    montant: 180_000,
                    nombre: 1,
                    depense_id: 'd20',
                },
                jours: 10,
                voyages: 1,
                long: true,
                sans_voyage: false,
            },
            {
                precedent: {
                    date: '2026-11-02',
                    montant: 150_000,
                    nombre: 2,
                    depense_id: 'd02',
                },
                suivant: {
                    date: '2026-11-05',
                    montant: 200_000,
                    nombre: 1,
                    depense_id: 'd05',
                },
                jours: 3,
                voyages: 3,
                long: false,
                sans_voyage: false,
            },
        ],
        page: 1,
        par_page: 20,
        total: 25,
    };

    function monter() {
        return mount(CarburantPneusIntervallesWidget, {
            props: {
                intervalles,
                url: '/backoffice/tableau-de-bord/carburant-pneus',
                seuilJours: 7,
            },
            global: { plugins: [PrimeVue] },
        });
    }

    it('signale les intervalles longs, montre les pleins regroupés et renvoie aux dépenses', () => {
        const wrapper = monter();

        expect(
            wrapper
                .findAll('[data-testid="intervalle-signale"]')
                .map((s) => s.text()),
        ).toEqual(['plus de 7 jours']);
        expect(
            wrapper.find('[data-testid="intervalle-regroupes"]').text(),
        ).toContain('2 pleins regroupés');
        expect(
            wrapper
                .findAll('[data-testid="intervalle-plein"]')
                .map((a) => a.attributes('href')),
        ).toEqual([
            '/backoffice/depenses/d10',
            '/backoffice/depenses/d20',
            '/backoffice/depenses/d02',
            '/backoffice/depenses/d05',
        ]);
    });

    it('change de page par le serveur en ne rechargeant que l’historique des intervalles', async () => {
        const wrapper = monter();

        await wrapper.find('.p-paginator-next').trigger('click');

        expect(router.get).toHaveBeenCalledWith(
            '/backoffice/tableau-de-bord/carburant-pneus',
            { vehicule_id: 'v1', page_intervalles: '2' },
            expect.objectContaining({ only: ['frequence_intervalles'] }),
        );
    });
});
