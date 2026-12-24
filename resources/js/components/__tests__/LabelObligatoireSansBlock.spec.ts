import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

/*
 * Standard A13 : `<Label required>` est un `flex` dont l'astérisque compense le `gap-2` par
 * `-ml-1`. La classe `block` annule le `flex` : l'astérisque chevauche alors la dernière lettre
 * du libellé (mesuré à -4 px). Ce test empêche la combinaison de revenir.
 */
const racine = join(process.cwd(), 'resources', 'js');

function fichiersVue(dossier: string): string[] {
    return readdirSync(dossier, { withFileTypes: true }).flatMap((entree) => {
        const chemin = join(dossier, entree.name);

        if (entree.isDirectory()) {
            return entree.name === 'node_modules' ? [] : fichiersVue(chemin);
        }

        return entree.name.endsWith('.vue') ? [chemin] : [];
    });
}

describe('<Label required>', () => {
    it("ne porte jamais la classe block, qui fait chevaucher l'astérisque et le libellé", () => {
        const fautifs = fichiersVue(racine).flatMap((fichier) => {
            const source = readFileSync(fichier, 'utf8');

            return [...source.matchAll(/<Label\b[^>]*>/g)]
                .filter(
                    ([balise]) =>
                        /\srequired\b/.test(balise) &&
                        /\bclass="[^"]*\bblock\b/.test(balise),
                )
                .map(
                    (correspondance) =>
                        `${relative(racine, fichier).replace(/\\/g, '/')}:${source.slice(0, correspondance.index).split('\n').length}`,
                );
        });

        expect(fautifs).toEqual([]);
    });
});
