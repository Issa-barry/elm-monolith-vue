/**
 * Filtres Statut / Période des listes de commissions : plusieurs valeurs cochées s'unissent
 * (cf. CommissionStatutFilter / CommissionPeriodeFilter côté backend).
 */

export interface PeriodeCommissionOption {
    code: string;
    label: string;
}

/** Code du choix « Toutes les périodes » (CommissionPeriodeFilter::TOUTES). */
export const TOUTES_PERIODES = 'toutes';

/** Au-delà, l'en-tête affiche un décompte plutôt que la liste complète des libellés. */
const MAX_LIBELLES_PERIODES = 2;

/** Options du filtre Période : « Toutes les périodes » puis les périodes du serveur. */
export function optionsPeriodes(
    periodes: PeriodeCommissionOption[],
): { value: string; label: string }[] {
    return [
        { value: TOUTES_PERIODES, label: 'Toutes les périodes' },
        ...periodes.map((p) => ({ value: p.code, label: p.label })),
    ];
}

/** Période unique cochée (« Toutes les périodes » n'en est pas une), sinon null. */
export function periodeUniqueSelectionnee(codes: string[]): string | null {
    return codes.length === 1 && codes[0] !== TOUTES_PERIODES ? codes[0] : null;
}

export function libellePeriodes(
    codes: string[],
    periodes: PeriodeCommissionOption[],
): string {
    if (codes.length === 0 || codes.includes(TOUTES_PERIODES)) {
        return 'Toutes les périodes';
    }
    if (codes.length > MAX_LIBELLES_PERIODES) {
        return `${codes.length} périodes sélectionnées`;
    }

    return codes
        .map((code) => periodes.find((p) => p.code === code)?.label ?? code)
        .join(' + ');
}

/** Ajoute statut[] et periode[] aux paramètres d'export — mêmes clés que DataFilters. */
export function ajouterStatutsEtPeriodes(
    params: URLSearchParams,
    statuts: string[],
    periodes: string[],
): URLSearchParams {
    for (const statut of statuts) params.append('statut[]', statut);
    for (const periode of periodes) params.append('periode[]', periode);
    return params;
}
