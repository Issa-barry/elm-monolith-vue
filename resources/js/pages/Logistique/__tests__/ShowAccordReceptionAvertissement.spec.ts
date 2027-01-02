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

const AVERTISSEMENT =
    'Surplus de 2 laissé en attente : Stock disponible insuffisant au site source.';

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
    statut: 'reception',
    statut_label: 'Réception',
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
    is_brouillon: false,
    is_cloture: false,
    is_terminal: false,
    is_annule: false,
    is_retourne: false,
    is_editable: false,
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
            can_avancer: false,
            can_valider_reception: false,
            can_annuler: false,
            can_update: false,
            can_organiser_transport: false,
            vehicules_possibles: [],
            modes_transport: [],
            can_valider_reception_admin: true,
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
            stubs: {
                teleport: true,
                // Le bouton « Oui, approuver » est dans le pied de la fenêtre.
                Dialog: {
                    template: '<div><slot /><slot name="footer" /></div>',
                },
            },
        },
    });

/** Approuve la réception, le serveur répondant avec les messages flash donnés. */
async function approuver(flash: Record<string, string | null>) {
    routeur.post.mockImplementation(
        (_url: string, _data: unknown, options: Record<string, any>) => {
            options.onSuccess({ props: { flash } });
            options.onFinish();
        },
    );
    const page = monter();

    const bouton = page
        .findAll('button-stub')
        .find((b) => b.text().includes('Oui, approuver'));
    expect(bouton).toBeDefined();
    await bouton!.trigger('click');
    await flushPromises();

    expect(routeur.post).toHaveBeenCalledWith(
        '/backoffice/logistique/12/validation-reception',
        expect.objectContaining({ decision: 'accord' }),
        expect.any(Object),
    );
}

describe('Transfert logistique — avertissement à l’accord de la réception (SUR-08)', () => {
    beforeEach(() => {
        window.matchMedia = vi.fn().mockReturnValue({
            matches: false,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
        });
        routeur.post.mockReset();
        notifications.add.mockReset();
    });

    it('affiche le succès puis l’avertissement du serveur, en orange', async () => {
        await approuver({
            success: 'Réception approuvée. Commission générée automatiquement.',
            warning: AVERTISSEMENT,
        });

        expect(notifications.add).toHaveBeenCalledTimes(2);
        expect(notifications.add).toHaveBeenNthCalledWith(
            1,
            expect.objectContaining({ severity: 'success' }),
        );
        expect(notifications.add).toHaveBeenNthCalledWith(
            2,
            expect.objectContaining({
                severity: 'warn',
                detail: AVERTISSEMENT,
            }),
        );
    });

    it('n’affiche que le succès sans avertissement du serveur', async () => {
        await approuver({
            success: 'Réception approuvée. Commission générée automatiquement.',
            warning: null,
        });

        expect(notifications.add).toHaveBeenCalledTimes(1);
        expect(notifications.add).toHaveBeenCalledWith(
            expect.objectContaining({ severity: 'success' }),
        );
    });
});
