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
            data() {
                return Object.fromEntries(
                    Object.keys(donnees).map((c) => [
                        c,
                        (this as Record<string, unknown>)[c],
                    ]),
                );
            },
            clearErrors: vi.fn(),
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
            modes_transport: [
                { value: 'flotte', label: 'Véhicule de la flotte' },
                { value: 'autre', label: 'Autre moyen de transport' },
            ],
            produits: [
                {
                    id: 11,
                    produit_id: 1,
                    nom: 'Pack de 6',
                    categorie_id: null,
                    fabricable: true,
                    poids_kg: null,
                    volume_m3: null,
                    stocks_par_site: { 1: 100 },
                },
            ],
            transfert: {
                id: 9,
                site_destination_id: 2,
                vehicule_id: null,
                mode_transport: null,
                transporteur_nom: null,
                transporteur_telephone: null,
                transport_reference: null,
                date_depart_prevue: '2027-01-05',
                date_arrivee_prevue: '2027-01-06',
                notes: null,
                lignes: [
                    {
                        produit_id: 1,
                        variante_id: 11,
                        quantite_demandee: 5,
                        notes: '',
                    },
                ],
            },
        } as never,
        global: {
            stubs: {
                AutoComplete: true,
                RadioButton: true,
                Dropdown: true,
                InputNumber: true,
            },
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
