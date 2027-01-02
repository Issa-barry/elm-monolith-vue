import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import EcartsARegulariser, {
    type ApercuCompensation,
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
    // Révision du 20/12/2026 : surplus saisi dans le reçu, traitement proposé à la réception.
    const decisionRetour = {
        id: 'd2',
        decision: 'retour_surplus',
        decision_label: 'Surplus retourné au site source',
        quantite: 2,
        commentaire: null,
        auteur: 'Admin',
        decide_at: '20/12/2026 10:00',
        compensee: false,
        compensee_at: null,
        compensation_motif: null,
        compensation_auteur: null,
        peut_compenser: false,
        arrivee_confirmee_at: null,
        peut_confirmer_arrivee: true,
    };
    const surplusRetourne = part({
        motif: 'erreur_chargement',
        motif_label: 'Erreur de chargement',
        quantite: 2,
        quantite_en_attente: 0,
        statut: 'retour_en_cours',
        statut_label: 'Retour en cours',
        est_excedent: true,
        traitement_propose: 'retourner',
        traitement_propose_label: 'Retourner au site source',
        traitement_propose_commentaire: null,
        decisions_possibles: [],
        decisions: [decisionRetour],
    });

    it('montre un surplus, le traitement proposé et l’arrivée à confirmer', () => {
        const wrapper = monter({ parts: [surplusRetourne] });

        expect(wrapper.text()).toContain(
            'Bidon 19L · Surplus · Erreur de chargement',
        );
        expect(wrapper.find('[data-testid="proposition-p1"]').text()).toContain(
            'Proposé à la réception : Retourner au site source',
        );
        expect(wrapper.text()).toContain('Arrivée au site source à confirmer');
    });

    it('confirme l’arrivée du surplus retourné, une seule fois malgré un double clic', async () => {
        const wrapper = monter({ parts: [surplusRetourne] });
        const bouton = wrapper.find('[data-testid="confirmer-arrivee-d2"]');

        await bouton.trigger('click');
        await bouton.trigger('click');

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenCalledWith(
            '/backoffice/logistique/t1/regularisations/d2/arrivee',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('sans droit ou arrivée déjà confirmée : aucun bouton, date affichée', () => {
        const wrapper = monter({
            parts: [
                {
                    ...surplusRetourne,
                    statut: 'regularisee',
                    decisions: [
                        {
                            ...decisionRetour,
                            arrivee_confirmee_at: '21/12/2026 08:15',
                            peut_confirmer_arrivee: false,
                        },
                    ],
                },
            ],
        });

        expect(
            wrapper.find('[data-testid="confirmer-arrivee-d2"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).toContain(
            'Arrivée au site source confirmée le 21/12/2026 08:15',
        );
    });

    // ADR 0084 (TRL-035, TRL-037) : effet présenté avant la compensation.
    function compensable(apercu: Partial<ApercuCompensation> = {}) {
        return part({
            quantite_en_attente: 0,
            decisions_possibles: [],
            decisions: [
                {
                    ...decisionRetour,
                    decision: 'provenance_inconnue',
                    decision_label: 'Provenance inconnue',
                    peut_confirmer_arrivee: false,
                    peut_compenser: true,
                    apercu_compensation: {
                        mouvements: [
                            {
                                cote: 'destination',
                                site: 'Sonfonia',
                                sens: 'sortie',
                                quantite: 2,
                            },
                        ],
                        valorisation: {
                            quantite_avant: 102,
                            quantite_apres: 100,
                            valeur_avant: 510000,
                            valeur_apres: 500000,
                            cout_moyen_avant: 5000,
                            cout_moyen_apres: 5000,
                        },
                        refus: null,
                        rouvre_transfert: true,
                        vehicule_bloque: 'Camion 2',
                        ...apercu,
                    },
                },
            ],
        });
    }

    it('présente la valeur, la réouverture et le véhicule bloqué avant de compenser', async () => {
        const wrapper = monter({ parts: [compensable()] });
        await wrapper.find('[data-testid="compenser-d2"]').trigger('click');

        const apercu = wrapper.find('[data-testid="compensation-apercu"]');
        expect(apercu.text()).toContain('510 000 GNF');
        expect(apercu.text()).toContain('500 000 GNF');
        expect(
            wrapper.find('[data-testid="compensation-rouvre"]').text(),
        ).toContain('Réceptionné');
        expect(
            wrapper.find('[data-testid="compensation-vehicule-bloque"]').text(),
        ).toContain('Camion 2');
    });

    it('n’envoie qu’avec un motif, et garde la même clé d’opération pour un nouvel essai', async () => {
        const wrapper = monter({ parts: [compensable()] });
        await wrapper.find('[data-testid="compenser-d2"]').trigger('click');
        const bouton = () =>
            wrapper.find('[data-testid="compensation-valider"]');

        expect(bouton().attributes('disabled')).toBeDefined();
        expect(
            wrapper.find('[data-testid="compensation-a-completer"]').text(),
        ).toBe('Indiquez le motif.');

        (wrapper.vm as unknown as Vm).motifCompensation = 'Erreur de saisie';
        await nextTick();
        expect(bouton().attributes('disabled')).toBeUndefined();

        await bouton().trigger('click');
        const premier = vi.mocked(router.post).mock.calls[0][2];
        premier?.onFinish?.({} as never);
        await nextTick();
        await bouton().trigger('click');
        const second = vi.mocked(router.post).mock.calls[1][2];

        expect(premier?.headers?.['Idempotency-Key']).toMatch(
            /^[0-9a-f-]{36}$/,
        );
        expect(second?.headers).toEqual(premier?.headers);
    });

    it('bloque la compensation que le serveur refuserait, avec la raison', async () => {
        const wrapper = monter({
            parts: [compensable({ refus: 'Annulation impossible : test.' })],
        });
        await wrapper.find('[data-testid="compenser-d2"]').trigger('click');
        (wrapper.vm as unknown as Vm).motifCompensation = 'Erreur de saisie';
        await nextTick();

        expect(
            wrapper.find('[data-testid="compensation-refus"]').text(),
        ).toContain('Annulation impossible');
        expect(
            wrapper
                .find('[data-testid="compensation-valider"]')
                .attributes('disabled'),
        ).toBeDefined();
    });

    it('signale un produit non valorisé, jamais une valeur de 0', async () => {
        const wrapper = monter({
            parts: [compensable({ valorisation: null })],
        });
        await wrapper.find('[data-testid="compenser-d2"]').trigger('click');

        const apercu = wrapper.find('[data-testid="compensation-apercu"]');
        expect(apercu.text()).toContain('non valorisé');
        expect(apercu.text()).not.toContain('GNF');
    });
});
