/**
 * Fenêtre « Ajuster le stock » : avertissement quand le produit choisi a, au site de l'ajustement,
 * de la marchandise mise de côté à la suite d'un retour (ADR 0082, RETREC-024). Le message cite la
 * vente et le retour, n'apparaît que pour ce produit et ce site, et ne bloque pas l'ajustement.
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AjusterStockModal, {
    type MiseDeCoteRetour,
} from '../AjusterStockModal.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (initiales: Record<string, unknown>) => {
            const form: Record<string, unknown> = reactive({
                ...structuredClone(initiales),
                errors: {} as Record<string, string>,
                processing: false,
                data: () =>
                    Object.fromEntries(
                        Object.keys(initiales).map((c) => [c, form[c]]),
                    ),
                reset: () => Object.assign(form, structuredClone(initiales)),
                clearErrors: () => {
                    form.errors = {};
                },
                post: vi.fn(),
            });

            return form;
        },
    };
});

const DialogStub = defineComponent({
    props: { visible: Boolean },
    setup:
        (props, { slots }) =>
        () =>
            props.visible
                ? h('div', [slots.default?.(), h('footer', slots.footer?.())])
                : null,
});

// Liste de sites : un <select> natif qui émet la valeur choisie, comme le Dropdown PrimeVue.
const DropdownStub = defineComponent({
    props: {
        modelValue: { type: String, default: null },
        options: { type: Array, default: () => [] },
        inputId: String,
    },
    emits: ['update:modelValue'],
    setup:
        (props, { emit }) =>
        () =>
            h(
                'select',
                {
                    id: props.inputId,
                    value: props.modelValue ?? '',
                    onChange: (e: Event) =>
                        emit(
                            'update:modelValue',
                            (e.target as HTMLSelectElement).value || null,
                        ),
                },
                [
                    h('option', { value: '' }, '—'),
                    ...(
                        props.options as { label: string; value: string }[]
                    ).map((o) => h('option', { value: o.value }, o.label)),
                ],
            ),
});

const PRODUIT = {
    id: 'p1',
    nom: 'Pack 1,5 L',
    sku: null,
    qte_stock: 40,
    stocks_par_site: [
        {
            site_id: 's1',
            site_code: 'AG1',
            site_nom: 'Agence 1',
            qte_stock: 30,
        },
        {
            site_id: 's2',
            site_code: 'AG2',
            site_nom: 'Agence 2',
            qte_stock: 10,
        },
    ],
};

const SITES = [
    { id: 's1', nom: 'Agence 1', code: 'AG1' },
    { id: 's2', nom: 'Agence 2', code: 'AG2' },
];

const MISE_DE_COTE: MiseDeCoteRetour = {
    produit_id: 'p1',
    site_id: 's1',
    quantite: 2,
    vente_reference: 'VTE-311226-001',
    retour_date: '31/12/2026',
};

function monter(
    misesDeCoteRetours: MiseDeCoteRetour[],
    sitesAutorises = SITES,
) {
    return mount(AjusterStockModal, {
        props: {
            visible: true,
            produit: PRODUIT,
            sitesAutorises,
            canAugmenter: true,
            canDiminuer: true,
            misesDeCoteRetours,
        },
        global: {
            stubs: {
                Dialog: DialogStub,
                Dropdown: DropdownStub,
                Calendar: true,
                InputText: true,
            },
        },
    });
}

const avertissement = '[data-testid="ajuster-avertissement-mise-de-cote"]';

describe('AjusterStockModal — marchandise mise de côté (RETREC-024)', () => {
    it('avertit, avec la vente et le retour, au site où la marchandise est mise de côté', () => {
        const wrapper = monter([MISE_DE_COTE], [SITES[0]]);

        const message = wrapper.find(avertissement);
        expect(message.exists()).toBe(true);
        expect(message.text()).toContain(
            'Marchandise mise de côté à la suite d’un retour',
        );
        expect(message.text()).toContain(
            'vente VTE-311226-001, retour du 31/12/2026, 2 mis de côté',
        );
        expect(message.text()).toContain(
            'ne doit pas être réintégrée par un ajustement manuel',
        );
    });

    it('cite chaque retour quand il y en a plusieurs', () => {
        const wrapper = monter(
            [
                MISE_DE_COTE,
                {
                    ...MISE_DE_COTE,
                    vente_reference: 'VTE-311226-002',
                    quantite: 1,
                },
            ],
            [SITES[0]],
        );

        expect(wrapper.find(avertissement).text()).toContain(
            'vente VTE-311226-001, retour du 31/12/2026, 2 mis de côté ; vente VTE-311226-002, retour du 31/12/2026, 1 mis de côté',
        );
    });

    it("n'avertit qu'une fois le site choisi, et seulement pour ce site", async () => {
        const wrapper = monter([MISE_DE_COTE]);
        expect(wrapper.find(avertissement).exists()).toBe(false);

        await wrapper.find('select#ajuster-site').setValue('s2');
        expect(wrapper.find(avertissement).exists()).toBe(false);

        await wrapper.find('select#ajuster-site').setValue('s1');
        expect(wrapper.find(avertissement).exists()).toBe(true);
    });

    it("n'avertit pas pour un autre produit ni sans mise de côté", () => {
        expect(
            monter([{ ...MISE_DE_COTE, produit_id: 'p2' }], [SITES[0]])
                .find(avertissement)
                .exists(),
        ).toBe(false);
        expect(monter([], [SITES[0]]).find(avertissement).exists()).toBe(false);
    });

    it("laisse l'ajustement possible", () => {
        const wrapper = monter([MISE_DE_COTE], [SITES[0]]);

        expect(wrapper.find(avertissement).exists()).toBe(true);
        const quantites = wrapper.findAll('input[type="number"]');
        expect(quantites.length).toBeGreaterThan(0);
        quantites.forEach((champ) =>
            expect(champ.attributes('disabled')).toBeUndefined(),
        );
    });
});
