/**
 * Tableau de bord Stat-Carburant & Pneus (App\Services\Depenses\TableauDeBordCarburantPneusService) :
 * montants et nombres calculés par le serveur, dépenses validées seulement (les soumises à part).
 * Les rubriques d'une section ne se mélangent jamais (achats de pneus et « Pneumatique »).
 */

export type CleSectionCarburantPneus = 'carburant' | 'groupe' | 'pneus';

export interface MontantNombre {
    montant: number;
    nombre: number;
}

export interface RubriqueCarburantPneus extends MontantNombre {
    /** `carburant`, `carburant_groupe`, `pneus`, `pneumatique`. */
    cle: string;
    libelle: string;
    /** Libellés exacts des types de dépense de l'organisation comptés dans la rubrique. */
    types: string[];
}

export interface TrancheCarburantPneus {
    cle: string;
    label: string;
    /** Montant validé de chaque rubrique sur la tranche (jour ou mois). */
    montants: Record<string, number>;
}

export interface PartCarburantPneus {
    id: string | null;
    label: string;
    montant: number;
}

export interface RubriqueVehicule extends MontantNombre {
    /** Date (Y-m-d) de la dernière dépense validée de la rubrique sur la période. */
    dernier: string | null;
}

export interface VehiculeCarburantPneus extends MontantNombre {
    id: string;
    nom: string;
    immatriculation: string | null;
    /** Véhicule supprimé depuis : pas de lien vers sa fiche. */
    supprime: boolean;
    dernier: string | null;
    rubriques: Record<string, RubriqueVehicule>;
}

export interface SectionCarburantPneus {
    cle: CleSectionCarburantPneus;
    titre: string;
    par_vehicule: boolean;
    /** Faux si l'organisation n'a aucun type de dépense suivi pour cette section. */
    types_trouves: boolean;
    rubriques: RubriqueCarburantPneus[];
    validees: MontantNombre;
    en_attente: MontantNombre;
    evolution: {
        granularite: 'jour' | 'mois';
        tranches: TrancheCarburantPneus[];
    };
    agences: PartCarburantPneus[];
    /** null pour une section sans véhicule (groupe électrogène). */
    vehicules: VehiculeCarburantPneus[] | null;
}

export interface LigneHistoriqueCarburantPneus {
    id: string;
    date: string;
    rubrique: string;
    type: string;
    vehicule: {
        id: string;
        nom: string;
        immatriculation: string | null;
        supprime: boolean;
    } | null;
    agence: string;
    montant: number;
    /** `valide` ou `soumis`. */
    statut: string;
    statut_label: string;
    /** Référence de la commande de référence (carburant, ADR 0031). */
    commande: string | null;
    commentaire: string | null;
}

export interface HistoriqueCarburantPneus {
    lignes: LigneHistoriqueCarburantPneus[];
    page: number;
    par_page: number;
    total: number;
}

/** Ravitaillement journalier : pleins validés d'un jour, montants additionnés (D4). */
export interface PleinJournalier {
    date: string;
    montant: number;
    /** Plus d'un plein ce jour-là : regroupés. */
    nombre: number;
    /** Plus petit identifiant des pleins du jour : lien vers la dépense. */
    depense_id: string;
}

/**
 * Fréquence de ravitaillement du véhicule choisi (FREQ-001 à FREQ-008). Hors droits ou hors
 * périmètre, l'état seul : aucun chiffre n'est envoyé.
 */
export type FrequenceRavitaillement =
    | { etat: 'droits' | 'hors_perimetre' }
    | {
          etat: 'ok';
          intervalles: number;
          mediane: number | null;
          moyenne: number | null;
          /** Toutes les valeurs constatées, de la plus petite à la plus grande. */
          repartition: { voyages: number; nombre: number }[];
          /** Intervalles de plus de `seuil_jours` jours (signalés, toujours comptés). */
          longs: number;
          sans_voyage: number;
          en_cours: { depuis: string; jours: number; voyages: number } | null;
          seuil_jours: number;
      };

export interface IntervalleRavitaillement {
    precedent: PleinJournalier;
    suivant: PleinJournalier;
    jours: number;
    voyages: number;
    long: boolean;
    sans_voyage: boolean;
}

export interface IntervallesRavitaillement {
    lignes: IntervalleRavitaillement[];
    page: number;
    par_page: number;
    total: number;
}
