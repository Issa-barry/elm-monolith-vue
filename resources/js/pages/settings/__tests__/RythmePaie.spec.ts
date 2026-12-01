import RythmePaie from '@/pages/settings/RythmePaie.vue';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));

const envoyer = vi.fn();
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, reactive } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        useForm: (donnees: Record<string, unknown>) =>
            reactive({
                ...donnees,
                errors: {},
                processing: false,
                put: envoyer,
            }),
    };
});

const OPTIONS = [
    {
        value: 'mensuel',
        label: 'Mensuel',
        description: 'Une paie par mois, du 1er au dernier jour du mois.',
    },
    {
        value: 'quinzaine',
        label: 'Deux fois par mois',
        description:
            'Deux paies par mois : du 1er au 15, puis du 16 au dernier jour du mois.',
    },
];

const monter = (surcharge: Record<string, unknown> = {}) =>
    shallowMount(RythmePaie, {
        props: {
            rythme_actuel: 'mensuel',
            rythme_applicable: 'mensuel',
            applicable_du: '2027-01-01',
            applicable_du_libelle: 'Janvier 2027',
            options: OPTIONS,
            historique: [],
            quinzaines_disponibles: true,
            ...surcharge,
        },
        global: { renderStubDefaultSlot: true },
    });

describe('Paramètres → Rythme de paie (ADR 0073)', () => {
    beforeEach(() => envoyer.mockClear());

    it('présente les deux rythmes et le mois de prise d’effet', () => {
        const wrapper = monter();

        expect(wrapper.find('[data-testid="rythme-actuel"]').text()).toBe(
            'Mensuel',
        );
        expect(wrapper.text()).toContain('Deux fois par mois');
        expect(wrapper.text()).toContain('du 1er au 15');
        expect(wrapper.text()).toContain('Janvier 2027');
    });

    it('n’enregistre rien tant que le rythme ne change pas', () => {
        const wrapper = monter();

        expect(
            wrapper
                .find('[data-testid="rythme-enregistrer"]')
                .attributes('disabled'),
        ).toBeDefined();
    });

    it('signale que la paie par quinzaine n’est pas encore disponible', () => {
        const wrapper = monter({ quinzaines_disponibles: false });

        expect(
            wrapper.find('[data-testid="rythme-quinzaine"]').text(),
        ).toContain('Pas encore disponible');
        expect(
            wrapper.find('[data-testid="rythme-mensuel"]').text(),
        ).not.toContain('Pas encore disponible');
    });

    it('envoie le rythme choisi', async () => {
        const wrapper = monter();
        await wrapper.find('form').trigger('submit');

        expect(envoyer).toHaveBeenCalledWith('/settings/paie', {
            preserveScroll: true,
        });
    });
});
