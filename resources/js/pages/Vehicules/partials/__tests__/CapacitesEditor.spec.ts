import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h } from 'vue';
import CapacitesEditor from '../CapacitesEditor.vue';

const InputNumber = defineComponent({
    name: 'InputNumber',
    props: ['modelValue', 'inputId'],
    emits: ['update:modelValue'],
    setup: () => () => h('input'),
});

const monter = (props: Record<string, unknown> = {}) =>
    mount(CapacitesEditor, {
        props: { modelValue: [], categoriesProduit: [], ...props },
        global: { stubs: { InputNumber, Dropdown: true } },
    });

const champ = (page: ReturnType<typeof monter>, id: string) =>
    page.findAllComponents(InputNumber).find((c) => c.props('inputId') === id)!;

describe('charge totale d’un véhicule (ADR 0084, TRL-012)', () => {
    it('une limite absente reste vide, jamais zéro', () => {
        const page = monter();

        expect(champ(page, 'charge-utile').props('modelValue')).toBeNull();
        expect(champ(page, 'volume-utile').props('modelValue')).toBeNull();
        expect(page.text()).toContain('Vide = non contrôlé');
    });

    it('transmet la charge et le volume saisis, puis leur effacement', () => {
        const page = monter({ chargeUtileKg: 800, volumeUtileM3: 4 });

        champ(page, 'charge-utile').vm.$emit('update:modelValue', 1000);
        champ(page, 'volume-utile').vm.$emit('update:modelValue', null);

        expect(page.emitted('update:chargeUtileKg')).toEqual([[1000]]);
        expect(page.emitted('update:volumeUtileM3')).toEqual([[null]]);
    });

    it('affiche le refus du serveur sous le champ', () => {
        const page = monter({
            errors: { charge_utile_kg: 'Charge utile invalide.' },
        });

        expect(page.text()).toContain('Charge utile invalide.');
    });
});
