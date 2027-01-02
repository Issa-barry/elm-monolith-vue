<script setup lang="ts">
import type {
    EncaissementPayload,
    MoyenEncaissement,
} from '@/components/payment/moyensEncaissement';
import PaymentCard from '@/components/payment/PaymentCard.vue';
import StatusDot from '@/components/StatusDot.vue';
import AlerteSurplusVehicule from '@/components/stock/AlerteSurplusVehicule.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    poolVehiculesPourClient,
    vehiculeEstDansPool,
} from '@/composables/useDistributionVehiculePool';
import { usePermissions } from '@/composables/usePermissions';
import { useVehiculeCommandeTarification } from '@/composables/useVehiculeCommandeTarification';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatPhoneDisplay } from '@/lib/utils';
import {
    estErreurPartage,
    type PartageCommissionDetails,
} from '@/pages/Ventes/partials/partage-commission';
import PartageCommissionAlert from '@/pages/Ventes/partials/PartageCommissionAlert.vue';
import SolvabiliteAlert from '@/pages/Ventes/partials/SolvabiliteAlert.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    CalendarClock,
    CheckCircle2,
    ChevronRight,
    ExternalLink,
    Info,
    Lock,
    MapPin,
    Package,
    Phone,
    Plus,
    Save,
    Store,
    Trash2,
    Truck,
    UserRound,
    UsersRound,
} from 'lucide-vue-next';
import AutoComplete from 'primevue/autocomplete';
import Dialog from 'primevue/dialog';
import Dropdown from 'primevue/dropdown';
import InputNumber from 'primevue/inputnumber';
import Popover from 'primevue/popover';
import Tooltip from 'primevue/tooltip';
import { useToast } from 'primevue/usetoast';
import { computed, nextTick, onMounted, ref, watch } from 'vue';

const toast = useToast();

const vTooltip = Tooltip;

// ── Types ─────────────────────────────────────────────────────────────────────
interface FactureDetail {
    commande_id: string;
    reference: string;
    date: string | null;
    montant: number;
    encaisse: number;
    restant: number;
    statut: string;
    statut_label: string;
}

interface SolvabiliteResult {
    // Cible réellement contrôlée par le backend (SolvabiliteService) — 'client' dès qu'un
    // client est sélectionné (c'est lui qui porte la facture, décision du 28/08/2026),
    // 'vehicule' seulement en repli (aucun client), cf. commandeBloquee ci-dessous qui doit
    // refléter exactement cette même priorité.
    cible: 'vehicule' | 'client' | 'aucun';
    has_debt: boolean;
    status: 'aucun' | 'partiel' | 'impaye';
    unpaid_invoices_count: number;
    total_remaining: number;
    total_encaisse: number;
    last_invoice_reference: string | null;
    last_invoice_date: string | null;
    controle_actif: boolean;
    seuil_impayes: number;
    // Origine du seuil ci-dessus — 'derogation' quand le plafond dérogatoire propre à la cible
    // (véhicule ou client) s'applique, jamais le seuil standard de l'organisation (cf.
    // SolvabiliteService::resoudrePlafondVehicule()/resoudrePlafondClient()). Pilote uniquement
    // le message explicatif affiché quand has_debt && !blocked — jamais la couleur du bloc
    // (toujours warning dans ce cas, cf. commandeBloquee/le principe SUCCESS/WARNING/DANGER).
    seuil_origine: 'standard' | 'derogation';
    // Dette comparée au plafond : total_remaining, plus la facture jamais encaissée quand une
    // dérogation remplace le verrou « première régularisation » (cf. SolvabiliteService).
    exposition: number;
    montant_disponible: number;
    blocked: boolean;
    depassement: number;
    // Dérogation active mais exposition au-delà de son plafond : bloqué par le plafond, jamais
    // par le verrou « première facture » (un simple encaissement ne suffirait pas).
    blocage_plafond_derogation: boolean;
    // Verrou « première régularisation » (cf. SolvabiliteService) : distinct du contrôle de
    // seuil ci-dessus — se déclenche dès qu'une facture n'a reçu AUCUN encaissement, quel que
    // soit le seuil ou le paramètre de contrôle des impayés. Ne concerne que la cible véhicule.
    blocage_premiere_facture: boolean;
    facture_bloquante_reference: string | null;
    facture_bloquante_commande_id: string | null;
    factures: FactureDetail[];
}

interface ProduitOption {
    id: number;
    nom: string;
    categorie_id: number | null;
    prix_vente: number;
    prix_usine: number;
    // Tarification par nature de client (cf. PrixVenteNatureResolver côté serveur) —
    // réservée aux produits fabricables, null = pas de tarif spécifique configuré.
    is_fabricable: boolean;
    prix_externe: number | null;
    prix_revendeur: number | null;
    prix_distributeur: number | null;
}

type PrixOrigine =
    | 'usine'
    | 'vente'
    | 'externe'
    | 'revendeur'
    | 'distributeur'
    | 'grossiste';

const PRIX_ORIGINE_LABELS: Record<PrixOrigine, string> = {
    usine: 'Prix usine',
    vente: 'Prix vente',
    externe: 'Prix externe',
    revendeur: 'Prix revendeur',
    distributeur: 'Prix distributeur',
    grossiste: 'Prix grossiste',
};

interface CapaciteCategorie {
    categorie_id: number;
    categorie_nom: string;
    capacite_max: number;
}

interface VehiculeOption {
    id: number;
    nom_vehicule: string;
    immatriculation: string;
    type_vehicule_nom: string | null;
    capacites: CapaciteCategorie[];
    capacites_manquantes: { categorie_id: number; categorie_nom: string }[];
    livreur_nom: string | null;
    chauffeur_indisponible_motif: string | null;
    /** Surplus non régularisé : véhicule sélectionnable mais refusé, avec la raison (ADR 0081). */
    blocage_surplus?: string | null;
    livreur_telephone: string | null;
    equipe_membres: EquipeMembreOption[];
}

interface EquipeMembreOption {
    id: string;
    nom: string;
    telephone: string | null;
    role: 'chauffeur' | 'convoyeur';
}

interface ClientVehiculeOption {
    id: number;
    libelle_affiche: string;
}

interface ClientOption {
    id: number;
    nom_complet: string;
    telephone: string | null;
    type: 'externe' | 'revendeur' | 'distributeur' | 'grossiste';
    type_label: string;
    vehicules: ClientVehiculeOption[];
}

interface UserSite {
    id: number;
    nom: string;
    label: string;
}

interface LigneForm {
    produit_id: number | null;
    qte: number;
    prix_vente: number;
    total: number;
}

// ── Props ─────────────────────────────────────────────────────────────────────
const props = defineProps<{
    produits: ProduitOption[];
    vehicules: VehiculeOption[];
    // Pool séparé : uniquement des véhicules autorisés pour l'usage logistique
    // (Vehicule::livraison_logistique = true) — jamais fusionné à `vehicules` ci-dessus, qui ne
    // contient que des véhicules autorisés pour la vente (cf. règle métier distribution client
    // du 31/08/2026, CommandeVenteFormBuilder::vehiculesLogistiques()).
    vehicules_distribution: VehiculeOption[];
    // Troisième pool (ADR 0023) : véhicules d'usage Grossiste, seuls proposés pour un client
    // grossiste (CommandeVenteFormBuilder::vehiculesGrossistes()).
    vehicules_grossiste: VehiculeOption[];
    clients: ClientOption[];
    user_site: UserSite;
    can_modifier_qte: boolean;
    autoriser_saisie_dessous_qte_max: boolean;
    /** Présent uniquement sur la route « Nouvelle précommande » (ADR 0019) : le contexte est imposé
     * par le serveur, jamais choisi dans ce formulaire. */
    precommande?: {
        acompte_obligatoire: boolean;
        acompte_min_pct: number;
        moyens_encaissement: MoyenEncaissement[];
        peut_encaisser_especes: boolean;
    } | null;
}>();

const estPrecommande = computed(() => !!props.precommande);

const { can } = usePermissions();
const canUpdateUnitPrice = computed(() => can('ventes.prix.update'));

const breadcrumbs: BreadcrumbItem[] = props.precommande
    ? [
          { title: 'Tableau de bord', href: '/backoffice/dashboard' },
          { title: 'Précommandes', href: '/backoffice/precommandes' },
          {
              title: 'Nouvelle précommande',
              href: '/backoffice/precommandes/create',
          },
      ]
    : [
          { title: 'Tableau de bord', href: '/backoffice/dashboard' },
          { title: 'Ventes', href: '/backoffice/ventes' },
          { title: 'Nouvelle commande', href: '/backoffice/ventes/create' },
      ];
const urlRetour = props.precommande
    ? '/backoffice/precommandes'
    : '/backoffice/ventes';
const dateMinPrecommande = new Date().toLocaleDateString('en-CA');
const OPTIONS_MODE_REMISE = [
    { value: 'retrait', label: 'Retrait sur site', icon: Store },
    { value: 'livraison', label: 'Livraison', icon: Truck },
] as const;

// Raccourcis de date prévue (date locale, jamais avant aujourd'hui) — utiles au doigt sur mobile,
// où le sélecteur natif demande plusieurs gestes.
function dansJours(jours: number): string {
    const date = new Date();
    date.setDate(date.getDate() + jours);
    return date.toLocaleDateString('en-CA');
}
const RACCOURCIS_DATE_PREVUE = [
    { label: "Aujourd'hui", jours: 0 },
    { label: 'Demain', jours: 1 },
    { label: 'Dans 7 jours', jours: 7 },
];

// ── Form ──────────────────────────────────────────────────────────────────────
const form = useForm({
    vehicule_id: null as number | null,
    client_id: null as number | null,
    // Véhicule partenaire — toujours facultatif, jamais un substitut au véhicule de
    // flotte (cf. ClientVehicle). Ne s'affiche que pour un client type=externe.
    client_vehicule_id: null as number | null,
    nature_operation: 'vente_standard' as
        | 'vente_standard'
        | 'distribution_client',
    // Pas de champ mode_remise_grossiste ici : depuis le 05/09/2026, le mode de remise Grossiste
    // n'est plus saisi par l'utilisateur, il est dérivé côté serveur de vehicule_id (cf.
    // CommandeVenteFormBuilder::deriverModeRemiseGrossiste()) — voir le computed local
    // `modeRemiseGrossiste` plus bas, purement un aperçu, jamais soumis.
    lignes: [
        { produit_id: null, qte: 1, prix_vente: 0, total: 0 },
    ] as LigneForm[],
    // Précommande uniquement (ignorés par la route de vente). Le mode de remise n'est pas stocké :
    // le serveur le dérive du véhicule et vérifie seulement la cohérence (décision D4).
    mode_remise: null as 'retrait' | 'livraison' | null,
    date_remise_prevue: '',
});

// ── AutoComplete : Véhicule ───────────────────────────────────────────────────
const vehiculeSelected = ref<VehiculeOption | null>(null);
const vehiculeSuggests = ref<VehiculeOption[]>([]);
const vehiculeSolvabilite = ref<SolvabiliteResult | null>(null);
const vehiculeSolvabiliteLoading = ref(false);

// Pool proposé à la saisie — règle métier distribution client du 31/08/2026 : dès qu'un client
// DISTRIBUTEUR est sélectionné, seuls les véhicules autorisés pour la logistique doivent être
// proposables (jamais un filtre visuel sur la liste complète, qui la rendrait confuse — une
// liste réellement filtrée). Piloté par le TYPE de client, jamais par nature_operation
// elle-même : un distributeur sans véhicule reste vente_standard (retrait sur site), la nature
// finale ne bascule qu'une fois un véhicule du pool distribution effectivement choisi (cf.
// useVehiculeCommandeTarification::natureOperationParDefaut, inchangée).
const vehiculesDisponibles = computed<VehiculeOption[]>(() =>
    poolVehiculesPourClient(
        clientSelected.value?.type,
        props.vehicules,
        props.vehicules_distribution,
        props.vehicules_grossiste,
    ),
);

// Union des deux pools — sert uniquement à résoudre PAR ID le véhicule déjà sélectionné (capacité,
// tarification, affichage), indépendamment du pool actuellement proposé à la saisie : un
// changement de type de client ne doit jamais faire disparaître à tort les infos du véhicule
// encore sélectionné avant que le watcher de désélection (plus bas) n'ait eu la main.
const vehiculesPourLookup = computed<VehiculeOption[]>(() => [
    ...props.vehicules,
    ...props.vehicules_distribution,
    ...props.vehicules_grossiste,
]);

function searchVehicule(event: { query: string }) {
    const q = event.query.toLowerCase().trim();
    const pool = vehiculesDisponibles.value;
    vehiculeSuggests.value = q
        ? pool.filter(
              (v) =>
                  v.nom_vehicule.toLowerCase().includes(q) ||
                  v.immatriculation.toLowerCase().includes(q) ||
                  (v.livreur_nom && v.livreur_nom.toLowerCase().includes(q)),
          )
        : [...pool];
}

/**
 * Requêtes de solvabilité centralisées ici (véhicule/client) — évite de dupliquer le même
 * fetch/try/finally à chaque appelant. Le montant de la vente en cours n'y est volontairement
 * jamais transmis : le plafond (standard ou dérogatoire) ne compare jamais que la dette DÉJÀ
 * existante, jamais la vente en cours de création (cf. SolvabiliteService, décision produit du
 * 22/08/2026) — inutile de rafraîchir cet aperçu quand seules les lignes changent.
 */
async function fetchVehiculeSolvabilite(vehiculeId: number) {
    vehiculeSolvabiliteLoading.value = true;
    try {
        const res = await fetch(
            `/backoffice/ventes/check-solvabilite?vehicule_id=${vehiculeId}`,
        );
        vehiculeSolvabilite.value = await res.json();
    } finally {
        vehiculeSolvabiliteLoading.value = false;
    }
}

async function fetchClientSolvabilite(clientId: number) {
    clientSolvabiliteLoading.value = true;
    try {
        const res = await fetch(
            `/backoffice/ventes/check-solvabilite?client_id=${clientId}`,
        );
        clientSolvabilite.value = await res.json();
    } finally {
        clientSolvabiliteLoading.value = false;
    }
}

async function onVehiculeSelect(v: VehiculeOption | null) {
    form.vehicule_id = v?.id ?? null;
    applyVehiculeCapacityOnSingleLine(v);
    recomputeAllTotals();
    if (v) {
        vehiculeSolvabilite.value = null;
        await fetchVehiculeSolvabilite(v.id);
    }
}

function onVehiculeClear() {
    form.vehicule_id = null;
    vehiculeSelected.value = null;
    vehiculeSolvabilite.value = null;
    recomputeAllTotals();
}

// Retrait sur site : jamais de véhicule (le serveur le refuserait).
watch(
    () => form.mode_remise,
    (mode) => {
        if (mode === 'retrait' && form.vehicule_id !== null) {
            onVehiculeClear();
        }
    },
);

// Pré-remplit la quantité de l'unique ligne à la capacité du véhicule POUR LA CATÉGORIE DU
// PRODUIT déjà choisi sur cette ligne — seulement s'il n'y a qu'une seule ligne avec un produit
// sélectionné (sinon ambigu : quelle ligne recevrait le plafond ?). Cible la capacité de la
// catégorie du produit, pas "la seule capacité du véhicule au total" (ancienne condition, trop
// fragile dès qu'un véhicule a plusieurs catégories plafonnées, ex: Sachet ET Bouteille — le
// produit de cette ligne n'appartenant qu'à l'une des deux, l'autre ne doit pas empêcher le
// pré-remplissage).
function applyVehiculeCapacityOnSingleLine(vehicule: VehiculeOption | null) {
    if (!vehicule || form.lignes.length !== 1) {
        return;
    }

    const ligne = form.lignes[0];
    if (ligne.produit_id === null) {
        return;
    }

    const categorieId = props.produits.find(
        (p) => p.id === ligne.produit_id,
    )?.categorie_id;
    if (categorieId === null || categorieId === undefined) {
        return;
    }

    const capacite = vehicule.capacites.find(
        (c) => c.categorie_id === categorieId,
    );
    if (!capacite) {
        return;
    }

    ligne.qte = capacite.capacite_max;
    ligne.total = computeLigneTotal(ligne);
}

// ── Mode de tarification (montant à encaisser par l'usine) & éligibilité aux
// commissions — deux notions indépendantes, jamais recalculées l'une à
// partir de l'autre (cf. useVehiculeCommandeTarification). Source de vérité
// côté serveur : VehiculeCommandeContextResolver — ce composable n'est qu'un
// miroir d'affichage.
const { modeTarification, commissionEligible, natureOperationParDefaut } =
    useVehiculeCommandeTarification(
        () => vehiculesPourLookup.value,
        () => form.vehicule_id,
        () => props.clients,
        () => form.client_id,
    );

// Purement informatif pour l'utilisateur (révision UX du 05/09/2026) : plus aucune
// surcharge manuelle possible depuis ce formulaire, nature_operation reflète toujours
// exactement natureOperationParDefaut (donc les règles métier existantes, jamais un choix
// utilisateur) — voir le badge en lecture seule dans le template, à la place des anciens
// boutons radio.
watch(natureOperationParDefaut, (valeur) => (form.nature_operation = valeur), {
    immediate: true,
});

// Aperçu du refus « partage de commission non conforme » (décision du 24/09/2026) — rejoue
// côté serveur exactement le contrôle de création, sur les seules catégories des produits
// saisis : le véhicule reste sélectionnable, seule la commande concernée est refusée. Jamais
// une sécurité : StoreCommandeVenteController refuse de toute façon.
const partageCommissionBloquant = ref<string | null>(null);
const partageCommissionDetails = ref<PartageCommissionDetails | null>(null);
const partageCommissionChecking = ref(false);
const partageCommissionCheckFailed = ref(false);
const partageCommissionRefresh = ref(0);
const partageCommissionMessage = computed(() =>
    estErreurPartage(form.errors.vehicule_id)
        ? form.errors.vehicule_id
        : estErreurPartage(partageCommissionBloquant.value)
          ? partageCommissionBloquant.value
          : null,
);
const partageCommissionEquipeUrl = computed(() => {
    if (!form.vehicule_id || !can('vehicules.read')) return null;
    const params = new URLSearchParams({ tab: 'equipe' });
    if (partageCommissionDetails.value)
        params.set('processus', partageCommissionDetails.value.processus_code);
    return `/backoffice/vehicules/${form.vehicule_id}?${params.toString()}`;
});
let partageCommissionRequete = 0;

watch(
    () =>
        [
            form.vehicule_id,
            form.client_id,
            form.nature_operation,
            form.lignes
                .map((l) => l.produit_id)
                .filter((id) => id !== null)
                .join(','),
            partageCommissionRefresh.value,
        ] as const,
    async ([vehiculeId, clientId, natureOperation, produitIds], previous) => {
        const requete = ++partageCommissionRequete;
        const contexteChange =
            !previous ||
            [vehiculeId, clientId, natureOperation, produitIds].some(
                (value, index) => value !== previous[index],
            );
        if (contexteChange) {
            partageCommissionBloquant.value = null;
            partageCommissionDetails.value = null;
            if (estErreurPartage(form.errors.vehicule_id))
                form.clearErrors('vehicule_id');
        }
        partageCommissionCheckFailed.value = false;
        partageCommissionChecking.value = false;
        if (vehiculeId === null || produitIds === '') {
            partageCommissionBloquant.value = null;

            return;
        }

        const params = new URLSearchParams({ vehicule_id: String(vehiculeId) });
        if (clientId !== null) params.set('client_id', String(clientId));
        if (natureOperation) params.set('nature_operation', natureOperation);
        produitIds
            .split(',')
            .forEach((id) => params.append('produit_ids[]', id));

        try {
            partageCommissionChecking.value = true;
            const res = await fetch(
                `/backoffice/ventes/check-partage-commission?${params.toString()}`,
                { headers: { Accept: 'application/json' } },
            );
            if (requete !== partageCommissionRequete) return;
            if (!res.ok) throw new Error('Vérification indisponible');
            const data = (await res.json()) as {
                bloquant: boolean;
                message: string | null;
                details?: PartageCommissionDetails | null;
            };
            if (requete !== partageCommissionRequete) return;
            partageCommissionBloquant.value = data.bloquant
                ? data.message
                : null;
            partageCommissionDetails.value = data.bloquant
                ? (data.details ?? null)
                : null;
            if (estErreurPartage(form.errors.vehicule_id))
                form.clearErrors('vehicule_id');
        } catch {
            // Aperçu indisponible (réseau) : le contrôle serveur à la création reste l'autorité.
            if (requete === partageCommissionRequete)
                partageCommissionCheckFailed.value = true;
        } finally {
            if (requete === partageCommissionRequete)
                partageCommissionChecking.value = false;
        }
    },
);

const natureOperationLabel = computed(() =>
    form.nature_operation === 'distribution_client' ? 'Distribution' : 'Vente',
);

// isGrossiste / modeRemiseGrossiste / grossisteTarifsClient sont déclarés plus bas, juste après
// `clientSelected = ref(...)` — jamais ici : isGrossiste lit clientSelected.value, qui n'est pas
// encore initialisé à ce point du fichier (TDZ garanti, cf. l'incident déjà documenté sur
// vehiculesDisponibles/clientSelected plus bas dans ce même fichier).

function produitPrixUsine(produitId: number | null): number {
    if (produitId === null) return 0;
    return props.produits.find((p) => p.id === produitId)?.prix_usine ?? 0;
}

/**
 * Résolution du prix RÉELLEMENT appliqué à une ligne — miroir d'affichage de
 * PrixVenteNatureResolver (backend, seul juge à l'enregistrement) :
 *  - produit fabricable + client sélectionné → tarif de la nature du client
 *    (Externe/Revendeur/Distributeur), ou repli sur prix_vente si ce tarif
 *    n'est pas configuré pour ce produit ;
 *  - sinon → comportement historique (modeTarification global : prix_usine
 *    pour un client Externe sans véhicule, prix_vente saisi/éditable sinon).
 */
function resoudrePrixLigne(ligne: LigneForm): {
    montant: number;
    origine: PrixOrigine;
} {
    const produit = props.produits.find((p) => p.id === ligne.produit_id);

    // Grossiste : tarif catégorie × mode PROPRE À CE CLIENT (cf. GrossisteTarifResolver côté
    // serveur, seule source de vérité — cette branche n'est qu'un aperçu, cf.
    // grossisteTarifsClient ci-dessous). Le tarif spécial est une SURCHARGE facultative (révision
    // du 05/09/2026) : sans catégorie sur le produit ou sans tarif configuré pour ce mode, repli
    // sur le prix normal du produit — jamais un blocage.
    if (isGrossiste.value && produit) {
        const categorieId = produit.categorie_id;
        const tarifSpecial =
            categorieId !== null && categorieId !== undefined
                ? grossisteTarifsClient.value[String(categorieId)]?.[
                      modeRemiseGrossiste.value
                  ]
                : undefined;

        return tarifSpecial !== undefined
            ? { montant: tarifSpecial, origine: 'grossiste' }
            : { montant: produit.prix_vente, origine: 'vente' };
    }

    if (produit?.is_fabricable && clientSelected.value) {
        const tarifsParNature: Record<
            'externe' | 'revendeur' | 'distributeur',
            number | null
        > = {
            externe: produit.prix_externe,
            revendeur: produit.prix_revendeur,
            distributeur: produit.prix_distributeur,
        };
        const nature = clientSelected.value.type;
        // Grossiste déjà traité par la branche ci-dessus (toujours vraie avant celle-ci quand
        // isGrossiste) — exclu ici uniquement pour satisfaire le typage strict de
        // tarifsParNature, qui ne porte que les 3 natures historiques.
        const tarif = nature === 'grossiste' ? null : tarifsParNature[nature];
        if (tarif !== null && tarif !== undefined) {
            return { montant: tarif, origine: nature };
        }

        return { montant: produit.prix_vente, origine: 'vente' };
    }

    if (modeTarification.value === 'prix_usine') {
        return {
            montant: produitPrixUsine(ligne.produit_id),
            origine: 'usine',
        };
    }

    return { montant: ligne.prix_vente, origine: 'vente' };
}

function computeLigneTotal(ligne: LigneForm): number {
    return resoudrePrixLigne(ligne).montant * ligne.qte;
}

function recomputeAllTotals() {
    form.lignes.forEach((l) => {
        l.total = computeLigneTotal(l);
    });
}

function vehiculeLabel(v: VehiculeOption): string {
    return `${v.nom_vehicule} — ${v.immatriculation}`;
}

// ── Prix affiché — "Prix appliqué" plutôt qu'un intitulé de colonne unique :
// des lignes différentes peuvent relever de politiques de prix différentes
// dans la même commande (ex: un produit fabricable au tarif Revendeur à côté
// d'un produit classique au prix de vente), donc chaque ligne affiche à la
// fois le montant et l'origine de son propre prix (cf. resoudrePrixLigne()).
const prixUnitLabel = 'Prix appliqué';
const totalColumnLabel = 'Total';
const totalCommandeLabel = 'Total commande';
function ligneUnitPrice(ligne: LigneForm): number {
    return resoudrePrixLigne(ligne).montant;
}
function ligneOrigineLabel(ligne: LigneForm): string {
    return PRIX_ORIGINE_LABELS[resoudrePrixLigne(ligne).origine];
}
/**
 * Une ligne au tarif de nature (fabricable + client) n'est jamais éditable — le serveur
 * ignore de toute façon le prix soumis pour ces lignes (cf. CommandeVenteFormBuilder::
 * buildLignesDataAndTotal()), l'éditer donnerait une fausse impression de contrôle.
 */
function ligneUnitPriceEditable(ligne: LigneForm): boolean {
    if (isGrossiste.value) {
        return false;
    }

    const produit = props.produits.find((p) => p.id === ligne.produit_id);
    if (produit?.is_fabricable && clientSelected.value) {
        return false;
    }

    return canUpdateUnitPrice.value && modeTarification.value !== 'prix_usine';
}

// ── AutoComplete : Client ─────────────────────────────────────────────────────
const clientSelected = ref<ClientOption | null>(null);
const clientSuggests = ref<ClientOption[]>([]);
const clientSolvabilite = ref<SolvabiliteResult | null>(null);
const clientSolvabiliteLoading = ref(false);

// ── Grossiste : mode de remise (Enlèvement/Livraison), par commande — jamais une
// caractéristique du client (cf. docs/grossiste.md). Depuis le 05/09/2026, plus un choix
// utilisateur indépendant : dérivé uniquement de la présence d'un véhicule (seule source de
// vérité), exactement comme le calcule le serveur (cf. CommandeVenteFormBuilder::
// deriverModeRemiseGrossiste()) — jamais un second champ à renseigner. Placé ICI (après
// clientSelected, jamais avant) : isGrossiste lit clientSelected.value, et le watch() ci-dessous
// évalue sa source dès son appel — même TDZ que vehiculesDisponibles plus bas, cf. son commentaire.
const isGrossiste = computed(() => clientSelected.value?.type === 'grossiste');

const modeRemiseGrossiste = computed<'enlevement' | 'livraison'>(() =>
    form.vehicule_id ? 'livraison' : 'enlevement',
);

// ── Tarifs Grossiste du client sélectionné — PROPRES À CE CLIENT (cf. docs/grossiste.md),
// jamais une grille organisation : fetch live au choix d'un client Grossiste, plutôt qu'une
// grille envoyée systématiquement au chargement de page (qui exposerait les tarifs négociés de
// TOUS les Grossistes de l'organisation à chaque création de vente, y compris pour un autre
// client). Simple aperçu : GrossisteTarifResolver recalcule et valide toujours côté serveur.
const grossisteTarifsClient = ref<Record<string, Record<string, number>>>({});

watch(
    () => (isGrossiste.value ? form.client_id : null),
    async (clientId) => {
        grossisteTarifsClient.value = {};
        if (!clientId) {
            recomputeAllTotals();

            return;
        }

        try {
            const res = await fetch(
                `/backoffice/clients/${clientId}/tarifs-grossiste`,
                {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                },
            );
            if (res.ok) {
                const data = (await res.json()) as {
                    tarifs: {
                        categorie_id: string;
                        mode: string;
                        prix: number;
                    }[];
                };
                const grille: Record<string, Record<string, number>> = {};
                for (const t of data.tarifs) {
                    grille[t.categorie_id] ??= {};
                    grille[t.categorie_id][t.mode] = t.prix;
                }
                grossisteTarifsClient.value = grille;
            }
        } catch {
            // Aperçu indisponible (réseau) : GrossisteTarifResolver reste l'autorité finale à la
            // confirmation, jamais bloquant ici.
        } finally {
            recomputeAllTotals();
        }
    },
);

// Désélection automatique du véhicule dès qu'il quitte le pool proposé — couvre les deux sens :
// passage à un client DISTRIBUTEUR alors qu'un véhicule vente-seulement était déjà choisi, ET
// retour à un client non-distributeur alors qu'un véhicule logistique-seulement était choisi (le
// pool "vente" ne le contient pas non plus). Un véhicule présent dans les deux pools reste
// sélectionné dans les deux cas. Placé ICI (après clientSelected, jamais avant) : watch() lit la
// valeur courante de sa source dès son appel, même sans { immediate: true } — la déclarer plus
// haut, avant clientSelected, provoquait un ReferenceError (TDZ) qui cassait le montage de toute
// la page /ventes/create (incident E2E facture-flow.spec.ts du 31/08/2026, cf. post-mortem).
watch(vehiculesDisponibles, (pool) => {
    if (!vehiculeEstDansPool(form.vehicule_id, pool)) {
        onVehiculeClear();
    }
});

function searchClient(event: { query: string }) {
    const q = event.query.toLowerCase().trim();
    clientSuggests.value = q
        ? props.clients.filter(
              (c) =>
                  c.nom_complet.toLowerCase().includes(q) ||
                  (c.telephone && c.telephone.includes(q)),
          )
        : [...props.clients];
}

// Véhicule partenaire mémorisé — visible seulement pour un client type=externe
// qui en a au moins un ; toujours facultatif (cf. form.client_vehicule_id).
const selectedClientVehicules = computed(
    () => clientSelected.value?.vehicules ?? [],
);

async function onClientSelect(c: ClientOption | null) {
    form.client_id = c?.id ?? null;
    form.client_vehicule_id = null;
    // Le type de client (externe) peut à lui seul faire basculer modeTarification
    // vers "prix_usine" (cf. useVehiculeCommandeTarification) — sans ce recalcul, le
    // total des lignes déjà saisies reste figé sur l'ancien mode (prix_vente) alors
    // que le prix unitaire affiché, lui, se met à jour immédiatement.
    recomputeAllTotals();
    if (c) {
        clientSolvabilite.value = null;
        await fetchClientSolvabilite(c.id);
    }
}

function onClientClear() {
    form.client_id = null;
    form.client_vehicule_id = null;
    clientSelected.value = null;
    clientSolvabilite.value = null;
    recomputeAllTotals();
}

function clientLabel(c: ClientOption): string {
    return `${c.nom_complet} (${c.type_label})`;
}

// ── Solvabilité — dialog ──────────────────────────────────────────────────────
interface DialogContext {
    type: 'vehicule' | 'client';
    titre: string;
    sousTitre?: string;
    chauffeur?: string;
}

const showFacturesDialog = ref(false);
const dialogSolvabilite = ref<SolvabiliteResult | null>(null);
const dialogContext = ref<DialogContext | null>(null);

function ouvrirDialogFactures(solv: SolvabiliteResult, ctx: DialogContext) {
    dialogSolvabilite.value = solv;
    dialogContext.value = ctx;
    showFacturesDialog.value = true;
}

// ── Solvabilité helpers ───────────────────────────────────────────────────────
function formatDate(dateStr: string | null): string {
    if (!dateStr) return '—';
    const [y, m, d] = dateStr.split('-');
    return `${d}/${m}/${y}`;
}

// ── Dropdown : Produit ────────────────────────────────────────────────────────
const produitOptions = computed(() =>
    props.produits.map((p) => ({
        value: p.id,
        label: p.nom,
    })),
);

// ── Formatage ─────────────────────────────────────────────────────────────────
function formatGNF(val: number): string {
    return new Intl.NumberFormat('fr-FR').format(val) + ' GNF';
}

// ── Gestion des lignes ────────────────────────────────────────────────────────
function onProduitChange(index: number, produitId: number | null) {
    if (produitId === null) {
        form.lignes[index].produit_id = null;
        form.lignes[index].prix_vente = 0;
        form.lignes[index].total = 0;
        return;
    }

    // Produit déjà présent → supprimer la ligne courante et incrémenter de +1
    const existingIndex = form.lignes.findIndex(
        (l, i) => i !== index && l.produit_id === produitId,
    );
    if (existingIndex !== -1) {
        form.lignes[existingIndex].qte += 1;
        form.lignes[existingIndex].total = computeLigneTotal(
            form.lignes[existingIndex],
        );
        form.lignes.splice(index, 1);
        return;
    }

    // Nouveau produit → capacité par défaut uniquement sur la 1re ligne
    const ligne = form.lignes[index];
    ligne.produit_id = produitId;
    const produit = props.produits.find((p) => p.id === produitId);
    ligne.prix_vente = produit ? produit.prix_vente : 0;
    const qteParDefaut =
        index === 0 ? (maxPourLigne(produitId) ?? ligne.qte) : ligne.qte;
    ligne.qte = Math.max(1, qteParDefaut);
    ligne.total = computeLigneTotal(ligne);
}

function onQteChange(index: number, qte: number | null) {
    const ligne = form.lignes[index];
    ligne.qte = Math.max(1, qte ?? 1);
    ligne.total = computeLigneTotal(ligne);
}

function onPrixChange(index: number, prix: number | null) {
    if (!canUpdateUnitPrice.value) {
        return;
    }

    const ligne = form.lignes[index];
    ligne.prix_vente = prix ?? 0;
    ligne.total = computeLigneTotal(ligne);
}

function addLigne() {
    form.lignes.push({ produit_id: null, qte: 1, prix_vente: 0, total: 0 });
}

function removeLigne(index: number) {
    if (form.lignes.length > 1) {
        form.lignes.splice(index, 1);
    }
}

// ── Total général ─────────────────────────────────────────────────────────────
const totalGeneral = computed(() =>
    form.lignes.reduce((sum, l) => sum + l.total, 0),
);

const quantiteTotale = computed(() =>
    form.lignes.reduce((sum, l) => sum + (l.qte ?? 0), 0),
);

const vehiculeSelectionne = computed(() => {
    if (form.vehicule_id === null) {
        return null;
    }

    return (
        vehiculesPourLookup.value.find((v) => v.id === form.vehicule_id) ?? null
    );
});

// Plafonds par groupe de capacité du véhicule sélectionné (Sachets, Bouteilles, ...) — vide si
// aucune capacité n'est configurée pour ce véhicule (non plafonné), exactement comme
// VehiculeCapaciteService côté serveur (plus aucun héritage depuis le type).
const capacitesSelectionnees = computed(
    () => vehiculeSelectionne.value?.capacites ?? [],
);

// Quantité commandée par catégorie effectivement vendue (les catégories absentes de la
// commande ne sont pas remontées ici — même logique que le regroupement backend).
const usageParCategorie = computed(() => {
    const capacites = capacitesSelectionnees.value;
    if (capacites.length === 0) return [];

    const qteParCategorie = new Map<number, number>();
    for (const ligne of form.lignes) {
        if (ligne.produit_id === null) continue;
        const categorieId =
            props.produits.find((p) => p.id === ligne.produit_id)
                ?.categorie_id ?? null;
        if (categorieId === null) continue;
        qteParCategorie.set(
            categorieId,
            (qteParCategorie.get(categorieId) ?? 0) + (ligne.qte ?? 0),
        );
    }

    return [...qteParCategorie.entries()]
        .map(([categorieId, qte]) => {
            const cap = capacites.find((c) => c.categorie_id === categorieId);
            return cap ? { ...cap, qte } : null;
        })
        .filter((c): c is CapaciteCategorie & { qte: number } => c !== null);
});

// Aucun dépassement n'est jamais toléré, pour aucun rôle (décision produit du 15/08/2026) —
// can_modifier_qte n'autorise que la saisie manuelle du champ quantité, plus aucun bypass de
// capacité. Seul autoriser_saisie_dessous_qte_max reste un levier, et uniquement à la baisse.
// Véhicule sans aucune capacité configurée = non plafonné, toujours conforme.
const capaciteVehiculeConforme = computed(() => {
    if (form.vehicule_id === null) return true;
    if (capacitesSelectionnees.value.length === 0) return true;

    return usageParCategorie.value.every((c) => {
        if (c.qte > c.capacite_max) return false;
        if (c.qte < c.capacite_max)
            return props.autoriser_saisie_dessous_qte_max;
        return true;
    });
});

// Catégories vendues dont la capacité est obligatoire (ADR 0042) mais absente de ce véhicule :
// le serveur refusera la vente — même liste que VehiculeCapaciteService::
// capacitesObligatoiresManquantes(), croisée avec les catégories présentes dans la commande.
const capacitesManquantesVendues = computed(() => {
    const manquantes = vehiculeSelectionne.value?.capacites_manquantes ?? [];
    if (manquantes.length === 0) return [];

    const categoriesVendues = new Set(
        form.lignes
            .filter((l) => l.produit_id !== null && (l.qte ?? 0) > 0)
            .map(
                (l) =>
                    props.produits.find((p) => p.id === l.produit_id)
                        ?.categorie_id ?? null,
            )
            .filter((id): id is number => id !== null),
    );

    return manquantes.filter((m) => categoriesVendues.has(m.categorie_id));
});

// Plafond "doux" affiché sur le champ quantité d'une ligne : celui de la catégorie du
// produit sélectionné sur cette ligne (undefined si aucune catégorie ou produit non choisi).
// Ne tient pas compte des autres lignes de la même catégorie — le vrai contrôle cumulé reste
// capaciteVehiculeConforme (et, en dernier ressort, le backend).
function maxPourLigne(produitId: number | null): number | undefined {
    if (produitId === null) return undefined;
    const categorieId = props.produits.find(
        (p) => p.id === produitId,
    )?.categorie_id;
    if (categorieId === null || categorieId === undefined) return undefined;
    return capacitesSelectionnees.value.find(
        (c) => c.categorie_id === categorieId,
    )?.capacite_max;
}

function capaciteLigneClass(qte: number, max: number): string {
    if (qte > max) return 'text-destructive';
    if (qte < max) return 'text-amber-600 dark:text-amber-400';
    return 'text-emerald-600 dark:text-emerald-400';
}

// La présélection automatique n'est pas une modification faite par l'utilisateur.
const saisieInitiale = ref('');
const showAnnulationDialog = ref(false);

function etatSaisie(): string {
    return JSON.stringify({
        donnees: form.data(),
        vehicule: vehiculeSelected.value,
        client: clientSelected.value,
    });
}

function annulerSaisie(): void {
    if (form.processing) return;
    if (etatSaisie() !== saisieInitiale.value) {
        showAnnulationDialog.value = true;
        return;
    }
    router.visit(urlRetour);
}

function quitterSaisie(): void {
    if (!form.processing) router.visit(urlRetour);
}

// ── Reset au montage (évite la persistance SPA entre navigations) ─────────────
onMounted(async () => {
    form.reset();
    vehiculeSelected.value = null;
    clientSelected.value = null;

    // Pré-sélectionner le premier produit sur la première ligne
    if (props.produits.length > 0) {
        const first = props.produits[0];
        form.lignes[0].produit_id = first.id;
        form.lignes[0].prix_vente = first.prix_vente;
        form.lignes[0].total = computeLigneTotal(form.lignes[0]);
    }
    await nextTick();
    saisieInitiale.value = etatSaisie();
});

// ── Type de commande ──────────────────────────────────────────────────────────
const isCommandeLogistique = computed(() => form.vehicule_id !== null);

const confirmationNatureLabel = computed(() => {
    if (form.nature_operation === 'distribution_client') {
        return 'Distribution';
    }

    return isCommandeLogistique.value
        ? 'Vente avec livraison'
        : 'Vente directe';
});

const confirmationActionLabel = computed(() =>
    form.nature_operation === 'distribution_client'
        ? 'Créer la distribution'
        : 'Créer la commande',
);

const libelleBoutonCreation = computed(() =>
    estPrecommande.value ? 'Enregistrer la précommande' : 'Créer la commande',
);

// ── Blocage impayés ───────────────────────────────────────────────────────────
// Même règle que SolvabiliteService côté backend (client prioritaire — c'est lui qui porte la
// facture dès qu'il est sélectionné — véhicule en repli uniquement si aucun client n'est
// renseigné, cf. décision du 28/08/2026) — jamais un OU des deux indépendamment, sinon le
// frontend bloquerait sur une dette véhicule que le backend ignore complètement dès qu'un
// client est choisi (et inversement).
const commandeBloquee = computed(() =>
    form.client_id
        ? (clientSolvabilite.value?.blocked ?? false)
        : (vehiculeSolvabilite.value?.blocked ?? false),
);

// ── Validation locale ────────────────────────────────────────────────────────
// Distribution client = livreur obligatoire (règle métier du 31/08/2026). Aucun champ
// "livreur_id" n'existe sur la commande : le livreur est dérivé de l'équipe du véhicule
// (cf. CommandeVenteFormBuilder::motifChauffeurIndisponible, source de vérité backend) — ici on
// ne fait que refléter le motif déjà résolu côté serveur, jamais la simple présence d'un nom : un
// chauffeur inactif reste membre de l'équipe mais bloque la distribution.
const livreurManquantPourDistribution = computed(() =>
    form.nature_operation === 'distribution_client' && vehiculeSelectionne.value
        ? vehiculeSelectionne.value.chauffeur_indisponible_motif
        : null,
);

// Précommande : client, mode de remise et date obligatoires ; livraison ⇒ véhicule (décision D4).
const precommandeComplete = computed(
    () =>
        !estPrecommande.value ||
        (form.client_id !== null &&
            form.mode_remise !== null &&
            form.date_remise_prevue !== '' &&
            (form.mode_remise === 'retrait' || form.vehicule_id !== null)),
);

const canSubmit = computed(
    () =>
        precommandeComplete.value &&
        (form.vehicule_id !== null || form.client_id !== null) &&
        totalGeneral.value > 0 &&
        capaciteVehiculeConforme.value &&
        capacitesManquantesVendues.value.length === 0 &&
        !commandeBloquee.value &&
        !vehiculeSelectionne.value?.blocage_surplus &&
        !livreurManquantPourDistribution.value &&
        !form.processing,
);

// ── Soumission ────────────────────────────────────────────────────────────────
const showConfirmDialog = ref(false);
const vehiculePopover = ref();
const equipePopover = ref();

const lignesVisibles = computed(() =>
    form.lignes.filter((l) => l.produit_id !== null),
);

function nomProduit(produitId: number | null): string {
    if (!produitId) return '—';
    return props.produits.find((p) => p.id === produitId)?.nom ?? '—';
}

function toggleVehiculePopover(event: Event) {
    vehiculePopover.value?.toggle(event);
}

function toggleEquipePopover(event: Event) {
    equipePopover.value?.toggle(event);
}

function roleEquipeLabel(role: EquipeMembreOption['role']): string {
    return role === 'chauffeur' ? 'Chauffeur' : 'Convoyeur';
}

function submit() {
    showConfirmDialog.value = true;
}

// ── Précommande : acompte (ADR 0019) ─────────────────────────────────────────
// Minimum affiché par confort ; le serveur le recalcule sur le total réellement facturé.
const acompteObligatoire = computed(
    () => props.precommande?.acompte_obligatoire ?? false,
);
const acompteMinimum = computed(() =>
    acompteObligatoire.value
        ? Math.ceil(
              (totalGeneral.value * (props.precommande?.acompte_min_pct ?? 0)) /
                  100,
          )
        : 0,
);
const showAcompteDialog = ref(false);
const CHAMPS_ACOMPTE = [
    'acompte_montant',
    'mode_paiement',
    'compte_tresorerie_id',
    'reference_paiement',
    'reference_paiement_facture',
    'date_encaissement',
    'site_encaissement_id',
];
// PaymentCard affiche l'erreur de montant sous la clé `montant`.
const erreursAcompte = computed<Record<string, string>>(() => {
    const erreurs = form.errors as Record<string, string>;
    return erreurs.acompte_montant
        ? { ...erreurs, montant: erreurs.acompte_montant }
        : erreurs;
});

function ouvrirAcompte() {
    showConfirmDialog.value = false;
    showAcompteDialog.value = true;
}

function enregistrerPrecommande(acompte: EncaissementPayload | null) {
    form.transform((data) => ({
        ...data,
        acompte_montant: acompte?.montant ?? 0,
        mode_paiement: acompte?.mode_paiement ?? null,
        compte_tresorerie_id: acompte?.compte_tresorerie_id ?? null,
        reference_paiement: acompte?.reference_paiement ?? null,
    })).post('/backoffice/precommandes', {
        onError: (errors) => {
            const surAcompte = Object.keys(errors).some((k) =>
                CHAMPS_ACOMPTE.includes(k),
            );
            // Refus lié au paiement : la fenêtre d'acompte reste ouverte avec son message ; sinon
            // retour au formulaire, qui affiche l'erreur sous le champ concerné.
            showAcompteDialog.value = surAcompte && acompte !== null;
            showConfirmDialog.value = false;
            if (!showAcompteDialog.value) {
                toast.add({
                    group: 'top',
                    severity: 'error',
                    summary: 'Précommande non enregistrée',
                    detail:
                        Object.values(errors)[0] ??
                        "La précommande n'a pas pu être enregistrée.",
                    life: 8000,
                });
            }
        },
    });
}

function confirmerEtCreer() {
    if (estPrecommande.value) {
        ouvrirAcompte();
        return;
    }
    // Sans onError, un refus (ex: stock insuffisant) laissait la modale de confirmation
    // ouverte indéfiniment, masquant le message d'erreur déjà affiché sur le formulaire
    // sous-jacent (form.errors.lignes ci-dessous) — 24/08/2026.
    form.post('/backoffice/ventes', {
        onError: (errors) => {
            showConfirmDialog.value = false;
            if (estErreurPartage(errors.vehicule_id)) {
                partageCommissionDetails.value = null;
                partageCommissionRefresh.value++;
            }
            // Le message reste aussi sous le champ concerné ; le toast rend le refus visible
            // même quand ce champ est hors de l'écran (ex. partage de commission non conforme).
            toast.add({
                group: 'top',
                severity: 'error',
                summary: 'Commande non créée',
                detail: estErreurPartage(errors.vehicule_id)
                    ? 'Corrigez le partage de commission de l’équipe. Les détails sont affichés sous le véhicule.'
                    : (Object.values(errors)[0] ??
                      'La commande n’a pas pu être créée.'),
                life: 8000,
            });
        },
    });
}
</script>

<template>
    <Head
        :title="estPrecommande ? 'Nouvelle précommande' : 'Nouvelle commande'"
    />

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <!-- Mobile sticky header -->
        <div
            class="sticky top-0 z-20 border-b border-border/60 bg-background/95 backdrop-blur-sm sm:hidden"
        >
            <div
                class="grid grid-cols-[5rem_minmax(0,1fr)_5rem] items-center gap-2 px-4 py-2"
            >
                <Button
                    type="button"
                    variant="ghost"
                    class="h-11 justify-start px-0 text-sm text-muted-foreground"
                    :disabled="form.processing"
                    @click="annulerSaisie"
                >
                    Annuler
                </Button>
                <div class="text-center">
                    <h1 class="text-[17px] leading-tight font-semibold">
                        {{
                            estPrecommande
                                ? 'Nouvelle précommande'
                                : 'Nouvelle commande'
                        }}
                    </h1>
                </div>
            </div>
        </div>

        <div class="vente-create-content mx-auto max-w-5xl p-4 sm:p-6">
            <div class="mb-6 hidden sm:block">
                <h1 class="text-2xl font-semibold tracking-tight">
                    {{
                        estPrecommande
                            ? 'Nouvelle précommande'
                            : 'Nouvelle commande de vente'
                    }}
                </h1>
                <!-- <p class="mt-1 text-sm text-muted-foreground">
                    Créez une commande et sa facture sera générée
                    automatiquement.
                </p> -->
            </div>

            <!-- Bandeau précommande (INFO) : rend le parcours impossible à confondre avec une vente. -->
            <div
                v-if="estPrecommande"
                class="mb-6 flex items-start gap-3 rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900 dark:border-blue-900/60 dark:bg-blue-950/30 dark:text-blue-200"
            >
                <CalendarClock class="mt-0.5 h-4 w-4 shrink-0" />
                <div>
                    <p class="font-semibold">Précommande</p>
                    <p class="mt-0.5">
                        Le stock est réservé dès l'enregistrement ; le client
                        repart sans la marchandise.
                        {{
                            acompteObligatoire
                                ? `Acompte obligatoire : au moins ${precommande?.acompte_min_pct} % du total.`
                                : 'Acompte facultatif.'
                        }}
                    </p>
                </div>
            </div>

            <form
                id="vente-form"
                class="space-y-5 sm:space-y-6"
                @submit.prevent="submit"
            >
                <!-- En-tête commande -->
                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                    <h2
                        class="mb-4 text-base font-semibold text-foreground sm:mb-5 sm:text-sm sm:tracking-wider sm:text-muted-foreground sm:uppercase"
                    >
                        Informations générales
                    </h2>
                    <!-- Site rattaché (lecture seule) -->
                    <div
                        class="mb-4 flex items-center gap-2 rounded-lg border bg-muted/30 px-3 py-2.5"
                    >
                        <span class="text-xs text-muted-foreground"
                            >Site :</span
                        >
                        <span class="text-sm font-medium">{{
                            user_site.label
                        }}</span>
                    </div>

                    <!-- Précommande (ADR 0019) : le mode de remise d'abord, car il décide s'il faut un
                         véhicule ; puis qui (Véhicule | Client), puis quand (date prévue, en bas). -->
                    <div v-if="estPrecommande" class="mb-4">
                        <Label class="mb-1.5 block text-sm">
                            Mode de remise
                            <span class="text-destructive">*</span>
                        </Label>
                        <div
                            class="grid grid-cols-2 gap-2"
                            role="radiogroup"
                            aria-label="Mode de remise"
                        >
                            <Button
                                v-for="option in OPTIONS_MODE_REMISE"
                                :key="option.value"
                                type="button"
                                role="radio"
                                :aria-checked="
                                    form.mode_remise === option.value
                                "
                                :data-testid="`mode-remise-${option.value}`"
                                class="h-11 sm:h-10"
                                :variant="
                                    form.mode_remise === option.value
                                        ? 'default'
                                        : 'outline'
                                "
                                @click="form.mode_remise = option.value"
                            >
                                <component
                                    :is="option.icon"
                                    class="mr-2 h-4 w-4"
                                />
                                {{ option.label }}
                            </Button>
                        </div>
                        <p
                            v-if="form.errors.mode_remise"
                            class="mt-1 text-xs text-destructive"
                        >
                            {{ form.errors.mode_remise }}
                        </p>
                        <p
                            v-else-if="form.mode_remise"
                            class="mt-1.5 text-xs text-muted-foreground"
                        >
                            {{
                                form.mode_remise === 'livraison'
                                    ? 'Chargée dans un véhicule de la flotte puis livrée au client.'
                                    : `Le client vient chercher la marchandise à ${user_site.label}.`
                            }}
                        </p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <!-- Véhicule — en précommande, seulement en livraison (décision D4). -->
                        <div
                            v-if="
                                !estPrecommande ||
                                form.mode_remise === 'livraison'
                            "
                        >
                            <Label class="mb-1.5 block text-sm">
                                Véhicule
                            </Label>
                            <AutoComplete
                                v-model="vehiculeSelected"
                                :suggestions="vehiculeSuggests"
                                :option-label="vehiculeLabel"
                                @complete="searchVehicule"
                                @item-select="
                                    onVehiculeSelect(vehiculeSelected)
                                "
                                @clear="onVehiculeClear"
                                placeholder="Nom, immatriculation, livreur…"
                                class="w-full"
                                input-class="w-full"
                                :class="{
                                    'p-invalid': form.errors.vehicule_id,
                                }"
                                dropdown
                                force-selection
                            >
                                <template #option="{ option }">
                                    <div class="py-0.5">
                                        <div class="leading-tight font-medium">
                                            {{ option.nom_vehicule }}
                                        </div>
                                        <div
                                            class="mt-0.5 flex items-center gap-2 text-xs text-muted-foreground"
                                        >
                                            <span class="font-mono">{{
                                                option.immatriculation
                                            }}</span>
                                            <span
                                                v-if="
                                                    option.capacites.length > 0
                                                "
                                                class="before:mr-2 before:content-['·']"
                                            >
                                                <template
                                                    v-for="(
                                                        c, i
                                                    ) in option.capacites"
                                                    :key="c.categorie_id"
                                                >
                                                    {{ c.categorie_nom }}
                                                    {{ c.capacite_max
                                                    }}<template
                                                        v-if="
                                                            i <
                                                            option.capacites
                                                                .length -
                                                                1
                                                        "
                                                        >,
                                                    </template>
                                                </template>
                                            </span>
                                            <span
                                                v-if="option.livreur_nom"
                                                class="before:mr-2 before:content-['·']"
                                                >{{ option.livreur_nom }}</span
                                            >
                                        </div>
                                    </div>
                                </template>
                                <template #empty>
                                    <span class="text-sm text-muted-foreground"
                                        >Aucun véhicule trouvé.</span
                                    >
                                </template>
                            </AutoComplete>
                            <!-- Commande réellement refusée à la création (DANGER, rule 10). -->
                            <PartageCommissionAlert
                                v-if="partageCommissionMessage"
                                :details="partageCommissionDetails"
                                :equipe-url="partageCommissionEquipeUrl"
                                :checking="partageCommissionChecking"
                                :check-failed="partageCommissionCheckFailed"
                                @retry="partageCommissionRefresh++"
                            />
                            <p
                                v-if="
                                    form.errors.vehicule_id &&
                                    !estErreurPartage(form.errors.vehicule_id)
                                "
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.vehicule_id }}
                            </p>
                            <p
                                v-else-if="
                                    partageCommissionBloquant &&
                                    !partageCommissionMessage
                                "
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ partageCommissionBloquant }}
                            </p>
                            <!-- Blocages réels (rule 10 CLAUDE.md : DANGER/rouge réservé à une
                            opération effectivement empêchée) — jamais affichés ensemble, la liste
                            vide rendant le second message sans objet. -->
                            <!-- Le mode de remise Grossiste (Enlèvement/Livraison) n'est plus
                            affiché ici sous le véhicule (révision du 06/09/2026) — il a son propre
                            badge « Mode » dans le bloc Nature de l'opération/Client ci-dessous,
                            au même niveau visuel que les autres informations de synthèse. -->
                            <p
                                v-else-if="
                                    clientSelected?.type === 'distributeur' &&
                                    vehiculesDisponibles.length === 0
                                "
                                class="mt-1 text-xs text-destructive"
                            >
                                Aucun véhicule autorisé pour la distribution
                                n'est disponible.
                            </p>
                            <p
                                v-else-if="livreurManquantPourDistribution"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ livreurManquantPourDistribution }}
                            </p>

                            <AlerteSurplusVehicule
                                :message="vehiculeSelectionne?.blocage_surplus"
                            />

                            <!-- Solvabilité véhicule — n'est le facteur de blocage QUE si aucun
                            client n'est sélectionné (le client est alors prioritaire, cf.
                            SolvabiliteService et commandeBloquee ci-dessus, décision du
                            28/08/2026 : c'est lui qui porte la facture) : ces 5 panneaux restent
                            tous masqués dès qu'un client est choisi, même si un véhicule est
                            également renseigné (le véhicule ne reste alors qu'un support
                            logistique), pour ne jamais laisser croire que la dette du véhicule
                            est prise en compte alors qu'elle ne l'est plus. -->
                            <template v-if="!form.client_id">
                                <div
                                    v-if="vehiculeSolvabiliteLoading"
                                    class="mt-3 flex items-center gap-2 text-xs text-muted-foreground"
                                >
                                    <svg
                                        class="h-3.5 w-3.5 animate-spin"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                    >
                                        <circle
                                            class="opacity-25"
                                            cx="12"
                                            cy="12"
                                            r="10"
                                            stroke="currentColor"
                                            stroke-width="4"
                                        />
                                        <path
                                            class="opacity-75"
                                            fill="currentColor"
                                            d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"
                                        />
                                    </svg>
                                    Vérification en cours…
                                </div>

                                <!-- 🚫 Commande bloquée — verrou « première régularisation » : une facture
                                 précédente n'a reçu AUCUN encaissement, indépendamment du seuil
                                 d'impayés et de has_debt/blocked ci-dessous (cf. SolvabiliteService —
                                 une facture encore CREEE n'entre pas dans has_debt mais déclenche
                                 quand même ce verrou). Vérifié en priorité, avant tout le reste de
                                 la chaîne, pour ne jamais laisser passer « ✓ Véhicule à jour ». -->
                                <div
                                    v-else-if="
                                        vehiculeSolvabilite?.blocage_premiere_facture
                                    "
                                    class="mt-3 rounded-xl border border-red-300 bg-red-100 p-3 dark:border-red-700 dark:bg-red-950/50"
                                >
                                    <div
                                        class="mb-2 flex items-center justify-between gap-3"
                                    >
                                        <p
                                            class="text-xs font-bold tracking-wide text-red-800 uppercase dark:text-red-300"
                                        >
                                            Commande bloquée — première facture
                                            non réglée
                                        </p>
                                        <button
                                            type="button"
                                            class="shrink-0 rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-medium text-red-700 transition-colors hover:bg-red-100 dark:border-red-700 dark:bg-red-950/60 dark:text-red-300 dark:hover:bg-red-900/60"
                                            @click="
                                                ouvrirDialogFactures(
                                                    vehiculeSolvabilite,
                                                    {
                                                        type: 'vehicule',
                                                        titre: vehiculeSelected
                                                            ? vehiculeLabel(
                                                                  vehiculeSelected,
                                                              )
                                                            : 'Véhicule',
                                                        chauffeur:
                                                            vehiculeSelected?.livreur_nom
                                                                ? vehiculeSelected.livreur_nom +
                                                                  (vehiculeSelected.livreur_telephone
                                                                      ? ' — ' +
                                                                        formatPhoneDisplay(
                                                                            vehiculeSelected.livreur_telephone,
                                                                        )
                                                                      : '')
                                                                : undefined,
                                                    },
                                                )
                                            "
                                        >
                                            Voir les factures
                                        </button>
                                    </div>
                                    <p
                                        class="text-sm text-red-900 dark:text-red-200"
                                    >
                                        Ce véhicule possède déjà une
                                        commande<template
                                            v-if="
                                                vehiculeSolvabilite.facture_bloquante_reference
                                            "
                                        >
                                            ({{
                                                vehiculeSolvabilite.facture_bloquante_reference
                                            }})</template
                                        >
                                        dont la facture n'a encore reçu aucun
                                        paiement. Enregistrez d'abord un
                                        encaissement avant de créer une nouvelle
                                        commande.
                                    </p>
                                </div>

                                <!-- ✅ Aucun impayé -->
                                <p
                                    v-else-if="
                                        vehiculeSolvabilite &&
                                        !vehiculeSolvabilite.has_debt &&
                                        !vehiculeSolvabilite.blocked &&
                                        !vehiculeSelectionne?.blocage_surplus
                                    "
                                    class="mt-2 flex items-center gap-1 text-xs font-medium text-emerald-600 dark:text-emerald-400"
                                >
                                    <span>✓</span>
                                    Véhicule à jour
                                </p>

                                <!-- ⚠ Dettes présentes MAIS commande autorisée (sous le seuil standard
                                 ou couverte par une dérogation) — TOUJOURS warning/orange ici :
                                 ce bloc ne s'affiche que quand !blocked, jamais en fonction du
                                 statut brut des factures (impaye/partiel). Le rouge est réservé
                                 exclusivement au bloc "Commande bloquée" ci-dessous, jamais à la
                                 seule existence d'une dette (cf. principe SUCCESS/WARNING/DANGER,
                                 audit du 28/08/2026). -->
                                <SolvabiliteAlert
                                    v-else-if="
                                        vehiculeSolvabilite &&
                                        vehiculeSolvabilite.has_debt &&
                                        !vehiculeSolvabilite.blocked
                                    "
                                    :status="vehiculeSolvabilite.status"
                                    :derogation="
                                        vehiculeSolvabilite.seuil_origine ===
                                        'derogation'
                                    "
                                    :montant="
                                        formatGNF(
                                            vehiculeSolvabilite.total_remaining,
                                        )
                                    "
                                    :plafond="
                                        formatGNF(
                                            vehiculeSolvabilite.seuil_impayes,
                                        )
                                    "
                                    :nombre-factures="
                                        vehiculeSolvabilite.unpaid_invoices_count
                                    "
                                    @voir-factures="
                                        ouvrirDialogFactures(
                                            vehiculeSolvabilite,
                                            {
                                                type: 'vehicule',
                                                titre: vehiculeSelected
                                                    ? vehiculeLabel(
                                                          vehiculeSelected,
                                                      )
                                                    : 'Véhicule',
                                                chauffeur:
                                                    vehiculeSelected?.livreur_nom
                                                        ? vehiculeSelected.livreur_nom +
                                                          (vehiculeSelected.livreur_telephone
                                                              ? ' — ' +
                                                                formatPhoneDisplay(
                                                                    vehiculeSelected.livreur_telephone,
                                                                )
                                                              : '')
                                                        : undefined,
                                            },
                                        )
                                    "
                                />

                                <!-- 🚫 Commande bloquée — seuil d'impayés dépassé -->
                                <div
                                    v-else-if="vehiculeSolvabilite?.blocked"
                                    class="mt-3 rounded-xl border border-red-300 bg-red-100 p-3 dark:border-red-700 dark:bg-red-950/50"
                                >
                                    <div
                                        class="mb-3 flex items-center justify-between gap-3"
                                    >
                                        <p
                                            class="text-xs font-bold tracking-wide text-red-800 uppercase dark:text-red-300"
                                        >
                                            Commande bloquée —
                                            {{
                                                vehiculeSolvabilite.blocage_plafond_derogation
                                                    ? 'plafond de dérogation dépassé'
                                                    : vehiculeSolvabilite.total_remaining >
                                                        0
                                                      ? 'plafond dépassé'
                                                      : 'cette vente dépasse le plafond'
                                            }}
                                        </p>
                                        <button
                                            v-if="
                                                vehiculeSolvabilite.unpaid_invoices_count >
                                                0
                                            "
                                            type="button"
                                            class="shrink-0 rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-medium text-red-700 transition-colors hover:bg-red-100 dark:border-red-700 dark:bg-red-950/60 dark:text-red-300 dark:hover:bg-red-900/60"
                                            @click="
                                                ouvrirDialogFactures(
                                                    vehiculeSolvabilite,
                                                    {
                                                        type: 'vehicule',
                                                        titre: vehiculeSelected
                                                            ? vehiculeLabel(
                                                                  vehiculeSelected,
                                                              )
                                                            : 'Véhicule',
                                                        chauffeur:
                                                            vehiculeSelected?.livreur_nom
                                                                ? vehiculeSelected.livreur_nom +
                                                                  (vehiculeSelected.livreur_telephone
                                                                      ? ' — ' +
                                                                        formatPhoneDisplay(
                                                                            vehiculeSelected.livreur_telephone,
                                                                        )
                                                                      : '')
                                                                : undefined,
                                                    },
                                                )
                                            "
                                        >
                                            Voir les factures
                                        </button>
                                    </div>
                                    <div
                                        class="grid grid-cols-3 gap-2 text-center"
                                    >
                                        <div>
                                            <p
                                                class="text-xs text-red-700 dark:text-red-400"
                                            >
                                                Dette actuelle
                                            </p>
                                            <p
                                                class="font-bold text-red-900 tabular-nums dark:text-red-200"
                                            >
                                                {{
                                                    formatGNF(
                                                        vehiculeSolvabilite.exposition,
                                                    )
                                                }}
                                            </p>
                                        </div>
                                        <div>
                                            <p
                                                class="text-xs text-red-700 dark:text-red-400"
                                            >
                                                Limite autorisé
                                            </p>
                                            <p
                                                class="font-bold text-red-900 tabular-nums dark:text-red-200"
                                            >
                                                {{
                                                    formatGNF(
                                                        vehiculeSolvabilite.seuil_impayes,
                                                    )
                                                }}
                                            </p>
                                        </div>
                                        <div>
                                            <p
                                                class="text-xs text-red-700 dark:text-red-400"
                                            >
                                                Dépassement
                                            </p>
                                            <p
                                                class="font-bold text-red-900 tabular-nums dark:text-red-200"
                                            >
                                                +{{
                                                    formatGNF(
                                                        vehiculeSolvabilite.depassement,
                                                    )
                                                }}
                                            </p>
                                        </div>
                                    </div>
                                    <p
                                        v-if="
                                            vehiculeSolvabilite.blocage_plafond_derogation
                                        "
                                        class="mt-3 text-sm text-red-900 dark:text-red-200"
                                    >
                                        La dérogation de ce véhicule ne couvre
                                        plus ses impayés. Encaissez au moins
                                        {{
                                            formatGNF(
                                                vehiculeSolvabilite.depassement,
                                            )
                                        }}
                                        pour débloquer une nouvelle commande.
                                    </p>
                                </div>
                            </template>
                        </div>

                        <!-- Précommande sans livraison : la place du véhicule reste occupée sur bureau,
                             pour que Véhicule et Client restent toujours sur la même ligne. Inutile
                             sur mobile, où les champs s'empilent. -->
                        <div
                            v-else
                            class="hidden sm:block"
                            data-testid="vehicule-sans-objet"
                        >
                            <Label class="mb-1.5 block text-sm">
                                Véhicule
                            </Label>
                            <div
                                class="flex h-10 items-center gap-2 rounded-md border border-dashed bg-muted/30 px-3 text-sm text-muted-foreground"
                            >
                                <Store
                                    v-if="form.mode_remise === 'retrait'"
                                    class="h-4 w-4 shrink-0"
                                />
                                {{
                                    form.mode_remise === 'retrait'
                                        ? 'Aucun véhicule : retrait sur site'
                                        : 'Choisissez d’abord le mode de remise'
                                }}
                            </div>
                        </div>

                        <!-- Client -->
                        <div>
                            <Label class="mb-1.5 block text-sm"> Client </Label>
                            <AutoComplete
                                v-model="clientSelected"
                                :suggestions="clientSuggests"
                                :option-label="clientLabel"
                                @complete="searchClient"
                                @item-select="onClientSelect(clientSelected)"
                                @clear="onClientClear"
                                placeholder="Nom, prénom, téléphone…"
                                class="w-full"
                                input-class="w-full"
                                :class="{ 'p-invalid': form.errors.client_id }"
                                dropdown
                                force-selection
                            >
                                <template #option="{ option }">
                                    <div class="py-0.5">
                                        <div class="leading-tight font-medium">
                                            {{ option.nom_complet }}
                                            <span
                                                class="font-normal text-muted-foreground"
                                                >— {{ option.type_label }}</span
                                            >
                                        </div>
                                        <div
                                            v-if="option.telephone"
                                            class="mt-0.5 text-xs text-muted-foreground"
                                        >
                                            {{
                                                formatPhoneDisplay(
                                                    option.telephone,
                                                )
                                            }}
                                        </div>
                                    </div>
                                </template>
                                <template #empty>
                                    <span class="text-sm text-muted-foreground"
                                        >Aucun client trouvé.</span
                                    >
                                </template>
                            </AutoComplete>
                            <p
                                v-if="form.errors.client_id"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.client_id }}
                            </p>
                            <!-- Précommande : consigne sous le champ concerné, visible sans défiler sur mobile. -->
                            <p
                                v-else-if="estPrecommande && !form.client_id"
                                class="mt-1 text-xs text-amber-600 dark:text-amber-400"
                            >
                                Sélectionnez le client de la précommande.
                            </p>

                            <!-- Véhicule externe : facultatif, jamais requis pour vendre -->
                            <div
                                v-if="
                                    clientSelected?.type === 'externe' &&
                                    selectedClientVehicules.length > 0
                                "
                                class="mt-3"
                            >
                                <Label class="mb-1.5 block text-sm">
                                    Véhicule partenaire (facultatif)
                                </Label>
                                <Dropdown
                                    v-model="form.client_vehicule_id"
                                    :options="selectedClientVehicules"
                                    option-label="libelle_affiche"
                                    option-value="id"
                                    placeholder="Non renseigné"
                                    class="w-full"
                                    show-clear
                                />
                            </div>

                            <!-- Grossiste : le mode de remise est déduit automatiquement du champ
                            Véhicule ci-dessus (seule source de vérité, cf. docs/grossiste.md) —
                            aucun champ supplémentaire à saisir ici. -->

                            <!-- Solvabilité client — c'est TOUJOURS le facteur de blocage dès
                            qu'un client est sélectionné (il porte la facture, cf.
                            SolvabiliteService et commandeBloquee ci-dessus, décision du
                            28/08/2026), qu'un véhicule soit également renseigné ou non — le
                            véhicule reste alors un simple support logistique, jamais débiteur. -->
                            <div
                                v-if="clientSolvabiliteLoading"
                                class="mt-3 flex items-center gap-2 text-xs text-muted-foreground"
                            >
                                <svg
                                    class="h-3.5 w-3.5 animate-spin"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                >
                                    <circle
                                        class="opacity-25"
                                        cx="12"
                                        cy="12"
                                        r="10"
                                        stroke="currentColor"
                                        stroke-width="4"
                                    />
                                    <path
                                        class="opacity-75"
                                        fill="currentColor"
                                        d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"
                                    />
                                </svg>
                                Vérification en cours…
                            </div>

                            <!-- ✅ Aucun impayé -->
                            <p
                                v-else-if="
                                    clientSolvabilite &&
                                    !clientSolvabilite.has_debt
                                "
                                class="mt-2 flex items-center gap-1 text-xs font-medium text-emerald-600 dark:text-emerald-400"
                            >
                                <span>✓</span>
                                Client à jour
                            </p>

                            <!-- ⚠ Dettes présentes MAIS commande autorisée (sous le seuil standard
                                 ou couverte par une dérogation) — TOUJOURS warning/orange ici,
                                 jamais en fonction du statut brut des factures (impaye/partiel).
                                 Le rouge est réservé exclusivement au bloc "Commande bloquée"
                                 ci-dessous (cf. principe SUCCESS/WARNING/DANGER, audit du
                                 28/08/2026). -->
                            <SolvabiliteAlert
                                v-else-if="
                                    clientSolvabilite &&
                                    clientSolvabilite.has_debt &&
                                    !clientSolvabilite.blocked
                                "
                                :status="clientSolvabilite.status"
                                :derogation="
                                    clientSolvabilite.seuil_origine ===
                                    'derogation'
                                "
                                :montant="
                                    formatGNF(clientSolvabilite.total_remaining)
                                "
                                :plafond="
                                    formatGNF(clientSolvabilite.seuil_impayes)
                                "
                                :nombre-factures="
                                    clientSolvabilite.unpaid_invoices_count
                                "
                                @voir-factures="
                                    ouvrirDialogFactures(clientSolvabilite, {
                                        type: 'client',
                                        titre: clientSelected
                                            ? clientLabel(clientSelected)
                                            : 'Client',
                                        sousTitre: clientSelected?.telephone
                                            ? formatPhoneDisplay(
                                                  clientSelected.telephone,
                                              )
                                            : undefined,
                                    })
                                "
                            />

                            <!-- 🚫 Commande bloquée -->
                            <div
                                v-else-if="clientSolvabilite?.blocked"
                                class="mt-3 rounded-xl border border-red-300 bg-red-100 p-3 dark:border-red-700 dark:bg-red-950/50"
                            >
                                <div
                                    class="mb-3 flex items-center justify-between gap-3"
                                >
                                    <p
                                        class="text-xs font-bold tracking-wide text-red-800 uppercase dark:text-red-300"
                                    >
                                        Commande bloquée — seuil dépassé
                                    </p>
                                    <button
                                        type="button"
                                        class="shrink-0 rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-medium text-red-700 transition-colors hover:bg-red-100 dark:border-red-700 dark:bg-red-950/60 dark:text-red-300 dark:hover:bg-red-900/60"
                                        @click="
                                            ouvrirDialogFactures(
                                                clientSolvabilite,
                                                {
                                                    type: 'client',
                                                    titre: clientSelected
                                                        ? clientLabel(
                                                              clientSelected,
                                                          )
                                                        : 'Client',
                                                    sousTitre:
                                                        clientSelected?.telephone
                                                            ? formatPhoneDisplay(
                                                                  clientSelected.telephone,
                                                              )
                                                            : undefined,
                                                },
                                            )
                                        "
                                    >
                                        Voir les factures
                                    </button>
                                </div>
                                <div class="grid grid-cols-3 gap-2 text-center">
                                    <div>
                                        <p
                                            class="text-xs text-red-700 dark:text-red-400"
                                        >
                                            Dette actuelle
                                        </p>
                                        <p
                                            class="font-bold text-red-900 tabular-nums dark:text-red-200"
                                        >
                                            {{
                                                formatGNF(
                                                    clientSolvabilite.total_remaining,
                                                )
                                            }}
                                        </p>
                                    </div>
                                    <div>
                                        <p
                                            class="text-xs text-red-700 dark:text-red-400"
                                        >
                                            Seuil autorisé
                                        </p>
                                        <p
                                            class="font-bold text-red-900 tabular-nums dark:text-red-200"
                                        >
                                            {{
                                                formatGNF(
                                                    clientSolvabilite.seuil_impayes,
                                                )
                                            }}
                                        </p>
                                    </div>
                                    <div>
                                        <p
                                            class="text-xs text-red-700 dark:text-red-400"
                                        >
                                            Dépassement
                                        </p>
                                        <p
                                            class="font-bold text-red-900 tabular-nums dark:text-red-200"
                                        >
                                            +{{
                                                formatGNF(
                                                    clientSolvabilite.depassement,
                                                )
                                            }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Hint véhicule ou client (vente ; la précommande l'affiche sous le champ Client) -->
                    <p
                        v-if="
                            !estPrecommande &&
                            !form.vehicule_id &&
                            !form.client_id
                        "
                        class="mt-3 text-xs text-amber-600 dark:text-amber-400"
                    >
                        Sélectionnez au moins un véhicule ou un client.
                    </p>

                    <!-- Nature de l'opération / Mode — TOUJOURS au même endroit et sous la même
                    forme (révision UX du 05/09/2026, révisée le 06/09/2026 : la nature du client
                    est retirée d'ici, déjà affichée entre parenthèses dans le sélecteur Client
                    ci-dessus pour toutes les natures — l'afficher une seconde fois ici était
                    redondant). « Mode » (Enlèvement/Livraison) la remplace, Grossiste uniquement —
                    seul type de client concerné par ce champ (cf. docs/grossiste.md) — et n'est
                    plus affiché sous le champ Véhicule. Deux simples badges en lecture seule,
                    jamais des boutons : ces valeurs sont déterminées par les règles métier
                    existantes (client + véhicule, cf. natureOperationParDefaut), jamais par une
                    action de l'utilisateur sur ce formulaire. -->
                    <div class="mt-4 grid gap-4 border-t pt-4 sm:grid-cols-2">
                        <!-- Précommande : quand remettre — après le mode et les personnes concernées. -->
                        <div v-if="estPrecommande">
                            <Label
                                for="date_remise_prevue"
                                class="mb-1.5 block text-sm"
                            >
                                Date prévue
                                {{
                                    form.mode_remise === 'livraison'
                                        ? 'de livraison'
                                        : 'de retrait'
                                }}
                                <span class="text-destructive">*</span>
                            </Label>
                            <input
                                id="date_remise_prevue"
                                v-model="form.date_remise_prevue"
                                type="date"
                                :min="dateMinPrecommande"
                                class="h-11 w-full rounded-md border border-input bg-background px-3 text-base sm:h-10 sm:text-sm"
                                :class="{
                                    'border-destructive':
                                        form.errors.date_remise_prevue,
                                }"
                            />
                            <div class="mt-2 flex flex-wrap gap-2">
                                <button
                                    v-for="raccourci in RACCOURCIS_DATE_PREVUE"
                                    :key="raccourci.jours"
                                    type="button"
                                    class="h-8 rounded-full border px-3 text-xs font-medium transition-colors"
                                    :class="
                                        form.date_remise_prevue ===
                                        dansJours(raccourci.jours)
                                            ? 'border-primary bg-primary text-primary-foreground'
                                            : 'border-input text-muted-foreground hover:bg-muted'
                                    "
                                    @click="
                                        form.date_remise_prevue = dansJours(
                                            raccourci.jours,
                                        )
                                    "
                                >
                                    {{ raccourci.label }}
                                </button>
                            </div>
                            <p
                                v-if="form.errors.date_remise_prevue"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.date_remise_prevue }}
                            </p>
                        </div>
                        <div>
                            <Label class="mb-1.5 block text-sm">
                                Nature de l'opération
                            </Label>
                            <span
                                class="inline-flex items-center rounded-full bg-muted px-2.5 py-0.5 text-xs font-medium"
                            >
                                {{ natureOperationLabel }}
                            </span>
                        </div>
                        <div v-if="isGrossiste">
                            <Label class="mb-1.5 block text-sm"> Mode </Label>
                            <span
                                class="inline-flex items-center rounded-full bg-muted px-2.5 py-0.5 text-xs font-medium"
                            >
                                {{
                                    form.vehicule_id
                                        ? 'Livraison'
                                        : 'Enlèvement'
                                }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Lignes de commande -->
                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                    <h2
                        class="mb-4 text-base font-semibold text-foreground sm:mb-5 sm:text-sm sm:tracking-wider sm:text-muted-foreground sm:uppercase"
                    >
                        Lignes de commande
                    </h2>

                    <p
                        v-if="form.errors.lignes"
                        class="mb-3 text-xs text-destructive"
                    >
                        {{ form.errors.lignes }}
                    </p>

                    <p
                        v-if="!canUpdateUnitPrice"
                        class="mb-3 flex items-center gap-1 text-xs text-muted-foreground"
                    >
                        <Lock class="h-3.5 w-3.5" />
                        Prix unitaire verrouille pour votre profil.
                    </p>

                    <!-- Règle de tarification + capacité — affichées une seule fois -->
                    <div
                        v-if="
                            modeTarification === 'prix_usine' ||
                            form.vehicule_id !== null
                        "
                        class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px] sm:text-xs"
                    >
                        <span
                            v-if="modeTarification === 'prix_usine'"
                            class="inline-flex items-center gap-1 font-medium text-amber-600 dark:text-amber-400"
                        >
                            Prix appliqué : Prix usine
                            <Info
                                v-tooltip.top="
                                    'L\'usine encaisse uniquement le prix usine (marge non répercutée).'
                                "
                                class="h-3.5 w-3.5 cursor-help"
                            />
                        </span>
                        <span
                            v-if="
                                form.vehicule_id !== null && !commissionEligible
                            "
                            class="inline-flex items-center gap-1 font-medium text-amber-600 dark:text-amber-400"
                        >
                            Aucune commission ne sera générée
                            <Info
                                v-tooltip.top="
                                    'Ce véhicule n\'est pas éligible aux commissions (indépendamment du mode de tarification).'
                                "
                                class="h-3.5 w-3.5 cursor-help"
                            />
                        </span>
                        <template v-if="form.vehicule_id !== null">
                            <span
                                v-for="m in capacitesManquantesVendues"
                                :key="`manquante-${m.categorie_id}`"
                                class="font-medium text-destructive"
                            >
                                {{ m.categorie_nom }} : capacité maximale non
                                configurée sur ce véhicule — obligatoire pour
                                vendre cette catégorie
                            </span>
                            <span
                                v-if="
                                    capacitesSelectionnees.length === 0 &&
                                    capacitesManquantesVendues.length === 0
                                "
                                class="text-muted-foreground"
                            >
                                Véhicule non plafonné
                            </span>
                            <span
                                v-for="c in usageParCategorie"
                                :key="c.categorie_id"
                                :class="
                                    capaciteLigneClass(c.qte, c.capacite_max)
                                "
                            >
                                {{ c.categorie_nom }} : {{ c.qte }} /
                                {{ c.capacite_max }}
                                <span v-if="c.qte === c.capacite_max">✓</span>
                                <span v-else-if="c.qte < c.capacite_max">
                                    ({{ c.capacite_max - c.qte }} manquant(s){{
                                        !autoriser_saisie_dessous_qte_max
                                            ? ' — chargement complet requis'
                                            : ''
                                    }})</span
                                >
                                <span v-else>
                                    (+{{ c.qte - c.capacite_max }} en
                                    trop)</span
                                >
                            </span>
                        </template>
                    </div>

                    <!-- ── Tableau desktop ── -->
                    <div
                        class="hidden overflow-hidden rounded-lg border sm:block"
                    >
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b bg-muted/40">
                                    <th
                                        class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                    >
                                        Produit
                                    </th>
                                    <th
                                        class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                        style="width: 110px"
                                    >
                                        <span
                                            class="inline-flex items-center justify-center gap-1"
                                        >
                                            Qté
                                            <Lock
                                                v-if="!can_modifier_qte"
                                                class="h-3.5 w-3.5"
                                            />
                                        </span>
                                    </th>
                                    <th
                                        class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                                        style="width: 180px"
                                    >
                                        <span
                                            class="inline-flex items-center justify-end gap-1"
                                        >
                                            {{ prixUnitLabel }}
                                            <Lock
                                                v-if="!canUpdateUnitPrice"
                                                class="h-3.5 w-3.5"
                                            />
                                        </span>
                                    </th>
                                    <th
                                        class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                                        style="width: 160px"
                                    >
                                        {{ totalColumnLabel }}
                                    </th>
                                    <th
                                        class="px-4 py-2.5"
                                        style="width: 48px"
                                    ></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr
                                    v-for="(ligne, index) in form.lignes"
                                    :key="index"
                                    class="hover:bg-muted/10 [&>td]:!align-top"
                                >
                                    <td class="px-4 py-3 align-top">
                                        <Dropdown
                                            :model-value="ligne.produit_id"
                                            @update:model-value="
                                                onProduitChange(index, $event)
                                            "
                                            :options="produitOptions"
                                            option-label="label"
                                            option-value="value"
                                            placeholder="Choisir un produit..."
                                            filter
                                            :disabled="commandeBloquee"
                                            class="w-full"
                                            :class="{
                                                'p-invalid': (
                                                    form.errors as any
                                                )[`lignes.${index}.produit_id`],
                                            }"
                                        />
                                        <p
                                            v-if="
                                                (form.errors as any)[
                                                    `lignes.${index}.produit_id`
                                                ]
                                            "
                                            class="mt-1 text-xs text-destructive"
                                        >
                                            {{
                                                (form.errors as any)[
                                                    `lignes.${index}.produit_id`
                                                ]
                                            }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 align-top">
                                        <InputNumber
                                            :model-value="ligne.qte"
                                            @update:model-value="
                                                onQteChange(index, $event)
                                            "
                                            :min="1"
                                            :max="
                                                can_modifier_qte
                                                    ? undefined
                                                    : maxPourLigne(
                                                          ligne.produit_id,
                                                      )
                                            "
                                            :disabled="commandeBloquee"
                                            :use-grouping="false"
                                            class="w-full"
                                            input-class="w-full text-center"
                                        />
                                    </td>
                                    <td class="px-4 py-3 align-top">
                                        <InputNumber
                                            :model-value="ligneUnitPrice(ligne)"
                                            @update:model-value="
                                                onPrixChange(index, $event)
                                            "
                                            :min="0"
                                            :disabled="
                                                !ligneUnitPriceEditable(ligne)
                                            "
                                            :use-grouping="false"
                                            suffix=" GNF"
                                            class="w-full"
                                            input-class="w-full text-right"
                                        />
                                        <p
                                            v-if="ligne.produit_id"
                                            class="mt-1 text-right text-[11px] text-muted-foreground"
                                        >
                                            {{ ligneOrigineLabel(ligne) }}
                                        </p>
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right font-medium tabular-nums"
                                    >
                                        {{
                                            ligne.total > 0
                                                ? formatGNF(ligne.total)
                                                : '—'
                                        }}
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            class="h-7 w-7 text-destructive hover:text-destructive"
                                            :disabled="form.lignes.length <= 1"
                                            @click="removeLigne(index)"
                                        >
                                            <Trash2 class="h-4 w-4" />
                                        </Button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- ── Cards mobile ── -->
                    <div class="space-y-3 sm:hidden">
                        <div
                            v-for="(ligne, index) in form.lignes"
                            :key="index"
                            class="rounded-xl border bg-muted/20 p-3"
                        >
                            <!-- Produit -->
                            <Label
                                :for="`ligne-${index}-produit`"
                                class="sr-only"
                            >
                                Produit de la ligne {{ index + 1 }}
                            </Label>
                            <Dropdown
                                :input-id="`ligne-${index}-produit`"
                                :model-value="ligne.produit_id"
                                @update:model-value="
                                    onProduitChange(index, $event)
                                "
                                :options="produitOptions"
                                option-label="label"
                                option-value="value"
                                placeholder="Choisir un produit..."
                                filter
                                :disabled="commandeBloquee"
                                class="w-full"
                                :class="{
                                    'p-invalid': (form.errors as any)[
                                        `lignes.${index}.produit_id`
                                    ],
                                }"
                            />

                            <!-- Qté + Prix -->
                            <div class="mt-2.5 grid grid-cols-2 gap-2.5">
                                <div>
                                    <Label
                                        :for="`ligne-${index}-quantite`"
                                        class="mb-1.5 block text-sm font-medium"
                                    >
                                        <span
                                            class="inline-flex items-center gap-1"
                                        >
                                            Quantité
                                            <Lock
                                                v-if="!can_modifier_qte"
                                                class="h-3.5 w-3.5"
                                            />
                                        </span>
                                    </Label>
                                    <InputNumber
                                        :input-id="`ligne-${index}-quantite`"
                                        :model-value="ligne.qte"
                                        @update:model-value="
                                            onQteChange(index, $event)
                                        "
                                        :min="1"
                                        :max="
                                            can_modifier_qte
                                                ? undefined
                                                : maxPourLigne(ligne.produit_id)
                                        "
                                        :disabled="commandeBloquee"
                                        :use-grouping="false"
                                        class="w-full"
                                        input-class="w-full text-center"
                                    />
                                </div>
                                <div>
                                    <Label
                                        :for="`ligne-${index}-prix`"
                                        class="mb-1.5 block text-sm font-medium"
                                    >
                                        <span
                                            class="inline-flex items-center gap-1"
                                        >
                                            {{ prixUnitLabel }} (GNF)
                                            <Lock
                                                v-if="!canUpdateUnitPrice"
                                                class="h-3.5 w-3.5"
                                            />
                                        </span>
                                    </Label>
                                    <InputNumber
                                        :input-id="`ligne-${index}-prix`"
                                        :model-value="ligneUnitPrice(ligne)"
                                        @update:model-value="
                                            onPrixChange(index, $event)
                                        "
                                        :min="0"
                                        :disabled="
                                            !ligneUnitPriceEditable(ligne)
                                        "
                                        :use-grouping="true"
                                        locale="fr-FR"
                                        class="w-full"
                                        input-class="w-full"
                                    />
                                    <p
                                        v-if="ligne.produit_id"
                                        class="mt-1 text-[13px] text-muted-foreground"
                                    >
                                        {{ ligneOrigineLabel(ligne) }}
                                    </p>
                                </div>
                            </div>

                            <!-- Total + Supprimer -->
                            <div
                                class="mt-2.5 flex items-center justify-between"
                            >
                                <div>
                                    <p
                                        class="text-[13px] text-muted-foreground"
                                    >
                                        {{ totalColumnLabel }}
                                    </p>
                                    <p
                                        class="text-base font-semibold tabular-nums"
                                    >
                                        {{
                                            ligne.total > 0
                                                ? formatGNF(ligne.total)
                                                : '—'
                                        }}
                                    </p>
                                </div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-11 w-11 text-destructive hover:text-destructive"
                                    :aria-label="`Supprimer la ligne ${index + 1}`"
                                    :disabled="form.lignes.length <= 1"
                                    @click="removeLigne(index)"
                                >
                                    <Trash2 class="h-4 w-4" />
                                </Button>
                            </div>
                        </div>
                    </div>

                    <!-- Ajouter + Total -->
                    <div
                        class="mt-4 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            class="h-11 text-sm sm:h-8"
                            :disabled="commandeBloquee"
                            @click="addLigne"
                        >
                            <Plus class="mr-2 h-4 w-4" />
                            Ajouter une ligne
                        </Button>
                        <div
                            class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 sm:block sm:text-right"
                        >
                            <p
                                class="text-sm text-muted-foreground sm:text-xs sm:tracking-wider sm:uppercase"
                            >
                                {{ totalCommandeLabel }}
                            </p>
                            <p
                                class="text-xl font-bold whitespace-nowrap tabular-nums sm:text-2xl"
                            >
                                {{ formatGNF(totalGeneral) }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Actions desktop : la barre fixe mobile est l'unique action de création sur téléphone. -->
                <div class="hidden items-center justify-between sm:flex">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.processing"
                        @click="annulerSaisie"
                    >
                        Annuler
                    </Button>
                    <Button type="submit" :disabled="!canSubmit">
                        {{ libelleBoutonCreation }}
                    </Button>
                </div>
            </form>
        </div>

        <!-- Mobile sticky footer -->
        <div
            class="vente-create-mobile-footer fixed right-0 bottom-0 left-0 z-20 border-t border-border/60 bg-background/95 px-4 py-3 backdrop-blur-sm sm:hidden"
        >
            <Button
                type="submit"
                form="vente-form"
                class="h-12 w-full text-base"
                :disabled="!canSubmit"
            >
                <Save class="mr-2 h-4 w-4" />
                {{ libelleBoutonCreation }}
            </Button>
        </div>

        <Dialog
            v-model:visible="showAnnulationDialog"
            modal
            header="Annuler la saisie ?"
            :style="{ width: '26rem', maxWidth: 'calc(100vw - 2rem)' }"
        >
            <p class="text-sm leading-relaxed text-muted-foreground">
                Vos modifications ne sont pas enregistrées. Si vous quittez
                cette page, elles seront perdues.
            </p>
            <template #footer>
                <div
                    class="flex w-full flex-col gap-2 sm:flex-row sm:justify-end"
                >
                    <Button
                        type="button"
                        variant="outline"
                        class="h-11"
                        @click="showAnnulationDialog = false"
                    >
                        Continuer la saisie
                    </Button>
                    <Button type="button" class="h-11" @click="quitterSaisie">
                        Quitter sans enregistrer
                    </Button>
                </div>
            </template>
        </Dialog>

        <!-- Dialog Confirmation création -->
        <Dialog
            v-model:visible="showConfirmDialog"
            modal
            :closable="true"
            :style="{ width: '960px', maxWidth: '96vw' }"
            :pt="{
                root: {
                    class: 'max-h-[94vh] overflow-hidden rounded-3xl shadow-2xl',
                },
                header: {
                    class: 'rounded-t-3xl border-b border-border/70 px-5 py-5 sm:px-8',
                },
                content: {
                    class: 'p-0',
                    style: { overflow: 'hidden' },
                },
                closeButton: {
                    class: 'rounded-full border-0 bg-transparent p-0 text-muted-foreground shadow-none transition-colors hover:bg-muted hover:text-foreground',
                    style: {
                        width: '2.25rem',
                        height: '2.25rem',
                        padding: '0',
                    },
                },
            }"
        >
            <template #header>
                <div class="min-w-0 pr-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-lg font-semibold tracking-tight">
                            Vérifier et confirmer
                        </h2>
                        <span
                            v-if="estPrecommande"
                            class="inline-flex items-center gap-1.5 rounded-md bg-blue-100 px-2.5 py-1 text-xs font-semibold text-blue-800 dark:bg-blue-900/40 dark:text-blue-300"
                        >
                            <CalendarClock class="h-3.5 w-3.5" />
                            Précommande
                        </span>
                        <span
                            v-else
                            class="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-semibold"
                            :class="
                                form.nature_operation === 'distribution_client'
                                    ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300'
                                    : 'bg-violet-100 text-violet-800 dark:bg-violet-900/40 dark:text-violet-300'
                            "
                        >
                            <CheckCircle2 class="h-3.5 w-3.5" />
                            {{ confirmationNatureLabel }}
                        </span>
                    </div>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{
                            estPrecommande
                                ? 'Contrôlez la précommande : le stock sera réservé et le client repartira sans la marchandise.'
                                : 'Contrôlez les informations avant la création définitive.'
                        }}
                    </p>
                    <p
                        v-if="estPrecommande"
                        class="mt-1 text-sm font-medium text-blue-800 dark:text-blue-300"
                    >
                        {{
                            form.mode_remise === 'livraison'
                                ? 'Livraison'
                                : 'Retrait sur site'
                        }}
                        prévu(e) le
                        {{
                            form.date_remise_prevue
                                ? new Date(
                                      form.date_remise_prevue + 'T00:00:00',
                                  ).toLocaleDateString('fr-FR')
                                : '—'
                        }}
                    </p>
                </div>
            </template>

            <div class="max-h-[calc(94vh-8.5rem)] overflow-y-auto">
                <!-- Informations générales -->
                <section class="border-b border-border/70 px-5 py-4 sm:px-8">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div
                            class="flex min-w-0 items-start gap-3 rounded-xl border border-border/60 bg-muted/15 p-3.5"
                        >
                            <div
                                class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center text-muted-foreground"
                            >
                                <MapPin class="h-4 w-4" />
                            </div>
                            <div class="min-w-0">
                                <p class="text-xs text-muted-foreground">
                                    Site
                                </p>
                                <p class="mt-0.5 truncate font-medium">
                                    {{ user_site.label }}
                                </p>
                            </div>
                        </div>

                        <div
                            class="flex min-w-0 items-start gap-3 rounded-xl border border-border/60 bg-muted/15 p-3.5"
                        >
                            <div
                                class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center text-muted-foreground"
                            >
                                <Truck class="h-4 w-4" />
                            </div>
                            <div class="min-w-0 flex-1">
                                <div
                                    class="flex items-center justify-between gap-3"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Véhicule
                                    </p>
                                    <button
                                        v-if="vehiculeSelected"
                                        type="button"
                                        class="inline-flex shrink-0 items-center gap-0.5 text-xs font-medium text-primary transition-colors hover:text-primary/80"
                                        @click="toggleVehiculePopover"
                                    >
                                        Voir les détails
                                        <ChevronRight class="h-3 w-3" />
                                    </button>
                                </div>
                                <p class="mt-0.5 truncate font-medium">
                                    {{
                                        vehiculeSelected
                                            ? vehiculeLabel(vehiculeSelected)
                                            : 'Non renseigné'
                                    }}
                                </p>
                                <Popover
                                    v-if="vehiculeSelected"
                                    ref="vehiculePopover"
                                    :pt="{ content: { class: 'p-0' } }"
                                >
                                    <div class="w-[22rem] max-w-[82vw] p-4">
                                        <div
                                            class="flex items-start gap-3 border-b border-border/70 pb-3"
                                        >
                                            <div
                                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-muted text-muted-foreground"
                                            >
                                                <Truck class="h-4 w-4" />
                                            </div>
                                            <div class="min-w-0">
                                                <p
                                                    class="truncate font-semibold"
                                                >
                                                    {{
                                                        vehiculeSelected.nom_vehicule
                                                    }}
                                                </p>
                                                <p
                                                    class="text-xs text-muted-foreground"
                                                >
                                                    {{
                                                        vehiculeSelected.immatriculation
                                                    }}
                                                </p>
                                            </div>
                                        </div>
                                        <dl class="mt-3 space-y-3 text-sm">
                                            <div
                                                class="flex items-start justify-between gap-4"
                                            >
                                                <dt
                                                    class="text-muted-foreground"
                                                >
                                                    Type
                                                </dt>
                                                <dd
                                                    class="text-right font-medium"
                                                >
                                                    {{
                                                        vehiculeSelected.type_vehicule_nom ??
                                                        'Non renseigné'
                                                    }}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt
                                                    class="mb-1.5 text-muted-foreground"
                                                >
                                                    Capacités
                                                </dt>
                                                <dd
                                                    v-if="
                                                        vehiculeSelected
                                                            .capacites.length
                                                    "
                                                    class="space-y-1"
                                                >
                                                    <div
                                                        v-for="capacite in vehiculeSelected.capacites"
                                                        :key="
                                                            capacite.categorie_id
                                                        "
                                                        class="flex items-center justify-between gap-4 rounded-lg bg-muted/50 px-2.5 py-1.5"
                                                    >
                                                        <span>{{
                                                            capacite.categorie_nom
                                                        }}</span>
                                                        <strong
                                                            class="tabular-nums"
                                                        >
                                                            {{
                                                                capacite.capacite_max
                                                            }}
                                                            packs
                                                        </strong>
                                                    </div>
                                                </dd>
                                                <dd
                                                    v-else
                                                    class="text-sm font-medium"
                                                >
                                                    Aucune limite configurée
                                                </dd>
                                            </div>
                                        </dl>
                                    </div>
                                </Popover>
                            </div>
                        </div>

                        <div
                            class="flex min-w-0 items-start gap-3 rounded-xl border border-border/60 bg-muted/15 p-3.5"
                        >
                            <div
                                class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center text-muted-foreground"
                            >
                                <UserRound class="h-4 w-4" />
                            </div>
                            <div class="min-w-0">
                                <p class="text-xs text-muted-foreground">
                                    Client
                                </p>
                                <p class="mt-0.5 truncate font-medium">
                                    {{
                                        clientSelected
                                            ? clientLabel(clientSelected)
                                            : 'Non renseigné'
                                    }}
                                </p>
                                <p
                                    v-if="clientSelected?.telephone"
                                    class="mt-1 flex items-center gap-1.5 text-xs text-muted-foreground"
                                >
                                    <Phone class="h-3 w-3" />
                                    {{
                                        formatPhoneDisplay(
                                            clientSelected.telephone,
                                        )
                                    }}
                                </p>
                                <p
                                    v-else-if="clientSelected"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    Téléphone non renseigné
                                </p>
                            </div>
                        </div>

                        <div
                            class="flex min-w-0 items-start gap-3 rounded-xl border border-border/60 bg-muted/15 p-3.5"
                        >
                            <div
                                class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center text-muted-foreground"
                            >
                                <UsersRound class="h-4 w-4" />
                            </div>
                            <div class="min-w-0 flex-1">
                                <div
                                    class="flex items-center justify-between gap-3"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Équipe de livraison
                                    </p>
                                    <button
                                        v-if="
                                            vehiculeSelected?.equipe_membres
                                                .length
                                        "
                                        type="button"
                                        class="inline-flex shrink-0 items-center gap-0.5 text-xs font-medium text-primary transition-colors hover:text-primary/80"
                                        @click="toggleEquipePopover"
                                    >
                                        Voir l’équipe ({{
                                            vehiculeSelected.equipe_membres
                                                .length
                                        }})
                                        <ChevronRight class="h-3 w-3" />
                                    </button>
                                </div>
                                <template v-if="vehiculeSelected?.livreur_nom">
                                    <p class="mt-0.5 truncate font-medium">
                                        {{ vehiculeSelected.livreur_nom }}
                                    </p>
                                    <p
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {{
                                            vehiculeSelected.livreur_telephone
                                                ? formatPhoneDisplay(
                                                      vehiculeSelected.livreur_telephone,
                                                  )
                                                : 'Téléphone non renseigné'
                                        }}
                                    </p>
                                    <Popover
                                        ref="equipePopover"
                                        :pt="{ content: { class: 'p-0' } }"
                                    >
                                        <div class="w-[22rem] max-w-[82vw] p-4">
                                            <div
                                                class="flex items-center justify-between gap-4 border-b border-border/70 pb-3"
                                            >
                                                <div>
                                                    <p class="font-semibold">
                                                        Équipe de livraison
                                                    </p>
                                                    <p
                                                        class="mt-0.5 text-xs text-muted-foreground"
                                                    >
                                                        {{
                                                            vehiculeSelected
                                                                .equipe_membres
                                                                .length
                                                        }}
                                                        membre{{
                                                            vehiculeSelected
                                                                .equipe_membres
                                                                .length > 1
                                                                ? 's'
                                                                : ''
                                                        }}
                                                    </p>
                                                </div>
                                                <UsersRound
                                                    class="h-4 w-4 text-muted-foreground"
                                                />
                                            </div>
                                            <ul
                                                class="mt-2 divide-y divide-border/60"
                                            >
                                                <li
                                                    v-for="membre in vehiculeSelected.equipe_membres"
                                                    :key="membre.id"
                                                    class="flex items-start gap-3 py-3"
                                                >
                                                    <div
                                                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground"
                                                    >
                                                        <UserRound
                                                            class="h-3.5 w-3.5"
                                                        />
                                                    </div>
                                                    <div class="min-w-0">
                                                        <p
                                                            class="truncate text-sm font-medium"
                                                        >
                                                            {{ membre.nom }}
                                                        </p>
                                                        <p
                                                            class="text-xs text-muted-foreground"
                                                        >
                                                            {{
                                                                roleEquipeLabel(
                                                                    membre.role,
                                                                )
                                                            }}
                                                            <template
                                                                v-if="
                                                                    membre.telephone
                                                                "
                                                            >
                                                                ·
                                                                {{
                                                                    formatPhoneDisplay(
                                                                        membre.telephone,
                                                                    )
                                                                }}
                                                            </template>
                                                        </p>
                                                    </div>
                                                </li>
                                            </ul>
                                        </div>
                                    </Popover>
                                </template>
                                <p
                                    v-else
                                    class="mt-0.5 text-sm text-muted-foreground"
                                >
                                    Non affecté
                                </p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Produits -->
                <section class="border-b border-border/70 px-5 py-6 sm:px-8">
                    <div class="mb-3 flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <Package class="h-4 w-4 text-muted-foreground" />
                            <h3 class="text-sm font-semibold">Produits</h3>
                        </div>
                        <span class="text-xs text-muted-foreground">
                            {{ lignesVisibles.length }}
                            {{ lignesVisibles.length > 1 ? 'lignes' : 'ligne' }}
                        </span>
                    </div>

                    <div
                        class="overflow-hidden rounded-xl border border-border"
                    >
                        <div class="max-h-64 overflow-auto">
                            <table class="w-full min-w-[640px] text-sm">
                                <thead
                                    class="sticky top-0 z-10 bg-muted/90 backdrop-blur-sm"
                                >
                                    <tr class="border-b border-border">
                                        <th
                                            class="px-4 py-2.5 text-left text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                        >
                                            Produit
                                        </th>
                                        <th
                                            class="px-4 py-2.5 text-right text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                        >
                                            Quantité
                                        </th>
                                        <th
                                            class="px-4 py-2.5 text-right text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                        >
                                            {{ prixUnitLabel }}
                                        </th>
                                        <th
                                            class="px-4 py-2.5 text-right text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                        >
                                            {{ totalColumnLabel }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-border">
                                    <tr
                                        v-for="(ligne, i) in lignesVisibles"
                                        :key="i"
                                        class="transition-colors hover:bg-muted/30"
                                    >
                                        <td class="px-4 py-3 font-medium">
                                            {{ nomProduit(ligne.produit_id) }}
                                        </td>
                                        <td
                                            class="px-4 py-3 text-right tabular-nums"
                                        >
                                            {{ ligne.qte }}
                                        </td>
                                        <td
                                            class="px-4 py-3 text-right text-muted-foreground tabular-nums"
                                        >
                                            {{
                                                formatGNF(ligneUnitPrice(ligne))
                                            }}
                                            <p class="mt-0.5 text-[11px]">
                                                {{ ligneOrigineLabel(ligne) }}
                                            </p>
                                        </td>
                                        <td
                                            class="px-4 py-3 text-right font-semibold tabular-nums"
                                        >
                                            {{ formatGNF(ligne.total) }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div
                            class="flex flex-col gap-3 border-t border-border bg-muted/25 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div
                                class="flex items-baseline justify-between gap-3 sm:block"
                            >
                                <p
                                    class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                                >
                                    Quantité totale
                                </p>
                                <p class="mt-0.5 font-semibold tabular-nums">
                                    {{ quantiteTotale }} packs
                                </p>
                            </div>
                            <div
                                class="flex items-baseline justify-between gap-4 sm:block sm:text-right"
                            >
                                <p
                                    class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                                >
                                    {{ totalCommandeLabel }}
                                </p>
                                <p
                                    class="mt-0.5 text-xl font-bold tracking-tight tabular-nums sm:text-2xl"
                                >
                                    {{ formatGNF(totalGeneral) }}
                                </p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Alertes — le client est prioritaire dès qu'il est sélectionné. -->
                <div
                    v-if="
                        (form.client_id && clientSolvabilite?.has_debt) ||
                        (!form.client_id && vehiculeSolvabilite?.has_debt)
                    "
                    class="space-y-2 border-b border-border bg-amber-50 px-5 py-3 sm:px-6 dark:bg-amber-950/20"
                >
                    <p
                        class="text-xs font-semibold tracking-wide text-amber-700 uppercase dark:text-amber-400"
                    >
                        Alertes
                    </p>
                    <div
                        v-if="!form.client_id && vehiculeSolvabilite?.has_debt"
                        class="flex items-center gap-2 text-sm text-amber-800 dark:text-amber-300"
                    >
                        <span>⚠</span>
                        <span
                            >Véhicule : factures impayées —
                            <strong>{{
                                formatGNF(vehiculeSolvabilite.total_remaining)
                            }}</strong></span
                        >
                    </div>
                    <div
                        v-if="form.client_id && clientSolvabilite?.has_debt"
                        class="flex items-center gap-2 text-sm text-amber-800 dark:text-amber-300"
                    >
                        <span>⚠</span>
                        <span
                            >Client : factures impayées —
                            <strong>{{
                                formatGNF(clientSolvabilite.total_remaining)
                            }}</strong></span
                        >
                    </div>
                </div>

                <!-- Actions -->
                <div
                    class="sticky bottom-0 flex flex-col-reverse gap-3 border-t border-border bg-background/95 px-5 py-4 backdrop-blur-sm sm:flex-row sm:items-center sm:justify-between sm:px-6"
                >
                    <Button
                        type="button"
                        variant="outline"
                        class="w-full sm:w-auto"
                        @click="showConfirmDialog = false"
                    >
                        <ArrowLeft class="mr-2 h-4 w-4" />
                        Retour à la saisie
                    </Button>
                    <div
                        v-if="estPrecommande"
                        class="flex w-full flex-col-reverse gap-3 sm:w-auto sm:flex-row"
                    >
                        <!-- Sans acompte : seulement si l'organisation ne l'exige pas (D6). -->
                        <Button
                            v-if="!acompteObligatoire"
                            type="button"
                            variant="outline"
                            class="w-full sm:w-auto"
                            :disabled="form.processing || commandeBloquee"
                            @click="enregistrerPrecommande(null)"
                        >
                            {{
                                form.processing
                                    ? 'Enregistrement…'
                                    : 'Enregistrer sans acompte'
                            }}
                        </Button>
                        <Button
                            type="button"
                            class="w-full sm:w-auto"
                            :disabled="form.processing || commandeBloquee"
                            @click="ouvrirAcompte"
                        >
                            Saisir l'acompte
                        </Button>
                    </div>
                    <Button
                        v-else
                        type="button"
                        class="w-full sm:w-auto"
                        :disabled="form.processing || commandeBloquee"
                        @click="confirmerEtCreer"
                    >
                        <Save v-if="!form.processing" class="mr-2 h-4 w-4" />
                        {{
                            form.processing
                                ? 'Création en cours…'
                                : confirmationActionLabel
                        }}
                    </Button>
                </div>
            </div>
        </Dialog>

        <!-- Acompte de la précommande : même fenêtre et mêmes contrôles qu'un encaissement
             (supports de l'agence, caisse dédiée pour les espèces, référence unique). -->
        <PaymentCard
            v-if="precommande"
            v-model:visible="showAcompteDialog"
            title="Acompte de la précommande"
            solde-label="Total de la précommande"
            :solde="totalGeneral"
            :montant-initial="acompteMinimum > 0 ? acompteMinimum : null"
            :min-montant="acompteMinimum"
            :info-rows="[
                {
                    label: 'Client',
                    value: clientSelected?.nom_complet ?? '—',
                },
                {
                    label: 'Acompte',
                    value: acompteObligatoire
                        ? `obligatoire (${precommande.acompte_min_pct} %)`
                        : 'facultatif',
                },
            ]"
            :moyens="precommande.moyens_encaissement"
            :especes-disponibles="precommande.peut_encaisser_especes"
            :processing="form.processing"
            :errors="erreursAcompte"
            @submit="enregistrerPrecommande"
        />

        <!-- Dialog Factures impayées -->
        <Dialog
            v-model:visible="showFacturesDialog"
            modal
            :closable="true"
            :style="{ width: '960px', maxWidth: '95vw' }"
            :pt="{
                root: { class: 'rounded-2xl shadow-2xl' },
                header: {
                    class: 'rounded-t-2xl border-b border-border px-6 py-4',
                },
                content: { class: 'p-0' },
            }"
        >
            <template #header>
                <div>
                    <h2 class="text-lg font-semibold">Factures impayées</h2>
                    <div v-if="dialogContext" class="mt-1 space-y-0.5">
                        <p class="text-sm font-medium text-foreground">
                            {{ dialogContext.titre }}
                        </p>
                        <p
                            v-if="dialogContext.chauffeur"
                            class="text-xs text-muted-foreground"
                        >
                            Chauffeur : {{ dialogContext.chauffeur }}
                        </p>
                        <p
                            v-if="dialogContext.sousTitre"
                            class="text-xs text-muted-foreground"
                        >
                            {{ dialogContext.sousTitre }}
                        </p>
                    </div>
                </div>
            </template>

            <template v-if="dialogSolvabilite">
                <!-- KPI cards -->
                <div
                    class="grid grid-cols-2 gap-3 border-b border-border p-5 sm:grid-cols-4"
                >
                    <div class="rounded-xl border bg-card p-3 text-center">
                        <p class="text-2xl font-bold tabular-nums">
                            {{ dialogSolvabilite.unpaid_invoices_count }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Facture(s)
                        </p>
                    </div>
                    <div class="rounded-xl border bg-card p-3 text-center">
                        <p class="text-lg font-bold tabular-nums">
                            {{ formatGNF(dialogSolvabilite.total_encaisse) }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Encaissé
                        </p>
                    </div>
                    <div class="rounded-xl border bg-card p-3 text-center">
                        <p class="text-lg font-bold tabular-nums">
                            {{
                                formatGNF(
                                    dialogSolvabilite.total_remaining +
                                        dialogSolvabilite.total_encaisse,
                                )
                            }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Montant total
                        </p>
                    </div>
                    <div class="rounded-xl border bg-card p-3 text-center">
                        <p
                            class="text-lg font-bold text-red-600 tabular-nums dark:text-red-400"
                        >
                            {{ formatGNF(dialogSolvabilite.total_remaining) }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Total impayé
                        </p>
                    </div>
                </div>

                <!-- Table -->
                <div class="max-h-[420px] overflow-y-auto">
                    <table class="w-full text-sm">
                        <thead
                            class="sticky top-0 bg-muted/60 backdrop-blur-sm"
                        >
                            <tr class="border-b border-border">
                                <th
                                    class="px-4 py-2.5 text-left text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                >
                                    Référence
                                </th>
                                <th
                                    class="px-4 py-2.5 text-left text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                >
                                    Date
                                </th>
                                <th
                                    class="px-4 py-2.5 text-right text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                >
                                    Montant
                                </th>
                                <th
                                    class="px-4 py-2.5 text-right text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                >
                                    Encaissé
                                </th>
                                <th
                                    class="px-4 py-2.5 text-right text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                >
                                    Reste
                                </th>
                                <th
                                    class="px-4 py-2.5 text-center text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                >
                                    Statut
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            <tr
                                v-for="f in dialogSolvabilite.factures"
                                :key="f.reference"
                                class="hover:bg-muted/30"
                            >
                                <td class="px-4 py-3">
                                    <a
                                        :href="`/backoffice/ventes/${f.commande_id}`"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="inline-flex items-center gap-1 font-mono text-xs text-primary underline underline-offset-2 hover:opacity-75"
                                    >
                                        {{ f.reference }}
                                        <ExternalLink
                                            class="h-3 w-3 shrink-0"
                                        />
                                    </a>
                                </td>
                                <td
                                    class="px-4 py-3 text-xs text-muted-foreground"
                                >
                                    {{ formatDate(f.date) }}
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums">
                                    {{ formatGNF(f.montant) }}
                                </td>
                                <td
                                    class="px-4 py-3 text-right text-muted-foreground tabular-nums"
                                >
                                    {{ formatGNF(f.encaisse) }}
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums">
                                    {{ formatGNF(f.restant) }}
                                </td>
                                <td class="px-4 py-3 text-center">
                                    <StatusDot
                                        :status="f.statut"
                                        :label="f.statut_label"
                                    />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Footer -->
                <div class="flex justify-end border-t border-border px-5 py-3">
                    <button
                        type="button"
                        class="rounded-lg border bg-card px-4 py-2 text-sm font-medium hover:bg-muted/50"
                        @click="showFacturesDialog = false"
                    >
                        Fermer
                    </button>
                </div>
            </template>
        </Dialog>
    </AppLayout>
</template>

<style scoped>
@media (width < 640px) {
    .vente-create-content {
        /* Barre d'action + espace de respiration, sans ajouter un bloc vide au formulaire. */
        padding-bottom: calc(5.5rem + env(safe-area-inset-bottom, 0px));
    }

    .vente-create-mobile-footer {
        padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px));
    }

    .vente-create-content :deep(.p-inputtext),
    .vente-create-content :deep(.p-inputnumber-input),
    .vente-create-content :deep(.p-select),
    .vente-create-content input[type='date'] {
        min-height: 44px;
    }

    .vente-create-content :deep(.p-autocomplete-dropdown),
    .vente-create-content :deep(.p-select-dropdown) {
        min-width: 44px;
    }
}
</style>
