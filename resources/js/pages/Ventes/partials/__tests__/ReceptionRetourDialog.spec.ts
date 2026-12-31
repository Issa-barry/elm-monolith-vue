/**
 * Fenêtre de réception d'un retour de livraison (ADR 0082) : reste à répartir, bouton désactivé
 * tant que la répartition n'est pas exacte (A14), justification de « Autre » obligatoire seulement
 * quand « Autre » est saisi (A13), mise de côté proposée seulement si la vente le permet.
 */
import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import ReceptionRetourDialog, {
    type RetourAReceptionner,
} from '../ReceptionRetourDialog.vue';

const envois = vi.hoisted(
    () => [] as { url: string; donnees: Record<string, unknown> }[],
);

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (initiales: Record<string, unknown>) => {
            let defauts = structuredClone(initiales);
            const form: Record<string, unknown> = reactive({
                ...structuredClone(initiales),
                errors: {} as Record<string, string>,
                processing: false,
                defaults: (d: Record<string, unknown>) => {
                    defauts = structuredClone(d);
                },
                reset: () => Object.assign(form, structuredClone(defauts)),
                clearErrors: () => {
                    form.errors = {};
                },
                data: () =>
                    Object.fromEntries(
                        Object.keys(initiales).map((cle) => [
                            cle,
                            JSON.parse(JSON.stringify(form[cle])),
                        ]),
                    ),
                transform: (
                    fn: (d: Record<string, unknown>) => Record<string, unknown>,
                ) => ({
                    post: (url: string) => {
                        envois.push({
                            url,
                            donnees: fn(
                                (form.data as () => Record<string, unknown>)(),
                            ),
                        });
                    },
                }),
            });

            return form;
        },
    };
});

const DialogStub = defineComponent({
    props: { visible: Boolean },
    setup:
        (props, { slots }) =>
        () =>
            props.visible
                ? h('div', { 'data-testid': 'dialog' }, [
                      slots.default?.(),
                      h('footer', slots.footer?.()),
                  ])
                : null,
});

const RETOUR: RetourAReceptionner = {
    id: 'r1',
    created_by: 'Agent Vente',
    created_at: '26/12/2026 10:00',
    livreur: 'Chauffeur Test',
    mise_de_cote_permise: false,
    lignes: [{ id: 'rl1', produit_nom: 'Eau 19L', quantite: 3 }],
};

function monter(retour: RetourAReceptionner = RETOUR) {
    return mount(ReceptionRetourDialog, {
        props: { visible: true, commandeId: 'c1', retour },
        global: { stubs: { Dialog: DialogStub, Textarea: true } },
    });
}

const bouton = (w: ReturnType<typeof monter>) =>
    w.get('[data-testid="reception-retour-valider"]');

async function saisir(
    w: ReturnType<typeof monter>,
    categorie: string,
    valeur: string,
    ligne = 0,
) {
    await w.get(`#reception-${ligne}-${categorie}`).setValue(valeur);
    await nextTick();
}

beforeEach(() => {
    envois.length = 0;
});

describe('ReceptionRetourDialog', () => {
    it('rien n’est prérempli : tout reste à répartir et le bouton est désactivé', () => {
        const w = monter();

        expect(w.get('[data-testid="reception-reste-0"]').text()).toBe(
            'reste à répartir : 3',
        );
        expect(bouton(w).attributes('disabled')).toBeDefined();
        expect(w.get('[data-testid="reception-a-completer"]').text()).toContain(
            '« Eau 19L » : 3 à répartir',
        );
    });

    it('s’active quand la répartition égale la quantité déclarée', async () => {
        const w = monter();
        await saisir(w, 'quantite_recue_saine', '2');
        await saisir(w, 'quantite_cassee', '1');

        expect(w.get('[data-testid="reception-reste-0"]').text()).toBe(
            'reste à répartir : 0',
        );
        expect(w.get('[data-testid="reception-entree-stock"]').text()).toBe(
            '2',
        );
        expect(w.find('[data-testid="reception-a-completer"]').exists()).toBe(
            false,
        );
        expect(bouton(w).attributes('disabled')).toBeUndefined();
    });

    it('reste désactivé quand la répartition dépasse la déclaration', async () => {
        const w = monter();
        await saisir(w, 'quantite_recue_saine', '4');

        expect(w.get('[data-testid="reception-reste-0"]').text()).toBe(
            '1 de trop',
        );
        expect(bouton(w).attributes('disabled')).toBeDefined();
    });

    it('reste désactivé pour une quantité négative ou décimale', async () => {
        const w = monter();
        await saisir(w, 'quantite_recue_saine', '4');
        await saisir(w, 'quantite_cassee', '-1');

        expect(bouton(w).attributes('disabled')).toBeDefined();
        expect(w.get('[data-testid="reception-a-completer"]').text()).toContain(
            'quantités entières positives',
        );
    });

    it('exige la justification de « Autre », avec son astérisque, seulement quand « Autre » est saisi', async () => {
        const w = monter();
        await saisir(w, 'quantite_recue_saine', '3');
        expect(w.find('#reception-0-justification').exists()).toBe(false);
        expect(champsObligatoiresSansIndicateur(w.element)).toEqual([]);
        expect(indicateursSansChampObligatoire(w.element)).toEqual([]);

        await saisir(w, 'quantite_recue_saine', '2');
        await saisir(w, 'quantite_autre', '1');

        const justification = w.get('#reception-0-justification');
        expect(justification.attributes('required')).toBeDefined();
        expect(champsObligatoiresSansIndicateur(w.element)).toEqual([]);
        expect(indicateursSansChampObligatoire(w.element)).toEqual([]);
        expect(bouton(w).attributes('disabled')).toBeDefined();

        await justification.setValue('Pack ouvert');
        expect(bouton(w).attributes('disabled')).toBeUndefined();
    });

    it('envoie la répartition à la route de réception du retour', async () => {
        const w = monter();
        await saisir(w, 'quantite_recue_saine', '1');
        await saisir(w, 'quantite_restee_client', '2');
        await bouton(w).trigger('click');

        expect(envois).toHaveLength(1);
        expect(envois[0].url).toBe(
            '/backoffice/ventes/c1/retours/r1/reception',
        );
        expect(envois[0].donnees).toMatchObject({
            commentaire: null,
            lignes: [
                {
                    id: 'rl1',
                    quantite_recue_saine: 1,
                    quantite_restee_client: 2,
                    quantite_autre: 0,
                    justification_autre: null,
                    quantite_mise_de_cote: 0,
                },
            ],
        });
    });

    it('ne propose la mise de côté que si la vente le permet', async () => {
        expect(monter().find('#reception-0-mise-de-cote').exists()).toBe(false);

        const w = monter({ ...RETOUR, mise_de_cote_permise: true });
        expect(w.find('#reception-0-mise-de-cote').exists()).toBe(true);
        expect(w.text()).toContain('Mettez cette marchandise à l’écart');
    });
});
