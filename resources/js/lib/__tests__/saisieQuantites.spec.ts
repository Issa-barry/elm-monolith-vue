import { describe, expect, it } from 'vitest';
import {
    calculerEcart,
    erreursSaisie,
    formaterEcart,
    motifObligatoire,
    qualifierEcart,
} from '../saisieQuantites';

describe('saisieQuantites', () => {
    it('distingue une quantité vide de 0', () => {
        expect(calculerEcart(null, 10)).toBeNull();
        expect(calculerEcart(undefined, 10)).toBeNull();
        expect(calculerEcart(0, 10)).toBe(-10);
        expect(calculerEcart(0, 0)).toBe(0);
    });

    it.each([
        [null, null, false, '—'],
        [0, 'conforme', false, '0'],
        [-2, 'manquant', true, '-2'],
        [3, 'surplus', true, '+3'],
    ])('qualifie un écart de %s', (ecart, type, obligatoire, texte) => {
        expect(qualifierEcart(ecart)).toBe(type);
        expect(motifObligatoire(ecart)).toBe(obligatoire);
        expect(formaterEcart(ecart)).toBe(texte);
    });

    it('signale chaque quantité vide et chaque écart sans motif', () => {
        expect(
            erreursSaisie([
                { article: 'Vide', quantite: null, ecart: null, motif: 'x' },
                { article: 'Conforme', quantite: 5, ecart: 0, motif: '' },
                { article: 'Espaces', quantite: 0, ecart: -5, motif: '  ' },
                { article: 'Motivé', quantite: 6, ecart: 1, motif: 'Bonus' },
            ]),
        ).toEqual([
            '« Vide » : saisissez la quantité (0 est accepté).',
            "« Espaces » : indiquez le motif de l'écart (-5).",
        ]);
    });
});
