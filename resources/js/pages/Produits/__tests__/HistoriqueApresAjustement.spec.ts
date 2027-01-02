import ProduitShow from '@/pages/Produits/Show.vue';
import { shallowMount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { template: '<a><slot /></a>' },
    router: { get: vi.fn(), reload: vi.fn(), visit: vi.fn() },
    usePage: () => ({
        props: { auth: { permissions: [], roles: [] } },
        url: '/backoffice/produits/p-1',
    }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const mouvement = (id: string, quantite: number) => ({
    id,
    type: 'sortie' as const,
    quantite,
    stock_avant: 200,
    stock_apres: 200 - quantite,
    notes: null,
    motif_type: 'ajustement',
    motif_label: 'Perte',
    site_nom: 'Matoto',
    site_code: '001',
    date: '31/12/2026',
    created_at: '2026-12-31T15:00:00Z',
    createur_nom: 'Testeur',
    valorisation_nature: null,
    valeur_unitaire: null,
    valeur_totale: null,
    valorisation_quantite: null,
    valorisation_valeur: null,
});

const produit = {
    id: 'p-1',
    nom: 'Pneu',
    categorie: null,
    fournisseur: null,
    sku: 'PNEU-1',
    code_barres: null,
    image_url: null,
    produit_type_id: 't-1',
    type_nom: 'Matériel',
    prix_usine_requis: false,
    achetable: true,
    vendable: false,
    statut: 'actif',
    statut_label: 'Actif',
    prix_usine: null,
    prix_usine_tricycle: null,
    prix_externe: null,
    prix_revendeur: null,
    prix_distributeur: null,
    prix_vente: null,
    prix_achat: 360000,
    cout: null,
    qte_stock: 200,
    nombre_sites_alerte_active: 0,
    nombre_sites_stock: 1,
    description: null,
    in_stock: true,
    is_low_stock: false,
    is_out_of_stock: false,
    nombre_alertes_stock: 0,
    has_stock: true,
    created_at: null,
    updated_at: null,
    stocks_par_site: [],
    variante_stocks_detail: [],
    valeur_stock: null,
    valorisation_partielle: false,
    diminution_inventaire_seulement: false,
    variantes: [],
    medias: [],
};

const monter = () =>
    shallowMount(ProduitShow, {
        props: {
            produit,
            mouvements: [mouvement('m-1', 100)],
            motifs_disponibles: [],
            historiques: [],
            can_ajuster_stock: true,
            can_augmenter_stock: true,
            can_diminuer_stock: true,
            sites_autorises: [],
            variante_stocks: [],
            mises_de_cote_retours: [],
            limites: { max_photos_produit: 5 },
            valorisations: [],
            can_ouvrir_valorisation: false,
        },
        global: { renderStubDefaultSlot: true },
    });

describe('Fiche produit — historique après « Ajuster le stock » (V-07)', () => {
    it('montre le nouveau mouvement renvoyé par le serveur sans recharger la page', async () => {
        const wrapper = monter();
        const historique = () =>
            wrapper.findComponent({ name: 'HistoriqueModal' });

        expect(historique().props('ajustements')).toHaveLength(1);

        // Après l'ajustement, Inertia renvoie les props de la page avec le nouveau mouvement.
        await wrapper.setProps({
            mouvements: [mouvement('m-2', 101), mouvement('m-1', 100)],
        });

        const ajustements = historique().props('ajustements') as Array<{
            id: string;
            date: string;
        }>;
        expect(ajustements.map((m) => m.id)).toEqual(['m-2', 'm-1']);
        expect(ajustements[0].date).toBe('31/12/2026');
    });
});
