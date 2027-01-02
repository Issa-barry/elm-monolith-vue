export interface DepenseRow {
    id: string;
    montant: number;
    date_depense: string;
    statut: string;
    statut_label: string;
    commentaire: string | null;
    type: {
        id: string;
        libelle: string;
        categorie: string;
        categorie_label: string;
    } | null;
    beneficiaire_type: string | null;
    beneficiaire_id: string | null;
    beneficiaire_label: string | null;
    beneficiaire_telephone: string | null;
    vehicule_id: string | null;
    vehicule_nom: string | null;
    vehicule_immatriculation: string | null;
    commande_reference: string | null;
    sans_commande: boolean;
    site: { id: string; nom: string } | null;
    user: { id: string; name: string };
    validateur: { id: string; name: string } | null;
    can_valider: boolean;
    can_rejeter: boolean;
}

/** Origine de la liste des dépenses (ADR 0083, DEPIMP-001). */
export type OrigineDepenses = 'saisies' | 'stock' | 'toutes';

/**
 * Dépense saisie dans les vues « Issues du stock » et « Toutes » : les colonnes ajoutées
 * (DEPIMP-030). Net imputable = montant si validée et imputée à un tiers, sinon null.
 */
export interface LigneDepenseSaisie extends DepenseRow {
    cle?: string;
    origine?: 'saisie';
    origine_label?: string;
    valeur_remise?: null;
    valeur_retournee?: null;
    net_imputable?: number | null;
    statut_imputation?: null;
}

/**
 * Imputation issue du stock (ADR 0083) : un bon de sortie remis et retenu sur le propriétaire,
 * lu en lecture seule. Aucune action de dépense ; un clic ouvre la fiche du bon (DEPIMP-009).
 */
export interface LigneImputationStock {
    id: string;
    cle: string;
    origine: 'stock';
    origine_label: string;
    sortie_stock_id: string;
    numero: string;
    date_depense: string | null;
    date_remise: string | null;
    date_intervention: string | null;
    montant: null;
    statut: string;
    statut_label: string;
    type: {
        id: null;
        libelle: string;
        categorie: string;
        categorie_label: string;
    };
    beneficiaire_type: string;
    beneficiaire_id: string | null;
    beneficiaire_label: string | null;
    beneficiaire_telephone: string | null;
    vehicule_id: string | null;
    vehicule_nom: string | null;
    vehicule_immatriculation: string | null;
    site: { id: string; nom: string | null } | null;
    user: { id: string; name: string } | null;
    nombre_produits: number;
    materiel: string | null;
    quantite_remise: number | null;
    quantite_retournee: number | null;
    etat_retour: string | null;
    valeur_remise: number;
    valeur_retournee: number;
    net_imputable: number;
    statut_imputation: string;
    statut_imputation_label: string | null;
    statut_comptable: string;
    statut_comptable_label: string;
}

export type LigneListeDepenses = LigneDepenseSaisie | LigneImputationStock;

export function estImputationStock(
    ligne: LigneListeDepenses,
): ligne is LigneImputationStock {
    return ligne.origine === 'stock';
}
