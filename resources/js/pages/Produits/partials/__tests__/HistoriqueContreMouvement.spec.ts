/**
 * L2-06 (recette du 31/12/2026) : un contre-mouvement s'affiche avec le motif du serveur
 * (« Annulation — … »), jamais avec ses notes techniques et l'identifiant interne du mouvement annulé.
 */
import HistoriqueModal from '@/pages/Produits/partials/HistoriqueModal.vue';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

window.matchMedia = vi.fn().mockImplementation((query: string) => ({
    matches: false,
    media: query,
    onchange: null,
    addListener: vi.fn(),
    removeListener: vi.fn(),
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
    dispatchEvent: () => false,
})) as typeof window.matchMedia;

globalThis.ResizeObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;

const DialogStub = defineComponent({
    props: { visible: Boolean },
    setup:
        (props, { slots }) =>
        () =>
            props.visible ? h('div', slots.default?.()) : null,
});

const mouvement = (id: string, notes: string | null, motif_label: string) => ({
    id,
    type: 'sortie' as const,
    quantite: 2,
    stock_avant: 32,
    stock_apres: 30,
    notes,
    motif_type: 'ecart_logistique',
    motif_label,
    site_nom: 'Matoto',
    site_code: '001',
    date: '31/12/2026',
    created_at: '31/12/2026 15:00',
    createur_nom: 'Testeur',
    valorisation_nature: null,
    valeur_unitaire: null,
    valeur_totale: null,
    valorisation_quantite: null,
    valorisation_valeur: null,
});

describe('Historique du stock — contre-mouvement (L2-06)', () => {
    it('montre le motif « Annulation — … » sans l’identifiant interne du mouvement annulé', () => {
        const wrapper = mount(HistoriqueModal, {
            props: {
                visible: true,
                ajustements: [
                    mouvement(
                        'm-2',
                        'Contre-mouvement — annule le mouvement 01MB6ZZZ',
                        'Annulation — Écart logistique (Provenance inconnue) — TRF-311226-001',
                    ),
                    mouvement('m-1', 'Casse constatée', 'Casse'),
                ],
                modifications: [],
            },
            global: { plugins: [PrimeVue], stubs: { Dialog: DialogStub } },
        });

        expect(wrapper.text()).toContain(
            'Annulation — Écart logistique (Provenance inconnue) — TRF-311226-001',
        );
        expect(wrapper.text()).not.toContain('01MB6ZZZ');
        const notes = wrapper.findAll('[data-testid="historique-notes"]');
        expect(notes.map((n) => n.text())).toEqual(['Casse constatée']);
    });
});
