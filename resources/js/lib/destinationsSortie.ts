/**
 * Destinations de sortie du catalogue (ADR 0079, STK-001 à STK-014) : types renvoyés par le
 * serveur, appel des aperçus et phrases d'explication. Le serveur reste seul juge (STK-013) :
 * l'aperçu n'est qu'informatif.
 */

export interface ResolutionDestination {
    destination: 'vehicule' | 'interne' | 'les_deux' | 'aucune';
    destination_label: string;
    raison: 'reglage' | 'sans_categorie' | 'sans_reglage' | 'non_gere_en_stock';
    explication: string;
    categorie_id: string | null;
    categorie_nom: string | null;
    categorie_source_id: string | null;
    categorie_source_nom: string | null;
    heritee: boolean;
}

export interface ApercuCategorie {
    avant: ResolutionDestination;
    apres: ResolutionDestination;
    change: boolean;
    produits_concernes: number;
    quantite_en_stock: number;
    sous_categories_concernees: number;
    transitions: {
        avant: string;
        apres: string;
        produits: number;
        quantite: number;
    }[];
}

export interface ApercuProduit {
    avant: ResolutionDestination;
    apres: ResolutionDestination;
    change: boolean;
    quantite_en_stock: number;
}

const nombre = (n: number) => new Intl.NumberFormat('fr-FR').format(n);

const pluriel = (n: number, singulier: string, plurielForme: string) =>
    `${nombre(n)} ${n > 1 ? plurielForme : singulier}`;

/** « Véhicule (hérité de « Pièces ») » : destination et origine du réglage. */
export function libelleResolution(resolution: ResolutionDestination): string {
    return `${resolution.destination_label} (${resolution.explication})`;
}

/** Résumé de l'aperçu d'un changement de réglage ou de parent d'une catégorie. */
export function resumeApercuCategorie(apercu: ApercuCategorie): string {
    if (!apercu.change) {
        return 'Aucun produit ne change de destination de sortie.';
    }

    const debut = `Sorties autorisées : ${apercu.avant.destination_label} → ${apercu.apres.destination_label}.`;
    if (apercu.produits_concernes === 0) {
        return `${debut} Aucun produit géré en stock n’est concerné pour l’instant.`;
    }

    const sousCategories =
        apercu.sous_categories_concernees > 0
            ? `, dont ${pluriel(apercu.sous_categories_concernees, 'sous-catégorie', 'sous-catégories')}`
            : '';

    return `${debut} ${pluriel(apercu.produits_concernes, 'produit concerné', 'produits concernés')}${sousCategories}, ${nombre(apercu.quantite_en_stock)} en stock.`;
}

/** Résumé de l'aperçu d'un changement de catégorie d'un produit. */
export function resumeApercuProduit(apercu: ApercuProduit): string {
    if (!apercu.change) {
        return `Sorties autorisées inchangées : ${libelleResolution(apercu.apres)}.`;
    }

    return `Sorties autorisées : ${apercu.avant.destination_label} → ${libelleResolution(apercu.apres)}, pour ${nombre(apercu.quantite_en_stock)} en stock.`;
}

export async function chargerApercu<T>(
    url: string,
    parametres: Record<string, string | null>,
): Promise<T | null> {
    const recherche = new URLSearchParams();
    for (const [cle, valeur] of Object.entries(parametres)) {
        if (valeur !== null && valeur !== '') recherche.set(cle, valeur);
    }

    const reponse = await fetch(`${url}?${recherche.toString()}`, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    return reponse.ok ? ((await reponse.json()) as T) : null;
}
