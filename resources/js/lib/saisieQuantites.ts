/**
 * Saisie des quantités au chargement et à la réception, ventes et transferts (ADR 0074, ADR 0081) :
 * chaque quantité est saisie (0 compris), le sens de l'écart est calculé (jamais choisi) et tout
 * écart a un seul motif choisi dans la liste de l'étape (D8 révisée le 20/12/2026 : aucune
 * répartition entre plusieurs motifs). Le motif suffit, « Autre » compris (ECLOG-005 révisée le
 * 20/12/2026) : aucun commentaire par ligne, un commentaire général facultatif par opération. À la
 * réception d'un transfert, le surplus se saisit dans la quantité reçue : il est calculé, qualifié
 * par son motif et reçoit un traitement proposé (révision du 20/12/2026). Le serveur applique les
 * mêmes règles et reste seul juge (App\Support\Stock\Ecarts\QualificationEcart) ; ces contrôles
 * évitent seulement un aller-retour.
 */

export type SensEcart = 'conforme' | 'surplus' | 'manquant';

export type EtapeEcart =
    | 'chargement_vente'
    | 'chargement_transfert'
    | 'reception_transfert'
    | 'reception_vente';

export interface MotifEcartOption {
    value: string;
    label: string;
}

/** Motifs proposés par étape et par sens, envoyés par le serveur (MotifEcart::catalogue()). */
export type CatalogueMotifsEcart = Record<
    EtapeEcart,
    Record<'surplus' | 'manquant', MotifEcartOption[]>
>;

/**
 * Motif envoyé au serveur : `lignes[].ecarts[]`, liste d'un élément au plus (type et non interface :
 * données de formulaire Inertia).
 */
export type PartEcart = {
    motif: string;
    quantite: number;
};

/**
 * Traitement proposé pour le surplus d'une réception de transfert (TraitementSurplus côté serveur) :
 * exécuté seulement à l'accord de la réception, par un utilisateur habilité.
 */
/** Transfert : conserver, retourner, classer ; vente : accepté ou refusé par le client. */
export type TraitementSurplus =
    | 'conserver'
    | 'retourner'
    | 'classer'
    | 'accepter'
    | 'refuser';

export interface TraitementSurplusOption {
    value: TraitementSurplus;
    label: string;
}

export interface LigneSaisie {
    article: string;
    quantite: number | null;
    /** null tant que la quantité n'est pas saisie. */
    ecart: number | null;
    /** Motif choisi dans la liste ; null tant qu'aucun n'est choisi. */
    motif: string | null;
    /** Part non préparée d'une précommande, posée par le serveur (ECLOG-006). */
    nonPrepare?: number;
    /** Quantité maximale de l'étape (ECLOG-003) ; null ou absent sans plafond. */
    plafond?: number | null;
    /** Origine du plafond, citée dans le message (« chargé 5, retourné 2 »). */
    detailPlafond?: string | null;
    /**
     * Au-delà du plafond, la quantité est un surplus à traiter et non une erreur (réception d'un
     * transfert seulement).
     */
    surplusATraiter?: boolean;
    /** Traitement proposé pour le surplus ; null tant qu'aucun n'est choisi. */
    traitement?: TraitementSurplus | null;
    /** Justification, obligatoire pour un classement sans suite. */
    justification?: string;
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

/** Quantité de l'écart à qualifier par un motif : hors part non préparée posée par le serveur. */
export function quantiteAQualifier(
    ecart: number | null,
    nonPrepare = 0,
): number {
    return ecart === null ? 0 : Math.max(0, Math.abs(ecart) - nonPrepare);
}

export function motifObligatoire(
    ecart: number | null,
    nonPrepare = 0,
): boolean {
    return quantiteAQualifier(ecart, nonPrepare) > 0;
}

export function libelleSens(sens: string | null): string {
    if (sens === 'conforme') return 'Conforme';
    if (sens === 'surplus') return 'Surplus';
    if (sens === 'manquant') return 'Manquant';
    return '—';
}

/** Motifs de l'étape permis pour le sens de l'écart ; aucun sans écart. */
export function motifsProposes(
    catalogue: CatalogueMotifsEcart | null | undefined,
    etape: EtapeEcart,
    ecart: number | null,
): MotifEcartOption[] {
    const sens = qualifierEcart(ecart);
    if (sens !== 'surplus' && sens !== 'manquant') return [];
    return catalogue?.[etape]?.[sens] ?? [];
}

/** Motif envoyé : il couvre tout l'écart à qualifier, hors part non préparée posée par le serveur. */
export function ecartsSaisis(
    ecart: number | null,
    motif: string | null,
    nonPrepare = 0,
): PartEcart[] {
    const quantite = quantiteAQualifier(ecart, nonPrepare);
    if (quantite === 0 || !motif) return [];
    return [{ motif, quantite }];
}

/** Commentaire général envoyé ; absent quand il est vide (facultatif, ECLOG-005 révisée). */
export function commentaireEnvoye(commentaire: string): Record<string, string> {
    const texte = commentaire.trim();
    return texte === '' ? {} : { commentaire: texte };
}

/** Surplus d'une ligne : quantité au-delà du plafond quand elle est un surplus à traiter, 0 sinon. */
export function surplusDeLigne({
    quantite,
    plafond,
    surplusATraiter,
}: Pick<LigneSaisie, 'quantite' | 'plafond' | 'surplusATraiter'>): number {
    if (
        !surplusATraiter ||
        plafond === null ||
        plafond === undefined ||
        quantite === null ||
        quantite === undefined
    ) {
        return 0;
    }
    return Math.max(0, quantite - plafond);
}

/** Traitement du surplus envoyé ; aucun champ sans surplus (contrat inchangé sinon). */
export function traitementEnvoye(ligne: LigneSaisie): Record<string, string> {
    if (surplusDeLigne(ligne) === 0 || !ligne.traitement) return {};
    const justification = (ligne.justification ?? '').trim();

    return {
        traitement_surplus: ligne.traitement,
        ...(justification !== '' ? { commentaire_surplus: justification } : {}),
    };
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
    return lignes.flatMap((ligne) => {
        const { article, quantite } = ligne;
        if (quantite === null || quantite === undefined) {
            return [`« ${article} » : saisissez la quantité (0 est accepté).`];
        }
        if (!Number.isFinite(quantite) || quantite < 0) {
            return [
                `« ${article} » : la quantité doit être un nombre positif ou nul.`,
            ];
        }

        const plafond = erreurPlafond(ligne);
        if (plafond !== null) return [plafond];

        return erreursMotifs(ligne);
    });
}

/** Messages de l'étape du traitement des surplus ; vide quand chaque surplus a son traitement. */
export function erreursTraitements(lignes: LigneSaisie[]): string[] {
    return lignes.flatMap((ligne) => {
        const surplus = surplusDeLigne(ligne);
        if (surplus === 0) return [];
        if (!ligne.traitement) {
            return [
                `« ${ligne.article} » : choisissez le traitement du surplus (+${surplus}).`,
            ];
        }
        if (
            ligne.traitement === 'classer' &&
            (ligne.justification ?? '').trim() === ''
        ) {
            return [
                `« ${ligne.article} » : justifiez le classement sans suite du surplus.`,
            ];
        }
        return [];
    });
}

/**
 * Quantité au-delà du plafond de l'étape (ECLOG-003) : refusée avec un message qui nomme l'article,
 * la quantité saisie et le plafond, jamais ramenée en silence au plafond. À la réception d'un
 * transfert, elle est au contraire un surplus à traiter.
 */
export function erreurPlafond({
    article,
    quantite,
    plafond,
    detailPlafond,
    surplusATraiter,
}: LigneSaisie): string | null {
    if (
        surplusATraiter ||
        plafond === null ||
        plafond === undefined ||
        quantite === null ||
        quantite === undefined ||
        quantite <= plafond
    ) {
        return null;
    }
    const detail = detailPlafond ? ` (${detailPlafond})` : '';

    return `« ${article} » : ${quantite} saisis, au plus ${plafond} autorisés${detail}.`;
}

function erreursMotifs({
    article,
    ecart,
    motif,
    nonPrepare,
}: LigneSaisie): string[] {
    if (!motifObligatoire(ecart, nonPrepare)) return [];

    if (!motif || motif.trim() === '') {
        return [
            `« ${article} » : indiquez le motif de l'écart (${formaterEcart(ecart)}).`,
        ];
    }
    return [];
}
