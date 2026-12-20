import { watch } from 'vue';

interface FormulaireAvecErreurs {
    data(): object;
    errors: Partial<Record<string, string>>;
    clearErrors(...champs: string[]): unknown;
}

function aplatir(
    valeur: unknown,
    chemin: string,
    resultat: Map<string, unknown>,
): Map<string, unknown> {
    if (valeur !== null && typeof valeur === 'object') {
        for (const [cle, sousValeur] of Object.entries(valeur)) {
            aplatir(sousValeur, chemin ? `${chemin}.${cle}` : cle, resultat);
        }
    } else {
        resultat.set(chemin, valeur);
    }

    return resultat;
}

function cheminsModifies(
    avant: Map<string, unknown>,
    apres: Map<string, unknown>,
): string[] {
    const chemins = new Set([...avant.keys(), ...apres.keys()]);

    return [...chemins].filter((c) => avant.get(c) !== apres.get(c));
}

const concerne = (erreur: string, chemin: string): boolean =>
    erreur === chemin ||
    chemin.startsWith(`${erreur}.`) ||
    erreur.startsWith(`${chemin}.`);

/**
 * Efface l'erreur d'un champ dès que sa valeur change (standards A14) : un message du serveur
 * décrit la saisie envoyée, il ne reste pas sous un champ déjà corrigé. Clés imbriquées comprises
 * (« lignes.0.quantite ») ; l'erreur d'un parent (« lignes ») tombe quand l'un de ses champs change.
 */
export function useEffacerErreursALaSaisie(form: FormulaireAvecErreurs): void {
    watch(
        () => aplatir(form.data(), '', new Map()),
        (apres, avant) => {
            const modifies = cheminsModifies(avant, apres);
            const aEffacer = Object.keys(form.errors).filter((erreur) =>
                modifies.some((chemin) => concerne(erreur, chemin)),
            );
            if (aEffacer.length > 0) {
                form.clearErrors(...aEffacer);
            }
        },
    );
}
