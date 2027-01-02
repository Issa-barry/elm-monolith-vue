/**
 * Contrôle du standard A13 sur le rendu réel d'un écran : tout champ obligatoire (`required` ou
 * `aria-required="true"`) a un astérisque rouge IndicateurObligatoire là où l'utilisateur lit son
 * libellé, et aucun astérisque n'annonce un champ qui n'est pas obligatoire.
 *
 * Emplacements reconnus pour l'astérisque d'un champ :
 *  - son libellé : `aria-labelledby`, `<label for>` ou `<label>` englobant ;
 *  - son conteneur `[data-champ]` (astérisque posé sur la ligne d'un tableau) ;
 *  - l'en-tête de sa colonne, dans un tableau dont tous les champs de la colonne sont obligatoires.
 */

const SELECTEUR_CHAMP_OBLIGATOIRE = '[required], [aria-required="true"]';
const SELECTEUR_INDICATEUR = '[data-indicateur-obligatoire]';

function contientIndicateur(element: Element | null | undefined): boolean {
    return !!element?.querySelector(SELECTEUR_INDICATEUR);
}

function enTeteDeColonne(cellule: HTMLTableCellElement): Element | null {
    const table = cellule.closest('table');
    const ligneEnTete = table?.tHead?.rows[0];
    if (!ligneEnTete) return null;

    return ligneEnTete.cells[cellule.cellIndex] ?? null;
}

function nomDuChamp(champ: Element): string {
    return (
        champ.getAttribute('aria-label') ??
        champ.getAttribute('name') ??
        (champ.id || champ.outerHTML.slice(0, 80))
    );
}

/** Astérisque lu par l'utilisateur pour ce champ, ou null s'il n'en a aucun. */
export function indicateurDuChamp(champ: Element): Element | null {
    // Composant monté hors du document : la recherche part de la racine de son arbre.
    const racine = champ.getRootNode() as ParentNode;
    const parId = (id: string): Element | null =>
        [...racine.querySelectorAll('[id]')].find((e) => e.id === id) ?? null;

    const candidats: (Element | null)[] = [
        ...(champ.getAttribute('aria-labelledby') ?? '')
            .split(/\s+/)
            .filter(Boolean)
            .map(parId),
        champ.id
            ? ([...racine.querySelectorAll('label')].find(
                  (libelle) => libelle.htmlFor === champ.id,
              ) ?? null)
            : null,
        champ.closest('label'),
        champ.closest('[data-champ]'),
    ];
    const cellule = champ.closest('td');
    if (cellule) candidats.push(enTeteDeColonne(cellule));

    for (const candidat of candidats) {
        if (contientIndicateur(candidat))
            return candidat!.querySelector(SELECTEUR_INDICATEUR);
    }

    return null;
}

/** Champs obligatoires de `racine` qui n'affichent aucun astérisque. */
export function champsObligatoiresSansIndicateur(racine: ParentNode): string[] {
    return [...racine.querySelectorAll(SELECTEUR_CHAMP_OBLIGATOIRE)]
        .filter((champ) => indicateurDuChamp(champ) === null)
        .map(nomDuChamp);
}

/**
 * Astérisques de `racine` qui ne désignent aucun champ obligatoire : un astérisque reste affiché
 * alors que la condition qui rendait son champ obligatoire est retombée.
 */
export function indicateursSansChampObligatoire(racine: ParentNode): Element[] {
    const designes = new Set(
        [...racine.querySelectorAll(SELECTEUR_CHAMP_OBLIGATOIRE)].map(
            indicateurDuChamp,
        ),
    );
    const enTetesDesignes = new Set<Element | null | undefined>(
        [...designes]
            .map((indicateur) => indicateur?.closest('th'))
            .filter(Boolean),
    );

    return [...racine.querySelectorAll(SELECTEUR_INDICATEUR)].filter(
        (indicateur) => {
            if (designes.has(indicateur)) return false;
            // Libellé de carte sur téléphone qui reprend l'en-tête d'une colonne obligatoire.
            const cellule = indicateur.closest('td');
            const enTete = cellule ? enTeteDeColonne(cellule) : null;

            return !(enTete && enTetesDesignes.has(enTete));
        },
    );
}
