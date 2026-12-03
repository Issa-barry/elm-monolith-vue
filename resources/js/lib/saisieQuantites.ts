/**
 * Saisie des quantités au chargement et à la réception, ventes et transferts (ADR 0074) : chaque
 * quantité est saisie (0 compris) et tout écart a un motif. Le serveur applique les mêmes règles
 * (App\Support\Stock\SaisieQuantites) ; ces contrôles évitent seulement un aller-retour.
 */

export interface LigneSaisie {
    article: string;
    quantite: number | null;
    /** null tant que la quantité n'est pas saisie. */
    ecart: number | null;
    motif: string;
}

/** Écart d'une quantité saisie ; null tant qu'elle est vide (0 est une vraie valeur). */
export function calculerEcart(
    quantite: number | null | undefined,
    reference: number,
): number | null {
    return quantite === null || quantite === undefined
        ? null
        : quantite - reference;
}

export function qualifierEcart(ecart: number | null): string | null {
    if (ecart === null) return null;
    if (ecart === 0) return 'conforme';
    return ecart < 0 ? 'manquant' : 'surplus';
}

export function motifObligatoire(ecart: number | null): boolean {
    return ecart !== null && ecart !== 0;
}

export function formaterEcart(ecart: number | null): string {
    if (ecart === null) return '—';
    return ecart > 0 ? `+${ecart}` : String(ecart);
}

export function classeEcart(ecart: number | null): string {
    if (ecart === null || ecart === 0) return 'text-muted-foreground';
    return ecart < 0 ? 'text-red-600' : 'text-amber-600';
}

/** Messages à afficher avant l'envoi ; vide quand la saisie est complète. */
export function erreursSaisie(lignes: LigneSaisie[]): string[] {
    return lignes.flatMap(({ article, quantite, ecart, motif }) => {
        if (quantite === null || quantite === undefined) {
            return [`« ${article} » : saisissez la quantité (0 est accepté).`];
        }
        if (motifObligatoire(ecart) && motif.trim() === '') {
            return [
                `« ${article} » : indiquez le motif de l'écart (${formaterEcart(ecart)}).`,
            ];
        }
        return [];
    });
}
