import { describe, expect, it } from 'vitest';
import {
    libelleResolution,
    resumeApercuCategorie,
    resumeApercuProduit,
    type ApercuCategorie,
    type ResolutionDestination,
} from '../destinationsSortie';

function resolution(
    destination: ResolutionDestination['destination'],
    label: string,
    explication: string,
): ResolutionDestination {
    return {
        destination,
        destination_label: label,
        raison: destination === 'aucune' ? 'sans_reglage' : 'reglage',
        explication,
        categorie_id: 'c1',
        categorie_nom: 'Freins',
        categorie_source_id: null,
        categorie_source_nom: null,
        heritee: false,
    };
}

const aucune = resolution('aucune', 'Aucune', 'aucun réglage');
const vehicule = resolution('vehicule', 'Véhicule', 'hérité de « Pièces »');

function apercu(partiel: Partial<ApercuCategorie>): ApercuCategorie {
    return {
        avant: aucune,
        apres: vehicule,
        change: true,
        produits_concernes: 0,
        quantite_en_stock: 0,
        sous_categories_concernees: 0,
        sorties_en_cours: 0,
        transitions: [],
        ...partiel,
    };
}

describe('destinationsSortie', () => {
    it('affiche la destination et son origine', () => {
        expect(libelleResolution(vehicule)).toBe(
            'Véhicule (hérité de « Pièces »)',
        );
    });

    it('résume un changement de catégorie sans effet', () => {
        expect(resumeApercuCategorie(apercu({ change: false }))).toBe(
            'Aucun produit ne change de destination de sortie.',
        );
    });

    it('résume un changement sans produit géré en stock', () => {
        expect(resumeApercuCategorie(apercu({}))).toBe(
            'Sorties autorisées : Aucune → Véhicule. Aucun produit géré en stock n’est concerné pour l’instant.',
        );
    });

    it('résume les produits, sous-catégories et quantités concernés', () => {
        const texte = resumeApercuCategorie(
            apercu({
                produits_concernes: 2,
                sous_categories_concernees: 1,
                quantite_en_stock: 1200,
            }),
        );

        expect(texte).toContain('2 produits concernés, dont 1 sous-catégorie');
        expect(texte.replace(/\s/g, ' ')).toContain('1 200 en stock.');
    });

    it('signale les sorties en cours qui deviendraient refusées', () => {
        expect(
            resumeApercuCategorie(
                apercu({
                    produits_concernes: 1,
                    quantite_en_stock: 4,
                    sorties_en_cours: 2,
                }),
            ),
        ).toContain(
            '2 sorties en cours (demandées ou validées) seraient refusées à leur validation ou à leur remise.',
        );
        expect(
            resumeApercuProduit({
                avant: vehicule,
                apres: aucune,
                change: true,
                quantite_en_stock: 4,
                sorties_en_cours: 1,
            }),
        ).toContain(
            '1 sortie en cours (demandée ou validée) serait refusée à sa validation ou à sa remise.',
        );
    });

    it('résume le changement de catégorie d’un produit', () => {
        expect(
            resumeApercuProduit({
                avant: aucune,
                apres: vehicule,
                change: true,
                quantite_en_stock: 25,
                sorties_en_cours: 0,
            }),
        ).toBe(
            'Sorties autorisées : Aucune → Véhicule (hérité de « Pièces »), pour 25 en stock.',
        );
        expect(
            resumeApercuProduit({
                avant: vehicule,
                apres: vehicule,
                change: false,
                quantite_en_stock: 25,
                sorties_en_cours: 0,
            }),
        ).toBe(
            'Sorties autorisées inchangées : Véhicule (hérité de « Pièces »).',
        );
    });
});
