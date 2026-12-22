/**
 * Standard A13 sur le rendu réel du formulaire de demande de sortie : listes et champs PrimeVue
 * réels, astérisque et `required` / `aria-required` de chaque champ obligatoire, champs
 * conditionnels et lignes de pièces compris.
 */
import SortieForm from '@/pages/Stock/Sorties/Form.vue';
import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import Select from 'primevue/select';
import { describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { template: '<span />' },
        Link: { template: '<a><slot /></a>' },
        useForm: (donnees: Record<string, unknown>) => {
            const form: Record<string, unknown> = reactive({
                ...donnees,
                errors: {},
                processing: false,
                clearErrors: vi.fn(),
                data: () =>
                    Object.fromEntries(
                        Object.keys(donnees).map((cle) => [cle, form[cle]]),
                    ),
            });

            return form;
        },
    };
});

// Le Select réel écoute l'orientation de l'écran ; jsdom ne fournit pas matchMedia.
window.matchMedia ??= ((requete: string) => ({
    matches: false,
    media: requete,
    onchange: null,
    addEventListener: () => {},
    removeEventListener: () => {},
    addListener: () => {},
    removeListener: () => {},
    dispatchEvent: () => false,
})) as typeof window.matchMedia;

const variante = (value: string) => ({
    value,
    label: value,
    reference: null,
    vehicule: true,
    interne: true,
});
const monter = () =>
    mount(SortieForm, {
        props: {
            sortie: null,
            options: {
                sites: [{ value: 'matoto', label: 'Matoto' }],
                sites_beneficiaires: [{ value: 'cba', label: 'CBA' }],
                vehicules: [{ value: 'abarry', label: 'Abarry' }],
                variantes: [variante('pneu'), variante('filtre')],
                disponibles: { pneu: { matoto: 5 }, filtre: { matoto: 5 } },
                motifs: [
                    { value: 'remplacement_usure', label: 'Remplacement' },
                    { value: 'autre', label: 'Autre' },
                ],
                destinations: [
                    { value: 'vehicule', label: 'Véhicule' },
                    { value: 'interne', label: 'Usage interne' },
                ],
            },
        },
        global: { plugins: [PrimeVue] },
    });

const choisir = async (page: VueWrapper, id: string, valeur: string) => {
    page.findAllComponents(Select)
        .find((s) => s.props('inputId') === id)!
        .vm.$emit('update:modelValue', valeur);
    await nextTick();
};
const obligatoires = (page: VueWrapper) =>
    page
        .findAll('[required], [aria-required="true"]')
        .map((champ) => champ.attributes('id'));
const verifier = (page: VueWrapper) => {
    expect(champsObligatoiresSansIndicateur(page.element)).toEqual([]);
    expect(indicateursSansChampObligatoire(page.element)).toEqual([]);
};
const libelleMasque = (page: VueWrapper, id: string) =>
    page.get(`label[for="${id}"]`).classes().includes('sm:sr-only');

describe('Demande de sortie : champs obligatoires', () => {
    it('chaque champ obligatoire a son astérisque, Produit et Quantité compris', () => {
        const page = monter();

        expect(obligatoires(page)).toEqual([
            'sortie-site',
            'sortie-date',
            'sortie-destination',
            'sortie-vehicule',
            'sortie-motif',
            'ligne-variante-0',
            'ligne-qte-0',
        ]);
        verifier(page);
    });

    it('les champs conditionnels suivent la destination et le motif', async () => {
        const page = monter();
        await choisir(page, 'sortie-destination', 'interne');
        await choisir(page, 'sortie-motif', 'autre');

        expect(obligatoires(page)).toContain('sortie-site-beneficiaire');
        expect(obligatoires(page)).toContain('sortie-motif-precision');
        expect(obligatoires(page)).not.toContain('sortie-vehicule');
        verifier(page);

        await choisir(page, 'sortie-motif', 'remplacement_usure');
        expect(obligatoires(page)).not.toContain('sortie-motif-precision');
        verifier(page);
    });

    it('plusieurs lignes : libellés visibles sur la première, réservés aux lecteurs d’écran ensuite', async () => {
        const page = monter();
        await choisir(page, 'sortie-site', 'matoto');
        await page
            .findAll('button')
            .find((b) => b.text().includes('Ajouter une ligne'))!
            .trigger('click');

        expect(obligatoires(page)).toContain('ligne-variante-1');
        expect(obligatoires(page)).toContain('ligne-qte-1');
        verifier(page);
        for (const champ of ['variante', 'qte', 'serie', 'repere']) {
            expect(libelleMasque(page, `ligne-${champ}-0`)).toBe(false);
            expect(libelleMasque(page, `ligne-${champ}-1`)).toBe(true);
        }
    });
});
