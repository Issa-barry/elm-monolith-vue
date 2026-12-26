import DataFilters from '@/components/filters/DataFilters.vue';
import QuickFilters from '@/components/filters/QuickFilters.vue';
import StockIndex from '@/pages/Produits/Stock/Index.vue';
import { shallowMount } from '@vue/test-utils';
import DataTable from 'primevue/datatable';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const routeur = vi.hoisted(() => ({
    get: vi.fn(),
    reload: vi.fn(),
}));
const auth = vi.hoisted(() => ({
    valeur: { voit_toutes_agences: true } as Record<string, unknown>,
}));

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { template: '<a><slot /></a>' },
    router: routeur,
    usePage: () => ({ props: { auth: auth.valeur } }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const sites = [
    { id: 'site-a', nom: 'Matoto', code: '001' },
    { id: 'site-b', nom: 'Cba', code: '002' },
];

const monter = (
    filters: Record<string, unknown> = {},
    pagination: Partial<{ total: number; current_page: number }> = {},
) =>
    shallowMount(StockIndex, {
        props: {
            stocks: {
                data: [],
                links: [],
                current_page: pagination.current_page ?? 1,
                last_page: 4,
                per_page: 25,
                from: 1,
                to: 25,
                total: pagination.total ?? 81,
            },
            sites,
            categories: [{ id: 'cat-1', nom: 'Emballages' }],
            stock_statuts: [{ value: 'rupture', label: 'Rupture de stock' }],
            filters,
            can_augmenter_stock: true,
            can_diminuer_stock: true,
        },
        global: {
            renderStubDefaultSlot: true,
            stubs: {
                ListPageActions: {
                    template: '<div><slot name="filters" /></div>',
                },
                DataTable: {
                    name: 'DataTable',
                    props: [
                        'value',
                        'lazy',
                        'paginator',
                        'rows',
                        'totalRecords',
                        'first',
                        'stripedRows',
                    ],
                    emits: ['page'],
                    template: '<div><slot /></div>',
                },
            },
        },
    });

describe('Stock — tableau aligné sur Ventes', () => {
    beforeEach(() => {
        routeur.reload.mockClear();
        auth.valeur = { voit_toutes_agences: true };
    });

    it('barre rapide : Agence, Produit ou SKU, Catégorie, puis la recherche globale', () => {
        const barres = monter().findAllComponents(QuickFilters);

        // Une barre pour les cartes mobiles, une en tête du tableau.
        expect(barres).toHaveLength(2);
        for (const barre of barres) {
            expect(barre.props('url')).toBe('/backoffice/produits/stock');
            expect(barre.props('searchKey')).toBe('recherche');
            expect(barre.props('savedFilterScope')).toBe('stock');
            expect(
                barre
                    .props('fields')
                    .map((f: { key: string; label: string }) => [
                        f.key,
                        f.label,
                    ]),
            ).toEqual([
                ['recherche', 'Rechercher dans le stock'],
                ['site_ids', 'Agence'],
                ['search', 'Produit ou SKU'],
                ['categorie_id', 'Catégorie'],
            ]);
        }
    });

    it('le panneau garde l’état du stock et laisse Agence à la barre', () => {
        const panneau = monter().getComponent(DataFilters);

        expect(panneau.props('triggerOnly')).toBe(true);
        expect(panneau.props('quickBar')).toBe(true);
        expect(panneau.props('hideAgenceSelector')).toBe(true);
        const horsBarre = panneau
            .props('fields')
            .filter((f: { inline?: boolean }) => !f.inline)
            .map((f: { key: string }) => f.key);
        expect(horsBarre).toEqual(['stock_statut']);
    });

    it('toutes les agences renvoyées par le serveur = aucun filtre Agence', () => {
        const barre = monter({
            site_ids: ['site-a', 'site-b'],
        }).getComponent(QuickFilters);

        expect(barre.props('values')).toMatchObject({ site_ids: [] });
    });

    it('restitue une sélection partielle d’agences', () => {
        const barre = monter({ site_ids: ['site-b'] }).getComponent(
            QuickFilters,
        );

        expect(barre.props('values')).toMatchObject({ site_ids: ['site-b'] });
    });

    it('verrouille Agence quand l’utilisateur ne consulte que ses agences', () => {
        auth.valeur = { voit_toutes_agences: false };
        const barre = monter({ site_ids: ['site-a'] }).getComponent(
            QuickFilters,
        );

        const agence = barre
            .props('fields')
            .find((f: { key: string }) => f.key === 'site_ids');
        expect(agence?.disabled).toBe(true);
        expect(barre.props('values')).toMatchObject({ site_ids: [] });
    });

    it('tableau des Ventes : lignes alternées et pagination serveur', () => {
        const tableau = monter({}, { current_page: 2 }).getComponent(DataTable);

        expect(tableau.props('stripedRows')).not.toBe(false);
        expect(tableau.props('lazy')).toBe(true);
        expect(tableau.props('paginator')).toBe(true);
        expect(tableau.props('rows')).toBe(25);
        expect(tableau.props('totalRecords')).toBe(81);
        expect(tableau.props('first')).toBe(25);
    });

    it('changer de page recharge la page demandée en gardant les filtres', () => {
        const tableau = monter().getComponent(DataTable);

        tableau.vm.$emit('page', { page: 2 });
        expect(routeur.reload).toHaveBeenCalledWith({ data: { page: 3 } });

        tableau.vm.$emit('page', { page: 0 });
        expect(routeur.reload).toHaveBeenLastCalledWith({
            data: { page: undefined },
        });
    });

    it('sans page suivante, pas de pagination', () => {
        const tableau = monter({}, { total: 20 }).getComponent(DataTable);

        expect(tableau.props('paginator')).toBe(false);
    });
});
