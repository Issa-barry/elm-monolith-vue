export interface ActorPayload {
    organization_name: string | null;
    profiles: string[];
    is_partner: boolean;
    client_id: number | null;
    proprietaire_id: number | null;
    livreur_id: number | null;
}

export interface VehiculeOption {
    id: string | number;
    nom_vehicule: string;
    immatriculation: string | null;
    type_label: string;
    livraison_vente?: boolean;
    livraison_logistique?: boolean;
    is_active?: boolean;
    capacites: { categorie_nom: string; capacite_max: number }[];
    photo_url: string | null;
}

export interface DashboardFiltersPayload {
    /** Ancien paramètre (liens existants, front Nuxt) ; la page envoie `periode`. */
    period: '7j' | '30j' | 'ce_mois' | 'mois_passe' | 'custom' | null;
    /** Clé de période résolue par le serveur (ADR 0057). */
    periode: string;
    date_debut: string | null;
    date_fin: string | null;
    vehicule_id: string | null;
    statut: string | null;
}

export interface TypeVehiculeOption {
    value: string;
    label: string;
}

export interface EarningsPayload {
    total_earned: number;
    total_paid: number;
    frais_depenses_total: number;
    balance: number;
    operations_count: number;
}

export interface EarningsVehiculePayload {
    vehicule_id: string | number;
    nom_vehicule: string;
    immatriculation: string | null;
    frais_depenses: number;
    total_earned: number;
    total_paid: number;
    balance: number;
}

export interface StatementLine {
    id: string;
    reference: string;
    vehicule_id: string | number | null;
    vehicule_nom: string;
    immatriculation: string | null;
    date_label: string | null;
    frais: number;
    montant_net: number;
    montant_verse: number;
    montant_restant: number;
    statut: string;
    statut_label: string;
}

export interface VehicleProposal {
    id: number;
    nom_vehicule: string;
    marque: string | null;
    modele: string | null;
    immatriculation: string;
    type_vehicule: string | null;
    capacite_packs: number | null;
    commentaire: string | null;
    statut: string;
    statut_label: string;
    decision_note: string | null;
    created_at_label: string | null;
}
