import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import EcartsARegulariser, {
    type PartARegulariser,
    type Regularisations,
} from '../EcartsARegulariser.vue';

vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));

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

function part(surcharge: Partial<PartARegulariser> = {}): PartARegulariser {
    return {
        id: 'p1',
        produit: 'Bidon 19L',
        motif: 'excedent_constate',
        motif_label: 'Excédent constaté',
        quantite: 4,
        quantite_en_attente: 4,
        commentaire: 'Bidons en trop',
        statut: 'en_attente',
        statut_label: 'En attente',
        constate_par: 'Awa Camara',
        constate_at: '18/12/2026 09:30',
        vehicule: 'Camion 2',
        equipe_livraison_id: null,
        decisions_possibles: [
            {
                value: 'provenance_source_confirmee',
                label: 'Provenance du site source confirmée',
                commentaire_obligatoire: false,
            },
            {
                value: 'provenance_inconnue',
                label: 'Provenance inconnue',
                commentaire_obligatoire: true,
            },
        ],
        decisions: [],
        ...surcharge,
    };
}

function monter(regularisations: Partial<Regularisations> = {}) {
    return mount(EcartsARegulariser, {
        props: {
            transfertId: 't1',
            siteSourceNom: 'Kouria',
            siteDestinationNom: 'Sonfonia',
            regularisations: {
                parts: [part()],
                raison_decision_impossible: null,
                raison_invalidation_impossible: null,
                ...regularisations,
            },
        },
        global: {
            stubs: {
                Dialog: DialogStub,
                InputNumber: true,
                Textarea: true,
                StatusDot: true,
            },
        },
    });
}

type Vm = {
    decision: string | null;
    quantite: number | null;
    commentaire: string;
    motifCompensation: string;
    peutDecider: boolean;
};

describe('EcartsARegulariser', () => {
    beforeEach(() => vi.mocked(router.post).mockClear());

    it('liste les écarts, leur attente et le constat', () => {
        const wrapper = monter();

        expect(wrapper.text()).toContain('Écarts à régulariser');
        expect(wrapper.text()).toContain('4 en attente');
        expect(wrapper.text()).toContain('Bidon 19L · Excédent constaté');
        expect(wrapper.text()).toContain('constaté par Awa Camara');
    });

    it('envoie la décision avec la quantité vue, commentaire exigé pour la provenance inconnue', async () => {
        const wrapper = monter();
        await wrapper.find('[data-testid="regulariser-p1"]').trigger('click');
        const vm = wrapper.vm as unknown as Vm;

        expect(wrapper.text()).toContain(
            'Sortie de 4 à Kouria et entrée de 4 à Sonfonia.',
        );

        vm.decision = 'provenance_inconnue';
        vm.quantite = 3;
        await nextTick();
        expect(vm.peutDecider).toBe(false);

        vm.commentaire = 'Origine non retrouvée';
        await nextTick();
        expect(vm.peutDecider).toBe(true);

        await wrapper
            .find('[data-testid="regularisation-valider"]')
            .trigger('click');

        expect(router.post).toHaveBeenCalledWith(
            '/backoffice/logistique/t1/ecarts/p1/regularisations',
            {
                decision: 'provenance_inconnue',
                quantite: 3,
                commentaire: 'Origine non retrouvée',
                en_attente: 4,
            },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('refuse une quantité au-delà de l’attente', async () => {
        const wrapper = monter();
        await wrapper.find('[data-testid="regulariser-p1"]').trigger('click');
        const vm = wrapper.vm as unknown as Vm;

        vm.decision = 'provenance_source_confirmee';
        vm.quantite = 5;
        await nextTick();

        expect(vm.peutDecider).toBe(false);
    });

    it('n’affiche ni « Régulariser » ni « Compenser » sans droit', () => {
        const wrapper = monter({
            parts: [
                part({
                    decisions_possibles: [],
                    decisions: [
                        {
                            id: 'd1',
                            decision: 'provenance_inconnue',
                            decision_label: 'Provenance inconnue',
                            quantite: 1,
                            commentaire: null,
                            auteur: 'Admin',
                            decide_at: '18/12/2026 10:00',
                            compensee: false,
                            compensee_at: null,
                            compensation_motif: null,
                            compensation_auteur: null,
                            peut_compenser: false,
                        },
                    ],
                }),
            ],
        });

        expect(wrapper.find('[data-testid="regulariser-p1"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-testid="compenser-d1"]').exists()).toBe(
            false,
        );
    });

    it('compense une décision avec un motif obligatoire et affiche la compensation', async () => {
        const decision = {
            id: 'd1',
            decision: 'retour_site_source',
            decision_label: 'Retour au site source',
            quantite: 3,
            commentaire: null,
            auteur: 'Admin',
            decide_at: '18/12/2026 10:00',
            compensee: false,
            compensee_at: null,
            compensation_motif: null,
            compensation_auteur: null,
            peut_compenser: true,
        };
        const wrapper = monter({
            parts: [
                part({ quantite_en_attente: 1, decisions: [decision] }),
                part({
                    id: 'p2',
                    decisions: [
                        {
                            ...decision,
                            id: 'd0',
                            compensee: true,
                            compensee_at: '18/12/2026 11:00',
                            compensation_motif: 'Saisi par erreur',
                            compensation_auteur: 'Chef',
                            peut_compenser: false,
                        },
                    ],
                }),
            ],
        });
        expect(wrapper.text()).toContain(
            'Compensée le 18/12/2026 11:00 par Chef : « Saisi par erreur »',
        );

        await wrapper.find('[data-testid="compenser-d1"]').trigger('click');
        expect(wrapper.text()).toContain('Sortie de 3 à Kouria.');
        const valider = wrapper.find('[data-testid="compensation-valider"]');
        expect(valider.attributes('disabled')).toBeDefined();

        (wrapper.vm as unknown as Vm).motifCompensation =
            'Retour saisi deux fois';
        await nextTick();
        await valider.trigger('click');

        expect(router.post).toHaveBeenCalledWith(
            '/backoffice/logistique/t1/regularisations/d1/compensation',
            { motif: 'Retour saisi deux fois' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('explique pourquoi aucune décision n’est encore possible', () => {
        const wrapper = monter({
            raison_decision_impossible:
                'La réception doit d’abord être approuvée.',
        });

        expect(
            wrapper.find('[data-testid="regularisation-fermee"]').text(),
        ).toContain('approuvée');
    });
});
