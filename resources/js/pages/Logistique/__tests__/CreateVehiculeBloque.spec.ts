import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Create from '../Create.vue';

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
            errors: {},
            processing: false,
            post: vi.fn(),
            put: vi.fn(),
        }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const MESSAGE =
    'Chargement impossible : ce véhicule possède un surplus provenant du transfert TRF-201226-001 qui n’a pas encore été régularisé.';

const vehicule = (id: number, blocage_surplus: string | null) => ({
    id,
    nom_vehicule: `Camion ${id}`,
    immatriculation: `RC-000${id}`,
    equipe_livraison_id: null,
    equipe_nom: null,
    capacites: [],
    blocage_surplus,
});

const VEHICULES = [vehicule(1, MESSAGE), vehicule(2, null)];

const AutoComplete = defineComponent({
    name: 'AutoComplete',
    props: ['modelValue', 'suggestions'],
    emits: ['update:modelValue', 'item-select', 'complete', 'clear'],
    setup: () => () => h('div'),
});

function monter() {
    return mount(Create, {
        props: {
            site_source: { id: 1, nom: 'Matoto' },
            sites: [
                { id: 1, nom: 'Matoto' },
                { id: 2, nom: 'Kindia' },
            ],
            vehicules: VEHICULES,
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
                vehicule_id: 2,
                mode_transport: 'flotte',
                transporteur_nom: null,
                transporteur_telephone: null,
                transport_reference: null,
                date_depart_prevue: null,
                date_arrivee_prevue: null,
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
                AutoComplete,
                RadioButton: true,
                Dropdown: true,
                InputNumber: true,
            },
        },
    });
}

type Page = ReturnType<typeof monter>;

async function choisir(page: Page, index: number) {
    const champ = page
        .get('[data-testid="vehicule-field"]')
        .getComponent(AutoComplete);
    champ.vm.$emit('update:modelValue', VEHICULES[index]);
    champ.vm.$emit('item-select', { value: VEHICULES[index] });
    await page.vm.$nextTick();
}

const enregistrer = (page: Page) =>
    page.get('button[type="submit"]').element as HTMLButtonElement;
const alerte = (page: Page) =>
    page.find('[data-testid="blocage-surplus-vehicule"]');

describe('transfert avec un véhicule bloqué par un surplus', () => {
    it('le véhicule reste sélectionnable ; sa sélection explique le blocage et empêche l’enregistrement', async () => {
        const page = monter();
        expect(alerte(page).exists()).toBe(false);
        expect(enregistrer(page).disabled).toBe(false);

        await choisir(page, 0);

        expect(alerte(page).attributes('role')).toBe('alert');
        expect(alerte(page).text()).toContain(MESSAGE);
        expect(enregistrer(page).disabled).toBe(true);
    });

    it('un autre véhicule se charge normalement', async () => {
        const page = monter();
        await choisir(page, 0);
        await choisir(page, 1);

        expect(alerte(page).exists()).toBe(false);
        expect(enregistrer(page).disabled).toBe(false);
    });
});
