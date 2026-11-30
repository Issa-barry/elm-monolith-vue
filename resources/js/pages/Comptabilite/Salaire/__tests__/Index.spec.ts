import SalaireIndex from '@/pages/Comptabilite/Salaire/Index.vue';
import { shallowMount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { template: '<a><slot /></a>' },
    router: { get: vi.fn(), post: vi.fn() },
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));
vi.mock('@/composables/usePaiementSalaire', () => ({
    usePaiementSalaire: () => ({
        salaire: { value: null },
        visible: { value: false },
        infoRows: { value: [] },
        processing: { value: false },
        errors: { value: {} },
        submit: vi.fn(),
        ouvrir: vi.fn(),
    }),
}));

const ligne = {
    id: '01JLIGNE',
    employe_id: '01JEMPLOYE',
    employe_nom: 'Salarié Test',
    poste: 'CDI',
    site: 'Matoto',
    salaire_base: 1500000,
    brut: 1500000,
    total_primes: 0,
    total_avantages_nature: 0,
    total_avances: 0,
    total_retenues: 0,
    deductions: 0,
    net: 1500000,
    deja_paye: 0,
    reste_a_payer: 1500000,
    statut: 'a_payer',
    statut_label: 'À payer',
    peut_payer: false,
    tresorerie: null,
    elements: [],
};

const monter = (surcharge: Record<string, unknown> = {}) =>
    shallowMount(SalaireIndex, {
        props: {
            lignes: [ligne],
            kpis: {
                nb_salaries: 1,
                total_brut: 1500000,
                total_net: 1500000,
                total_avantages_nature: 0,
                total_paye: 0,
                total_reste: 1500000,
            },
            periode: null,
            reprise: {
                courante: null,
                reprise: null,
                brouillon: null,
                a_jour: true,
                a_reprendre: false,
                etape: { code: 'a_preparer', label: 'À préparer' },
            },
            can_reprendre: false,
            can_valider_periode: false,
            can_payer: false,
            filtre_mois: 11,
            filtre_annee: 2026,
            filtre_statut: '',
            filtre_site_ids: [],
            periodes_disponibles: [],
            search: '',
            sites: [],
            ...surcharge,
        } as never,
        global: { renderStubDefaultSlot: true },
    });

const lienPdf = (surcharge: Record<string, unknown> = {}) =>
    monter(surcharge)
        .find('[data-testid="salaire-ligne-pdf"]')
        .attributes('href');

describe('Paiement salaire — export PDF depuis une ligne (ADR 0073)', () => {
    it.each([1, 2])(
        'exporte la quinzaine affichée (%d), jamais celle du jour',
        (quinzaine) => {
            expect(lienPdf({ filtre_quinzaine: quinzaine })).toBe(
                `/backoffice/comptabilite/salaires/export/pdf?mois=11&annee=2026&quinzaine=${quinzaine}`,
            );
        },
    );

    it('garde le lien du mois entier au rythme mensuel', () => {
        expect(lienPdf({ filtre_quinzaine: 0 })).toBe(
            '/backoffice/comptabilite/salaires/export/pdf?mois=11&annee=2026',
        );
    });
});
