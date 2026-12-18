import { describe, expect, it } from 'vitest';
import {
    etapeDeLAction,
    lignesEtape,
    lignesRetour,
    resumeActivite,
    texteEcart,
    texteEtape,
    texteMontantRecalcule,
    texteQuantites,
    texteRetour,
} from '../activiteVente';

const espaces = (texte: string) => texte.replace(/[  ]/g, ' ');

describe('resumeActivite', () => {
    it('affiche le montant d’un acompte ou d’un remboursement', () => {
        expect(espaces(resumeActivite({ montant: 2000000 }))).toBe(
            '2 000 000 GNF',
        );
    });

    it('additionne les quantités par ligne de la préparation et du retrait', () => {
        expect(espaces(resumeActivite({ quantites: { a: 500, b: 40 } }))).toBe(
            '540 unités',
        );
    });

    it('résume la création d’une précommande : acompte et date prévue', () => {
        expect(
            espaces(
                resumeActivite({
                    date_remise_prevue: '2026-10-06',
                    acompte: 2000000,
                }),
            ),
        ).toBe('Acompte 2 000 000 GNF · Remise prévue le 06/10/2026');
    });

    it('indique le nouveau mode de remise et le véhicule', () => {
        expect(
            resumeActivite({ mode: 'livraison', vehicule: 'Abarry (AI3462)' }),
        ).toBe('Livraison · Abarry (AI3462)');
        expect(resumeActivite({ mode: 'retrait', vehicule: null })).toBe(
            'Retrait',
        );
    });

    it('n’affiche rien sans détail utile', () => {
        expect(resumeActivite(null)).toBe('');
        expect(resumeActivite({ motif: 'Client absent', acompte: 0 })).toBe('');
    });
});

// Trace figée d'un chargement validé (VTE-171226-001) : 540 demandés, 500 chargés, Casse 40.
const CHARGEMENT = [
    {
        produit: 'Pack Bouteille de 1500ml',
        reference: 540,
        quantite: 500,
        ecart: -40,
        sens: 'manquant',
        motifs: [
            { code: 'casse', motif: 'Casse', quantite: 40, commentaire: null },
        ],
    },
];

describe('trace des étapes logistiques', () => {
    it('décrit les quantités selon l’étape', () => {
        const [ligne] = lignesEtape(CHARGEMENT);
        expect(texteQuantites(ligne, 'chargement')).toBe(
            'Pack Bouteille de 1500ml : 500 chargées sur 540 demandées',
        );
        expect(
            texteQuantites(
                { ...ligne, reference: 500, quantite: 300 },
                'reception',
            ),
        ).toBe('Pack Bouteille de 1500ml : 300 acceptées sur 500 chargées');
    });

    it('détaille l’écart et ses motifs, rien pour une ligne conforme', () => {
        const [ligne] = lignesEtape(CHARGEMENT);
        expect(texteEcart(ligne)).toBe('Écart −40 : Casse 40');
        expect(
            texteEcart({
                ...ligne,
                ecart: 100,
                motifs: [
                    {
                        code: 'erreur_chargement',
                        motif: 'Erreur de chargement',
                        quantite: 100,
                        commentaire: 'Palette en plus',
                    },
                ],
            }),
        ).toBe('Écart +100 : Erreur de chargement 100 (Palette en plus)');
        expect(texteEcart({ ...ligne, ecart: 0, motifs: [] })).toBe('');
    });

    it('écrit une ligne par produit dans l’historique', () => {
        expect(texteEtape(CHARGEMENT, 'chargement')).toBe(
            'Pack Bouteille de 1500ml : 500 chargées sur 540 demandées — Écart −40 : Casse 40',
        );
        expect(texteEtape(null, 'reception')).toBe('—');
    });

    it('ignore les entrées sans détail (journal d’avant la trace)', () => {
        expect(lignesEtape(undefined)).toEqual([]);
        expect(lignesEtape([{ quantite: 500 }])).toEqual([]);
    });

    it('indique le montant recalculé seulement s’il a changé', () => {
        expect(
            espaces(
                texteMontantRecalcule({
                    montant_avant: 9500000,
                    montant_apres: 5700000,
                }),
            ),
        ).toBe('Montant recalculé : 9 500 000 GNF → 5 700 000 GNF');
        expect(
            texteMontantRecalcule({ montant_avant: 100, montant_apres: 100 }),
        ).toBe('');
        expect(texteMontantRecalcule({ quantite: 500 })).toBe('');
    });
});

describe('trace des étapes d’un transfert', () => {
    it('reconnaît l’étape d’un transfert par son détail', () => {
        const transfert = { etape: 'reception_transfert' };
        expect(etapeDeLAction('reception_validee', transfert)).toBe(
            'reception_transfert',
        );
        expect(etapeDeLAction('reception_invalidee', transfert)).toBe(
            'reception_annulee',
        );
        expect(
            etapeDeLAction('chargement_valide', {
                etape: 'chargement_transfert',
            }),
        ).toBe('chargement');
        expect(etapeDeLAction('reception_validee')).toBe('reception');
        expect(etapeDeLAction('reception_invalidee')).toBeNull();
    });

    it('compare le reçu à l’attendu et nomme la réception annulée', () => {
        const [ligne] = lignesEtape([
            { produit: 'Bidon', reference: 100, quantite: 90, ecart: -10 },
        ]);
        expect(texteQuantites(ligne, 'reception_transfert')).toBe(
            'Bidon : 90 reçues sur 100 attendues',
        );
        expect(texteQuantites(ligne, 'reception_annulee')).toBe(
            'Bidon : 90 reçues annulées sur 100 attendues',
        );
    });

    it('affiche l’excédent déclaré sur une ligne sans écart', () => {
        const [ligne] = lignesEtape([
            {
                produit: 'Bidon',
                reference: 100,
                quantite: 100,
                ecart: 0,
                motifs: [
                    {
                        code: 'excedent_constate',
                        motif: 'Excédent constaté',
                        quantite: 1,
                        commentaire: 'Autre lot',
                    },
                ],
            },
        ]);
        expect(texteEcart(ligne)).toBe('Excédent constaté 1 (Autre lot)');
    });

    it('détaille un retour par produit', () => {
        const lignes = lignesRetour([
            { produit: 'Bidon', quantite: 30, quantite_chargee: 100 },
            { quantite: 5 },
        ]);
        expect(lignes).toHaveLength(1);
        expect(texteRetour(lignes[0])).toBe(
            'Bidon : 30 retournées sur 100 chargées',
        );
        expect(lignesRetour(undefined)).toEqual([]);
    });
});
