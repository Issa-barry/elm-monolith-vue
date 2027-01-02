import { flushPromises, mount } from '@vue/test-utils';
import axios from 'axios';
import PrimeVue from 'primevue/config';
import Select from 'primevue/select';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import PiecesTab from '../PiecesTab.vue';

vi.mock('axios', () => ({ default: { get: vi.fn() } }));
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: {
            periodes: [
                { value: 'tout', label: 'Toutes les périodes' },
                { value: 'ce_mois', label: 'Ce mois' },
                { value: 'personnalisee', label: 'Période personnalisée' },
            ],
        },
    }),
    Link: defineComponent({
        props: { href: String },
        setup(props, { slots }) {
            return () => h('a', { href: props.href }, slots.default?.());
        },
    }),
}));

const ligne = {
    id: 'l1',
    sortie_id: 's1',
    numero: 'BS-181226-001',
    date_intervention: '17/12/2026',
    produit: 'Pneu 185',
    reference: null,
    numero_serie: 'SN-1',
    repere: 'AV gauche',
    quantite: 3,
    qte_retournee: 1,
    valeur: 3000,
    proprietaire_nom: 'Mamadou Bah',
    retenue: 'En attente de retenue',
};

function reponse(data: unknown[], total = data.length, page = 1) {
    return {
        data: {
            data,
            total,
            par_page: 20,
            page,
            periode: {
                cle: 'tout',
                date_debut: null,
                date_fin: null,
                options: [],
                libelle: 'Toutes les périodes',
            },
        },
    };
}

function monter() {
    return mount(PiecesTab, {
        props: { vehiculeId: 'v1' },
        global: { plugins: [PrimeVue], stubs: { Select: true } },
    });
}

describe('PiecesTab', () => {
    beforeEach(() => vi.mocked(axios.get).mockReset());

    it('affiche les pièces remises renvoyées par le serveur', async () => {
        vi.mocked(axios.get).mockResolvedValue(reponse([ligne]));
        const wrapper = monter();
        await flushPromises();

        expect(axios.get).toHaveBeenCalledWith(
            '/backoffice/vehicules/v1/pieces',
            {
                params: { periode: 'tout', page: 1 },
            },
        );
        const texte = wrapper.find('[data-testid="piece-ligne"]').text();
        expect(texte).toContain('Pneu 185');
        expect(texte).toContain('BS-181226-001');
        expect(texte).toContain('Retournée : 1');
        expect(texte).toContain('3 000 GNF');
        expect(texte).toContain('Mamadou Bah');
        expect(texte).toContain('En attente de retenue');
        expect(wrapper.find('a').attributes('href')).toBe(
            '/backoffice/stock/sorties/s1',
        );
    });

    it('recharge depuis le serveur quand la période change', async () => {
        vi.mocked(axios.get).mockResolvedValue(reponse([]));
        const wrapper = monter();
        await flushPromises();
        expect(wrapper.text()).toContain('Aucune pièce remise');

        wrapper.findComponent(Select).vm.$emit('update:modelValue', 'ce_mois');
        await flushPromises();
        expect(axios.get).toHaveBeenLastCalledWith(
            '/backoffice/vehicules/v1/pieces',
            { params: { periode: 'ce_mois', page: 1 } },
        );
    });

    it('affiche le message de validation du serveur', async () => {
        const erreur422 = Object.assign(
            new Error('Request failed with status code 422'),
            {
                response: {
                    status: 422,
                    data: {
                        errors: {
                            periode: ['La période choisie est invalide.'],
                        },
                    },
                },
            },
        );
        // Fonction simple, pas vi.fn : le suivi des résultats de vi.fn signale la promesse rejetée
        // comme une erreur du test, alors que le composant la traite.
        const client = axios as unknown as { get: unknown };
        const original = client.get;
        client.get = () => Promise.reject(erreur422);
        try {
            const wrapper = monter();
            await flushPromises();
            expect(wrapper.find('[role="alert"]').text()).toBe(
                'La période choisie est invalide.',
            );
        } finally {
            client.get = original;
        }
    });
});
