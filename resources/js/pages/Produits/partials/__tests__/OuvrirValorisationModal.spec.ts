import OuvrirValorisationModal from '@/pages/Produits/partials/OuvrirValorisationModal.vue';
import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, reactive } from 'vue';

const envoi = vi.hoisted(() => ({
    post: vi.fn(),
    errors: {} as Record<string, string>,
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            data: () => ({}),
            errors: envoi.errors,
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            post: envoi.post,
        }),
}));

const Dialog = defineComponent({
    props: ['visible', 'header'],
    template:
        '<div v-if="visible"><h2>{{ header }}</h2><slot /><slot name="footer" /></div>',
});
const InputText = defineComponent({
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template:
        '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
});
const Textarea = defineComponent({
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template:
        '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
});

const ETAT = {
    sites: [
        { site_id: 's1', site_nom: 'Dépôt central', quantite: 8 },
        { site_id: 's2', site_nom: 'Matoto', quantite: 2 },
    ],
    quantite_sites: 10,
    quantite_transit: 2,
    quantite: 12,
};

const monter = (etat = ETAT) =>
    mount(OuvrirValorisationModal, {
        props: {
            visible: true,
            produitId: 'p1',
            produitNom: 'Pneu R14',
            varianteId: 'v1',
            varianteLibelle: '',
            etat,
        },
        global: { stubs: { Dialog, InputText, Textarea } },
    });

async function remplir(w: ReturnType<typeof monter>) {
    await w.find('#valorisation-cump').setValue('450000');
    await w.find('#valorisation-motif').setValue('Inventaire initial');
}

describe('OuvrirValorisationModal', () => {
    beforeEach(() => {
        envoi.post.mockReset();
        for (const cle of Object.keys(envoi.errors)) delete envoi.errors[cle];
    });

    it('affiche les quantités par site, le transit et la quantité valorisée', () => {
        const w = monter();
        const texte = w.find('[data-testid="valorisation-quantites"]').text();

        expect(texte).toContain('Dépôt central');
        expect(texte).toContain('En transit');
        expect(
            w.find('[data-testid="valorisation-quantite-totale"]').text(),
        ).toBe('12');
    });

    it('ne permet l’envoi qu’avec un coût et un motif, sans exiger de justificatif', async () => {
        const w = monter();
        const bouton = w.find('[data-testid="valorisation-submit"]');
        expect(bouton.attributes('disabled')).toBeDefined();

        expect(w.find('[data-testid="valorisation-a-completer"]').text()).toBe(
            'À compléter : coût unitaire, motif.',
        );

        await w.find('#valorisation-motif').setValue('Inventaire initial');
        await w.find('#valorisation-cump').setValue('0');
        expect(bouton.attributes('disabled')).toBeDefined();

        await remplir(w);
        await nextTick();

        expect(bouton.attributes('disabled')).toBeUndefined();
        expect(
            w.find('[data-testid="valorisation-a-completer"]').exists(),
        ).toBe(false);
        expect(w.find('[data-testid="valorisation-apercu"]').text()).toContain(
            '5 400 000 GNF',
        );
    });

    it('formate le coût pendant la frappe et envoie un nombre', async () => {
        const w = monter();
        await remplir(w);

        const champ = w.find('#valorisation-cump').element as HTMLInputElement;
        expect(champ.value).toBe('450 000');

        await w.find('[data-testid="valorisation-submit"]').trigger('click');
        const form = envoi.post.mock.contexts[0] as { cump: number };
        expect(form.cump).toBe(450000);
    });

    it('marque d’un astérisque les seuls champs obligatoires', () => {
        const w = monter();

        expect(champsObligatoiresSansIndicateur(w.element)).toEqual([]);
        expect(indicateursSansChampObligatoire(w.element)).toEqual([]);
        expect(
            w.find('#valorisation-justificatif').attributes('required'),
        ).toBeUndefined();
    });

    it('renvoie la quantité affichée pour qu’elle soit recomptée par le serveur', async () => {
        const w = monter();
        await remplir(w);
        await w.find('[data-testid="valorisation-submit"]').trigger('click');

        expect(envoi.post).toHaveBeenCalledWith(
            '/backoffice/produits/p1/variantes/v1/ouvrir-valorisation',
            expect.anything(),
        );
        const form = envoi.post.mock.contexts[0] as {
            quantite_attendue: number;
        };
        expect(form.quantite_attendue).toBe(12);
    });

    it('bloque l’ouverture d’un stock négatif', async () => {
        const w = monter({ ...ETAT, quantite: -3 });
        await remplir(w);

        expect(w.find('[data-testid="valorisation-negatif"]').exists()).toBe(
            true,
        );
        expect(
            w
                .find('[data-testid="valorisation-submit"]')
                .attributes('disabled'),
        ).toBeDefined();
    });

    it('affiche le refus du serveur quand les quantités ont changé', async () => {
        envoi.errors.quantite_attendue = 'Le stock a changé depuis l’affichage';
        const w = monter();

        expect(w.find('[data-testid="valorisation-erreur"]').text()).toContain(
            'Le stock a changé',
        );
    });
});
