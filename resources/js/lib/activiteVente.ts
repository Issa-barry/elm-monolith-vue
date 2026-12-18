import { formatGNF, formatQuantite } from '@/lib/utils';

/** Préparation / retrait : quantités par ligne ; chargement / retour : quantité totale. */
function quantiteTotale(details: Record<string, unknown>): number | null {
    if (typeof details.quantite === 'number') return details.quantite;
    if (!details.quantites || typeof details.quantites !== 'object') {
        return null;
    }
    return Object.values(details.quantites as Record<string, unknown>)
        .map(Number)
        .filter((q) => Number.isFinite(q))
        .reduce((total, q) => total + q, 0);
}

/**
 * Résumé lisible des détails d'une entrée du journal d'activité d'une commande
 * (CommandeVenteActiviteService) : montant, acompte, quantité, date prévue. Le motif reste affiché
 * à part par les fiches.
 */
export function resumeActivite(
    details: Record<string, unknown> | null | undefined,
): string {
    if (!details) return '';
    const parties: string[] = [];

    // Changement du mode de remise d'une précommande : nouveau mode, et véhicule en livraison.
    if (details.mode === 'livraison' || details.mode === 'retrait') {
        parties.push(details.mode === 'livraison' ? 'Livraison' : 'Retrait');
        if (typeof details.vehicule === 'string' && details.vehicule) {
            parties.push(details.vehicule);
        }
    }

    if (typeof details.montant === 'number' && details.montant > 0) {
        parties.push(formatGNF(details.montant));
    }
    if (typeof details.acompte === 'number' && details.acompte > 0) {
        parties.push(`Acompte ${formatGNF(details.acompte)}`);
    }

    const quantite = quantiteTotale(details);
    if (quantite !== null) {
        parties.push(
            `${formatQuantite(quantite)} unité${quantite > 1 ? 's' : ''}`,
        );
    }

    if (
        typeof details.date_remise_prevue === 'string' &&
        /^\d{4}-\d{2}-\d{2}$/.test(details.date_remise_prevue)
    ) {
        const [a, m, j] = details.date_remise_prevue.split('-');
        parties.push(`Remise prévue le ${j}/${m}/${a}`);
    }

    return parties.join(' · ');
}

/** Motif d'une part d'écart, figé à la validation de l'étape (TraceSaisie côté serveur). */
export interface MotifTrace {
    code: string;
    motif: string;
    quantite: number;
    commentaire: string | null;
}

/** Ligne d'une étape logistique validée : quantité saisie, référence, écart et motifs. */
export interface LigneEtape {
    produit: string;
    reference: number;
    quantite: number;
    ecart: number;
    sens: string;
    motifs: MotifTrace[];
}

/**
 * Étape dont la trace porte le détail par produit : chargement (référence = demandée), réception
 * d'une vente (référence = chargée), réception d'un transfert (référence = attendue) et réception de
 * transfert annulée par une invalidation.
 */
export type EtapeTracee =
    | 'chargement'
    | 'reception'
    | 'reception_transfert'
    | 'reception_annulee';

const VERBES: Record<EtapeTracee, { saisie: string; reference: string }> = {
    chargement: { saisie: 'chargées', reference: 'demandées' },
    reception: { saisie: 'acceptées', reference: 'chargées' },
    reception_transfert: { saisie: 'reçues', reference: 'attendues' },
    reception_annulee: { saisie: 'reçues annulées', reference: 'attendues' },
};

function estLigneEtape(valeur: unknown): valeur is LigneEtape {
    if (!valeur || typeof valeur !== 'object') return false;
    const l = valeur as Record<string, unknown>;
    return (
        typeof l.produit === 'string' &&
        typeof l.quantite === 'number' &&
        typeof l.reference === 'number'
    );
}

/** Lignes tracées d'une entrée (journal ou historique) ; vide pour les entrées sans détail. */
export function lignesEtape(valeur: unknown): LigneEtape[] {
    return Array.isArray(valeur)
        ? valeur.filter(estLigneEtape).map((l) => ({
              ...l,
              ecart: Number(l.ecart ?? l.quantite - l.reference),
              motifs: Array.isArray(l.motifs) ? l.motifs : [],
          }))
        : [];
}

/**
 * Étape décrite par une action du journal d'activité. La trace d'un transfert porte son étape
 * (`details.etape`, valeur d'EtapeEcart) : la réception y compare le reçu à l'attendu.
 */
export function etapeDeLAction(
    action: string,
    details?: Record<string, unknown> | null,
): EtapeTracee | null {
    const transfert = details?.etape === 'reception_transfert';
    if (action === 'chargement_valide') return 'chargement';
    if (action === 'reception_validee')
        return transfert ? 'reception_transfert' : 'reception';
    if (action === 'reception_invalidee' && transfert)
        return 'reception_annulee';
    return null;
}

/** « Pack : 500 chargées sur 540 demandées » */
export function texteQuantites(ligne: LigneEtape, etape: EtapeTracee): string {
    const v = VERBES[etape];
    return `${ligne.produit} : ${formatQuantite(ligne.quantite)} ${v.saisie} sur ${formatQuantite(ligne.reference)} ${v.reference}`;
}

/**
 * « Écart −40 : Casse 40 (Bidons écrasés) » ; sans écart, les seuls motifs déclarés (excédent d'un
 * transfert : « Excédent constaté 1 (…) ») ; vide pour une ligne conforme.
 */
export function texteEcart(ligne: LigneEtape): string {
    const motifs = ligne.motifs
        .map(
            (m) =>
                `${m.motif} ${formatQuantite(m.quantite)}${m.commentaire ? ` (${m.commentaire})` : ''}`,
        )
        .join(', ');
    if (ligne.ecart === 0) return motifs;
    const signe = ligne.ecart > 0 ? '+' : '−';
    return `Écart ${signe}${formatQuantite(Math.abs(ligne.ecart))}${motifs ? ` : ${motifs}` : ''}`;
}

/** Ligne d'un retour de transfert : quantité retournée, figée à l'enregistrement du retour. */
export interface LigneRetour {
    produit: string;
    quantite: number;
    quantite_chargee: number | null;
}

/** Lignes tracées d'un retour ; vide pour un retour enregistré avant la traçabilité par produit. */
export function lignesRetour(valeur: unknown): LigneRetour[] {
    if (!Array.isArray(valeur)) return [];
    return valeur
        .filter(
            (l): l is Record<string, unknown> =>
                !!l &&
                typeof l === 'object' &&
                typeof (l as Record<string, unknown>).produit === 'string' &&
                typeof (l as Record<string, unknown>).quantite === 'number',
        )
        .map((l) => ({
            produit: l.produit as string,
            quantite: l.quantite as number,
            quantite_chargee:
                typeof l.quantite_chargee === 'number'
                    ? l.quantite_chargee
                    : null,
        }));
}

/** « Bidon : 30 retournées sur 100 chargées » */
export function texteRetour(ligne: LigneRetour): string {
    const charge =
        ligne.quantite_chargee !== null
            ? ` sur ${formatQuantite(ligne.quantite_chargee)} chargées`
            : '';
    return `${ligne.produit} : ${formatQuantite(ligne.quantite)} retournées${charge}`;
}

/** Texte d'une étape pour l'historique des modifications : une ligne par produit. */
export function texteEtape(valeur: unknown, etape: EtapeTracee): string {
    const lignes = lignesEtape(valeur);
    if (lignes.length === 0) return '—';
    return lignes
        .map((l) => {
            const ecart = texteEcart(l);
            return ecart
                ? `${texteQuantites(l, etape)} — ${ecart}`
                : `${texteQuantites(l, etape)} — conforme`;
        })
        .join('\n');
}

/** « Montant recalculé : 10 260 000 GNF → 5 700 000 GNF » ; vide si inchangé ou absent. */
export function texteMontantRecalcule(
    details: Record<string, unknown> | null | undefined,
): string {
    if (
        !details ||
        typeof details.montant_avant !== 'number' ||
        typeof details.montant_apres !== 'number' ||
        Math.round(details.montant_avant) === Math.round(details.montant_apres)
    ) {
        return '';
    }
    return `Montant recalculé : ${formatGNF(details.montant_avant)} → ${formatGNF(details.montant_apres)}`;
}
