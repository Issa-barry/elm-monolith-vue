import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Create from '../Create.vue';

const formulaire = vi.hoisted(() => ({
    erreurs: {} as Record<string, string>,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { template: '<a><slot /></a>' },
    useForm: (donnees: Record<string, unknown>) =>
        reactive({
            ...donnees,
            errors: formulaire.erreurs,
            processing: false,
            post: vi.fn(),
            put: vi.fn(),
        }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const monter = () =>
    mount(Create, {
        props: {
            site_source: { id: 1, nom: 'Usine' },
            sites: [
                { id: 1, nom: 'Usine' },
                { id: 2, nom: 'Matoto' },
            ],
            vehicules: [],
            equipes: [],
            produits: [
                {
                    id: 1,
                    nom: 'Pack de 6',
                    categorie_id: null,
                    gere_stock: false,
                    stocks_par_site: {},
                },
            ],
            transfert: {
                id: 9,
                site_destination_id: 2,
                vehicule_id: null,
                equipe_livraison_id: null,
                date_depart_prevue: '2027-01-05',
                date_arrivee_prevue: '2027-01-06',
                notes: null,
                lignes: [{ produit_id: 1, quantite_demandee: 5, notes: '' }],
            },
        } as never,
        global: {
            stubs: { AutoComplete: true, Dropdown: true, InputNumber: true },
        },
    });

describe('modification d’un transfert — erreur sur une date sans champ à l’écran', () => {
    it('affiche le message du serveur dans le bandeau d’erreur', () => {
        formulaire.erreurs = {
            date_depart_prevue:
                'La date de départ prévue n’est pas valide (format attendu : AAAA-MM-JJ).',
        };
        const page = monter();

        const messages = page.findAll('[data-testid="erreur-sans-champ"]');
        expect(messages).toHaveLength(1);
        expect(messages[0].text()).toContain(
            'La date de départ prévue n’est pas valide',
        );
    });

    it('n’affiche rien sans erreur', () => {
        formulaire.erreurs = {};
        const page = monter();

        expect(page.find('[data-testid="erreur-sans-champ"]').exists()).toBe(
            false,
        );
    });
});
