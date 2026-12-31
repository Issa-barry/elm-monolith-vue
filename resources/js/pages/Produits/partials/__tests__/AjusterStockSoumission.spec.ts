/**
 * Fenêtre « Ajuster le stock » : bouton de soumission (standards A14) et astérisques (A13), sur
 * les champs PrimeVue réels (seul le Dialog est remplacé). Recette du 31/12/2026 (AJ-01, AJ-02) :
 * une diminution au-delà du stock du site laissait le bouton actif, et le refus du serveur restait
 * affiché après correction de la quantité.
 */
import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import Dropdown from 'primevue/dropdown';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import AjusterStockModal from '../AjusterStockModal.vue';

const formulaires: Record<string, unknown>[] = [];

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (initiales: Record<string, unknown>) => {
            const champs = Object.keys(initiales);
            const form: Record<string, unknown> = reactive({
                ...structuredClone(initiales),
                errors: {} as Record<string, string>,
                processing: false,
                data: () => Object.fromEntries(champs.map((c) => [c, form[c]])),
                reset: () => Object.assign(form, structuredClone(initiales)),
                clearErrors: (...noms: string[]) => {
                    const erreurs = form.errors as Record<string, string>;
                    if (noms.length === 0) form.errors = {};
                    else noms.forEach((nom) => delete erreurs[nom]);
                },
                post: vi.fn(),
            });
            formulaires.push(form);

            return form;
        },
    };
});

// Le Dropdown réel écoute l'orientation de l'écran ; jsdom ne fournit pas matchMedia.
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

const DialogStub = defineComponent({
    props: { visible: Boolean },
    setup:
        (props, { slots }) =>
        () =>
            props.visible
                ? h('div', [slots.default?.(), h('footer', slots.footer?.())])
                : null,
});

const PNEU = {
    id: 'p1',
    nom: 'Pneu Michelin',
    sku: '100019',
    qte_stock: 101,
    stocks_par_site: [
        { site_id: 's1', site_code: '001', site_nom: 'Matoto', qte_stock: 101 },
        { site_id: 's2', site_code: '002', site_nom: 'Cba', qte_stock: 0 },
    ],
    diminution_inventaire_seulement: true,
};

const MATOTO = { id: 's1', nom: 'Matoto', code: '001' };
const CBA = { id: 's2', nom: 'Cba', code: '002' };

function monter(sitesAutorises = [MATOTO]) {
    const wrapper = mount(AjusterStockModal, {
        props: {
            visible: true,
            produit: PNEU,
            sitesAutorises,
            canAugmenter: true,
            canDiminuer: true,
        },
        global: { plugins: [PrimeVue], stubs: { Dialog: DialogStub } },
    });

    return { wrapper, form: formulaires[formulaires.length - 1] };
}

type Monte = ReturnType<typeof monter>['wrapper'];

const bouton = (w: Monte) => w.find('[data-testid="stock-submit-button"]');
const aCompleter = (w: Monte) => w.find('[data-testid="ajuster-a-completer"]');

async function choisirMotif(w: Monte, motif: string) {
    const listes = w.findAllComponents(Dropdown);
    listes[listes.length - 1].vm.$emit('update:modelValue', motif);
    await nextTick();
}

describe('AjusterStockModal — bouton de soumission (A14)', () => {
    it('reste désactivé sur une fenêtre vide et dit ce qui manque', () => {
        const { wrapper } = monter([MATOTO, CBA]);

        expect(bouton(wrapper).attributes('disabled')).toBeDefined();
        expect(aCompleter(wrapper).text()).toBe(
            'À compléter pour valider : site, quantité, motif.',
        );
    });

    it('reste désactivé quand la diminution dépasse le stock du site (AJ-01)', async () => {
        const { wrapper } = monter();
        await wrapper.find('#ajuster-diminuer').setValue('102');
        await choisirMotif(wrapper, 'perte');

        expect(wrapper.find('[data-testid="stock-preview"]').text()).toContain(
            '-1',
        );
        expect(bouton(wrapper).attributes('disabled')).toBeDefined();
        expect(
            wrapper.find('[data-testid="ajuster-diminuer-depasse"]').text(),
        ).toBe('Au plus 101 : le stock physique de ce site.');
        expect(aCompleter(wrapper).text()).toContain(
            'quantité à diminuer au plus égale au stock du site (101)',
        );
    });

    it("s'active dès que la quantité est corrigée", async () => {
        const { wrapper } = monter();
        await wrapper.find('#ajuster-diminuer').setValue('102');
        await choisirMotif(wrapper, 'perte');
        await wrapper.find('#ajuster-diminuer').setValue('101');

        expect(bouton(wrapper).attributes('disabled')).toBeUndefined();
        expect(aCompleter(wrapper).exists()).toBe(false);
        expect(
            wrapper.find('[data-testid="ajuster-diminuer-depasse"]').exists(),
        ).toBe(false);
    });

    it('signale une quantité négative ou décimale au lieu de l’ignorer', async () => {
        const { wrapper } = monter();

        for (const saisie of ['-1', '1.5']) {
            await wrapper.find('#ajuster-diminuer').setValue(saisie);
            expect(
                wrapper
                    .find('[data-testid="ajuster-diminuer-invalide"]')
                    .text(),
            ).toBe('Saisissez un nombre entier, au moins 1.');
            expect(aCompleter(wrapper).text()).toContain(
                'quantité en nombre entier, au moins 1',
            );
            expect(bouton(wrapper).attributes('disabled')).toBeDefined();
        }

        await wrapper.find('#ajuster-diminuer').setValue('2');
        expect(
            wrapper.find('[data-testid="ajuster-diminuer-invalide"]').exists(),
        ).toBe(false);
    });

    it('efface le refus du serveur dès que la quantité change (AJ-02)', async () => {
        const { wrapper, form } = monter();
        await wrapper.find('#ajuster-diminuer').setValue('50');
        await choisirMotif(wrapper, 'perte');
        const refus =
            'La quantité à retirer (50) est supérieure au stock disponible sur ce site (40).';
        form.errors = { diminuer: refus };
        await nextTick();
        expect(wrapper.text()).toContain(refus);

        await wrapper.find('#ajuster-diminuer').setValue('40');

        expect(wrapper.text()).not.toContain(refus);
        expect(bouton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('exige la précision du motif « Autre »', async () => {
        const { wrapper } = monter();
        await wrapper.find('#ajuster-augmenter').setValue('3');
        await choisirMotif(wrapper, 'autre');

        expect(aCompleter(wrapper).text()).toBe(
            'À compléter pour valider : précision du motif.',
        );
        await wrapper.find('#ajuster-motif-detail').setValue('Inventaire');
        expect(bouton(wrapper).attributes('disabled')).toBeUndefined();
    });
});

describe('AjusterStockModal — astérisques (A13)', () => {
    it('chaque champ obligatoire a son astérisque, et aucun astérisque de trop', async () => {
        const { wrapper } = monter([MATOTO, CBA]);
        // Site, date et motif portent l'information pour les lecteurs d'écran.
        expect(
            wrapper.findAll('[required], [aria-required="true"]'),
        ).toHaveLength(3);
        expect(champsObligatoiresSansIndicateur(wrapper.element)).toEqual([]);
        expect(indicateursSansChampObligatoire(wrapper.element)).toEqual([]);

        // Précision du motif : n'apparaît, avec son astérisque, qu'avec « Autre ».
        await wrapper.find('#ajuster-augmenter').setValue('3');
        await choisirMotif(wrapper, 'autre');
        expect(
            wrapper
                .find(
                    'label[for="ajuster-motif-detail"] [data-indicateur-obligatoire]',
                )
                .exists(),
        ).toBe(true);
        expect(champsObligatoiresSansIndicateur(wrapper.element)).toEqual([]);
        expect(indicateursSansChampObligatoire(wrapper.element)).toEqual([]);
    });

    it('site verrouillé (un seul site) : pas d’astérisque, rien à saisir', () => {
        const { wrapper } = monter();

        expect(
            wrapper
                .find('label[for="ajuster-site"] [data-indicateur-obligatoire]')
                .exists(),
        ).toBe(false);
        expect(indicateursSansChampObligatoire(wrapper.element)).toEqual([]);
    });
});
