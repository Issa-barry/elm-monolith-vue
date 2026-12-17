import { describe, expect, it } from 'vitest';
import {
    type CatalogueMotifsEcart,
    calculerEcart,
    ecartsSaisis,
    erreursSaisie,
    formaterEcart,
    libelleSens,
    motifObligatoire,
    motifsProposes,
    qualifierEcart,
    quantiteAQualifier,
} from '../saisieQuantites';

describe('saisieQuantites', () => {
    it('distingue une quantité vide de 0', () => {
        expect(calculerEcart(null, 10)).toBeNull();
        expect(calculerEcart(undefined, 10)).toBeNull();
        expect(calculerEcart(0, 10)).toBe(-10);
        expect(calculerEcart(0, 0)).toBe(0);
    });

    it.each([
        [null, null, '—', false, '—'],
        [0, 'conforme', 'Conforme', false, '0'],
        [-2, 'manquant', 'Manquant', true, '-2'],
        [3, 'surplus', 'Surplus', true, '+3'],
    ])(
        'calcule le sens d’un écart de %s',
        (ecart, sens, libelle, obligatoire, texte) => {
            expect(qualifierEcart(ecart)).toBe(sens);
            expect(libelleSens(qualifierEcart(ecart))).toBe(libelle);
            expect(motifObligatoire(ecart)).toBe(obligatoire);
            expect(formaterEcart(ecart)).toBe(texte);
        },
    );

    it('ne fait qualifier que la part non posée par le serveur (précommande)', () => {
        expect(quantiteAQualifier(-50, 40)).toBe(10);
        expect(quantiteAQualifier(-40, 40)).toBe(0);
        expect(motifObligatoire(-40, 40)).toBe(false);
    });

    it("propose les motifs de l'étape pour le sens calculé, aucun sans écart", () => {
        const catalogue = {
            reception_vente: {
                manquant: [{ value: 'refus_client', label: 'Refus du client' }],
                surplus: [],
            },
        } as unknown as CatalogueMotifsEcart;

        expect(motifsProposes(catalogue, 'reception_vente', -3)).toEqual([
            { value: 'refus_client', label: 'Refus du client' },
        ]);
        expect(motifsProposes(catalogue, 'reception_vente', 0)).toEqual([]);
        expect(motifsProposes(catalogue, 'reception_vente', null)).toEqual([]);
        expect(motifsProposes(catalogue, 'reception_vente', 2)).toEqual([]);
    });

    it("attribue tout l'écart à qualifier au motif choisi", () => {
        expect(ecartsSaisis(-5, 'casse', '  ')).toEqual([
            { motif: 'casse', quantite: 5, commentaire: null },
        ]);
        expect(ecartsSaisis(4, 'ajout_demande', ' Dépôt ')).toEqual([
            { motif: 'ajout_demande', quantite: 4, commentaire: 'Dépôt' },
        ]);
        expect(ecartsSaisis(-50, 'casse', '', 40)).toEqual([
            { motif: 'casse', quantite: 10, commentaire: null },
        ]);
        expect(ecartsSaisis(0, 'casse', '')).toEqual([]);
        expect(ecartsSaisis(-5, null, '')).toEqual([]);
    });

    it('signale chaque quantité vide, chaque écart sans motif et « Autre » sans commentaire', () => {
        expect(
            erreursSaisie([
                { article: 'Vide', quantite: null, ecart: null, motif: 'x' },
                { article: 'Conforme', quantite: 5, ecart: 0, motif: null },
                { article: 'Sans motif', quantite: 0, ecart: -5, motif: null },
                {
                    article: 'Autre',
                    quantite: 3,
                    ecart: -2,
                    motif: 'autre',
                    commentaire: '  ',
                },
                {
                    article: 'Motivé',
                    quantite: 6,
                    ecart: 1,
                    motif: 'ajout_demande',
                },
                {
                    article: 'Préparé',
                    quantite: 500,
                    ecart: -40,
                    motif: null,
                    nonPrepare: 40,
                },
            ]),
        ).toEqual([
            '« Vide » : saisissez la quantité (0 est accepté).',
            "« Sans motif » : indiquez le motif de l'écart (-5).",
            '« Autre » : précisez le motif « Autre » par un commentaire.',
        ]);
    });
});
