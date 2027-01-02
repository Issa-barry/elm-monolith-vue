import { controlerCharge } from '@/lib/transportTransfert';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ControleCharge from '../partials/ControleCharge.vue';

describe('résultat du contrôle de charge', () => {
    it('un véhicule sans limite est « Non contrôlé », jamais « Conforme »', () => {
        const controle = controlerCharge({}, [
            { nom: 'Pneu', poids_kg: 9, volume_m3: null, quantite: 2 },
        ]);
        const texte = mount(ControleCharge, { props: { controle } }).text();

        expect(texte).toContain('Poids : Non contrôlé');
        expect(texte).toContain('Volume : Non contrôlé');
        expect(texte).not.toContain('Conforme');
    });

    it('juge séparément le poids et le volume (critère 25)', () => {
        const controle = controlerCharge(
            { charge_utile_kg: 100, volume_utile_m3: 5 },
            [{ nom: 'Pneu', poids_kg: 9, volume_m3: null, quantite: 2 }],
        );
        const page = mount(ControleCharge, { props: { controle } });

        expect(page.get('[data-testid="controle-poids"]').text()).toBe(
            'Poids : Conforme · 18 kg / 100 kg',
        );
        expect(page.get('[data-testid="controle-volume"]').text()).toContain(
            'Contrôle incomplet',
        );
        expect(page.get('[data-testid="controle-manquants"]').text()).toContain(
            'Pneu (volume)',
        );
    });
});
