import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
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

const Dropdown = defineComponent({
    name: 'Dropdown',
    props: ['modelValue', 'options'],
    emits: ['update:modelValue', 'change'],
    setup: () => () => h('div'),
});

const variante = (id: number, nom: string, poids: number | null) => ({
    id,
    produit_id: id * 10,
    nom,
    categorie_id: null,
    fabricable: false,
    poids_kg: poids,
    volume_m3: null,
    stocks_par_site: { 1: 500 },
});

type Ligne = { variante_id: number; quantite_demandee: number };

const monter = (
    transport: Record<string, unknown>,
    lignes: Ligne[],
    reel = false,
) =>
    mount(Create, {
        props: {
            site_source: { id: 1, nom: 'Matoto' },
            sites: [
                { id: 1, nom: 'Matoto' },
                { id: 2, nom: 'Kindia' },
            ],
            modes_transport: [
                { value: 'flotte', label: 'Véhicule de la flotte' },
                { value: 'autre', label: 'Autre moyen de transport' },
            ],
            vehicules: [
                {
                    id: 7,
                    nom_vehicule: 'Camion 7',
                    immatriculation: 'RC-0007',
                    equipe_livraison_id: 3,
                    equipe_nom: 'Équipe 3',
                    capacites: [],
                    charge_utile_kg: 1000,
                    volume_utile_m3: null,
                    blocage_surplus: null,
                },
            ],
            produits: [
                variante(1, 'Pneu avant', 9),
                variante(2, 'Pneu arrière', 15),
                variante(3, 'Filtre', null),
            ],
            transfert: {
                id: 9,
                site_destination_id: 2,
                mode_transport: null,
                vehicule_id: null,
                transporteur_nom: null,
                transporteur_telephone: null,
                transport_reference: null,
                date_depart_prevue: null,
                date_arrivee_prevue: null,
                notes: null,
                lignes: lignes.map((l) => ({
                    ...l,
                    produit_id: l.variante_id * 10,
                    notes: '',
                })),
                ...transport,
            },
        } as never,
        global: reel
            ? { plugins: [PrimeVue] }
            : {
                  plugins: [PrimeVue],
                  stubs: {
                      AutoComplete: true,
                      RadioButton: true,
                      InputNumber: true,
                      Dropdown,
                  },
              },
    });

const bouton = (page: ReturnType<typeof monter>) =>
    page.get('button[type="submit"]').element as HTMLButtonElement;
const FLOTTE = { mode_transport: 'flotte', vehicule_id: 7 };
const UNE_LIGNE = [{ variante_id: 1, quantite_demandee: 2 }];

window.matchMedia = vi.fn().mockReturnValue({
    matches: false,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
});

describe('demande de transfert — transport et charge (ADR 0084, lot 2)', () => {
    it('s’enregistre sans transport, à choisir avant le chargement', () => {
        const page = monter({}, UNE_LIGNE);

        expect(bouton(page).disabled).toBe(false);
        expect(page.text()).toContain('avant de démarrer le chargement');
    });

    it('hors flotte : le nom du transporteur est exigé, sans contrôle de charge', async () => {
        const page = monter({ mode_transport: 'autre' }, UNE_LIGNE);

        expect(bouton(page).disabled).toBe(true);
        expect(page.get('[data-testid="transfert-manques"]').text()).toContain(
            'le nom du transporteur',
        );

        await page.get('#transporteur-nom').setValue('Moto-taxi du marché');

        expect(bouton(page).disabled).toBe(false);
        expect(page.find('[data-testid="controle-charge"]').exists()).toBe(
            false,
        );
    });

    it('bloque 1 050 kg sur un véhicule limité à 1 000 kg', () => {
        const page = monter(FLOTTE, [
            { variante_id: 1, quantite_demandee: 100 },
            { variante_id: 2, quantite_demandee: 10 },
        ]);

        expect(page.get('[data-testid="controle-poids"]').text()).toContain(
            'soit 50 kg en trop',
        );
        expect(bouton(page).disabled).toBe(true);
    });

    it('un contrôle incomplet avertit sans bloquer et nomme le produit', () => {
        const page = monter(FLOTTE, [
            ...UNE_LIGNE,
            { variante_id: 3, quantite_demandee: 1 },
        ]);

        expect(page.get('[data-testid="controle-poids"]').text()).toContain(
            'Contrôle incomplet',
        );
        expect(page.get('[data-testid="controle-manquants"]').text()).toContain(
            'Filtre (poids)',
        );
        expect(bouton(page).disabled).toBe(false);
    });

    it('ne repropose pas une variante déjà prise par une autre ligne', () => {
        const page = monter({}, [
            ...UNE_LIGNE,
            { variante_id: 2, quantite_demandee: 1 },
        ]);
        const listes = page
            .findAllComponents(Dropdown)
            .map((d) => d.props('options') as { id: number; nom?: string }[])
            .filter((o) => o.some((p) => p.nom === 'Filtre'))
            .map((o) => o.map((p) => p.id));

        expect(listes).toContainEqual([1, 3]);
        expect(listes).toContainEqual([2, 3]);
        expect(listes).not.toContainEqual([1, 2, 3]);
    });

    it.each([
        ['flotte', FLOTTE],
        ['autre', { mode_transport: 'autre' }],
    ])(
        'transport « %s » : astérisques et champs obligatoires concordent',
        async (_, transport) => {
            const page = monter(transport, UNE_LIGNE, true);
            await page.vm.$nextTick();

            expect(
                page.element.querySelectorAll(
                    '[required], [aria-required="true"]',
                ).length,
            ).toBeGreaterThan(3);
            expect(champsObligatoiresSansIndicateur(page.element)).toEqual([]);
            expect(indicateursSansChampObligatoire(page.element)).toEqual([]);
        },
    );
});
