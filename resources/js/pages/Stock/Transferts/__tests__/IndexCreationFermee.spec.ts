import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Index from '../Index.vue';

// Toutes les permissions accordées : l'absence du bouton ne vient pas d'un droit manquant.
vi.mock('@/composables/usePermissions', () => ({
    usePermissions: () => ({ can: () => true }),
}));
vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: () => {} }));
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { get: vi.fn() },
}));

describe('Liste des transferts de stock : création fermée (ADR 0084, lot 0)', () => {
    it('ne propose aucun accès à la création', () => {
        const wrapper = mount(Index, {
            props: {
                transferts: { data: [], total: 0, par_page: 30, page: 1 },
                filters: {},
                statuts: [],
                sites: [],
            },
            global: {
                stubs: {
                    AppLayout: { template: '<div><slot /></div>' },
                    DataFilters: true,
                    DataTable: true,
                    Column: true,
                    Paginator: true,
                },
            },
        });

        expect(wrapper.text()).toContain('Transferts de stock');
        expect(wrapper.text()).not.toContain('Nouveau');
        expect(wrapper.find('a[href$="/transferts/create"]').exists()).toBe(
            false,
        );
    });
});
