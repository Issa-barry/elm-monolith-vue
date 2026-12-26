import AppSidebar from '@/components/AppSidebar.vue';
import NavMain from '@/components/NavMain.vue';
import type { NavItem } from '@/types';
import { shallowMount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

const permissions = vi.hoisted(() => ({
    valeur: {} as Record<string, boolean>,
}));

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('a', slots.default?.()),
        }),
        usePage: () => ({
            props: {
                auth: { permissions: permissions.valeur, roles: [] },
                tableaux_de_bord: { ventes: true, stock: true },
            },
        }),
    };
});
vi.mock('@/routes', () => ({
    dashboard: () => ({ url: '/backoffice/dashboard', method: 'get' }),
    home: () => ({ url: '/', method: 'get' }),
}));

function menu(perms: Record<string, boolean>): NavItem[] {
    permissions.valeur = perms;

    return shallowMount(AppSidebar, {
        global: { renderStubDefaultSlot: true },
    })
        .findComponent(NavMain)
        .props('items') as NavItem[];
}

function sousMenuProduits(perms: Record<string, boolean>): string[] {
    return (
        menu(perms)
            .find((i) => i.title === 'Produits')
            ?.items?.map((i) => i.title) ?? []
    );
}

// Décision du 25/12/2026 : demander une sortie suffit pour ouvrir la liste
// (limitée par le serveur à ses propres demandes) et le formulaire.
describe('AppSidebar — Sorties de stock', () => {
    it('apparaît avec la seule permission de demander une sortie', () => {
        expect(
            sousMenuProduits({
                'produits.read': true,
                'sorties-stock.create': true,
            }),
        ).toContain('Sorties de stock');
    });

    it('apparaît avec la permission de consulter les bons', () => {
        expect(
            sousMenuProduits({
                'produits.read': true,
                'sorties-stock.read': true,
            }),
        ).toContain('Sorties de stock');
    });

    it('sans accès au catalogue : entrée seule, sans aucun lien vers les produits', () => {
        const liste = menu({ 'sorties-stock.create': true });
        const sorties = liste.find((i) => i.title === 'Sorties de stock');

        expect(sorties?.href).toBe('/backoffice/stock/sorties');
        expect(sorties?.group).toBe('Opérations');
        expect(sorties?.items).toBeUndefined();
        expect(liste.some((i) => i.title === 'Produits')).toBe(false);
        expect(JSON.stringify(liste).includes('/backoffice/produits')).toBe(
            false,
        );
    });

    it('avec le catalogue : pas d’entrée en double hors du menu Produits', () => {
        const liste = menu({
            'produits.read': true,
            'sorties-stock.create': true,
        });

        expect(liste.filter((i) => i.title === 'Sorties de stock')).toEqual([]);
    });

    it('n’apparaît pas sans demander ni consulter', () => {
        expect(sousMenuProduits({ 'produits.read': true })).not.toContain(
            'Sorties de stock',
        );
        expect(menu({}).some((i) => i.title === 'Sorties de stock')).toBe(
            false,
        );
    });
});
