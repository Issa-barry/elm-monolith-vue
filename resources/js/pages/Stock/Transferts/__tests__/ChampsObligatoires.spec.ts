import TransfertForm from '@/pages/Stock/Transferts/Form.vue';
import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/layouts/AppLayout.vue', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        }),
    };
});
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h, reactive } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        Link: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('a', slots.default?.()),
        }),
        useForm: (donnees: Record<string, unknown>) =>
            reactive({
                ...donnees,
                errors: {} as Record<string, string>,
                processing: false,
                post: vi.fn(),
                put: vi.fn(),
                transform: vi.fn(),
                clearErrors: vi.fn(),
            }),
    };
});
// Liste factice : rend l'élément focusable de la liste PrimeVue avec les attributs reçus par `pt.label`.
vi.mock('primevue/select', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            props: {
                modelValue: { type: String, default: null },
                inputId: { type: String, default: undefined },
                pt: { type: Object, default: () => ({}) },
            },
            setup: (props) => () =>
                h('span', {
                    role: 'combobox',
                    id: props.inputId,
                    ...((props.pt as { label?: Record<string, string> })
                        .label ?? {}),
                }),
        }),
    };
});
vi.mock('primevue/inputtext', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            setup:
                (_, { attrs }) =>
                () =>
                    h('input', attrs),
        }),
    };
});

const OPTIONS = {
    sites_source: [{ value: 'matoto', label: 'Matoto' }],
    sites_destination: [{ value: 'lambanyi', label: 'Lambanyi' }],
    variantes: [],
    disponibles: {},
};

describe('Formulaire de transfert de stock — champs obligatoires (A13)', () => {
    it('marque les sites de départ et destinataire par l’astérisque partagé', () => {
        const page = mount(TransfertForm, {
            props: { transfert: null, options: OPTIONS },
        });

        const obligatoires = page.findAll('[aria-required="true"]');
        expect(obligatoires.map((champ) => champ.attributes('id'))).toEqual([
            'transfert-source',
            'transfert-destination',
        ]);
        expect(champsObligatoiresSansIndicateur(page.element)).toEqual([]);
        expect(indicateursSansChampObligatoire(page.element)).toEqual([]);
        expect(page.html()).not.toContain('text-destructive">*');
    });
});
