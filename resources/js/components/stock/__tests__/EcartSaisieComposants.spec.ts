import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import MotifEcartSelect from '../MotifEcartSelect.vue';
import RepartitionEcart from '../RepartitionEcart.vue';
import SensEcartBadge from '../SensEcartBadge.vue';

const SelectStub = defineComponent({
    name: 'SelectStub',
    props: {
        modelValue: { type: null, default: null },
        options: { type: Array, default: () => [] },
        disabled: Boolean,
        placeholder: { type: String, default: '' },
    },
    emits: ['update:modelValue'],
    setup: () => () => h('span'),
});

const InputTextStub = defineComponent({
    name: 'InputText',
    props: {
        modelValue: { type: null, default: null },
        placeholder: { type: String, default: '' },
    },
    emits: ['update:modelValue'],
    setup: () => () => h('input'),
});

describe('SensEcartBadge', () => {
    it.each([
        [null, '—'],
        [0, 'Conforme'],
        [5, 'Surplus'],
        [-3, 'Manquant'],
    ])(
        'affiche le sens calculé d’un écart de %s, en lecture seule',
        (ecart, texte) => {
            const wrapper = mount(SensEcartBadge, { props: { ecart } });

            expect(wrapper.text()).toBe(texte);
            expect(wrapper.find('select').exists()).toBe(false);
            expect(wrapper.find('input').exists()).toBe(false);
        },
    );
});

describe('MotifEcartSelect', () => {
    const OPTIONS = [
        { value: 'casse', label: 'Casse' },
        { value: 'autre', label: 'Autre' },
    ];

    function monter(props: Record<string, unknown>) {
        return mount(MotifEcartSelect, {
            props: {
                options: OPTIONS,
                article: 'Pack',
                obligatoire: true,
                motif: null,
                commentaire: '',
                ...props,
            },
            global: { stubs: { Select: SelectStub, InputText: InputTextStub } },
        });
    }

    it('propose seulement les motifs reçus, désactivé sans écart', () => {
        expect(monter({}).findComponent(SelectStub).props('options')).toEqual(
            OPTIONS,
        );
        const sansEcart = monter({ obligatoire: false, options: [] });
        expect(sansEcart.findComponent(SelectStub).props('disabled')).toBe(
            true,
        );
        // Sans écart, la liste dit pourquoi elle est fermée.
        expect(sansEcart.findComponent(SelectStub).props('placeholder')).toBe(
            'Aucun écart',
        );
    });

    it('exige un commentaire pour « Autre », facultatif sinon', () => {
        expect(monter({}).findComponent(InputTextStub).exists()).toBe(false);
        expect(
            monter({ motif: 'autre' })
                .findComponent(InputTextStub)
                .props('placeholder'),
        ).toContain('obligatoire');
        expect(
            monter({ motif: 'casse' })
                .findComponent(InputTextStub)
                .props('placeholder'),
        ).toContain('facultatif');
    });

    it("retire un motif qui n'est plus permis quand le sens change", async () => {
        const wrapper = monter({ motif: 'casse' });

        await wrapper.setProps({
            options: [{ value: 'ajout_demande', label: 'Ajout demandé' }],
        });
        await nextTick();

        expect(wrapper.emitted('update:motif')?.at(-1)).toEqual([null]);
    });
});

describe('RepartitionEcart', () => {
    const OPTIONS = [
        { value: 'casse', label: 'Casse' },
        { value: 'perte', label: 'Perte' },
        { value: 'autre', label: 'Autre' },
    ];

    const MotifStub = defineComponent({
        name: 'MotifStub',
        props: {
            motif: { type: null, default: null },
            options: { type: Array, default: () => [] },
        },
        emits: ['update:motif', 'update:commentaire'],
        setup: () => () => h('span'),
    });

    const QuantiteStub = defineComponent({
        name: 'QuantiteStub',
        props: { modelValue: { type: null, default: null } },
        emits: ['update:modelValue'],
        setup: () => () => h('span'),
    });

    function monter(props: Record<string, unknown>) {
        const wrapper = mount(RepartitionEcart, {
            props: {
                options: OPTIONS,
                article: 'Pack',
                obligatoire: true,
                aQualifier: 10,
                parts: [{ motif: null, quantite: null, commentaire: '' }],
                'onUpdate:parts': (parts: unknown) =>
                    wrapper.setProps({ parts } as Record<string, unknown>),
                ...props,
            },
            global: {
                stubs: {
                    MotifEcartSelect: MotifStub,
                    InputNumber: QuantiteStub,
                },
            },
        });
        return wrapper;
    }

    const ajouter = (wrapper: ReturnType<typeof monter>) =>
        wrapper
            .findAll('button')
            .find((b) => b.text().includes('Ajouter un motif'));

    it('propose « Ajouter un motif » seulement après le choix d’un motif, pour un écart d’au moins 2', () => {
        expect(ajouter(monter({}))).toBeUndefined();
        const choisi = [{ motif: 'casse', quantite: null, commentaire: '' }];
        expect(ajouter(monter({ parts: choisi }))).toBeDefined();
        expect(
            ajouter(monter({ parts: choisi, aQualifier: 1 })),
        ).toBeUndefined();
        expect(
            ajouter(monter({ parts: choisi, obligatoire: false })),
        ).toBeUndefined();
    });

    it('la première part garde tout l’écart, la suivante ne propose pas un motif déjà choisi', async () => {
        const wrapper = monter({
            parts: [{ motif: 'casse', quantite: null, commentaire: '' }],
        });
        await ajouter(wrapper)!.trigger('click');
        await nextTick();

        expect(wrapper.props('parts')).toEqual([
            { motif: 'casse', quantite: 10, commentaire: '' },
            { motif: null, quantite: null, commentaire: '' },
        ]);
        const motifs = wrapper.findAllComponents(MotifStub);
        expect(
            (motifs[1].props('options') as { value: string }[]).map(
                (o) => o.value,
            ),
        ).toEqual(['perte', 'autre']);
        // La part ajoutée est vide : signalée, jamais « entièrement réparti » (recette du 19/12/2026).
        expect(wrapper.find('[data-testid="reste-a-repartir"]').text()).toBe(
            'Motif 2 incomplet : indiquez sa quantité et son motif, ou retirez-le.',
        );
    });

    it('affiche le reste à répartir ou le dépassement', async () => {
        const wrapper = monter({
            parts: [
                { motif: 'casse', quantite: 6, commentaire: '' },
                { motif: 'perte', quantite: 2, commentaire: '' },
            ],
        });
        expect(wrapper.find('[data-testid="reste-a-repartir"]').text()).toBe(
            'Reste à répartir : 2 sur 10.',
        );

        await wrapper.setProps({
            parts: [
                { motif: 'casse', quantite: 9, commentaire: '' },
                { motif: 'perte', quantite: 3, commentaire: '' },
            ],
        });
        expect(wrapper.find('[data-testid="reste-a-repartir"]').text()).toBe(
            "Les motifs dépassent l'écart de 2.",
        );
    });

    it('revient à un seul motif vide quand le sens change', async () => {
        const wrapper = monter({
            parts: [
                { motif: 'casse', quantite: 6, commentaire: '' },
                { motif: 'perte', quantite: 4, commentaire: '' },
            ],
        });
        await wrapper.setProps({
            options: [{ value: 'ajout_demande', label: 'Ajout demandé' }],
        });
        await nextTick();

        expect(wrapper.props('parts')).toEqual([
            { motif: null, quantite: null, commentaire: '' },
        ]);
    });
});
