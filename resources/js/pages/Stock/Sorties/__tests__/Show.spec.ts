import SortieShow from '@/pages/Stock/Sorties/Show.vue';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { template: '<span />' },
        Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
        router: { patch: vi.fn() },
        useForm: (donnees: Record<string, unknown>) =>
            reactive({
                ...donnees,
                errors: {},
                processing: false,
                reset: vi.fn(),
                clearErrors: vi.fn(),
            }),
    };
});
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const HISTORIQUE = [
    {
        id: 'h3',
        le: '19/12/2026 à 11:00',
        par: 'Mamadou DIALLO',
        action: 'Validation',
        statut_avant: 'Demandée',
        statut_apres: 'Validée',
        detail: 'Demande validée, valeur estimée 720 000 GNF',
    },
    {
        id: 'h2',
        le: '19/12/2026 à 10:30',
        par: 'Issa BARRY',
        action: 'Modification',
        statut_avant: 'Demandée',
        statut_apres: 'Demandée',
        detail: 'Pièces : Pneu Michelin × 1 → Pneu Michelin × 2',
    },
    {
        id: 'h1',
        le: '19/12/2026 à 10:15',
        par: 'Issa BARRY',
        action: 'Création',
        statut_avant: null,
        statut_apres: 'Demandée',
        detail: 'Demande créée : Pneu Michelin × 1 — Matoto → Abarry — AA1176',
    },
];

const monter = (actions: Partial<Record<string, boolean>> = {}) =>
    mount(SortieShow, {
        props: {
            sortie: {
                id: 's1',
                numero: 'BS-191226-001',
                statut: 'validee',
                statut_label: 'Validée',
                date_intervention: '19/12/2026',
                date_remise: null,
                site_nom: 'Matoto',
                destination: 'vehicule',
                destination_label: 'Véhicule',
                beneficiaire: 'Abarry — AA1176',
                proprietaire_nom: 'Saoudatou KEITA',
                motif_label: 'Remplacement (usure)',
                observations: null,
                imputation_label: null,
                retenue_label: null,
                montant: 720000,
                montant_estime: 720000,
                montant_estime_partiel: false,
                regle_validation: null,
                journal: [],
                historique: HISTORIQUE,
                lignes: [],
                retours: [],
                actions: {
                    modifier: false,
                    valider: false,
                    motif_non_validable: null,
                    remettre: false,
                    annuler: false,
                    retour: false,
                    ...actions,
                },
            },
        },
        global: {
            stubs: {
                Dialog: {
                    props: ['visible', 'header'],
                    template:
                        '<div v-if="visible" data-testid="fenetre">{{ header }}<slot /></div>',
                },
                ListeDeroulante: true,
                Select: true,
                Textarea: true,
            },
        },
    });

const ouvrirAvec = (action: string) =>
    window.history.replaceState(
        {},
        '',
        `/backoffice/stock/sorties/s1?action=${action}`,
    );

describe('Fiche d’une sortie de stock', () => {
    afterEach(() => window.history.replaceState({}, '', '/'));

    it('historique : du plus récent au plus ancien, avec utilisateur, action, statut et détail', () => {
        const lignes = monter()
            .get('[data-testid="historique-sortie"]')
            .findAll('tbody tr')
            .map((tr) => tr.findAll('td').map((td) => td.text()));

        expect(lignes).toEqual([
            [
                '19/12/2026 à 11:00',
                'Mamadou DIALLO',
                'Validation',
                'Demandée → Validée',
                'Demande validée, valeur estimée 720 000 GNF',
            ],
            [
                '19/12/2026 à 10:30',
                'Issa BARRY',
                'Modification',
                'Demandée',
                'Pièces : Pneu Michelin × 1 → Pneu Michelin × 2',
            ],
            [
                '19/12/2026 à 10:15',
                'Issa BARRY',
                'Création',
                'Demandée',
                'Demande créée : Pneu Michelin × 1 — Matoto → Abarry — AA1176',
            ],
        ]);
    });

    it('le menu de la liste ouvre l’action choisie quand elle est permise', async () => {
        ouvrirAvec('remettre');
        const page = monter({ remettre: true });
        await nextTick();

        expect(page.get('[data-testid="fenetre"]').text()).toContain(
            'Remettre les pièces',
        );
    });

    it('une action non permise n’ouvre rien, même demandée dans l’adresse', async () => {
        ouvrirAvec('annuler');
        const page = monter({ annuler: false });
        await nextTick();

        expect(page.find('[data-testid="fenetre"]').exists()).toBe(false);
    });
});
