import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import DetailEtapeActivite from '../DetailEtapeActivite.vue';

const espaces = (texte: string) => texte.replace(/[  ]/g, ' ');

const RECEPTION = {
    quantite: 300,
    montant_avant: 9500000,
    montant_apres: 5700000,
    lignes: [
        {
            produit: 'Pack Bouteille de 1500ml',
            reference: 500,
            quantite: 300,
            ecart: -200,
            sens: 'manquant',
            motifs: [
                {
                    code: 'casse',
                    motif: 'Casse',
                    quantite: 200,
                    commentaire: null,
                },
            ],
        },
    ],
};

describe('DetailEtapeActivite', () => {
    it('détaille la réception validée : accepté, écart, motif et montant', () => {
        const texte = espaces(
            mount(DetailEtapeActivite, {
                props: { action: 'reception_validee', details: RECEPTION },
            }).text(),
        );

        expect(texte).toContain('Détail par produit');
        expect(texte).toContain(
            'Pack Bouteille de 1500ml : 300 acceptées sur 500 chargées',
        );
        expect(texte).toContain('Écart −200 : Casse 200');
        expect(texte).toContain(
            'Montant recalculé : 9 500 000 GNF → 5 700 000 GNF',
        );
    });

    it('affiche le commentaire général de l’étape, sans remplacer les motifs (ECLOG-005 révisée)', () => {
        const wrapper = mount(DetailEtapeActivite, {
            props: {
                action: 'reception_validee',
                details: {
                    ...RECEPTION,
                    commentaire: '  Client absent à 10 h  ',
                },
            },
        });

        expect(
            wrapper.find('[data-testid="activite-commentaire-etape"]').text(),
        ).toBe('Commentaire : Client absent à 10 h');
        expect(espaces(wrapper.text())).toContain('Écart −200 : Casse 200');

        // Ancienne trace, sans commentaire général : rien n'est ajouté.
        expect(
            mount(DetailEtapeActivite, {
                props: { action: 'reception_validee', details: RECEPTION },
            })
                .find('[data-testid="activite-commentaire-etape"]')
                .exists(),
        ).toBe(false);
    });

    it('n’affiche rien pour une autre action ou une entrée sans détail', () => {
        expect(
            mount(DetailEtapeActivite, {
                props: { action: 'encaissement_recu', details: RECEPTION },
            })
                .find('details')
                .exists(),
        ).toBe(false);
        expect(
            mount(DetailEtapeActivite, {
                props: {
                    action: 'chargement_valide',
                    details: { quantite: 500 },
                },
            })
                .find('details')
                .exists(),
        ).toBe(false);
    });

    it('détaille la réception d’un transfert sans montant', () => {
        const texte = espaces(
            mount(DetailEtapeActivite, {
                props: {
                    action: 'reception_validee',
                    details: {
                        etape: 'reception_transfert',
                        quantite: 95,
                        lignes: [
                            {
                                produit: 'Bidon',
                                reference: 100,
                                quantite: 95,
                                ecart: -5,
                                sens: 'manquant',
                                excedent: 0,
                                motifs: [
                                    {
                                        code: 'casse',
                                        motif: 'Casse',
                                        quantite: 5,
                                        commentaire: null,
                                    },
                                ],
                            },
                        ],
                    },
                },
            }).text(),
        );

        expect(texte).toContain('Bidon : 95 reçues sur 100 attendues');
        expect(texte).toContain('Écart −5 : Casse 5');
        expect(texte).not.toContain('Montant recalculé');
    });
});
