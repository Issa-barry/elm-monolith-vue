/**
 * Saisie des quantités au chargement et à la réception, ventes et transferts (ADR 0074, ADR 0081) :
 * chaque quantité est saisie (0 compris), le sens de l'écart est calculé (jamais choisi) et tout
 * écart a un seul motif choisi dans la liste de l'étape (D8 révisée le 20/12/2026 : aucune
 * répartition entre plusieurs motifs). Le motif suffit, « Autre » compris (ECLOG-005 révisée le
 * 20/12/2026) : aucun commentaire par ligne, un commentaire général facultatif par opération. Le serveur applique les mêmes règles et reste
 * seul juge (App\Support\Stock\Ecarts\QualificationEcart) ; ces contrôles évitent seulement un
 * aller-retour.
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

/** Excédent physique déclaré à part de la quantité reçue (réception d'un transfert, ECLOG-010). */
export type ExcedentSaisi = {
    quantite: number | null;
    commentaire: string;
};

export interface LigneSaisie {
    article: string;
    quantite: number | null;
    /** null tant que la quantité n'est pas saisie. */
    ecart: number | null;
    /** Motif choisi dans la liste ; null tant qu'aucun n'est choisi. */
    motif: string | null;
    /** Part non préparée d'une précommande, posée par le serveur (ECLOG-006). */
    nonPrepare?: number;
    /** Excédent ouvert à l'écran ; null ou absent s'il n'est pas déclaré. */
    excedent?: ExcedentSaisi | null;
    /** Quantité maximale de l'étape (ECLOG-003) ; null ou absent sans plafond. */
    plafond?: number | null;
    /** Origine du plafond, citée dans le message (« chargé 5, retourné 2 »). */
    detailPlafond?: string | null;
    /** La marchandise en trop se déclare à part (réception d'un transfert, ECLOG-010). */
    excedentPossible?: boolean;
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

/** Champs de l'excédent envoyés ; aucun tant qu'il n'est pas déclaré (contrat inchangé sinon). */
export function excedentEnvoye(
    excedent: ExcedentSaisi | null | undefined,
): Record<string, number | string | null> {
    if (!excedent || !excedent.quantite || excedent.quantite <= 0) return {};

    return {
        quantite_excedent: excedent.quantite,
        commentaire_excedent: excedent.commentaire.trim() || null,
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

        return [...erreursMotifs(ligne), ...erreursExcedent(ligne)];
    });
}

/**
 * Quantité au-delà du plafond de l'étape (ECLOG-003) : refusée avec un message qui nomme l'article,
 * la quantité saisie et le plafond, jamais ramenée en silence au plafond. À la réception d'un
 * transfert, la marchandise en trop se déclare comme excédent (ECLOG-010).
 */
export function erreurPlafond({
    article,
    quantite,
    plafond,
    detailPlafond,
    excedentPossible,
}: LigneSaisie): string | null {
    if (
        plafond === null ||
        plafond === undefined ||
        quantite === null ||
        quantite === undefined ||
        quantite <= plafond
    ) {
        return null;
    }
    const detail = detailPlafond ? ` (${detailPlafond})` : '';
    const suite = excedentPossible
        ? ' Déclarez la marchandise en trop avec « Déclarer un excédent ».'
        : '';

    return `« ${article} » : ${quantite} saisis, au plus ${plafond} autorisés${detail}.${suite}`;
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

function erreursExcedent({ article, excedent }: LigneSaisie): string[] {
    if (!excedent) return [];
    if (!excedent.quantite || excedent.quantite <= 0) {
        return [
            `« ${article} » : indiquez la quantité de l'excédent (au moins 1), ou retirez-le.`,
        ];
    }
    return [];
}
