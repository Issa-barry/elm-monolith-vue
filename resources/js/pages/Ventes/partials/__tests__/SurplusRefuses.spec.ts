import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import SurplusRefuses, { type SurplusRefuse } from '../SurplusRefuses.vue';

vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));

function surplus(surcharge: Partial<SurplusRefuse> = {}): SurplusRefuse {
    return {
        id: 'p1',
        produit: 'Pack',
        quantite: 100,
        motif_label: 'Erreur de chargement',
        traitement_label: 'Refusé par le client',
        statut: 'retour_en_cours',
        statut_label: 'Retour en cours',
        regularisation_id: 'r1',
        arrivee_confirmee_at: null,
        peut_confirmer_arrivee: true,
        ...surcharge,
    };
}

function monter(liste: SurplusRefuse[]) {
    return mount(SurplusRefuses, {
        props: {
            commandeId: 'c1',
            surplus: liste,
        },
        global: { stubs: { StatusDot: true } },
    });
}

describe('SurplusRefuses', () => {
    beforeEach(() => vi.mocked(router.post).mockClear());

    it('affiche le surplus refusé, son arrivée à confirmer et le blocage du véhicule, pas de l’encaissement', () => {
        const wrapper = monter([surplus()]);

        expect(wrapper.text()).toContain(
            'Pack · surplus de 100 · Erreur de chargement',
        );
        expect(wrapper.text()).toContain("Arrivée à l'agence à confirmer");
        const texte = wrapper.find('[data-testid="vehicule-bloque"]').text();
        expect(texte).toContain('ne peut pas préparer de nouveau chargement');
        expect(texte).toContain("L'encaissement reste possible");
    });

    it('confirme l’arrivée une seule fois malgré un double clic', async () => {
        const wrapper = monter([surplus()]);
        const bouton = wrapper.find(
            '[data-testid="confirmer-arrivee-surplus-p1"]',
        );

        await bouton.trigger('click');
        await bouton.trigger('click');

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenCalledWith(
            '/backoffice/ventes/c1/surplus/r1/arrivee',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('arrivée confirmée ou sans droit : aucun bouton, plus de blocage', () => {
        const wrapper = monter([
            surplus({
                statut: 'regularisee',
                arrivee_confirmee_at: '21/12/2026 08:15',
                peut_confirmer_arrivee: false,
            }),
        ]);

        expect(
            wrapper
                .find('[data-testid="confirmer-arrivee-surplus-p1"]')
                .exists(),
        ).toBe(false);
        expect(wrapper.text()).toContain(
            "Arrivée à l'agence confirmée le 21/12/2026 08:15",
        );
        expect(wrapper.find('[data-testid="vehicule-bloque"]').exists()).toBe(
            false,
        );
    });
});
