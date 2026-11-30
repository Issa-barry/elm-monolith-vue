/** Tableau de bord des écarts de stock, Stat-Écarts (docs/tableau-de-bord-ecarts.md). */

export type TypeEcartFiltre = 'manquant' | 'surplus' | 'informatique';

export interface CartesEcarts {
    /** Transferts avec au moins une ligne en écart, tous articles. */
    transferts: number;
    /** Lignes en écart, tous articles. */
    lignes: number;
    /** Quantités manquantes de l'article choisi. */
    manquants: number;
    /** Quantités en surplus de l'article choisi. */
    surplus: number;
    /** Lignes dont le journal du stock ne correspond pas aux quantités déclarées, tous articles. */
    informatiques: number;
    transferts_informatiques: number;
}

export interface EvolutionEcarts {
    granularite: 'jour' | 'mois';
    tranches: { cle: string; label: string }[];
    manquants: number[];
    surplus: number[];
}

export interface AgenceEcarts {
    id: string;
    label: string;
    lignes: number;
    manquants: number;
    surplus: number;
}

export interface ArticleEcarts {
    id: string;
    label: string;
    lignes: number;
    manquants: number;
    surplus: number;
    informatiques: number;
}

export interface ActiviteEcart {
    action: string;
    label: string;
    par: string | null;
    le: string;
}

export interface MouvementEcart {
    type: 'Entrée' | 'Sortie';
    site: string;
    quantite: number;
    le: string;
    annule: boolean;
    contre_mouvement: boolean;
}

export interface LigneEcart {
    id: string;
    transfert_id: string;
    reference: string;
    date_arrivee: string;
    source: string;
    destination: string;
    article: string;
    demandee: number | null;
    chargee: number;
    recue: number;
    retournee: number;
    ecart: number;
    ecart_type: string | null;
    ecart_type_label: string | null;
    ecart_motif: string | null;
    validation_motif: string | null;
    vehicule: string | null;
    livreurs: string[];
    charge_par: string | null;
    recu_par: string | null;
    valide_par: string | null;
    validation: string | null;
    invalidations: number;
    anomalies: string[];
    historique: ActiviteEcart[];
    mouvements: MouvementEcart[];
}
