import { formatGNF } from '@/lib/utils';
import { describe, expect, it } from 'vitest';

describe('formatGNF', () => {
    it('sépare les milliers par une espace normale et arrondit à l’unité', () => {
        expect(formatGNF(0)).toBe('0 GNF');
        expect(formatGNF(999)).toBe('999 GNF');
        expect(formatGNF(120_000)).toBe('120 000 GNF');
        expect(formatGNF(1_234_567)).toBe('1 234 567 GNF');
        expect(formatGNF(1234.5)).toBe('1 235 GNF');
        expect(formatGNF(1234.4)).toBe('1 234 GNF');
    });

    it('accepte les montants reçus du serveur sous forme de texte', () => {
        expect(formatGNF('1500.00')).toBe('1 500 GNF');
        expect(formatGNF('2500.5')).toBe('2 501 GNF');
    });

    it('affiche 0 pour une valeur absente', () => {
        expect(formatGNF(null)).toBe('0 GNF');
        expect(formatGNF(undefined)).toBe('0 GNF');
    });

    it('garde le signe des montants négatifs, sans jamais afficher -0', () => {
        expect(formatGNF(-1234)).toBe('-1 234 GNF');
        expect(formatGNF(-1500.4)).toBe('-1 500 GNF');
        expect(formatGNF(-0.4)).toBe('0 GNF');
        expect(formatGNF(-0.0000001)).toBe('0 GNF');
    });
});
