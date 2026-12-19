/**
 * Saisie des quantités au chargement et à la réception, ventes et transferts (ADR 0074, ADR 0081) :
 * chaque quantité est saisie (0 compris), le sens de l'écart est calculé (jamais choisi) et tout
 * écart a un motif choisi dans la liste de l'étape. Le serveur applique les mêmes règles et reste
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

/** Seul motif dont le commentaire est obligatoire (ECLOG-005). */
export const MOTIF_AUTRE = 'autre';

/** Part envoyée au serveur : `lignes[].ecarts[]` (type et non interface : données de formulaire Inertia). */
export type PartEcart = {
    motif: string;
    quantite: number;
    commentaire: string | null;
};

/**
 * Motif d'une ligne à l'écran. Seul, il couvre tout l'écart à qualifier (sa quantité est ignorée) ;
 * à partir de deux, chacun porte sa quantité et la somme doit couvrir l'écart (ECLOG-004).
 */
export type PartSaisie = {
    motif: string | null;
    quantite: number | null;
    commentaire: string;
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
    commentaire?: string;
    /** Part non préparée d'une précommande, posée par le serveur (ECLOG-006). */
    nonPrepare?: number;
    /** Répartition entre plusieurs motifs ; à partir de deux parts, remplace motif et commentaire. */
    parts?: PartSaisie[];
    /** Excédent ouvert à l'écran ; null ou absent s'il n'est pas déclaré. */
    excedent?: ExcedentSaisi | null;
}

export function partVide(): PartSaisie {
    return { motif: null, quantite: null, commentaire: '' };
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

/** Répartition envoyée : tout l'écart à qualifier attribué au motif choisi. */
export function ecartsSaisis(
    ecart: number | null,
    motif: string | null,
    commentaire: string,
    nonPrepare = 0,
): PartEcart[] {
    const quantite = quantiteAQualifier(ecart, nonPrepare);
    if (quantite === 0 || !motif) return [];
    return [{ motif, quantite, commentaire: commentaire.trim() || null }];
}

/** Répartition envoyée : un seul motif couvre tout l'écart ; plusieurs portent chacun leur quantité. */
export function ecartsRepartis(
    ecart: number | null,
    parts: PartSaisie[],
    nonPrepare = 0,
): PartEcart[] {
    if (parts.length < 2) {
        return ecartsSaisis(
            ecart,
            parts[0]?.motif ?? null,
            parts[0]?.commentaire ?? '',
            nonPrepare,
        );
    }
    if (quantiteAQualifier(ecart, nonPrepare) === 0) return [];

    return parts
        .filter((p) => p.motif)
        .map((p) => ({
            motif: p.motif as string,
            quantite: p.quantite ?? 0,
            commentaire: p.commentaire.trim() || null,
        }));
}

/** Quantité de l'écart encore à attribuer quand il est réparti entre plusieurs motifs. */
export function resteARepartir(
    ecart: number | null,
    parts: PartSaisie[],
    nonPrepare = 0,
): number {
    if (parts.length < 2) return 0;
    const couvert = parts.reduce((s, p) => s + (p.quantite ?? 0), 0);

    return quantiteAQualifier(ecart, nonPrepare) - couvert;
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

        return [...erreursMotifs(ligne), ...erreursExcedent(ligne)];
    });
}

function erreursMotifs({
    article,
    ecart,
    motif,
    commentaire,
    nonPrepare,
    parts,
}: LigneSaisie): string[] {
    if (!motifObligatoire(ecart, nonPrepare)) return [];

    if (parts && parts.length >= 2) {
        if (parts.some((p) => !p.motif)) {
            return [
                `« ${article} » : indiquez le motif de chaque part de l'écart (${formaterEcart(ecart)}).`,
            ];
        }
        if (parts.some((p) => !p.quantite || p.quantite <= 0)) {
            return [
                `« ${article} » : indiquez la quantité de chaque motif (au moins 1).`,
            ];
        }
        if (
            parts.some(
                (p) => p.motif === MOTIF_AUTRE && p.commentaire.trim() === '',
            )
        ) {
            return [
                `« ${article} » : précisez le motif « Autre » par un commentaire.`,
            ];
        }
        const couvert = parts.reduce((s, p) => s + (p.quantite ?? 0), 0);
        const attendu = quantiteAQualifier(ecart, nonPrepare);
        if (couvert !== attendu) {
            return [
                `« ${article} » : les motifs couvrent ${couvert} sur ${attendu} à qualifier (écart ${formaterEcart(ecart)}).`,
            ];
        }
        return [];
    }

    if (!motif || motif.trim() === '') {
        return [
            `« ${article} » : indiquez le motif de l'écart (${formaterEcart(ecart)}).`,
        ];
    }
    if (motif === MOTIF_AUTRE && (commentaire ?? '').trim() === '') {
        return [
            `« ${article} » : précisez le motif « Autre » par un commentaire.`,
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
