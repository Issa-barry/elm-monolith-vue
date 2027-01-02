/**
 * Fenêtre de déclaration d'un retour de livraison (ADR 0082) : libellés de la déclaration,
 * astérisques des champs obligatoires (A13) et bouton désactivé tant que la saisie est incomplète,
 * ce qui manque affiché à côté (A14).
 */
import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import RetourDialog from '../RetourDialog.vue';

vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));

const DialogStub = defineComponent({
    props: { visible: Boolean, header: String },
    setup:
        (props, { slots }) =>
        () =>
            props.visible
                ? h('div', { 'data-testid': 'dialog' }, [
                      h('h2', props.header),
                      slots.default?.(),
                      h('footer', slots.footer?.()),
                  ])
                : null,
});

// Le Select réel n'est pas nécessaire : seul son attribut d'accessibilité est vérifié.
const SelectStub = defineComponent({
    props: { inputId: String, pt: Object },
    setup: (props) => () =>
        h('span', {
            id: props.inputId,
            role: 'combobox',
            tabindex: 0,
            ...(props.pt as { label?: Record<string, string> })?.label,
        }),
});

function monter() {
    return mount(RetourDialog, {
        props: {
            visible: true,
            commandeId: 'c1',
            lignes: [
                {
                    id: 'l1',
                    produit_nom: 'Eau 19L',
                    quantite_chargee: 10,
                    quantite_retournee: 0,
                    quantite_retournable: 10,
                    prix_unitaire: 2000,
                },
            ],
            motifs: [
                { value: 'client_refus', label: 'Le client a refusé' },
                { value: 'autre', label: 'Autre' },
            ],
            montantFacture: 20000,
        },
        global: {
            stubs: {
                Dialog: DialogStub,
                Select: SelectStub,
                InputNumber: true,
                Textarea: {
                    props: ['required'],
                    template:
                        '<textarea id="retour-commentaire" :required="required" />',
                },
            },
        },
    });
}

const bouton = (w: ReturnType<typeof monter>) =>
    w.findAll('button').find((b) => b.text().includes('Déclarer le retour'))!;

beforeEach(() => vi.mocked(router.post).mockReset());

describe('RetourDialog', () => {
    it('parle de déclaration et annonce la réception à l’agence', () => {
        const w = monter();

        expect(w.get('h2').text()).toBe('Déclarer un retour de livraison');
        expect(w.text()).toContain(
            'La marchandise n’entre en stock qu’à sa réception',
        );
        expect(bouton(w)).toBeDefined();
    });

    it('bouton désactivé et ce qui manque affiché tant que la saisie est vide', () => {
        const w = monter();

        expect(bouton(w).attributes('disabled')).toBeDefined();
        expect(w.get('[data-testid="retour-a-completer"]').text()).toBe(
            'À compléter : au moins une quantité, motif.',
        );
    });

    it('le motif obligatoire porte son astérisque, le commentaire seulement pour « Autre »', async () => {
        const w = monter();
        expect(w.get('#retour-motif').attributes('aria-required')).toBe('true');
        expect(champsObligatoiresSansIndicateur(w.element)).toEqual([]);
        expect(indicateursSansChampObligatoire(w.element)).toEqual([]);
        expect(
            w.get('#retour-commentaire').attributes('required'),
        ).toBeUndefined();

        (w.vm as unknown as { motif: string }).motif = 'autre';
        await nextTick();

        expect(
            w.get('#retour-commentaire').attributes('required'),
        ).toBeDefined();
        expect(champsObligatoiresSansIndicateur(w.element)).toEqual([]);
        expect(indicateursSansChampObligatoire(w.element)).toEqual([]);
    });
});
