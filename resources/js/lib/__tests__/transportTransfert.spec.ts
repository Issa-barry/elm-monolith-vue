import { describe, expect, it } from 'vitest';
import {
    chargeDepassee,
    controlerCharge,
    manquesTransport,
    texteManquant,
    texteMesure,
    type LigneCharge,
} from '../transportTransfert';

const ligne = (patch: Partial<LigneCharge>): LigneCharge => ({
    nom: 'Pneu',
    poids_kg: 50,
    volume_m3: 0.1,
    quantite: 1,
    ...patch,
});

describe('charge totale d’un véhicule (ADR 0084)', () => {
    it('refuse 900 kg + 150 kg sur 1 000 kg et annonce 50 kg en trop', () => {
        const controle = controlerCharge(
            { charge_utile_kg: 1000, volume_utile_m3: null },
            [
                ligne({ poids_kg: 9, quantite: 100 }),
                ligne({ poids_kg: 15, quantite: 10 }),
            ],
        );

        expect(controle.poids).toMatchObject({
            resultat: 'depassement',
            total: 1050,
            depassement: 50,
        });
        expect(texteMesure(controle.poids, 'kg')).toBe(
            'Dépassement · 1 050 kg / 1 000 kg, soit 50 kg en trop',
        );
        expect(controle.volume.resultat).toBe('non_controle');
        expect(chargeDepassee(controle)).toBe(true);
    });

    it('accepte la limite exacte sans erreur d’arrondi', () => {
        const controle = controlerCharge(
            { charge_utile_kg: 0.3, volume_utile_m3: 0.3 },
            [ligne({ poids_kg: 0.1, volume_m3: 0.1, quantite: 3 })],
        );

        expect(controle.poids.resultat).toBe('conforme');
        expect(controle.volume.resultat).toBe('conforme');
    });

    it('annonce un contrôle incomplet et nomme le produit et ses mesures', () => {
        const controle = controlerCharge(
            { charge_utile_kg: 1000, volume_utile_m3: 5 },
            [
                ligne({}),
                ligne({ nom: 'Filtre', poids_kg: null, volume_m3: null }),
            ],
        );

        expect(controle.poids.resultat).toBe('incomplet');
        expect(texteMesure(controle.poids, 'kg')).toContain('50 kg connus');
        expect(controle.manquants.map(texteManquant)).toEqual([
            'Filtre (poids et volume)',
        ]);
        expect(chargeDepassee(controle)).toBe(false);
    });

    it('un total connu qui dépasse reste un dépassement malgré une mesure manquante', () => {
        const controle = controlerCharge({ charge_utile_kg: 40 }, [
            ligne({}),
            ligne({ nom: 'Filtre', poids_kg: null }),
        ]);

        expect(controle.poids.resultat).toBe('depassement');
    });
});

describe('transport à compléter', () => {
    const vide = {
        mode_transport: null,
        vehicule_id: null,
        transporteur_nom: '',
        transporteur_telephone: '',
        transport_reference: '',
    };

    it('le mode est facultatif à la demande, obligatoire ensuite', () => {
        expect(manquesTransport(vide, false)).toEqual([]);
        expect(manquesTransport(vide, true)).toEqual(['le moyen de transport']);
    });

    it('exige le véhicule ou le nom du transporteur, jamais le téléphone', () => {
        expect(
            manquesTransport({ ...vide, mode_transport: 'flotte' }, false),
        ).toEqual(['le véhicule']);
        expect(
            manquesTransport(
                { ...vide, mode_transport: 'autre', transporteur_nom: '  ' },
                false,
            ),
        ).toEqual(['le nom du transporteur']);
        expect(
            manquesTransport(
                {
                    ...vide,
                    mode_transport: 'autre',
                    transporteur_nom: 'Porteur',
                },
                true,
            ),
        ).toEqual([]);
    });
});
