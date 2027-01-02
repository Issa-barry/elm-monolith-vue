import AlerteSurplusVehicule from '@/components/stock/AlerteSurplusVehicule.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('AlerteSurplusVehicule — titre selon la cause du blocage (RET-02)', () => {
    it("n'annonce pas un surplus quand le blocage vient d'un retour non réceptionné", () => {
        const message =
            "Chargement impossible : ce véhicule a un retour de la vente VNT-0001 qui n'a pas encore été réceptionné à l'agence.";
        const alerte = mount(AlerteSurplusVehicule, { props: { message } });

        expect(alerte.text()).toContain('Véhicule bloqué');
        expect(alerte.text()).toContain(message);
        expect(alerte.text().replace(message, '')).not.toMatch(/surplus/i);
    });

    it("n'affiche rien sans blocage", () => {
        const alerte = mount(AlerteSurplusVehicule, {
            props: { message: null },
        });

        expect(
            alerte.find('[data-testid="blocage-surplus-vehicule"]').exists(),
        ).toBe(false);
    });
});
