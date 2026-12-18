import CarburantPneusEvolutionWidget from '@/components/dashboard/carburant-pneus/CarburantPneusEvolutionWidget.vue';
import DepensesBarresWidget from '@/components/dashboard/depenses/DepensesBarresWidget.vue';
import type { RubriqueCarburantPneus } from '@/types/dashboard-carburant-pneus';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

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
    props: ['type', 'data', 'options', 'height', 'plugins'],
    setup: () => () => h('canvas'),
});

const rubriques: RubriqueCarburantPneus[] = [
    {
        cle: 'carburant',
        libelle: 'Carburant véhicules',
        types: ['CARBURANT'],
        montant: 0,
        nombre: 0,
    },
];

function tranche(label: string, montant: number) {
    return { cle: label, label, montants: { carburant: montant } };
}

describe('CarburantPneusEvolutionWidget', () => {
    // Recette du 03/12/2026 : le serveur renvoie toutes les tranches, même à zéro ; l'axe vide
    // remplaçait le message.
    it('affiche le message plutôt qu’un axe vide quand toutes les tranches sont à zéro', () => {
        const wrapper = mount(CarburantPneusEvolutionWidget, {
            props: {
                rubriques,
                tranches: [tranche('Jan', 0), tranche('Fév', 0)],
            },
            global: { stubs: { Chart: ChartStub } },
        });

        expect(wrapper.find('canvas').exists()).toBe(false);
        // Encart vide en deux lignes depuis le 15/12/2026 : le titre, puis le texte d'aide.
        const encart = wrapper.find('[data-testid="evolution-vide"]');
        expect(encart.find('p').text()).toBe(
            'Aucune dépense validée sur la période',
        );
        expect(encart.text()).toContain(
            'Les données apparaîtront ici lorsqu’une dépense sera validée.',
        );
    });

    it('affiche le graphique dès qu’une tranche a un montant', () => {
        const wrapper = mount(CarburantPneusEvolutionWidget, {
            props: {
                rubriques,
                tranches: [tranche('Jan', 0), tranche('Fév', 150_000)],
            },
            global: { stubs: { Chart: ChartStub } },
        });

        expect(wrapper.find('canvas').exists()).toBe(true);
        expect(wrapper.find('[data-testid="evolution-vide"]').exists()).toBe(
            false,
        );
    });
});

describe('DepensesBarresWidget — qualificatif', () => {
    const monter = (qualificatif?: 'payées' | 'validées', parts = []) =>
        mount(DepensesBarresWidget, {
            props: {
                titre: 'Répartition par agence',
                parts,
                testidVide: 'vide',
                ...(qualificatif ? { qualificatif } : {}),
            },
            global: { stubs: { Chart: ChartStub } },
        });

    it('parle de dépenses validées sur Stat-Carburant & Pneus', () => {
        expect(monter('validées').find('[data-testid="vide"]').text()).toBe(
            'Aucune dépense validée sur la période',
        );

        const options = monter('validées', [
            { id: 'm', label: 'Matoto', montant: 100 },
        ] as never).findComponent(ChartStub);
        expect(options.props('data').datasets[0].label).toBe(
            'Dépenses validées',
        );
    });

    it('garde « payées » par défaut, pour Stat-Dépenses', () => {
        expect(monter().find('[data-testid="vide"]').text()).toBe(
            'Aucune dépense payée sur la période',
        );
    });
});
