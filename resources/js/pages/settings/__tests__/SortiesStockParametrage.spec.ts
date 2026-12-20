import SortiesStockParametrage from '@/pages/settings/SortiesStockParametrage.vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type Options = { onSuccess?: () => void };

const etat = vi.hoisted(() => ({
    put: null as null | ReturnType<typeof vi.fn>,
}));

const ajouterToast = vi.fn();
vi.mock('primevue/usetoast', () => ({
    useToast: () => ({ add: ajouterToast }),
}));

vi.mock('@/layouts/AppLayout.vue', async () => {
    const { defineComponent, h } = await import('vue');
    const enveloppe = defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    });

    return { default: enveloppe };
});
vi.mock('@/layouts/settings/Layout.vue', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('section', slots.default?.()),
        }),
    };
});

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, reactive } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        useForm: (donnees: Record<string, unknown>) => {
            const put = vi.fn();
            etat.put = put;
            const form: Record<string, unknown> & {
                errors: Record<string, string>;
            } = reactive({
                ...donnees,
                errors: {} as Record<string, string>,
                processing: false,
                put,
                data: () =>
                    Object.fromEntries(
                        Object.keys(donnees).map((cle) => [cle, form[cle]]),
                    ),
                clearErrors: (...champs: string[]) => {
                    for (const champ of champs) delete form.errors[champ];
                },
            });

            return form;
        },
    };
});

type Regle = {
    role_name: string;
    role_label: string;
    a_permission: boolean;
    valide: boolean;
    perimetre: 'son_agence' | 'agences_selectionnees' | 'toutes_agences';
    sites: string[];
    sans_limite: boolean;
    plafond: number | null;
};

const regle = (surcharges: Partial<Regle> = {}): Regle => ({
    role_name: 'responsable_agence',
    role_label: 'Responsable d’agence',
    a_permission: true,
    valide: false,
    perimetre: 'son_agence',
    sites: [],
    sans_limite: false,
    plafond: null,
    ...surcharges,
});

const monter = (regles = [regle()]) =>
    mount(SortiesStockParametrage, {
        props: {
            regles,
            sites: [
                { id: 's1', nom: 'Kaloum' },
                { id: 's2', nom: 'Matoto' },
            ],
        },
    });

const ligne = (wrapper: VueWrapper, role = 'responsable_agence') =>
    wrapper.find(`[data-testid="regle-${role}"]`);
const effet = (wrapper: VueWrapper, role?: string) =>
    ligne(wrapper, role).find('[data-testid="effet-regle"]').text();
const bouton = (wrapper: VueWrapper) =>
    wrapper.find('[data-testid="enregistrer-regles"]');

describe('Paramètres → Sorties de stock', () => {
    beforeEach(() => ajouterToast.mockReset());

    it('un rôle coché part sur ses agences de rattachement, jamais sur toutes les agences', async () => {
        const wrapper = monter();
        expect(effet(wrapper)).toBe('Ne valide aucune sortie.');

        await ligne(wrapper).find('input[type="checkbox"]').setValue(true);
        await ligne(wrapper).find('input[type="number"]').setValue('5000');

        expect(
            (ligne(wrapper).find('select').element as HTMLSelectElement).value,
        ).toBe('son_agence');
        expect(effet(wrapper)).toContain(
            'dans les agences de rattachement de chaque utilisateur',
        );
        expect(effet(wrapper)).toContain('y compris ses propres demandes');
    });

    it('« Toutes les agences » annonce qu’elle couvre aussi les agences sans rattachement', async () => {
        const wrapper = monter([regle({ valide: true, sans_limite: true })]);
        await ligne(wrapper).find('select').setValue('toutes_agences');

        expect(effet(wrapper)).toBe(
            'Valide sans limite de montant, dans toutes les agences, y compris ses propres demandes. Hors de ses agences de rattachement, il ne voit les sorties qu’avec le droit « consulter les données de toutes les agences ».',
        );
    });

    it('signale en orange une règle sans la permission de valider', () => {
        const wrapper = monter([
            regle({ valide: true, a_permission: false, sans_limite: true }),
        ]);

        const message = ligne(wrapper).find('[data-testid="effet-regle"]');
        expect(message.text()).toContain('ce réglage n’a pas d’effet');
        expect(message.classes()).toContain('text-amber-600');
    });

    it('garde « Enregistrer » désactivé tant que des agences choisies manquent', async () => {
        const wrapper = monter([regle({ valide: true, plafond: 5000 })]);
        expect(bouton(wrapper).attributes('disabled')).toBeUndefined();

        await ligne(wrapper).find('select').setValue('agences_selectionnees');
        expect(bouton(wrapper).attributes('disabled')).toBeDefined();
        expect(
            wrapper.find('[data-testid="regles-a-completer"]').text(),
        ).toContain('agences de « Responsable d’agence »');

        await ligne(wrapper)
            .find('input[type="checkbox"][value="s2"]')
            .setValue(true);
        expect(bouton(wrapper).attributes('disabled')).toBeUndefined();
        expect(effet(wrapper)).toContain('dans 1 agence choisie');
    });

    it('enregistre les règles et confirme par un message', async () => {
        const wrapper = monter([regle({ valide: true, plafond: 5000 })]);
        await bouton(wrapper).trigger('click');

        expect(etat.put).toHaveBeenCalledWith(
            '/settings/sorties-stock/validation',
            expect.any(Object),
        );
        (etat.put!.mock.calls[0][1] as Options).onSuccess?.();
        expect(ajouterToast).toHaveBeenCalledWith(
            expect.objectContaining({ severity: 'success' }),
        );
    });
});
