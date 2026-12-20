#!/usr/bin/env node
/**
 * Vérifie le respect de standards UI internes que les outils de lint
 * généralistes (ESLint/Prettier) ne couvrent pas :
 *
 *  1. Statut affiché avec un badge à fond coloré (pill) au lieu du composant
 *     `StatusDot.vue` (point coloré + texte simple).
 *  2. Page avec plusieurs filtres "faits maison" (refs `filterXxx`) sans
 *     utiliser le composant standard `DataFilters.vue`.
 *  2bis. Sur les pages de liste déjà migrées vers le standard "actions
 *     d'en-tête" (AGENTS.md §2) : import de `ListPageActions.vue` et usage de
 *     `DataFilters` en mode `trigger-only`. Allowlist positive
 *     (`LIST_PAGE_ACTIONS_REQUIRED`) plutôt qu'un ban général — la
 *     standardisation se fait page par page, une page absente de la liste
 *     n'est pas encore contrôlée et ne casse pas le CI.
 *  3. Toast PrimeVue placé ailleurs qu'en haut à droite.
 *  4. Icône de copie (presse-papiers) autre que `pi pi-clipboard`,
 *     `pi pi-clipboard` utilisée ailleurs que pour une copie, ou bouton de
 *     copie sans infobulle title="Cliquez pour copier …".
 *  5. Filtre de période hors standard (ADR 0057) : champ `type: 'date-range'`
 *     au lieu de `type: 'period'`, ou liste de périodes rapides codée en dur
 *     (`value: 'ce_mois'`, `value: 'last_week'`…) au lieu des choix fournis par
 *     le serveur (`page.props.periodes`, Periode::options()). Les bornes ne sont
 *     jamais calculées dans le navigateur. Seule dérogation : un commentaire
 *     `periode-standard-ignore: <raison>` (raison obligatoire) ;
 *     `ui-standard-ignore-file` ne la désactive pas.
 *  6. Copie locale de `formatGNF` (ou `formatGnf`) dans un `.vue` au lieu
 *     d'importer celle de `resources/js/lib/utils.ts`. Les copies existantes
 *     au 28/11/2026 sont listées dans `FORMAT_GNF_LOCAUX_EXISTANTS` (liste qui
 *     ne fait que rétrécir) ; `ui-standard-ignore-file` ne la désactive pas.
 *  7. Astérisque de champ obligatoire écrit à la main (`<span class="text-destructive">*</span>`,
 *     `Nom *</label>`…) au lieu de `<Label required>` ou du composant `IndicateurObligatoire.vue`
 *     (standard A13). Les astérisques existants au 19/12/2026 sont comptés fichier par fichier dans
 *     `ASTERISQUES_MANUELS_EXISTANTS` (liste qui ne fait que rétrécir : un fichier n'en gagne
 *     aucun) ; `ui-standard-ignore-file` ne la désactive pas.
 *
 * Pourquoi un script dédié plutôt qu'une règle ESLint custom : ESLint analyse
 * du JS/TS, pas des classes Tailwind dans un template Vue. Une règle AST
 * serait plus lourde à écrire/maintenir qu'un scan ciblé par fenêtre de
 * lignes, pour un gain équivalent.
 *
 * Échappatoire volontaire : un commentaire `ui-standard-ignore-file` n'importe
 * où dans le fichier désactive les checks Badge/DataFilters/ListPageActions
 * pour ce fichier (cas légitimes : catégorie/rôle/type, pas un statut). La
 * position des Toasts reste obligatoire et ne peut pas être ignorée.
 */

import { readFileSync, readdirSync } from 'node:fs';
import { join, relative } from 'node:path';

const ROOT = join(import.meta.dirname, '..');
const SCAN_DIRS = [
    'resources/js/pages',
    'resources/js/components',
    'resources/js/layouts',
];
const EXCLUDE_PATHS = [
    'resources/js/components/ui',
    'resources/js/components/StatusDot.vue',
    'resources/js/components/filters/DataFilters.vue',
];

const COLOR_BG_RE =
    /bg-(?:red|emerald|green|amber|orange|blue|teal|zinc|slate|violet|purple|yellow|indigo|cyan|rose|lime|sky|fuchsia|pink)-(?:50|100)\b/;
const ROUNDED_FULL_RE = /rounded-full/;
// "statut" doit être utilisé comme identifiant de code (statut_label,
// commande.statut], statut.value...), pas comme mot dans une phrase en dur
// ("Voir informations et statut") — sinon trop de faux positifs.
const STATUT_RE = /\bstatut(?=[_.[\])])/i;
const IGNORE_FILE_RE = /ui-standard-ignore-file/;
const DATAFILTERS_IMPORT_RE =
    /from\s+['"]@\/components\/filters\/DataFilters\.vue['"]/;
// Préfixe filter/filtre suivi d'une majuscule (camelCase) pour ne capturer que
// les filtres métier nommés (filterType, filtreAgence...), pas les noms
// internes de PrimeVue comme `globalFilter` ou `filtersMeta`.
const FILTER_REF_RE =
    /\b(?:const|let)\s+((?:filtre|[Ff]ilter)[A-Z]\w*)\s*=\s*ref\(/g;
const TOAST_TAG_RE = /<Toast\b[\s\S]*?>/g;
const TOAST_TOP_RIGHT_RE = /\bposition\s*=\s*["']top-right["']/;

const LIST_PAGE_ACTIONS_IMPORT_RE =
    /from\s+['"]@\/components\/ListPageActions\.vue['"]/;
const DATAFILTERS_TAG_RE = /<DataFilters\b/g;
const TRIGGER_ONLY_RE = /\btrigger-only\b|:trigger-only\s*=/;

// Icône de copie : `pi pi-clipboard` et elle seule (décision du 01/10/2026), et
// réservée à la copie. Interdits : les icônes de copie Lucide et `pi-copy`. Une
// `pi-clipboard` dans un fichier qui ne copie rien dans le presse-papiers
// (navigator.clipboard / useClipboard) est un détournement de l'icône.
const LUCIDE_IMPORT_RE =
    /import\s*\{([^}]*)\}\s*from\s*['"]lucide-vue-next['"]/g;
const LUCIDE_COPY_ICON_RE = /^(?:Copy|CopyCheck|ClipboardCopy)(?:Icon)?$/;
const PI_COPY_RE = /\bpi-copy\b/g;
const PI_CLIPBOARD_RE = /\bpi-clipboard\b/g;
const CLIPBOARD_USAGE_RE = /navigator\.clipboard|useClipboard\b/;

function lineOf(content, index) {
    return content.slice(0, index).split('\n').length;
}

function checkCopyIcons(content) {
    const hits = [];

    for (const match of content.matchAll(LUCIDE_IMPORT_RE)) {
        const icones = match[1]
            .split(',')
            .map((nom) => nom.trim().split(/\s+as\s+/)[0])
            .filter((nom) => LUCIDE_COPY_ICON_RE.test(nom));
        if (icones.length > 0) {
            hits.push({
                line: lineOf(content, match.index),
                detail: `Icône de copie Lucide (${icones.join(', ')}) détectée. Toute icône de copie doit être PrimeIcons : <i class="pi pi-clipboard" />.`,
            });
        }
    }

    for (const match of content.matchAll(PI_COPY_RE)) {
        hits.push({
            line: lineOf(content, match.index),
            detail: 'Icône `pi-copy` détectée. Toute icône de copie doit être `pi pi-clipboard`.',
        });
    }

    const copieDansLeFichier = CLIPBOARD_USAGE_RE.test(content);
    for (const match of content.matchAll(PI_CLIPBOARD_RE)) {
        if (!copieDansLeFichier) {
            hits.push({
                line: lineOf(content, match.index),
                detail: "`pi pi-clipboard` est réservée à l'action de copie, or ce fichier ne copie rien dans le presse-papiers (navigator.clipboard / useClipboard). Choisis une autre icône.",
            });
        } else if (!boutonDeCopieExplicite(content, match.index)) {
            hits.push({
                line: lineOf(content, match.index),
                detail: 'Le bouton qui porte `pi pi-clipboard` doit expliciter la copie au survol : title="Cliquez pour copier …" (ex: "Cliquez pour copier le numéro de facture").',
            });
        }
    }

    return hits;
}

// Infobulle obligatoire : la balise <button>/<Button> ouvrante la plus proche
// avant l'icône doit porter un title commençant par « Cliquez pour copier ».
const BUTTON_OPEN_RE = /<(?:button|Button)\b/g;
const TITLE_COPIE_RE = /(?<![:\w-])title\s*=\s*["']Cliquez pour copier \S/;

function boutonDeCopieExplicite(content, iconIndex) {
    const ouvertures = [
        ...content.slice(0, iconIndex).matchAll(BUTTON_OPEN_RE),
    ];
    const derniere = ouvertures.pop();
    if (!derniere) return false;

    const finBalise = content.indexOf('>', derniere.index);
    return TITLE_COPIE_RE.test(content.slice(derniere.index, finBalise + 1));
}

// Détecte un champ de recherche "search" fait maison branché directement sur un
// <input> (bypass total de DataFilters), PAS le cas légitime d'un ref `search`
// utilisé uniquement dans le bloc mobile (`sm:hidden`) — cf. convention établie
// dans Vehicules/Fournisseurs/Packings/Prestataires/Index.vue, où `search`/
// `mobileSearch` alimente une carte-liste mobile en dehors de tout DataFilters.
// Signal : le <input v-model="search"> le plus proche est précédé (dans le
// fichier) par un marqueur `sm:flex` (bloc desktop) plutôt que `sm:hidden`
// (bloc mobile) — reproduit exactement l'anomalie constatée sur
// Factures/Index.vue (30/08/2026) : recherche locale dupliquant/contournant
// DataFilters au lieu d'un champ `type: 'text', inline: true` dans filterFields.
const SEARCH_INPUT_RE = /<input\b[^>]*v-model="search"/g;
const RESPONSIVE_MARKER_RE = /sm:hidden|sm:flex/g;

function checkDuplicateDesktopSearch(content) {
    if (!DATAFILTERS_IMPORT_RE.test(content)) return [];
    if (!content.includes('sm:hidden') || !content.includes('sm:flex')) {
        // Pas de split mobile/desktop reconnaissable : contexte insuffisant
        // pour trancher sans faux positif, on ne se prononce pas.
        return [];
    }

    const markers = [...content.matchAll(RESPONSIVE_MARKER_RE)].map((m) => ({
        index: m.index,
        kind: m[0],
    }));

    const hits = [];
    for (const match of content.matchAll(SEARCH_INPUT_RE)) {
        const preceding = markers.filter((m) => m.index < match.index).pop();
        if (preceding?.kind === 'sm:flex') {
            hits.push(content.slice(0, match.index).split('\n').length);
        }
    }
    return hits;
}

// Phase 1 de la standardisation des pages de liste (AGENTS.md §2) : chemins
// des pages déjà migrées vers <ListPageActions> + <DataFilters trigger-only>.
// Allowlist volontairement positive (pas un ban général sur toutes les pages
// utilisant DataFilters) pour que le check reste adoptable pendant que les
// pages restantes sont migrées progressivement — ajoute un chemin ici dès
// qu'une page est migrée, ne retire jamais une page de cette liste après coup.
const LIST_PAGE_ACTIONS_REQUIRED = [
    'resources/js/pages/Sites/Index.vue',
    'resources/js/pages/Ventes/Index.vue',
    'resources/js/pages/Proprietaires/Index.vue',
    'resources/js/pages/Depenses/Types/Index.vue',
    'resources/js/pages/Produits/Index.vue',
    'resources/js/pages/Vehicules/Index.vue',
    'resources/js/components/commission/CommissionIndexLayout.vue',
    'resources/js/pages/Produits/Stock/Index.vue',
    'resources/js/pages/Depenses/Index.vue',
    'resources/js/pages/Comptabilite/Tresorerie/Supports/Index.vue',
    'resources/js/pages/TransmissionsPaie/Index.vue',
    'resources/js/pages/Comptabilite/Salaire/Index.vue',
    'resources/js/pages/Factures/Index.vue',
    'resources/js/pages/Absences/Index.vue',
    'resources/js/pages/Paie/SoldesRetenues.vue',
    'resources/js/pages/Employes/Index.vue',
    'resources/js/pages/TypesRemuneration/Index.vue',
    'resources/js/pages/Contrats/Index.vue',
    'resources/js/pages/Packings/Index.vue',
    'resources/js/pages/Comptabilite/Fiches/Index.vue',
    'resources/js/pages/Stock/Sorties/Index.vue',
    'resources/js/pages/Stock/Transferts/Index.vue',
];

// Copies locales de formatGNF existantes au 28/11/2026 (audit d'organisation). Elles divergent
// de lib/utils.ts (arrondi, espace des milliers) : leur alignement change l'affichage et se décide
// écran par écran. Retirer un chemin dès que le fichier importe la fonction partagée ; n'en
// ajouter aucun.
const FORMAT_GNF_LOCAUX_EXISTANTS = [
    'resources/js/components/commission/CommissionMontantFixeEditor.vue',
    'resources/js/components/dashboard/banking/StatsBankingWidget.vue',
    'resources/js/components/DerogationImpayesCard.vue',
    'resources/js/components/PaymentDialogCompact.vue',
    'resources/js/components/print/TicketCommandeVente.vue',
    'resources/js/pages/Achats/Factures/Form.vue',
    'resources/js/pages/Achats/Factures/Index.vue',
    'resources/js/pages/Achats/Factures/Show.vue',
    'resources/js/pages/Achats/Form.vue',
    'resources/js/pages/Achats/Index.vue',
    'resources/js/pages/Achats/Show.vue',
    'resources/js/pages/Cashback/Index.vue',
    'resources/js/pages/Employes/partials/PrimesSalarie.vue',
    'resources/js/pages/Logistique/Show.vue',
    'resources/js/pages/Packings/Index.vue',
    'resources/js/pages/Packings/Show.vue',
    'resources/js/pages/PDV/Index.vue',
    'resources/js/pages/Proprietaires/Show.vue',
    'resources/js/pages/settings/CommissionRegles/Reconfiguration.vue',
    'resources/js/pages/TypesRemuneration/Index.vue',
    'resources/js/pages/Vehicules/partials/EquipeStepperModal.vue',
    'resources/js/pages/Vehicules/partials/ParrainDialog.vue',
    'resources/js/pages/Vehicules/partials/PartParrainEdition.vue',
    'resources/js/pages/Vehicules/Show.vue',
    'resources/js/pages/Ventes/Create.vue',
    'resources/js/pages/Ventes/Edit.vue',
    'resources/js/pages/Ventes/Show.vue',
];
const FORMAT_GNF_LOCAL_RE =
    /(?:function\s+formatGNF\s*\(|(?:const|let)\s+formatGNF\s*=)/gi;

/** @returns {{line: number, detail: string}[]} */
function checkFormatGnfLocal(relPath, content) {
    const match = FORMAT_GNF_LOCAL_RE.exec(content);
    FORMAT_GNF_LOCAL_RE.lastIndex = 0;
    const listed = FORMAT_GNF_LOCAUX_EXISTANTS.includes(relPath);

    if (match && !listed) {
        return [
            {
                line: lineOf(content, match.index),
                detail: "Copie locale de formatGNF : importe la fonction partagée (import { formatGNF } from '@/lib/utils').",
            },
        ];
    }
    if (!match && listed) {
        return [
            {
                line: 1,
                detail: 'Ce fichier ne définit plus formatGNF localement : retire son chemin de FORMAT_GNF_LOCAUX_EXISTANTS dans scripts/check-ui-standards.mjs.',
            },
        ];
    }
    return [];
}

// Astérisques écrits à la main au 19/12/2026 (standard A13), nombre par fichier. Un fichier mis au
// standard (Label required, IndicateurObligatoire) voit son nombre baisser puis disparaît de la
// liste ; aucun fichier n'y est ajouté et aucun nombre n'y augmente.
const ASTERISQUES_MANUELS_EXISTANTS = {
    'resources/js/components/Depenses/CommandeCarburantField.vue': 1,
    'resources/js/components/PhoneOtpRegistrationSteps.vue': 4,
    'resources/js/components/commission/PaiementGroupeDialog.vue': 2,
    'resources/js/components/contacts/RattachementEntreprise.vue': 1,
    'resources/js/components/fournisseurs/CreateFournisseurModal.vue': 3,
    'resources/js/components/payment/PaymentCard.vue': 4,
    'resources/js/components/rh/CreateFonctionRhModal.vue': 1,
    'resources/js/components/rh/EmployeDossierFields.vue': 1,
    'resources/js/components/rh/absences/AbsenceFormDialog.vue': 4,
    'resources/js/components/users/ValidateAccountModal.vue': 5,
    'resources/js/pages/Achats/Factures/Show.vue': 1,
    'resources/js/pages/Achats/Form.vue': 4,
    'resources/js/pages/Achats/Index.vue': 1,
    'resources/js/pages/Achats/Show.vue': 2,
    'resources/js/pages/Cashback/Index.vue': 3,
    'resources/js/pages/Clients/Show.vue': 1,
    'resources/js/pages/Clients/partials/ClientForm.vue': 4,
    'resources/js/pages/Comptabilite/CommissionVente/partials/AjusterCommissionDialog.vue': 1,
    'resources/js/pages/Comptabilite/Tresorerie/Remises/Show.vue': 1,
    'resources/js/pages/Comptabilite/Tresorerie/Supports/Index.vue': 16,
    'resources/js/pages/Contacts/Categories/Index.vue': 1,
    'resources/js/pages/Contacts/Creer.vue': 2,
    'resources/js/pages/Contacts/partials/ChampsFonction.vue': 2,
    'resources/js/pages/Contacts/partials/ModifierIdentiteDialog.vue': 1,
    'resources/js/pages/Contrats/Create.vue': 4,
    'resources/js/pages/Contrats/Edit.vue': 4,
    'resources/js/pages/Contrats/partials/ConditionsContrat.vue': 3,
    'resources/js/pages/Contrats/partials/PrimesContrat.vue': 5,
    'resources/js/pages/Depenses/Create.vue': 11,
    'resources/js/pages/Depenses/Edit.vue': 11,
    'resources/js/pages/Depenses/Index.vue': 2,
    'resources/js/pages/Depenses/Show.vue': 2,
    'resources/js/pages/Depenses/Types/Index.vue': 2,
    'resources/js/pages/Distributions/Show.vue': 2,
    'resources/js/pages/Employes/Create.vue': 5,
    'resources/js/pages/Employes/Edit.vue': 4,
    'resources/js/pages/Employes/partials/PrimesSalarie.vue': 13,
    'resources/js/pages/FonctionsRh/Index.vue': 1,
    'resources/js/pages/Fournisseurs/partials/FournisseurForm.vue': 6,
    'resources/js/pages/Install/Wizard.vue': 9,
    'resources/js/pages/Invitations/Accept.vue': 5,
    'resources/js/pages/Livreurs/partials/EditLivreurDialog.vue': 2,
    'resources/js/pages/Logistique/Create.vue': 3,
    'resources/js/pages/Logistique/partials/ChangerDestinationDialog.vue': 2,
    'resources/js/pages/Logistique/partials/EcartsARegulariser.vue': 2,
    'resources/js/pages/Logistique/partials/RetourTransfertDialog.vue': 1,
    'resources/js/pages/MotifsAbsence/Index.vue': 1,
    'resources/js/pages/Onboarding/Site.vue': 3,
    'resources/js/pages/Packings/Show.vue': 2,
    'resources/js/pages/Packings/partials/PackingForm.vue': 5,
    'resources/js/pages/Prestataires/partials/PrestataireForm.vue': 7,
    'resources/js/pages/Produits/Categories/Index.vue': 1,
    'resources/js/pages/Produits/Options/Index.vue': 1,
    'resources/js/pages/Produits/Types/Index.vue': 1,
    'resources/js/pages/Produits/partials/AjusterStockModal.vue': 5,
    'resources/js/pages/Produits/partials/CreateCategorieModal.vue': 1,
    'resources/js/pages/Produits/partials/CreateOptionCatalogueModal.vue': 1,
    'resources/js/pages/Produits/partials/OuvrirValorisationModal.vue': 3,
    'resources/js/pages/Produits/partials/ProduitForm.vue': 10,
    'resources/js/pages/Produits/partials/VarianteEditModal.vue': 2,
    'resources/js/pages/Proprietaires/partials/PieceIdentiteSection.vue': 3,
    'resources/js/pages/Proprietaires/partials/ProprietaireForm.vue': 5,
    'resources/js/pages/Roles/Create.vue': 1,
    'resources/js/pages/ServicesRh/Index.vue': 1,
    'resources/js/pages/Sites/Show.vue': 2,
    'resources/js/pages/Sites/partials/SiteForm.vue': 2,
    'resources/js/pages/Stock/Sorties/Form.vue': 7,
    'resources/js/pages/TransmissionsPaie/Index.vue': 3,
    'resources/js/pages/TransmissionsPaie/Show.vue': 2,
    'resources/js/pages/TypeVehicules/Create.vue': 1,
    'resources/js/pages/TypeVehicules/Edit.vue': 1,
    'resources/js/pages/TypesRemuneration/Index.vue': 5,
    'resources/js/pages/Users/Create.vue': 2,
    'resources/js/pages/Users/partials/UserForm.vue': 7,
    'resources/js/pages/Vehicules/Propositions/Show.vue': 1,
    'resources/js/pages/Vehicules/partials/ParrainDialog.vue': 6,
    'resources/js/pages/Vehicules/partials/VehiculeForm.vue': 6,
    'resources/js/pages/Ventes/Create.vue': 2,
    'resources/js/pages/Ventes/Index.vue': 2,
    'resources/js/pages/Ventes/Show.vue': 3,
    'resources/js/pages/Ventes/partials/AnnulationExceptionnelleDialog.vue': 1,
    'resources/js/pages/Ventes/partials/PrecommandeActions.vue': 2,
    'resources/js/pages/Ventes/partials/RegularisationDialog.vue': 2,
    'resources/js/pages/Ventes/partials/RetourDialog.vue': 1,
    'resources/js/pages/auth/Login.vue': 2,
    'resources/js/pages/client/VehicleProposals.vue': 3,
    'resources/js/pages/client/Vehicles.vue': 3,
    'resources/js/pages/settings/CommissionRegles/Index.vue': 2,
    'resources/js/pages/settings/Organisation.vue': 2,
    'resources/js/pages/settings/Profile.vue': 2,
};
const INDICATEUR_OBLIGATOIRE_PATH =
    'resources/js/components/IndicateurObligatoire.vue';
// Balise qui ne contient qu'un astérisque, ou astérisque écrit à la fin d'un libellé.
const ASTERISQUE_MANUEL_RE =
    /<(span|sup|strong|b|small|em|i)\b[^>]*>\s*\*\s*<\/\1\s*>|[^\s>*]\s*\*\s*<\/label\s*>/gi;

/** @returns {{line: number, detail: string}[]} */
function checkAsterisquesManuels(relPath, content) {
    if (relPath === INDICATEUR_OBLIGATOIRE_PATH) return [];

    const matches = [...content.matchAll(ASTERISQUE_MANUEL_RE)];
    const tolere = ASTERISQUES_MANUELS_EXISTANTS[relPath] ?? 0;

    if (matches.length > tolere) {
        return [
            {
                line: lineOf(content, matches[tolere].index),
                detail: `Astérisque de champ obligatoire écrit à la main (${matches.length} dans ce fichier, ${tolere} toléré(s)). Utilise <Label required> ou <IndicateurObligatoire /> (standard A13, docs/developpement/standards.md).`,
            },
        ];
    }
    if (matches.length < tolere) {
        return [
            {
                line: 1,
                detail:
                    matches.length === 0
                        ? "Ce fichier n'écrit plus d'astérisque à la main : retire son chemin de ASTERISQUES_MANUELS_EXISTANTS dans scripts/check-ui-standards.mjs."
                        : `Ce fichier n'écrit plus que ${matches.length} astérisque(s) à la main : abaisse son nombre (${tolere}) dans ASTERISQUES_MANUELS_EXISTANTS de scripts/check-ui-standards.mjs.`,
            },
        ];
    }
    return [];
}

/** @returns {string[]} absolute paths of .vue files under dir */
function walkVueFiles(dir) {
    const out = [];
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const full = join(dir, entry.name);
        if (entry.isDirectory()) {
            out.push(...walkVueFiles(full));
        } else if (entry.isFile() && entry.name.endsWith('.vue')) {
            out.push(full);
        }
    }
    return out;
}

function isExcluded(relPath) {
    return EXCLUDE_PATHS.some(
        (p) => relPath === p || relPath.startsWith(p + '/'),
    );
}

const OPEN_TAG_RE = /<(span|Badge|button)\b/;

/**
 * Cherche, pour chaque balise span/Badge/button, si SON propre contenu
 * (jusqu'à sa balise fermante, pas celle d'un voisin) combine un fond
 * coloré + "statut" — pour éviter de capturer un <StatusDot> adjacent qui
 * référence aussi `statut_label`.
 */
function checkColoredBadge(lines) {
    const hits = [];
    for (let i = 0; i < lines.length; i++) {
        const tagMatch = lines[i].match(OPEN_TAG_RE);
        if (!tagMatch) continue;
        const tag = tagMatch[1];
        const closeRe = new RegExp(`</${tag}>`);
        let end = i;
        while (
            end < lines.length &&
            end < i + 25 &&
            !closeRe.test(lines[end])
        ) {
            end++;
        }
        const block = lines.slice(i, end + 1).join('\n');
        if (
            ROUNDED_FULL_RE.test(block) &&
            COLOR_BG_RE.test(block) &&
            STATUT_RE.test(block)
        ) {
            hits.push(i + 1);
        }
    }
    return hits;
}

// Filtre de période (ADR 0057) : un seul champ `period`, résolu côté serveur.
const DATE_RANGE_FIELD_RE = /type:\s*['"]date-range['"]/g;
const PERIODE_LITERAL_RE =
    /value:\s*['"](?:aujourd_hui|hier|cette_semaine|semaine_precedente|semaine_derniere|ce_mois|mois_precedent|mois_dernier|cette_annee|annee_precedente|today|yesterday|week|last_week|month|last_month|year|last_year|last_3_months|last_6_months)['"]/g;
const PERIODE_IGNORE_RE = /periode-standard-ignore:\s*\S+/;

function checkPeriodFilters(content) {
    if (PERIODE_IGNORE_RE.test(content)) return [];
    const hits = [];
    const lineAt = (index) => content.slice(0, index).split('\n').length;
    for (const match of content.matchAll(DATE_RANGE_FIELD_RE)) {
        hits.push({
            line: lineAt(match.index),
            detail: "Filtre de dates hors standard : utilise un champ type: 'period' (raccourcis + Du/Au résolus par Periode côté serveur, ADR 0057, docs/periodes.md) au lieu de type: 'date-range'.",
        });
    }
    for (const match of content.matchAll(PERIODE_LITERAL_RE)) {
        hits.push({
            line: lineAt(match.index),
            detail: 'Liste de périodes codée en dur : les choix viennent du serveur (page.props.periodes, Periode::options() ou optionsAvecBornes()) et le navigateur ne calcule jamais leurs bornes (ADR 0057).',
        });
    }
    return hits;
}

function checkHomemadeFilters(content, lines) {
    if (DATAFILTERS_IMPORT_RE.test(content)) return null;
    const names = [...content.matchAll(FILTER_REF_RE)].map((m) => m[1]);
    if (names.length < 2) return null;
    const firstLine =
        lines.findIndex((l) => l.includes(`${names[0]} = ref(`)) + 1;
    return { line: firstLine || 1, names };
}

/**
 * @returns {{line: number, detail: string}[]} violations pour une page listée
 * dans LIST_PAGE_ACTIONS_REQUIRED : import manquant de ListPageActions.vue, ou
 * un <DataFilters> sans trigger-only (grosse barre manuelle refusée).
 */
function checkListPageActions(relPath, content) {
    if (!LIST_PAGE_ACTIONS_REQUIRED.includes(relPath)) return [];

    const hits = [];

    if (!LIST_PAGE_ACTIONS_IMPORT_RE.test(content)) {
        hits.push({
            line: 1,
            detail: "Page migrée vers le standard de liste (AGENTS.md §2) : elle doit importer et utiliser <ListPageActions> pour ses actions d'en-tête (Exporter/Importer/Filtres/Nouveau).",
        });
    }

    for (const match of content.matchAll(DATAFILTERS_TAG_RE)) {
        const tagEnd = content.indexOf('>', match.index);
        const tag = content.slice(
            match.index,
            tagEnd === -1 ? match.index + 200 : tagEnd + 1,
        );
        if (!TRIGGER_ONLY_RE.test(tag)) {
            hits.push({
                line: content.slice(0, match.index).split('\n').length,
                detail: 'DataFilters doit être utilisé en mode trigger-only sur cette page migrée (une grosse barre de filtres manuelle au-dessus du tableau est refusée, cf. AGENTS.md §2).',
            });
        }
    }

    return hits;
}

function checkToastPositions(content) {
    const hits = [];
    for (const match of content.matchAll(TOAST_TAG_RE)) {
        if (TOAST_TOP_RIGHT_RE.test(match[0])) continue;
        const line = content.slice(0, match.index).split('\n').length;
        hits.push(line);
    }
    return hits;
}

function main() {
    /** @type {{file: string, line: number, type: 'badge'|'filter'|'toast', detail: string}[]} */
    const violations = [];
    const scannedFiles = new Set();

    for (const dir of SCAN_DIRS) {
        const absDir = join(ROOT, dir);
        let files;
        try {
            files = walkVueFiles(absDir);
        } catch {
            continue;
        }

        for (const file of files) {
            const relPath = relative(ROOT, file).replaceAll('\\', '/');
            if (isExcluded(relPath)) continue;

            const content = readFileSync(file, 'utf8');

            for (const line of checkToastPositions(content)) {
                violations.push({
                    file: relPath,
                    line,
                    type: 'toast',
                    detail: 'Toast hors standard détecté. Tout <Toast> PrimeVue doit déclarer explicitement position="top-right".',
                });
            }

            for (const hit of checkPeriodFilters(content)) {
                violations.push({
                    file: relPath,
                    line: hit.line,
                    type: 'periode',
                    detail: hit.detail,
                });
            }

            scannedFiles.add(relPath);

            for (const hit of checkFormatGnfLocal(relPath, content)) {
                violations.push({
                    file: relPath,
                    line: hit.line,
                    type: 'format-gnf',
                    detail: hit.detail,
                });
            }

            for (const hit of checkAsterisquesManuels(relPath, content)) {
                violations.push({
                    file: relPath,
                    line: hit.line,
                    type: 'required-indicator',
                    detail: hit.detail,
                });
            }

            if (IGNORE_FILE_RE.test(content)) continue;

            const lines = content.split('\n');

            for (const line of checkColoredBadge(lines)) {
                violations.push({
                    file: relPath,
                    line,
                    type: 'badge',
                    detail: 'Badge de statut à fond coloré détecté. Utilise <StatusDot :status="..." :label="..." /> (point coloré + texte) au lieu d\'un span/Badge avec classes bg-*-50/100 + rounded-full.',
                });
            }

            for (const hit of checkCopyIcons(content)) {
                violations.push({
                    file: relPath,
                    line: hit.line,
                    type: 'copy-icon',
                    detail: hit.detail,
                });
            }

            for (const hit of checkListPageActions(relPath, content)) {
                violations.push({
                    file: relPath,
                    line: hit.line,
                    type: 'list-page-actions',
                    detail: hit.detail,
                });
            }

            if (relPath.startsWith('resources/js/pages/')) {
                const filterHit = checkHomemadeFilters(content, lines);
                if (filterHit) {
                    violations.push({
                        file: relPath,
                        line: filterHit.line,
                        type: 'filter',
                        detail: `Filtres faits maison détectés (${filterHit.names.join(', ')}) sans import de DataFilters.vue. Utilise <DataFilters :fields="..." /> (ordre Filtres/Recherche/Agence, Agence via site_ids[]).`,
                    });
                }

                for (const line of checkDuplicateDesktopSearch(content)) {
                    violations.push({
                        file: relPath,
                        line,
                        type: 'duplicate-search',
                        detail: "Champ de recherche fait maison détecté dans la section desktop, en plus de <DataFilters>. Aucun champ de recherche hors DataFilters n'est autorisé : exprime-le comme un champ type: 'text' avec inline: true dans filterFields (cf. Ventes/Index.vue), ou comme un champ 'search' dans filterFields mirroré localement via @apply (cf. Sites/Index.vue). Un ref `search`/`mobileSearch` utilisé uniquement dans le bloc mobile (sm:hidden) reste autorisé.",
                    });
                }
            }
        }
    }

    for (const listed of FORMAT_GNF_LOCAUX_EXISTANTS) {
        if (scannedFiles.has(listed)) continue;
        violations.push({
            file: listed,
            line: 1,
            type: 'format-gnf',
            detail: 'Fichier déplacé ou supprimé : retire son chemin de FORMAT_GNF_LOCAUX_EXISTANTS dans scripts/check-ui-standards.mjs.',
        });
    }

    for (const listed of Object.keys(ASTERISQUES_MANUELS_EXISTANTS)) {
        if (scannedFiles.has(listed)) continue;
        violations.push({
            file: listed,
            line: 1,
            type: 'required-indicator',
            detail: 'Fichier déplacé ou supprimé : retire son chemin de ASTERISQUES_MANUELS_EXISTANTS dans scripts/check-ui-standards.mjs.',
        });
    }

    if (violations.length === 0) {
        console.log(
            '✓ Standards UI (StatusDot / DataFilters / ListPageActions / Toast top-right / icône de copie / filtre de période / formatGNF partagé / astérisque obligatoire) respectés.',
        );
        return;
    }

    console.error(
        `✗ ${violations.length} violation(s) des standards UI internes :\n`,
    );
    for (const v of violations) {
        console.error(`  ${v.file}:${v.line} [${v.type}]\n    ${v.detail}\n`);
    }
    console.error(
        "Si le badge/filtre n'est volontairement PAS un statut/filtre (ex: catégorie, rôle, type), " +
            'ajoute un commentaire `ui-standard-ignore-file` en haut du fichier. Les règles Toast top-right, formatGNF et astérisque obligatoire ne peuvent pas être ignorées.',
    );
    process.exitCode = 1;
}

main();
