export interface MotifOption {
    label: string;
    value: string;
}

export const MOTIFS_AUGMENTATION: MotifOption[] = [
    { label: 'Après production', value: 'apres_production' },
    { label: 'Après achat', value: 'apres_achat' },
    { label: 'Retour', value: 'retour' },
    { label: 'Correction de stock', value: 'correction_stock' },
    { label: 'Autre', value: 'autre' },
];

/** Motifs d'inventaire seuls permis en diminution quand la catégorie du produit autorise une sortie
 * (ADR 0079, STK-003 — DestinationsSortieService::MOTIFS_DIMINUTION_INVENTAIRE). */
export const MOTIFS_DIMINUTION_INVENTAIRE: string[] = [
    'perte',
    'casse',
    'correction_stock',
];

export const MOTIFS_DIMINUTION: MotifOption[] = [
    { label: 'Perte', value: 'perte' },
    { label: 'Casse', value: 'casse' },
    { label: 'Don', value: 'don' },
    { label: 'Correction de stock', value: 'correction_stock' },
    { label: 'Sortie exceptionnelle', value: 'sortie_exceptionnelle' },
    { label: 'Autre', value: 'autre' },
];
