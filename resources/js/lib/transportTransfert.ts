/**
 * Transport et charge d'un transfert (ADR 0084, sections 4.2 et 4.3). Le calcul de la charge totale
 * reprend celui du serveur (VehiculeCapaciteService::chargeTotale) pour informer pendant la saisie ;
 * seul le serveur autorise ou refuse.
 */

export type ModeTransport = 'flotte' | 'autre';

export interface OptionModeTransport {
    value: ModeTransport;
    label: string;
}

export interface CapaciteCategorie {
    categorie_id: string;
    categorie_nom: string;
    capacite_max: number;
}

export interface VehiculeTransfert {
    id: string | number;
    nom_vehicule: string;
    immatriculation: string;
    equipe_livraison_id: string | number | null;
    equipe_nom: string | null;
    capacites: CapaciteCategorie[];
    /** null = limite non renseignée : non contrôlée, jamais zéro (TRL-012). */
    charge_utile_kg?: number | null;
    volume_utile_m3?: number | null;
    /** Surplus non régularisé : véhicule sélectionnable mais refusé, avec la raison (ADR 0081). */
    blocage_surplus?: string | null;
}

export interface TransportSaisi {
    mode_transport: ModeTransport | null;
    vehicule_id: string | number | null;
    transporteur_nom: string;
    transporteur_telephone: string;
    transport_reference: string;
}

export type ResultatCharge =
    | 'conforme'
    | 'incomplet'
    | 'depassement'
    | 'non_controle';

export interface MesureCharge {
    resultat: ResultatCharge;
    label: string;
    total: number;
    limite: number | null;
    depassement: number | null;
    complet: boolean;
}

export interface ControleCharge {
    poids: MesureCharge;
    volume: MesureCharge;
    manquants: { produit: string; mesures: ('poids' | 'volume')[] }[];
}

export interface LigneCharge {
    nom: string;
    poids_kg: number | null;
    volume_m3: number | null;
    quantite: number;
}

const LABELS: Record<ResultatCharge, string> = {
    conforme: 'Conforme',
    incomplet: 'Contrôle incomplet',
    depassement: 'Dépassement',
    non_controle: 'Non contrôlé',
};

/** Unités entières (gramme, cent-millième de m³), comme le serveur : aucun écart d'arrondi. */
const ECHELLES = { poids: 1000, volume: 100000 };

function mesurer(
    lignes: LigneCharge[],
    champ: 'poids_kg' | 'volume_m3',
    limite: number | null | undefined,
    echelle: number,
): MesureCharge {
    let total = 0;
    let complet = true;
    for (const ligne of lignes) {
        const unitaire = ligne[champ];
        if (unitaire === null) complet = false;
        else total += Math.round(unitaire * echelle) * ligne.quantite;
    }

    const plafond = limite == null ? null : Math.round(limite * echelle);
    let resultat: ResultatCharge = 'conforme';
    if (plafond === null) resultat = 'non_controle';
    else if (total > plafond) resultat = 'depassement';
    else if (!complet) resultat = 'incomplet';

    return {
        resultat,
        label: LABELS[resultat],
        total: total / echelle,
        limite: limite ?? null,
        depassement:
            resultat === 'depassement' ? (total - plafond!) / echelle : null,
        complet,
    };
}

export function controlerCharge(
    vehicule: Pick<VehiculeTransfert, 'charge_utile_kg' | 'volume_utile_m3'>,
    saisie: LigneCharge[],
): ControleCharge {
    const lignes = saisie.filter((l) => l.quantite > 0);

    return {
        poids: mesurer(
            lignes,
            'poids_kg',
            vehicule.charge_utile_kg,
            ECHELLES.poids,
        ),
        volume: mesurer(
            lignes,
            'volume_m3',
            vehicule.volume_utile_m3,
            ECHELLES.volume,
        ),
        manquants: lignes
            .map((l) => ({
                produit: l.nom,
                mesures: [
                    ...(vehicule.charge_utile_kg != null && l.poids_kg === null
                        ? (['poids'] as const)
                        : []),
                    ...(vehicule.volume_utile_m3 != null && l.volume_m3 === null
                        ? (['volume'] as const)
                        : []),
                ],
            }))
            .filter((m) => m.mesures.length > 0),
    };
}

export const chargeDepassee = (controle: ControleCharge | null): boolean =>
    controle !== null &&
    [controle.poids, controle.volume].some((m) => m.resultat === 'depassement');

const formatNombre = (valeur: number): string =>
    new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 5 })
        .format(valeur)
        .replace(/[\u202f\u00a0]/g, ' ');

/** « Contrôle incomplet · 900 kg connus / 1 000 kg » */
export function texteMesure(mesure: MesureCharge, unite: string): string {
    const total = `${formatNombre(mesure.total)} ${unite}${mesure.complet ? '' : ' connus'}`;
    if (mesure.limite === null) {
        return `${mesure.label} (aucune limite sur le véhicule)`;
    }
    const base = `${mesure.label} · ${total} / ${formatNombre(mesure.limite)} ${unite}`;

    return mesure.depassement === null
        ? base
        : `${base}, soit ${formatNombre(mesure.depassement)} ${unite} en trop`;
}

export const texteManquant = (m: {
    produit: string;
    mesures: string[];
}): string => `${m.produit} (${m.mesures.join(' et ')})`;

/** Ce qui manque pour que le transport choisi soit complet ; vide quand il l'est. */
export function manquesTransport(
    transport: TransportSaisi,
    obligatoire: boolean,
): string[] {
    if (transport.mode_transport === null) {
        return obligatoire ? ['le moyen de transport'] : [];
    }
    if (transport.mode_transport === 'flotte') {
        return transport.vehicule_id === null ? ['le véhicule'] : [];
    }

    return transport.transporteur_nom.trim() === ''
        ? ['le nom du transporteur']
        : [];
}
