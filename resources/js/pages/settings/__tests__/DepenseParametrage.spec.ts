import DepenseParametrage from '@/pages/settings/DepenseParametrage.vue';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const ajouterToast = vi.fn();
vi.mock('primevue/usetoast', () => ({
    useToast: () => ({ add: ajouterToast }),
}));

vi.mock('@/composables/usePermissions', () => ({
    usePermissions: () => ({ roleLabel: (r: string) => r }),
}));

type Options = {
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};
const put = vi.fn<(url: string, donnees: unknown, options: Options) => void>();
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        router: {
            put: (url: string, donnees: unknown, options: Options) =>
                put(url, donnees, options),
        },
    };
});

const monter = (actif = true, commandes = 3) =>
    shallowMount(DepenseParametrage, {
        props: {
            config: [],
            sites: [],
            frequence_carburant: {
                actif,
                commandes_entre_pleins: commandes,
                max: 50,
            },
        },
        global: { renderStubDefaultSlot: true },
    });

const champ = (wrapper: ReturnType<typeof monter>) =>
    wrapper.find('#frequence-commandes');

describe('Paramètres → Dépenses : fréquence des pleins', () => {
    beforeEach(() => {
        put.mockReset();
        ajouterToast.mockReset();
    });

    it('affiche le réglage et l’exemple de lecture du seuil', () => {
        const wrapper = monter(true, 3);

        expect((champ(wrapper).element as HTMLInputElement).value).toBe('3');
        expect(
            wrapper.find('[data-testid="frequence-exemple"]').text(),
        ).toContain('prochain plein permis sur la commande 4');
    });

    it('enregistre la case et le nombre de commandes', async () => {
        const wrapper = monter(true, 3);
        await champ(wrapper).setValue('5');
        await wrapper
            .find('[data-testid="frequence-enregistrer"]')
            .trigger('click');

        expect(put).toHaveBeenCalledWith(
            '/settings/depenses/frequence-carburant',
            { actif: true, commandes_entre_pleins: 5 },
            expect.any(Object),
        );
        put.mock.calls[0][2].onSuccess?.();
        expect(ajouterToast).toHaveBeenCalledWith(
            expect.objectContaining({ severity: 'success' }),
        );
    });

    it('verrouille le bouton pendant l’enregistrement', async () => {
        const wrapper = monter();
        const bouton = wrapper.find('[data-testid="frequence-enregistrer"]');
        await bouton.trigger('click');

        // Bouton remplacé par un stub : la prop est rendue telle quelle.
        expect(bouton.attributes('disabled')).toBe('true');
        put.mock.calls[0][2].onFinish?.();
        await wrapper.vm.$nextTick();
        expect(bouton.attributes('disabled')).toBe('false');
    });

    it('affiche l’erreur du serveur', async () => {
        const wrapper = monter();
        await wrapper
            .find('[data-testid="frequence-enregistrer"]')
            .trigger('click');
        put.mock.calls[0][2].onError?.({
            commandes_entre_pleins:
                'Il faut au moins 1 commande entre deux pleins.',
        });
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-testid="frequence-erreur"]').text()).toBe(
            'Il faut au moins 1 commande entre deux pleins.',
        );
    });

    it('désactive le nombre quand le contrôle est désactivé', () => {
        const wrapper = monter(false);

        expect(champ(wrapper).attributes('disabled')).toBeDefined();
    });
});
