import { describe, expect, it } from 'vitest';
import {
    type CatalogueMotifsEcart,
    calculerEcart,
    ecartsRepartis,
    ecartsSaisis,
    erreursSaisie,
    excedentEnvoye,
    formaterEcart,
    libelleSens,
    motifObligatoire,
    motifsProposes,
    qualifierEcart,
    quantiteAQualifier,
    resteARepartir,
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
                { article: 'Négatif', quantite: -1, ecart: -6, motif: 'x' },
                { article: 'Invalide', quantite: NaN, ecart: NaN, motif: 'x' },
            ]),
        ).toEqual([
            '« Vide » : saisissez la quantité (0 est accepté).',
            "« Sans motif » : indiquez le motif de l'écart (-5).",
            '« Autre » : précisez le motif « Autre » par un commentaire.',
            '« Négatif » : la quantité doit être un nombre positif ou nul.',
            '« Invalide » : la quantité doit être un nombre positif ou nul.',
        ]);
    });

    const part = (
        motif: string | null,
        quantite: number | null,
        commentaire = '',
    ) => ({
        motif,
        quantite,
        commentaire,
    });

    it('répartit l’écart entre plusieurs motifs, un seul motif couvrant tout l’écart', () => {
        expect(ecartsRepartis(-10, [part('casse', 3, ' x ')])).toEqual([
            { motif: 'casse', quantite: 10, commentaire: 'x' },
        ]);
        expect(
            ecartsRepartis(-10, [part('casse', 7), part('autre', 3, ' Vol ')]),
        ).toEqual([
            { motif: 'casse', quantite: 7, commentaire: null },
            { motif: 'autre', quantite: 3, commentaire: 'Vol' },
        ]);
        // Précommande : la part non préparée reste au serveur, la répartition couvre le reste.
        expect(
            ecartsRepartis(-50, [part('casse', 6), part('autre', 4, 'x')], 40),
        ).toHaveLength(2);
        expect(ecartsRepartis(0, [part('casse', 7), part('autre', 3)])).toEqual(
            [],
        );
    });

    it('calcule le reste à répartir, nul avec un seul motif', () => {
        expect(resteARepartir(-10, [part('casse', null)])).toBe(0);
        expect(resteARepartir(-10, [part('casse', 7), part(null, null)])).toBe(
            3,
        );
        expect(resteARepartir(-10, [part('casse', 8), part('autre', 4)])).toBe(
            -2,
        );
        expect(
            resteARepartir(-50, [part('casse', 6), part('autre', 2)], 40),
        ).toBe(2);
    });

    it('n’envoie l’excédent que s’il est déclaré avec une quantité', () => {
        expect(excedentEnvoye(null)).toEqual({});
        expect(excedentEnvoye({ quantite: null, commentaire: 'x' })).toEqual(
            {},
        );
        expect(excedentEnvoye({ quantite: 3, commentaire: '  ' })).toEqual({
            quantite_excedent: 3,
            commentaire_excedent: null,
        });
        expect(
            excedentEnvoye({ quantite: 2, commentaire: ' Bidons ' }),
        ).toEqual({
            quantite_excedent: 2,
            commentaire_excedent: 'Bidons',
        });
    });

    it('contrôle chaque part d’une répartition et l’excédent ouvert', () => {
        const ligne = (parts: ReturnType<typeof part>[]) => ({
            article: 'Pack',
            quantite: 0,
            ecart: -10,
            motif: parts[0].motif,
            commentaire: parts[0].commentaire,
            parts,
        });

        expect(
            erreursSaisie([ligne([part('casse', 7), part(null, 3)])]),
        ).toEqual([
            "« Pack » : indiquez le motif de chaque part de l'écart (-10).",
        ]);
        expect(
            erreursSaisie([
                ligne([part('casse', 7), part('autre', null, 'x')]),
            ]),
        ).toEqual([
            '« Pack » : indiquez la quantité de chaque motif (au moins 1).',
        ]);
        expect(
            erreursSaisie([ligne([part('casse', 7), part('autre', 3)])]),
        ).toEqual([
            '« Pack » : précisez le motif « Autre » par un commentaire.',
        ]);
        expect(
            erreursSaisie([ligne([part('casse', 6), part('autre', 3, 'x')])]),
        ).toEqual([
            '« Pack » : les motifs couvrent 9 sur 10 à qualifier (écart -10).',
        ]);
        expect(
            erreursSaisie([ligne([part('casse', 7), part('autre', 3, 'x')])]),
        ).toEqual([]);
        expect(
            erreursSaisie([
                {
                    article: 'Pack',
                    quantite: 10,
                    ecart: 0,
                    motif: null,
                    excedent: { quantite: null, commentaire: '' },
                },
            ]),
        ).toEqual([
            "« Pack » : indiquez la quantité de l'excédent (au moins 1), ou retirez-le.",
        ]);
    });
});
