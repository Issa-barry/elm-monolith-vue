import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import MotifEcartSelect from '../MotifEcartSelect.vue';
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
