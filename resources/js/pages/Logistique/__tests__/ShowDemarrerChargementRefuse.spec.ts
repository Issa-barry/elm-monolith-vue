import LogistiqueShow from '@/pages/Logistique/Show.vue';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const routeur = vi.hoisted(() => ({ post: vi.fn(), visit: vi.fn() }));
const notifications = vi.hoisted(() => ({ add: vi.fn() }));

vi.mock('primevue/usetoast', () => ({ useToast: () => notifications }));
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { template: '<a><slot /></a>' },
    router: routeur,
    usePage: () => ({ props: { auth: { permissions: {} } }, url: '/' }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const MESSAGE =
    "Chargement impossible : ce véhicule possède un surplus provenant du transfert TRF-201226-001 qui n'a pas encore été régularisé.";

const transfert = {
    id: 12,
    reference: 'TRF-311226-001',
    site_source_nom: 'Usine',
    site_source_id: 1,
    site_destination_nom: 'Matoto',
    site_destination_id: 2,
    vehicule_id: 3,
    vehicule_nom: 'Camion 1',
    immatriculation: 'RC-0001',
    equipe_livraison_id: null,
    equipe_nom: null,
    statut: 'brouillon',
    statut_label: 'Préparation',
    statut_dot_class: '',
    date_depart_prevue: null,
    date_depart_reelle: null,
    date_arrivee_prevue: null,
    date_arrivee_reelle: null,
    notes: null,
    createur: null,
    validation_reception: null,
    validated_by_nom: null,
    validated_at: null,
    validation_motif: null,
    lignes: [],
    commission: null,
    commission_generique_genere: false,
    commission_generique_montant_total: 0,
    commission_generique_livreurs: [],
    commission_statut: null,
    commission_statut_label: null,
    is_brouillon: true,
    is_cloture: false,
    is_terminal: false,
    is_annule: false,
    is_retourne: false,
    is_editable: true,
    created_at: '2026-12-31T10:00:00Z',
    retours: [],
    mode_transport: 'flotte' as const,
    mode_transport_label: 'Véhicule de la flotte',
    transporteur_nom: null,
    transporteur_telephone: null,
    transport_reference: null,
    controle_charge: null,
    commission_attendue: true,
};

const monter = () =>
    shallowMount(LogistiqueShow, {
        props: {
            transfert,
            contexte: 'transferts',
            motifs_ecart: {} as never,
            traitements_surplus: [],
            regularisations: {
                parts: [],
                raison_decision_impossible: null,
                raison_invalidation_impossible: null,
            },
            can_avancer: true,
            can_valider_reception: false,
            can_annuler: true,
            can_update: true,
            can_organiser_transport: false,
            vehicules_possibles: [],
            modes_transport: [],
            can_valider_reception_admin: false,
            can_enregistrer_retour: false,
            motifs_retour: [],
            can_changer_destination: false,
            destinations_possibles: [],
            motifs_changement_destination: [],
            date_du_jour: '2026-12-31',
            activites: [],
        },
        global: {
            renderStubDefaultSlot: true,
            stubs: { teleport: true },
        },
    });

describe('Transfert logistique — « Démarrer le chargement » refusé (SUR-25)', () => {
    beforeEach(() => {
        window.matchMedia = vi.fn().mockReturnValue({
            matches: false,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
        });
        routeur.post.mockReset();
        notifications.add.mockReset();
    });

    it('affiche la raison du refus du serveur', async () => {
        routeur.post.mockImplementation(
            (_url: string, _data: unknown, options: Record<string, any>) => {
                options.onError({ statut: MESSAGE });
                options.onFinish();
            },
        );
        const page = monter();

        const bouton = page
            .findAll('button-stub')
            .find((b) => b.text().includes('Démarrer le chargement'));
        expect(bouton).toBeDefined();
        await bouton!.trigger('click');
        await flushPromises();

        expect(routeur.post).toHaveBeenCalledWith(
            '/backoffice/logistique/12/statut/avancer',
            {},
            expect.any(Object),
        );
        expect(notifications.add).toHaveBeenCalledWith(
            expect.objectContaining({ severity: 'error', detail: MESSAGE }),
        );
    });
});
