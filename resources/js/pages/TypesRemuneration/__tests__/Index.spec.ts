import TypesRemuneration from '@/pages/TypesRemuneration/Index.vue';
import { shallowMount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/composables/usePermissions', () => ({
    usePermissions: () => ({ can: () => true }),
}));
vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, reactive } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        router: { patch: vi.fn(), delete: vi.fn() },
        useForm: (donnees: Record<string, unknown>) =>
            reactive({
                ...donnees,
                errors: {},
                processing: false,
                reset: vi.fn(),
                clearErrors: vi.fn(),
                transform: vi.fn(),
            }),
    };
});

const PERIODICITES = [
    { value: 'mensuelle', label: 'Mensuelle' },
    { value: 'ponctuelle', label: 'Ponctuelle' },
    { value: 'quinzaine', label: 'Tous les 2 semaines' },
];

const monter = (paieParQuinzaine: boolean) =>
    shallowMount(TypesRemuneration, {
        props: {
            types: [],
            modes_calcul: [
                { value: 'montant_fixe', label: 'Montant fixe' },
                {
                    value: 'pourcentage_salaire_base',
                    label: 'Pourcentage du salaire de base',
                },
            ],
            periodicites: PERIODICITES,
            natures_montant: [
                { value: 'fixe', label: 'Fixe' },
                { value: 'variable', label: 'Saisi chaque mois' },
            ],
            statuts: [],
            premier_jour_modifiable: null,
            premier_jour_modifiable_quinzaine: null,
            paie_par_quinzaine: paieParQuinzaine,
        },
        global: { renderStubDefaultSlot: true },
    });

const options = (wrapper: ReturnType<typeof monter>) =>
    wrapper.findAll('#tr-periodicite option').map((o) => o.text());

describe('Primes et avantages — périodicité « Tous les 2 semaines » (ADR 0073)', () => {
    it('ne la propose qu’à une organisation payée deux fois par mois', () => {
        expect(options(monter(false))).toEqual(['Mensuelle', 'Ponctuelle']);
        expect(options(monter(true))).toEqual([
            'Mensuelle',
            'Ponctuelle',
            'Tous les 2 semaines',
        ]);
    });

    it('impose un montant fixe et explique les deux périodes de versement', async () => {
        const wrapper = monter(true);
        await wrapper.find('#tr-mode').setValue('pourcentage_salaire_base');
        await wrapper.find('#tr-periodicite').setValue('quinzaine');

        const mode = wrapper.find<HTMLSelectElement>('#tr-mode');
        const nature = wrapper.find<HTMLSelectElement>('#tr-nature');
        expect([mode.element.value, nature.element.value]).toEqual([
            'montant_fixe',
            'fixe',
        ]);
        expect(mode.attributes('disabled')).toBeDefined();
        expect(nature.attributes('disabled')).toBeDefined();
        expect(
            wrapper.find('[data-testid="aide-periodicite-quinzaine"]').text(),
        ).toContain('du 1er au 15, puis du 16 au dernier jour du mois');
        expect(
            wrapper.find('[data-testid="aide-nature-montant"]').text(),
        ).toContain('à chaque quinzaine');
    });
});
