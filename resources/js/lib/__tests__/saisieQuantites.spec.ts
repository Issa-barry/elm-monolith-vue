import { describe, expect, it } from 'vitest';
import {
    type CatalogueMotifsEcart,
    calculerEcart,
    commentaireEnvoye,
    ecartsSaisis,
    erreurPlafond,
    erreursSaisie,
    excedentEnvoye,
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

    it("attribue tout l'écart à qualifier au motif choisi, sans commentaire par ligne", () => {
        expect(ecartsSaisis(-5, 'casse')).toEqual([
            { motif: 'casse', quantite: 5 },
        ]);
        expect(ecartsSaisis(4, 'ajout_demande')).toEqual([
            { motif: 'ajout_demande', quantite: 4 },
        ]);
        expect(ecartsSaisis(-5, 'autre')).toEqual([
            { motif: 'autre', quantite: 5 },
        ]);
        expect(ecartsSaisis(0, 'casse')).toEqual([]);
        expect(ecartsSaisis(-5, null)).toEqual([]);
    });

    it('n’envoie le commentaire général que s’il est renseigné', () => {
        expect(commentaireEnvoye('')).toEqual({});
        expect(commentaireEnvoye('   ')).toEqual({});
        expect(commentaireEnvoye(' Client absent ')).toEqual({
            commentaire: 'Client absent',
        });
    });

    it('signale chaque quantité vide et chaque écart sans motif ; « Autre » suffit (ECLOG-005 révisée)', () => {
        expect(
            erreursSaisie([
                { article: 'Vide', quantite: null, ecart: null, motif: 'x' },
                { article: 'Conforme', quantite: 5, ecart: 0, motif: null },
                { article: 'Sans motif', quantite: 0, ecart: -5, motif: null },
                { article: 'Autre', quantite: 3, ecart: -2, motif: 'autre' },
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
            '« Négatif » : la quantité doit être un nombre positif ou nul.',
            '« Invalide » : la quantité doit être un nombre positif ou nul.',
        ]);
    });

    it('un seul motif par ligne : il couvre tout l’écart à qualifier (D8 révisée)', () => {
        expect(ecartsSaisis(-10, 'casse')).toHaveLength(1);
        // Précommande : la part non préparée reste posée par le serveur, le motif couvre le reste.
        expect(ecartsSaisis(-50, 'casse', 40)).toEqual([
            { motif: 'casse', quantite: 10 },
        ]);
        expect(ecartsSaisis(-50, 'casse', 50)).toEqual([]);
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

    it('contrôle l’excédent ouvert', () => {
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
    // ECLOG-003 et D3 : à la réception d'un transfert, le reçu est plafonné au chargé net des
    // retours ; la marchandise en trop se déclare comme excédent (ECLOG-010).
    describe('plafond de l’étape', () => {
        const reception = (
            quantite: number | null,
            plafond: number,
            detailPlafond: string,
        ) => ({
            article: 'Pack 500 ml',
            quantite,
            ecart: quantite === null ? null : quantite - plafond,
            motif: null,
            plafond,
            detailPlafond,
            excedentPossible: true,
        });

        it.each([
            [5, 5, 'chargé 5', null],
            [
                7,
                5,
                'chargé 5',
                '« Pack 500 ml » : 7 saisis, au plus 5 autorisés (chargé 5). Déclarez la marchandise en trop avec « Déclarer un excédent ».',
            ],
            [
                10,
                5,
                'chargé 5',
                '« Pack 500 ml » : 10 saisis, au plus 5 autorisés (chargé 5). Déclarez la marchandise en trop avec « Déclarer un excédent ».',
            ],
            [
                8,
                7,
                'chargé 10, retourné 3',
                '« Pack 500 ml » : 8 saisis, au plus 7 autorisés (chargé 10, retourné 3). Déclarez la marchandise en trop avec « Déclarer un excédent ».',
            ],
            [7, 7, 'chargé 10, retourné 3', null],
        ])(
            'reçu %s pour un plafond de %s (%s)',
            (quantite, plafond, detail, attendu) => {
                const ligne = reception(quantite, plafond, detail);
                expect(erreurPlafond(ligne)).toBe(attendu);
                // Au-delà du plafond, seul ce message est donné : aucun motif n'est demandé.
                expect(erreursSaisie([ligne])).toEqual(
                    attendu === null ? [] : [attendu],
                );
            },
        );

        it('sans excédent possible, ne propose pas de le déclarer ; sans plafond, rien', () => {
            expect(
                erreurPlafond({
                    article: 'Bidon',
                    quantite: 510,
                    ecart: 10,
                    motif: null,
                    plafond: 500,
                    detailPlafond: 'préparé 500',
                }),
            ).toBe(
                '« Bidon » : 510 saisis, au plus 500 autorisés (préparé 500).',
            );
            expect(
                erreurPlafond({
                    article: 'Bidon',
                    quantite: 510,
                    ecart: 10,
                    motif: null,
                    plafond: null,
                }),
            ).toBeNull();
            expect(
                erreurPlafond({
                    article: 'Bidon',
                    quantite: null,
                    ecart: null,
                    motif: null,
                    plafond: 5,
                }),
            ).toBeNull();
        });
    });
});
