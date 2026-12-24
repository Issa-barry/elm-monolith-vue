import SortieForm from '@/pages/Stock/Sorties/Form.vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

const etat = vi.hoisted(() => ({
    formulaire: null as null | {
        errors: Record<string, string>;
        post: ReturnType<typeof vi.fn>;
    },
}));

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
        useForm: (donnees: Record<string, unknown>) => {
            const form: Record<string, unknown> & {
                errors: Record<string, string>;
            } = reactive({
                ...donnees,
                errors: {} as Record<string, string>,
                processing: false,
                post: vi.fn(),
                put: vi.fn(),
                transform: vi.fn(),
                data: () =>
                    Object.fromEntries(
                        Object.keys(donnees).map((cle) => [cle, form[cle]]),
                    ),
                clearErrors: (...champs: string[]) => {
                    for (const champ of champs) delete form.errors[champ];
                },
            });
            etat.formulaire = form as never;

            return form;
        },
    };
});
// PrimeVue exige son plugin : listes et champs texte sont remplacés par des composants factices.
vi.mock('primevue/select', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            name: 'ListeFactice',
            props: {
                modelValue: { type: String, default: null },
                options: { type: Array, default: () => [] },
                inputId: { type: String, default: '' },
                disabled: { type: Boolean, default: false },
                placeholder: { type: String, default: '' },
            },
            emits: ['update:modelValue'],
            setup: () => () => h('div'),
        }),
    };
});
vi.mock('primevue/inputtext', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            props: { modelValue: { type: String, default: null } },
            emits: ['update:modelValue'],
            setup:
                (props, { emit, attrs }) =>
                () =>
                    h('input', {
                        ...attrs,
                        value: props.modelValue,
                        onInput: (e: Event) =>
                            emit(
                                'update:modelValue',
                                (e.target as HTMLInputElement).value,
                            ),
                    }),
        }),
    };
});

const OPTIONS = {
    sites: [
        { value: 'matoto', label: 'Matoto' },
        { value: 'lambanyi', label: 'Lambanyi' },
    ],
    sites_beneficiaires: [{ value: 'cba', label: 'CBA' }],
    vehicules: [{ value: 'abarry', label: 'Abarry — AI3462' }],
    variantes: [
        {
            value: 'pneu',
            label: 'Pneu Michelin — 185/65 R15',
            reference: '100019',
            vehicule: true,
            interne: false,
        },
        {
            value: 'ramette',
            label: 'Ramette A4',
            reference: '100020',
            vehicule: false,
            interne: true,
        },
    ],
    disponibles: { pneu: { matoto: 100 }, ramette: { matoto: 5 } },
    motifs: [
        { value: 'remplacement_usure', label: 'Remplacement (usure)' },
        { value: 'autre', label: 'Autre' },
    ],
    destinations: [
        { value: 'vehicule', label: 'Véhicule' },
        { value: 'interne', label: 'Usage interne' },
    ],
};

type Page = VueWrapper;

const monter = () =>
    mount(SortieForm, { props: { sortie: null, options: OPTIONS } });
const liste = (page: Page, id: string) =>
    page
        .findAllComponents({ name: 'ListeFactice' })
        .find((l) => l.props('inputId') === id)!;
const choisir = async (page: Page, id: string, valeur: string) => {
    liste(page, id).vm.$emit('update:modelValue', valeur);
    await nextTick();
};
const bouton = (page: Page) => page.get('[data-testid="sortie-enregistrer"]');
const desactive = (page: Page) =>
    bouton(page).attributes('disabled') !== undefined;
const aCompleter = (page: Page) =>
    page.find('[data-testid="sortie-a-completer"]').text();
const produits = (page: Page) =>
    liste(page, 'ligne-variante-0').props('options') as {
        value: string;
        disponible: number;
        indisponible: boolean;
    }[];

async function remplir(page: Page) {
    await choisir(page, 'sortie-site', 'matoto');
    await choisir(page, 'sortie-vehicule', 'abarry');
    await choisir(page, 'sortie-motif', 'remplacement_usure');
    await choisir(page, 'ligne-variante-0', 'pneu');
}

describe('Nouvelle sortie de stock', () => {
    beforeEach(() => {
        etat.formulaire = null;
    });

    it('formulaire vide : bouton désactivé et ce qui manque est affiché', () => {
        const page = monter();

        expect(desactive(page)).toBe(true);
        expect(aCompleter(page)).toContain('site de sortie');
        expect(aCompleter(page)).toContain('véhicule');
        expect(aCompleter(page)).toContain('motif');
        expect(aCompleter(page)).toContain('produit de chaque ligne');
    });

    it('formulaire complet : bouton activé ; un champ retiré le désactive à nouveau', async () => {
        const page = monter();
        await remplir(page);

        expect(desactive(page)).toBe(false);
        expect(page.find('[data-testid="sortie-a-completer"]').exists()).toBe(
            false,
        );

        await choisir(page, 'sortie-motif', '');
        expect(desactive(page)).toBe(true);
        expect(aCompleter(page)).toBe('À compléter pour enregistrer : motif.');

        await choisir(page, 'sortie-motif', 'remplacement_usure');
        expect(desactive(page)).toBe(false);
    });

    it('valeurs invalides : quantité nulle, au-delà du disponible, date future, motif Autre sans précision', async () => {
        const page = monter();
        await remplir(page);
        const quantite = page.get('#ligne-qte-0');

        await quantite.setValue('0');
        expect(desactive(page)).toBe(true);
        expect(aCompleter(page)).toContain('au moins 1');

        await quantite.setValue('101');
        expect(desactive(page)).toBe(true);
        expect(page.get('[data-testid="quantite-depasse"]').text()).toBe(
            'Au plus 100 disponibles.',
        );

        await quantite.setValue('2');
        await page.get('#sortie-date').setValue('2999-01-01');
        expect(desactive(page)).toBe(true);
        expect(aCompleter(page)).toContain("date d'intervention");

        await page.get('#sortie-date').setValue('2026-12-01');
        await choisir(page, 'sortie-motif', 'autre');
        expect(aCompleter(page)).toContain('précision du motif');
        await page.get('#sortie-motif-precision').setValue('Pneu de secours');
        expect(desactive(page)).toBe(false);
    });

    it('usage interne : le site utilisateur est exigé à la place du véhicule', async () => {
        const page = monter();
        await choisir(page, 'sortie-site', 'matoto');
        await choisir(page, 'sortie-destination', 'interne');
        await choisir(page, 'sortie-motif', 'remplacement_usure');
        await choisir(page, 'ligne-variante-0', 'ramette');

        expect(aCompleter(page)).toBe(
            'À compléter pour enregistrer : site utilisateur.',
        );
        await choisir(page, 'sortie-site-beneficiaire', 'cba');
        expect(desactive(page)).toBe(false);
    });

    it('les produits dépendent du site : aucun sans site, grisés sans stock disponible', async () => {
        const page = monter();
        expect(liste(page, 'ligne-variante-0').props('disabled')).toBe(true);
        expect(produits(page)).toEqual([]);

        await choisir(page, 'sortie-site', 'matoto');
        expect(produits(page)).toMatchObject([
            { value: 'pneu', disponible: 100, indisponible: false },
        ]);

        await choisir(page, 'sortie-site', 'lambanyi');
        expect(produits(page)).toMatchObject([
            { value: 'pneu', disponible: 0, indisponible: true },
        ]);
        expect(page.get('[data-testid="aucun-stock-au-site"]').text()).toBe(
            'Aucun produit n’a de stock disponible à Lambanyi pour cette destination.',
        );
    });

    it('passer de Matoto à Lambanyi vide la ligne du pneu et désactive le bouton', async () => {
        const page = monter();
        await remplir(page);
        expect(desactive(page)).toBe(false);

        await choisir(page, 'sortie-site', 'lambanyi');

        expect(liste(page, 'ligne-variante-0').props('modelValue')).toBeNull();
        expect(desactive(page)).toBe(true);
    });

    it('la demande part avec une clé d’opération : la même pour un double envoi, une nouvelle si la saisie change', async () => {
        const page = monter();
        await remplir(page);
        const cle = (appel: number) =>
            etat.formulaire!.post.mock.calls[appel][1].headers[
                'Idempotency-Key'
            ];

        await page.get('form').trigger('submit');
        await page.get('form').trigger('submit');
        expect(etat.formulaire!.post.mock.calls[0][0]).toBe(
            '/backoffice/stock/sorties',
        );
        expect(cle(0)).toMatch(/^[0-9a-f-]{36}$/);
        expect(cle(1)).toBe(cle(0));

        await page.get('#ligne-qte-0').setValue('2');
        await page.get('form').trigger('submit');
        expect(cle(2)).not.toBe(cle(0));
    });

    it('un refus sans champ (demande validée entre-temps, clé refusée) est affiché près du bouton', async () => {
        const page = monter();
        const erreur = () =>
            page.find('[data-testid="sortie-erreur-generale"]');
        expect(erreur().exists()).toBe(false);

        etat.formulaire!.errors.sortie =
            'Seule une demande non validée peut être modifiée.';
        await nextTick();
        expect(erreur().text()).toBe(
            'Seule une demande non validée peut être modifiée.',
        );

        delete etat.formulaire!.errors.sortie;
        etat.formulaire!.errors.operation =
            'Cette opération a déjà servi pour une saisie différente : rechargez la page puis recommencez. Rien n’a été enregistré.';
        await nextTick();
        expect(erreur().text()).toContain('déjà servi');
    });

    it('une erreur du serveur disparaît dès que le champ est corrigé', async () => {
        const page = monter();
        await remplir(page);
        etat.formulaire!.errors['lignes.0.quantite'] =
            'Stock insuffisant à Matoto : 0 disponible, 2 demandés.';
        etat.formulaire!.errors.motif = 'Le motif est obligatoire.';
        await nextTick();
        expect(page.text()).toContain('Stock insuffisant à Matoto');

        await page.get('#ligne-qte-0').setValue('3');

        expect(page.text()).not.toContain('Stock insuffisant à Matoto');
        expect(etat.formulaire!.errors.motif).toBe('Le motif est obligatoire.');
    });
});
