/**
 * Tableau de bord RH, Stat-RH lots R1 et R2 (App\Services\Rh\TableauDeBordRhService) : tous les
 * chiffres sont calculés par le serveur. Chaque bloc n'est envoyé qu'avec la permission de sa liste
 * (Employés, Contrats, Absences, Transmission de paie, Paiement salaire) : null sinon.
 */

export interface BlocsRh {
    effectifs: boolean;
    contrats: boolean;
    absences: boolean;
    /** Lot R2 : Transmission de paie (`rh-transmissions-paie.read`). */
    primes: boolean;
    /** Lot R2 : Paiement salaire (`rh-paie.read`). */
    paie: boolean;
}

/**
 * Mois de paie compté par le bloc Primes : version validée par les RH, calcul provisoire du mois
 * ouvert, ou rien (mois figé sans version validée).
 */
export interface MoisPrimesRh {
    annee: number;
    mois: number;
    libelle: string;
    statut: 'valide' | 'provisoire' | 'aucune';
}

export interface PrimeTypeRh {
    cle: string;
    libelle: string;
    code: string | null;
    /** verse : payé dans le net ; valorise : avantage en nature, hors net. */
    versement: 'verse' | 'valorise';
    beneficiaires: number;
    montant: number;
}

/** Primes et avantages des mois de paie qui recoupent la période (lot R2). Montants en GNF. */
export interface PrimesRh {
    mois: MoisPrimesRh[];
    /** Primes, indemnités et allocations versées. */
    primes: number;
    /** Avantages en nature : valorisés, jamais dans le net. */
    avantages: number;
    /** Salaires de base + primes versées. */
    total_verse: number;
    /** Salariés avec au moins une prime ou un avantage. */
    beneficiaires: number;
    /** Salariés de la paie des mois comptés. */
    salaries: number;
    par_type: PrimeTypeRh[];
}

/** Paie validée par la Comptabilité sur les mois comptés (lot R2). Montants en GNF. */
export interface PaieRh {
    /** Mois validés (Validé RH, payé, clôturé), du plus ancien au plus récent. */
    mois: string[];
    masse_salariale: number;
    primes: number;
    net: number;
    paye: number;
    reste: number;
    salaries: number;
    salaries_a_payer: number;
}

/** Effectif à ce jour ; entrées (date d'embauche) et sorties (date de sortie) de la période. */
export interface EffectifsRh {
    actifs: number;
    suspendus: number;
    entrees: number;
    sorties: number;
}

export interface EffectifAgenceRh {
    site_id: string | null;
    site: string;
    actifs: number;
    suspendus: number;
    entrees: number;
    sorties: number;
}

/** Dossiers des salariés présents (actifs et suspendus) auxquels il manque une donnée. */
export interface ACompleterRh {
    presents: number;
    sans_date_embauche: number;
    sans_fonction: number;
    sans_service: number;
    sans_agence: number;
    /** Anciennes fiches « Sorti » sans date de sortie : exclues du taux d'absentéisme. */
    sortis_sans_date: number;
}

/** Contrats en cours des salariés présents ; salariés actifs sans contrat en cours. */
export interface ContratsRh {
    cdi: number;
    cdd: number;
    sans_contrat: number;
}

/** CDD en cours dont la fin prévue est dépassée ou proche (30 jours). */
export interface FinCddRh {
    contrat_id: string;
    /** null sans accès aux fiches salariés : pas de lien. */
    employe_id: string | null;
    salarie: string;
    matricule: string | null;
    site: string;
    date_fin: string;
    /** Jours jusqu'à la fin prévue ; négatif si elle est dépassée. */
    jours: number;
    statut: 'expire_bientot' | 'echeance_depassee';
    statut_label: string;
}

export interface MotifAbsenceRh {
    motif_id: string;
    libelle: string;
    injustifiee: boolean;
    absences: number;
    jours: number;
}

/**
 * Absences enregistrées, en jours calendaires, sur les jours écoulés de la période et dans la
 * période d'emploi connue de chaque salarié.
 */
export interface AbsencesRh {
    jours: number;
    absences: number;
    salaries: number;
    /**
     * Déjà en pourcentage (8,5 = 8,5 %), calculé sur les seuls salariés dont la période d'emploi est
     * connue (date d'embauche, et date de sortie s'ils sont sortis) ; null si non calculable.
     */
    taux: number | null;
    /** Pourquoi le taux manque : période non bornée ou pas commencée, ou aucun salarié retenu. */
    taux_motif: 'periode' | 'aucun_salarie' | null;
    /** Détail du taux, envoyé seulement avec l'accès aux fiches salariés (il révèle l'effectif). */
    jours_attendus: number | null;
    salaries_taux: number | null;
    salaries_exclus: number | null;
    injustifiees_jours: number;
    injustifiees_absences: number;
    absents_aujourdhui: number;
    a_venir: number;
    /** Dernier jour compté (aujourd'hui au plus tard) ; null si la période n'a pas commencé. */
    jusqu_au: string | null;
    par_motif: MotifAbsenceRh[];
}
