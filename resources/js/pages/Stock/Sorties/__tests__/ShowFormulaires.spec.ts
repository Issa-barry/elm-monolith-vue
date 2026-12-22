/**
 * Fenêtres Remettre, Annuler et Retour de la fiche d'une sortie : standards A13 (astérisque des
 * champs obligatoires) et A14 (bouton désactivé tant que la saisie est incomplète). Champs réels,
 * seule la fenêtre est remplacée pour éviter la téléportation.
 */
import SortieShow from '@/pages/Stock/Sorties/Show.vue';
import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import Select from 'primevue/select';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

interface FormulaireSimule {
    cles: string[];
    envoi: ReturnType<typeof vi.fn>;
    form: { errors: Record<string, string>; processing: boolean };
}
const formulaires = vi.hoisted(() => [] as FormulaireSimule[]);

vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { template: '<span />' },
        Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
        router: { patch: vi.fn() },
        useForm: (donnees: Record<string, unknown>) => {
            const envoi = vi.fn();
            const form: Record<string, unknown> = reactive({
                ...donnees,
                errors: {} as Record<string, string>,
                processing: false,
                post: envoi,
                patch: envoi,
                reset: () => Object.assign(form, donnees),
                clearErrors: (...champs: string[]) => {
                    const erreurs = form.errors as Record<string, string>;
                    for (const c of champs.length
                        ? champs
                        : Object.keys(erreurs))
                        delete erreurs[c];
                },
                data: () =>
                    Object.fromEntries(
                        Object.keys(donnees).map((cle) => [cle, form[cle]]),
                    ),
            });
            formulaires.push({
                cles: Object.keys(donnees),
                envoi,
                form: form as unknown as FormulaireSimule['form'],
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

const ligne = (id: string, retournable: number) => ({
    id,
    libelle: `Pièce ${id}`,
    reference: null,
    quantite: 3,
    qte_retournee: 0,
    retournable,
    numero_serie: null,
    repere: null,
    categorie_nom: null,
    valeur_unitaire: 1000,
    montant: 3000,
    disponible: null,
});

const DEMAIN = '2999-01-01';

const ouvrir = async (
    action: 'remettre' | 'annuler' | 'retour',
    lignes = [ligne('l1', 2)],
) => {
    const page = mount(SortieShow, {
        props: {
            sortie: {
                id: 's1',
                numero: 'BS-191226-001',
                statut: 'validee',
                statut_label: 'Validée',
                date_intervention: '19/12/2026',
                date_remise: null,
                site_nom: 'Matoto',
                destination: 'vehicule',
                destination_label: 'Véhicule',
                beneficiaire: 'Abarry — AA1176',
                proprietaire_nom: null,
                motif_label: 'Remplacement (usure)',
                observations: null,
                imputation_label: null,
                retenue_label: null,
                montant: 3000,
                montant_estime: 3000,
                montant_estime_partiel: false,
                regle_validation: null,
                journal: [],
                historique: [],
                lignes,
                retours: [],
                actions: {
                    modifier: false,
                    valider: false,
                    motif_non_validable: null,
                    remettre: action === 'remettre',
                    annuler: action === 'annuler',
                    retour: action === 'retour',
                },
            },
        },
        global: {
            plugins: [PrimeVue],
            stubs: {
                Dialog: {
                    props: ['visible'],
                    template:
                        '<div v-if="visible" data-testid="fenetre"><slot /><slot name="footer" /></div>',
                },
            },
        },
    });
    await page.get(`[data-testid="action-${action}"]`).trigger('click');

    return page;
};

const bouton = (page: VueWrapper) =>
    page.get('[data-testid="fenetre"]').findAll('button').at(-1)!;
const estDesactive = (page: VueWrapper) =>
    bouton(page).attributes('disabled') !== undefined;
const manque = (page: VueWrapper, action: string) => {
    const texte = page.find(`[data-testid="${action}-a-completer"]`);

    return texte.exists() ? texte.text() : null;
};
const formulaire = (cle: string) =>
    formulaires.find((f) => f.cles.includes(cle))!;

describe('Fenêtres de la fiche d’une sortie : champs obligatoires et bouton', () => {
    beforeEach(() => (formulaires.length = 0));

    it.each([
        ['remettre', 1],
        ['annuler', 1],
        ['retour', 4],
    ] as const)(
        '%s : chaque champ obligatoire porte son astérisque',
        async (action, nombre) => {
            const fenetre = (await ouvrir(action)).get(
                '[data-testid="fenetre"]',
            ).element;

            expect(
                fenetre.querySelectorAll('[required], [aria-required="true"]'),
            ).toHaveLength(nombre);
            expect(champsObligatoiresSansIndicateur(fenetre)).toEqual([]);
            expect(indicateursSansChampObligatoire(fenetre)).toEqual([]);
        },
    );

    it('Remettre : prêt avec la date du jour, désactivé sans date ou avec une date future', async () => {
        const page = await ouvrir('remettre');
        const date = page.get('#date-remise');
        expect(estDesactive(page)).toBe(false);
        expect(manque(page, 'remettre')).toBeNull();

        for (const invalide of ['', DEMAIN]) {
            await date.setValue(invalide);
            expect(estDesactive(page)).toBe(true);
            expect(manque(page, 'remettre')).toContain('date de remise');
            await bouton(page).trigger('click');
        }
        expect(formulaire('date_remise').envoi).not.toHaveBeenCalled();

        await date.setValue('2026-12-01');
        await bouton(page).trigger('click');
        expect(formulaire('date_remise').envoi).toHaveBeenCalledTimes(1);
    });

    it('Annuler : désactivé sans motif, avec des espaces seuls ou au-delà de 500 caractères', async () => {
        const page = await ouvrir('annuler');
        const motif = page.get('#motif-annulation');

        for (const invalide of ['', '   ', 'a'.repeat(501)]) {
            await motif.setValue(invalide);
            expect(estDesactive(page)).toBe(true);
            expect(manque(page, 'annuler')).toContain('motif d’annulation');
        }

        await motif.setValue('a'.repeat(500));
        expect(estDesactive(page)).toBe(false);
        expect(manque(page, 'annuler')).toBeNull();
    });

    it('Retour : désactivé tant que pièce, quantité, date et motif ne sont pas valides', async () => {
        const page = await ouvrir('retour', [ligne('l1', 2), ligne('l2', 1)]);
        expect(estDesactive(page)).toBe(true);
        expect(manque(page, 'retour')).toBe('À compléter : pièce, motif.');

        page.getComponent(Select).vm.$emit('update:modelValue', 'l1');
        await page.get('#retour-motif').setValue('Pièce non montée');
        expect(estDesactive(page)).toBe(false);
        expect(manque(page, 'retour')).toBeNull();

        const quantite = page.get('#retour-quantite');
        for (const [saisie, message] of [
            ['', 'quantité (au moins 1)'],
            ['0', 'quantité (au moins 1)'],
            ['1.5', 'quantité (au moins 1)'],
            ['3', 'quantité (2 au plus)'],
        ]) {
            await quantite.setValue(saisie);
            expect(estDesactive(page)).toBe(true);
            expect(manque(page, 'retour')).toContain(message);
        }

        await quantite.setValue('2');
        expect(estDesactive(page)).toBe(false);

        await page.get('#retour-date').setValue(DEMAIN);
        expect(estDesactive(page)).toBe(true);
        await page.get('#retour-date').setValue('2026-12-01');
        expect(estDesactive(page)).toBe(false);
    });

    it('un refus du serveur disparaît dès que le champ est modifié', async () => {
        const page = await ouvrir('annuler');
        await page.get('#motif-annulation').setValue('Erreur');
        const { form } = formulaire('motif');
        form.errors.motif = 'Motif refusé.';
        await nextTick();
        expect(page.text()).toContain('Motif refusé.');

        await page.get('#motif-annulation').setValue('Pièce trouvée ailleurs');
        expect(page.text()).not.toContain('Motif refusé.');
    });

    it('le bouton reste verrouillé pendant l’envoi d’une saisie valide', async () => {
        const page = await ouvrir('annuler');
        await page.get('#motif-annulation').setValue('Erreur');
        formulaire('motif').form.processing = true;
        await nextTick();

        expect(estDesactive(page)).toBe(true);
    });
});
