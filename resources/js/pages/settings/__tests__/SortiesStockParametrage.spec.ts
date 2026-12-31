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
    verrouille: boolean;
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
    verrouille: false,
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
        await ligne(wrapper)
            .find('[data-testid="plafond-regle"]')
            .setValue('5000');

        expect(
            (ligne(wrapper).find('select').element as HTMLSelectElement).value,
        ).toBe('son_agence');
        expect(effet(wrapper)).toContain(
            'dans les agences de rattachement de chaque utilisateur',
        );
        expect(effet(wrapper)).toContain('y compris ses propres demandes');
    });

    it('affiche le plafond avec les séparateurs de milliers et garde un nombre dans le formulaire', async () => {
        const wrapper = monter([regle({ valide: true, plafond: 1000000 })]);
        const champ = ligne(wrapper).find<HTMLInputElement>(
            '[data-testid="plafond-regle"]',
        );
        expect(champ.element.value).toBe('1 000 000');
        expect(ligne(wrapper).text()).toContain('GNF');

        await champ.setValue('2500000');
        expect(champ.element.value).toBe('2 500 000');
        // formatGNF du texte « 2 500 000 » donnerait « NaN GNF » : la règle porte bien un nombre.
        expect(effet(wrapper)).toContain('jusqu’à 2 500 000 GNF');
    });

    it('affiche la règle du super administrateur verrouillée, sans rien à décocher ni à régler', () => {
        const wrapper = monter([
            regle(),
            regle({
                role_name: 'super_admin',
                role_label: 'Super administrateur',
                verrouille: true,
                valide: true,
                perimetre: 'toutes_agences',
                sans_limite: true,
            }),
        ]);
        const superAdmin = ligne(wrapper, 'super_admin');

        expect(
            superAdmin.find('[data-testid="regle-verrouillee"]').exists(),
        ).toBe(true);
        expect(superAdmin.findAll('input')).toHaveLength(0);
        expect(superAdmin.find('select').exists()).toBe(false);
        expect(superAdmin.text()).toContain('Toutes les agences');
        expect(superAdmin.text()).toContain('Sans limite');
        expect(effet(wrapper, 'super_admin')).toContain('Règle fixe');
        expect(bouton(wrapper).attributes('disabled')).toBeUndefined();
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

    it('garde « Enregistrer » désactivé tant qu’un rôle coché n’a ni plafond ni « Sans limite »', async () => {
        const wrapper = monter();
        await ligne(wrapper).find('input[type="checkbox"]').setValue(true);

        expect(bouton(wrapper).attributes('disabled')).toBeDefined();
        expect(
            wrapper.find('[data-testid="regles-a-completer"]').text(),
        ).toContain('plafond de « Responsable d’agence » (ou Sans limite)');

        await ligne(wrapper)
            .find('[data-testid="plafond-regle"]')
            .setValue('5000');
        expect(bouton(wrapper).attributes('disabled')).toBeUndefined();

        await ligne(wrapper).find('[data-testid="plafond-regle"]').setValue('');
        expect(bouton(wrapper).attributes('disabled')).toBeDefined();

        await ligne(wrapper)
            .findAll('input[type="checkbox"]')
            .find((c) =>
                c.element.parentElement?.textContent?.includes('Sans limite'),
            )!
            .setValue(true);
        expect(bouton(wrapper).attributes('disabled')).toBeUndefined();
        expect(
            wrapper.find('[data-testid="regles-a-completer"]').exists(),
        ).toBe(false);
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
