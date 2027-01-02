<script setup lang="ts">
import StatusDot from '@/components/StatusDot.vue';
import DetailEtapeActivite from '@/components/commande-vente/DetailEtapeActivite.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { lignesRetour, texteRetour } from '@/lib/activiteVente';
import {
    type CatalogueMotifsEcart,
    type TraitementSurplusOption,
} from '@/lib/saisieQuantites';
import {
    type ControleCharge as ControleChargeTransfert,
    type ModeTransport,
    type OptionModeTransport,
    type TransportSaisi,
    type VehiculeTransfert,
} from '@/lib/transportTransfert';
import ChangerDestinationDialog, {
    type DestinationPossible,
    type MotifChangementDestination,
} from '@/pages/Logistique/partials/ChangerDestinationDialog.vue';
import ChargementDialog from '@/pages/Logistique/partials/ChargementDialog.vue';
import ControleCharge from '@/pages/Logistique/partials/ControleCharge.vue';
import EcartsARegulariser, {
    type Regularisations,
} from '@/pages/Logistique/partials/EcartsARegulariser.vue';
import ReceptionDialog from '@/pages/Logistique/partials/ReceptionDialog.vue';
import RetourTransfertDialog from '@/pages/Logistique/partials/RetourTransfertDialog.vue';
import TransportDialog from '@/pages/Logistique/partials/TransportDialog.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowRight,
    CheckCircle2,
    ChevronRight,
    FileEdit,
    History,
    MapPin,
    MoreHorizontal,
    Package,
    PackageCheck,
    PackageMinus,
    Pencil,
    Route,
    ShieldCheck,
    ShieldX,
    Truck,
    X,
    XCircle,
} from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import Textarea from 'primevue/textarea';
import { useToast } from 'primevue/usetoast';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import '../../../css/logistique-mobile.css';

// ── Types ─────────────────────────────────────────────────────────────────────

interface Versement {
    id: number;
    montant: number;
    date_versement: string;
    enregistre_le: string;
    mode_paiement: string;
    note: string | null;
    created_by: string | null;
}

interface CommissionPart {
    id: number;
    type_beneficiaire: 'livreur' | 'proprietaire';
    beneficiaire_nom: string;
    taux_commission: number;
    montant_brut: number;
    frais_supplementaires: number;
    montant_net: number;
    montant_verse: number;
    montant_restant: number;
    statut: string;
    statut_label: string;
    statut_dot_class: string;
    is_versee: boolean;
    versements: Versement[];
}

interface Commission {
    id: number;
    base_calcul: string;
    base_calcul_label: string;
    valeur_base: number;
    quantite_reference: number | null;
    montant_total: number;
    montant_verse: number;
    montant_restant: number;
    statut: string;
    statut_label: string;
    statut_dot_class: string;
    is_versee: boolean;
    parts: CommissionPart[];
}

interface Ligne {
    id: number;
    produit_id: number;
    produit_nom: string;
    produit_code: string | null;
    produit_image_url: string | null;
    quantite_demandee: number;
    quantite_chargee: number | null;
    quantite_recue: number | null;
    quantite_retournee: number;
    quantite_retournable: number;
    quantite_recevable_max: number | null;
    ecart: number | null;
    ecart_type: string | null;
    ecart_label: string;
    ecart_dot_class: string;
    ecart_motif: string | null;
    notes: string | null;
    est_reception_complete: boolean;
}

interface Transfert {
    id: number;
    reference: string;
    site_source_nom: string | null;
    site_source_id: number | null;
    site_destination_nom: string | null;
    site_destination_id: number | null;
    vehicule_id: number | null;
    vehicule_nom: string | null;
    immatriculation: string | null;
    mode_transport: ModeTransport | null;
    mode_transport_label: string | null;
    transporteur_nom: string | null;
    transporteur_telephone: string | null;
    transport_reference: string | null;
    /** Figé au départ ; avant, charge prévue (ADR 0084, TRL-017). Null hors flotte. */
    controle_charge: ControleChargeTransfert | null;
    /** Faux hors flotte ou sans produit fabriqué : aucune commission n'est due. */
    commission_attendue: boolean;
    equipe_livraison_id: number | null;
    equipe_nom: string | null;
    statut: string;
    statut_label: string;
    statut_dot_class: string;
    date_depart_prevue: string | null;
    date_depart_reelle: string | null;
    date_arrivee_prevue: string | null;
    date_arrivee_reelle: string | null;
    notes: string | null;
    createur: string | null;
    validation_reception: 'accord' | 'refus' | null;
    validated_by_nom: string | null;
    validated_at: string | null;
    validation_motif: string | null;
    lignes: Ligne[];
    commission: Commission | null;
    // Moteur générique (organisation migrée) : la commission n'est jamais écrite dans `commission`
    // ci-dessus (relation legacy CommissionLogistique) — cf.
    // TransfertLogistiqueController::mapTransfertDetail(), incident du 02/09/2026.
    commission_generique_genere: boolean;
    commission_generique_montant_total: number;
    // Détail par livreur uniquement (jamais propriétaire/site/consultant, cf.
    // TransfertLogistiqueController::mapCommissionLivreursGeneriques()) — son total ne
    // correspond donc volontairement pas à commission_generique_montant_total ci-dessus.
    commission_generique_livreurs: CommissionLivreurGenerique[];
    // Statut agrégé (impayé/partiel/payé) recalculé côté serveur depuis
    // CommissionEnveloppePart — alimente le libellé de l'étape "Commission" du stepper
    // ci-dessous. null tant qu'aucune part n'existe (commission pas encore générée).
    commission_statut: string | null;
    commission_statut_label: string | null;
    is_brouillon: boolean;
    is_cloture: boolean;
    is_terminal: boolean;
    is_annule: boolean;
    is_retourne: boolean;
    is_editable: boolean;
    created_at: string;
    retours: RetourTransfert[];
}

interface RetourTransfert {
    id: string;
    motif: string;
    motif_label: string;
    commentaire: string | null;
    quantite_totale: number;
    retour_total: boolean;
    site_nom: string | null;
    auteur_nom: string | null;
    created_at: string | null;
    lignes: {
        transfert_ligne_id: string;
        libelle: string | null;
        quantite: number;
    }[];
}

interface CommissionLivreurGenerique {
    id: string;
    nom: string;
    montant_unitaire: number;
    montant: number;
    statut_label: string;
    statut_dot_class: string;
}

// ── Props ─────────────────────────────────────────────────────────────────────

interface Activite {
    id: number;
    action: string;
    action_label: string;
    user_nom: string;
    details: Record<string, any> | null;
    created_at: string;
}

const props = defineProps<{
    transfert: Transfert;
    contexte: 'transferts' | 'receptions';
    /** Motifs d'écart proposés par étape et par sens (ADR 0081). */
    motifs_ecart: CatalogueMotifsEcart;
    traitements_surplus: TraitementSurplusOption[];
    regularisations: Regularisations;
    can_avancer: boolean;
    can_valider_reception: boolean;
    can_annuler: boolean;
    can_update: boolean;
    /** Transport modifiable jusqu'à l'expédition (ADR 0084, TRL-007). */
    can_organiser_transport: boolean;
    vehicules_possibles: VehiculeTransfert[];
    modes_transport: OptionModeTransport[];
    can_valider_reception_admin: boolean;
    can_enregistrer_retour: boolean;
    motifs_retour: { value: string; label: string }[];
    /** Changement de destination (ADR 0077) : statut, première réception, permission et périmètre. */
    can_changer_destination: boolean;
    destinations_possibles: DestinationPossible[];
    motifs_changement_destination: MotifChangementDestination[];
    date_du_jour: string;
    activites: Activite[];
}>();

const toast = useToast();

const contexteLabel =
    props.contexte === 'receptions' ? 'Réceptions' : 'Transferts';
const contexteHref = `/backoffice/logistique/${props.contexte}`;

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: contexteLabel, href: contexteHref },
    {
        title: props.transfert.reference,
        href: `/backoffice/logistique/${props.transfert.id}`,
    },
];

// ── Progression ───────────────────────────────────────────────────────────────

// Étape virtuelle "Commission" insérée entre Réceptionné (3) et Clôturé (5).
// Son libellé reflète le statut réel de la commission.
const STEPS = computed(() => [
    { key: 'brouillon', shortLabel: 'Brouillon', icon: FileEdit },
    { key: 'chargement', shortLabel: 'Chargement', icon: Package },
    { key: 'transit', shortLabel: 'Livraison', icon: Truck },
    { key: 'reception', shortLabel: 'Réceptionné', icon: PackageCheck },
    {
        key: 'commission',
        shortLabel: props.transfert.commission_attendue
            ? (props.transfert.commission_statut_label ?? 'Commission')
            : 'Sans commission',
        icon: ShieldCheck,
    },
    { key: 'cloture', shortLabel: 'Clôturé', icon: CheckCircle2 },
]);

// Cloturé est à l'index 5 (commission virtuelle insérée en 4).
// Quand la commission est générée, on avance le marqueur sur l'étape commission (4)
// afin que "Réceptionné" passe au vert.
const currentStepIdx = computed(() => {
    const statut = props.transfert.statut;
    // commission_generique_genere (moteur CommissionEnveloppe, seul moteur depuis le
    // 03/09/2026) — remplace l'ancien test sur `commission` (relation legacy jamais peuplée
    // pour une commission générée après cette date, cf. TypeScript ci-dessus).
    if (statut === 'reception' && props.transfert.commission_generique_genere)
        return 4;
    const map: Record<string, number> = {
        brouillon: 0,
        chargement: 1,
        transit: 2,
        reception: 3,
        cloture: 5,
    };
    return map[statut] ?? -1;
});

// État indépendant de l'étape commission (index 4)
const commissionStepState = computed((): 'done' | 'current' | 'future' => {
    const s = props.transfert.statut;
    if (s !== 'reception' && s !== 'cloture') return 'future';
    if (!props.transfert.commission_attendue)
        return s === 'cloture' ? 'done' : 'future';
    if (!props.transfert.commission_generique_genere) return 'future';
    if (s === 'cloture' || props.transfert.commission_statut === 'paye')
        return 'done';
    return 'current';
});

function stepState(idx: number): 'done' | 'current' | 'future' {
    if (idx === 4) return commissionStepState.value;
    const cur = currentStepIdx.value;
    if (cur === -1) return 'future'; // annulé
    if (idx < cur) return 'done';
    if (idx === cur) return 'current';
    return 'future';
}

// Connecteur vert si l'étape est passée, ou si la commission est atteinte
function connectorIsActive(idx: number): boolean {
    if (currentStepIdx.value === -1) return false;
    if (idx < currentStepIdx.value) return true;
    // Connecteur entre Réceptionné (3) et Commission (4) : vert dès que la commission existe
    if (idx === 3 && commissionStepState.value !== 'future') return true;
    return false;
}

// ── Action principale par état ────────────────────────────────────────────────

const mainActionLabel = computed(() => {
    if (props.transfert.is_terminal) return null;
    const statut = props.transfert.statut;

    // TRANSIT → RECEPTION : uniquement si l'utilisateur est du site d'arrivée
    if (statut === 'transit') {
        return props.can_valider_reception ? 'Valider la réception' : null;
    }

    // Autres transitions (brouillon, chargement)
    if (!props.can_avancer) return null;
    const labels: Record<string, string> = {
        brouillon: 'Démarrer le chargement',
        chargement: 'Valider le chargement',
    };
    return labels[statut] ?? null;
});

const approvalAction = computed(
    () =>
        props.can_valider_reception_admin &&
        props.transfert.statut === 'reception' &&
        props.transfert.validation_reception !== 'accord',
);
const primaryActionLabel = computed(() =>
    approvalAction.value ? 'Approuver la réception' : mainActionLabel.value,
);
const isMobile = ref(false);
const stepScroller = ref<HTMLElement | null>(null);
let mobileQuery: MediaQueryList | null = null;
function updateMobile() {
    isMobile.value = mobileQuery?.matches ?? false;
}
async function revealCurrentStep() {
    await nextTick();
    const scroller = stepScroller.value;
    if (!scroller || !isMobile.value) return;
    const step = scroller.querySelector<HTMLElement>(
        `[data-step-index="${currentStepIdx.value}"]`,
    );
    if (step)
        scroller.scrollLeft =
            step.offsetLeft - (scroller.clientWidth - step.offsetWidth) / 2;
}
onMounted(() => {
    mobileQuery = window.matchMedia('(max-width: 639px)');
    updateMobile();
    mobileQuery.addEventListener('change', updateMobile);
    revealCurrentStep();
});
onBeforeUnmount(() => mobileQuery?.removeEventListener('change', updateMobile));
watch([currentStepIdx, isMobile], revealCurrentStep);

// ── Dialogs visibilité ────────────────────────────────────────────────────────

const showChargementDialog = ref(false);
const showReceptionDialog = ref(false);
const processing = ref(false);
const dialogErrors = ref<string[]>([]);
const showAnnulationDialog = ref(false);
const showRetourDialog = ref(false);
const showChangerDestinationDialog = ref(false);
const showTransportDialog = ref(false);

const transportActuel = computed<TransportSaisi>(() => ({
    mode_transport: props.transfert.mode_transport,
    vehicule_id: props.transfert.vehicule_id,
    transporteur_nom: props.transfert.transporteur_nom ?? '',
    transporteur_telephone: props.transfert.transporteur_telephone ?? '',
    transport_reference: props.transfert.transport_reference ?? '',
}));

const chargeFigee = computed(
    () => !['brouillon', 'chargement'].includes(props.transfert.statut),
);

// Colonne « Retourné » et historique dès le premier retour au site source (ADR 0029).
const aDesRetours = computed(() =>
    props.transfert.lignes.some((l) => (l.quantite_retournee ?? 0) > 0),
);

// ── Dispatch action principale ────────────────────────────────────────────────

function onMainAction() {
    const statut = props.transfert.statut;
    if (statut === 'brouillon') avancerDirect();
    else if (statut === 'chargement') showChargementDialog.value = true;
    else if (statut === 'transit') showReceptionDialog.value = true;
    // reception → clôture automatique, pas d'action manuelle
}

function avancerDirect() {
    processing.value = true;
    dialogErrors.value = [];
    router.post(
        `/backoffice/logistique/${props.transfert.id}/statut/avancer`,
        {},
        {
            onSuccess: () => {
                toast.add({
                    severity: 'success',
                    summary: 'Statut mis à jour',
                    life: 3000,
                });
            },
            onError: (errors) => {
                // Refus du serveur (véhicule bloqué depuis la préparation, SUR-25) : la raison
                // s'affiche à l'écran, aucune fenêtre n'étant ouverte pour la montrer.
                toast.add({
                    severity: 'error',
                    summary: 'Chargement non démarré',
                    detail: Object.values(errors).flat().join(' '),
                });
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}

function annulerTransfert() {
    processing.value = true;
    router.post(
        `/backoffice/logistique/${props.transfert.id}/statut/annuler`,
        {},
        {
            onSuccess: () => {
                showAnnulationDialog.value = false;
            },
            onError: (errors) => {
                dialogErrors.value = Object.values(errors).flat() as string[];
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}

// ── Versement ─────────────────────────────────────────────────────────────────

const MODES_PAIEMENT = [
    { value: 'especes', label: 'Espèces' },
    { value: 'virement', label: 'Virement' },
    { value: 'cheque', label: 'Chèque' },
    { value: 'mobile_money', label: 'Mobile Money' },
];

// ── Formatage ─────────────────────────────────────────────────────────────────

function formatGNF(val: number): string {
    return new Intl.NumberFormat('fr-FR').format(val) + ' GNF';
}

function formatModePaiement(mode: string): string {
    const option = MODES_PAIEMENT.find((item) => item.value === mode);
    if (option) return option.label;
    return mode.replaceAll('_', ' ');
}

// Afficher la section commission ?
const showCommissionSection = computed(
    () =>
        props.transfert.statut === 'reception' ||
        props.transfert.statut === 'cloture' ||
        !!props.transfert.commission,
);

const livreurParts = computed(
    () =>
        props.transfert.commission?.parts.filter(
            (part) => part.type_beneficiaire === 'livreur',
        ) ?? [],
);

function aggregateParts(parts: CommissionPart[]) {
    return parts.reduce(
        (acc, part) => {
            acc.brut += part.montant_brut;
            acc.frais += part.frais_supplementaires;
            acc.net += part.montant_net;
            acc.verse += part.montant_verse;
            acc.restant += part.montant_restant;
            return acc;
        },
        {
            brut: 0,
            frais: 0,
            net: 0,
            verse: 0,
            restant: 0,
        },
    );
}

const livreurTotals = computed(() => aggregateParts(livreurParts.value));
const partLivreurTotal = computed(() => livreurTotals.value.net);

// Moteur générique (seul moteur depuis le 03/09/2026) : détail par livreur affiché directement
// dans l'onglet, distinct du total global (qui inclut aussi propriétaire/site/consultant).
const livreurPartsGeneriques = computed(
    () => props.transfert.commission_generique_livreurs ?? [],
);
const livreurGeneriqueTotal = computed(() =>
    livreurPartsGeneriques.value.reduce((sum, p) => sum + p.montant, 0),
);

// ── Validation admin ──────────────────────────────────────────────────────────

const showValidationCommissionDialog = ref(false);
const validationProcessing = ref(false);
const validationErrors = ref<string[]>([]);

/**
 * Surplus en attente : le traitement proposé à la réception est exécuté avec l'accord, ou celui que
 * le responsable retient à la place (révision du 20/12/2026, REGUL-002).
 */
const surplusAApprouver = computed(() =>
    props.regularisations.parts.filter(
        (p) => p.est_excedent && p.statut === 'en_attente',
    ),
);
const traitementsAccord = ref<
    Record<string, { traitement: string | null; commentaire: string }>
>({});

const traitementsAccordIncomplets = computed(() =>
    surplusAApprouver.value.some((p) => {
        const choix = traitementsAccord.value[p.id];
        return (
            choix?.traitement === 'classer' && choix.commentaire.trim() === ''
        );
    }),
);

watch(showValidationCommissionDialog, (open) => {
    if (open) {
        validationErrors.value = [];
        traitementsAccord.value = Object.fromEntries(
            surplusAApprouver.value.map((p) => [
                p.id,
                {
                    traitement: p.traitement_propose ?? null,
                    commentaire: p.traitement_propose_commentaire ?? '',
                },
            ]),
        );
    }
});

function submitValiderAccord() {
    validationProcessing.value = true;
    validationErrors.value = [];
    router.post(
        `/backoffice/logistique/${props.transfert.id}/validation-reception`,
        {
            decision: 'accord',
            traitements: Object.fromEntries(
                Object.entries(traitementsAccord.value)
                    .filter(([, choix]) => choix.traitement !== null)
                    .map(([id, choix]) => [
                        id,
                        {
                            traitement: choix.traitement,
                            commentaire: choix.commentaire.trim() || null,
                        },
                    ]),
            ),
        },
        {
            onSuccess: (page) => {
                showValidationCommissionDialog.value = false;
                toast.add({
                    severity: 'success',
                    summary: 'Réception approuvée',
                    detail: props.transfert.commission_attendue
                        ? 'Commission générée automatiquement.'
                        : 'Aucune commission pour ce transfert.',
                    life: 4000,
                });
                // SUR-08 : un surplus laissé en attente à l'accord revient en avertissement du
                // serveur (flash.warning). Affiché jusqu'à sa fermeture.
                const avertissement = (
                    page.props as { flash?: { warning?: string | null } }
                ).flash?.warning;
                if (avertissement) {
                    toast.add({
                        severity: 'warn',
                        summary: 'Surplus restant à régulariser',
                        detail: avertissement,
                    });
                }
                nextTick(() => setActiveDetailTab('commission'));
            },
            onError: (errors) => {
                validationErrors.value = Object.values(
                    errors,
                ).flat() as string[];
            },
            onFinish: () => {
                validationProcessing.value = false;
            },
        },
    );
}

function submitValiderInvalider() {
    validationProcessing.value = true;
    validationErrors.value = [];
    router.post(
        `/backoffice/logistique/${props.transfert.id}/validation-reception`,
        { decision: 'invalider' },
        {
            onSuccess: () => {
                showValidationCommissionDialog.value = false;
                toast.add({
                    severity: 'info',
                    summary: 'Réception renvoyée',
                    detail: 'Le transfert est de nouveau en livraison.',
                    life: 4000,
                });
            },
            onError: (errors) => {
                validationErrors.value = Object.values(
                    errors,
                ).flat() as string[];
            },
            onFinish: () => {
                validationProcessing.value = false;
            },
        },
    );
}

const showHistoriqueDialog = ref(false);
const historiquePart = ref<CommissionPart | null>(null);

const showActivitesDialog = ref(false);
const activitesTriees = computed(() => [...props.activites].reverse());
const lightboxUrl = ref<string | null>(null);
const lightboxAlt = ref('');

function openProductLightbox(url: string, alt: string) {
    lightboxUrl.value = url;
    lightboxAlt.value = alt;
}

function closeProductLightbox() {
    lightboxUrl.value = null;
}

function onKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        closeProductLightbox();
    }
}

onMounted(() => document.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown));

type DetailTabKey = 'informations' | 'lignes' | 'commission';
const activeDetailTab = ref<DetailTabKey>('informations');

function setActiveDetailTab(tab: DetailTabKey) {
    if (tab === 'commission' && !showCommissionSection.value) return;
    activeDetailTab.value = tab;
}

function onTabKeydown(event: KeyboardEvent, tab: DetailTabKey) {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const tabs: DetailTabKey[] = showCommissionSection.value
        ? ['informations', 'lignes', 'commission']
        : ['informations', 'lignes'];
    const index = tabs.indexOf(tab);
    const next =
        event.key === 'Home'
            ? 0
            : event.key === 'End'
              ? tabs.length - 1
              : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) %
                tabs.length;
    setActiveDetailTab(tabs[next]);
    nextTick(() =>
        document.getElementById(`logistique-tab-${tabs[next]}`)?.focus(),
    );
}

watch(showCommissionSection, (visible) => {
    if (!visible && activeDetailTab.value === 'commission') {
        activeDetailTab.value = 'informations';
    }
});

/** Date AAAA-MM-JJ de l'historique affichée JJ/MM/AAAA ; « — » si absente. */
function dateIso(valeur: string | null | undefined): string {
    if (!valeur) return '—';
    const [annee, mois, jour] = valeur.split('-');
    return `${jour}/${mois}/${annee}`;
}

function activiteDotClass(action: string): string {
    if (action === 'annule') return 'bg-amber-500';
    if (action === 'retour_enregistre' || action === 'retourne')
        return 'bg-orange-500';
    if (action === 'cloture') return 'bg-emerald-500';
    if (action === 'creation') return 'bg-blue-500';
    if (action === 'versement_effectue') return 'bg-purple-500';
    if (action === 'destination_changee') return 'bg-sky-500';
    if (action === 'reception_saisie_effacee') return 'bg-zinc-400';
    if (action === 'regularisation_decidee') return 'bg-emerald-500';
    if (action === 'regularisation_compensee') return 'bg-amber-500';
    if (action === 'surplus_arrivee_confirmee') return 'bg-emerald-500';
    return 'bg-primary';
}
</script>

<template>
    <Head :title="transfert.reference" />

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <header
            data-testid="logistique-mobile-header"
            class="fixed inset-x-0 top-0 z-20 grid grid-cols-[2.75rem_minmax(0,1fr)_2.75rem] items-center gap-2 border-b bg-background px-4 pt-[max(0.5rem,env(safe-area-inset-top))] pb-2 sm:hidden"
        >
            <Link
                :href="contexteHref"
                :aria-label="`Retour aux ${contexteLabel.toLowerCase()}`"
                class="flex size-11 items-center justify-center rounded-full text-muted-foreground hover:bg-muted"
                ><ArrowLeft class="size-5"
            /></Link>
            <div class="min-w-0 text-center">
                <h1 class="text-base font-semibold">Transfert</h1>
                <p
                    class="truncate text-xs text-muted-foreground"
                    :title="transfert.reference"
                >
                    {{ transfert.reference }}
                </p>
            </div>
            <DropdownMenu>
                <DropdownMenuTrigger as-child
                    ><Button
                        variant="ghost"
                        size="icon"
                        class="size-11"
                        aria-label="Actions du transfert"
                        ><MoreHorizontal class="size-5" /></Button
                ></DropdownMenuTrigger>
                <DropdownMenuContent
                    align="end"
                    class="max-w-[calc(100vw-2rem)]"
                >
                    <DropdownMenuItem
                        class="min-h-11 gap-2"
                        @select="showActivitesDialog = true"
                        ><History class="size-4" /> Historique ({{
                            activites.length
                        }})</DropdownMenuItem
                    >
                    <DropdownMenuItem
                        v-if="can_update && transfert.is_editable"
                        as-child
                        class="min-h-11 gap-2"
                        ><Link
                            :href="`/backoffice/logistique/${transfert.id}/editer`"
                            ><Pencil class="size-4" /> Modifier</Link
                        ></DropdownMenuItem
                    >
                    <DropdownMenuItem
                        v-if="can_organiser_transport"
                        class="min-h-11 gap-2"
                        @select="showTransportDialog = true"
                        ><Truck class="size-4" /> Modifier le
                        transport</DropdownMenuItem
                    >
                    <DropdownMenuItem
                        v-if="can_enregistrer_retour"
                        class="min-h-11 gap-2"
                        @select="showRetourDialog = true"
                        ><PackageMinus class="size-4" /> Enregistrer un
                        retour</DropdownMenuItem
                    >
                    <DropdownMenuItem
                        v-if="can_changer_destination"
                        class="min-h-11 gap-2"
                        @select="showChangerDestinationDialog = true"
                        ><Route class="size-4" /> Changer la
                        destination</DropdownMenuItem
                    >
                    <DropdownMenuItem
                        v-if="can_annuler"
                        class="min-h-11 gap-2 text-destructive focus:text-destructive"
                        :disabled="processing"
                        @select="
                            dialogErrors = [];
                            showAnnulationDialog = true;
                        "
                        ><XCircle class="size-4" /> Annuler le
                        transfert</DropdownMenuItem
                    >
                </DropdownMenuContent>
            </DropdownMenu>
        </header>
        <div
            class="logistique-detail min-w-0 space-y-4 px-4 pt-[calc(77px+env(safe-area-inset-top))] sm:space-y-5 sm:px-6 sm:py-6"
            :class="
                primaryActionLabel
                    ? 'pb-[calc(6rem+env(safe-area-inset-bottom))]'
                    : 'pb-[max(1rem,env(safe-area-inset-bottom))]'
            "
        >
            <header
                class="hidden flex-wrap items-start justify-between gap-3 sm:flex"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <Link
                        :href="contexteHref"
                        :aria-label="`Retour aux ${contexteLabel.toLowerCase()}`"
                        class="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground hover:bg-muted/80"
                        ><ArrowLeft class="size-4"
                    /></Link>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="text-xl font-bold tracking-tight">
                                {{ contexteLabel }}
                            </h1>
                            <StatusDot
                                :label="transfert.statut_label"
                                :dot-class="transfert.statut_dot_class"
                            />
                        </div>
                        <p class="mt-0.5 text-xs text-muted-foreground">
                            N° transfert : {{ transfert.reference }}
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        @click="showActivitesDialog = true"
                        ><History class="mr-1.5 size-3.5" /> Historique
                        <span
                            class="ml-1 rounded-full bg-muted px-1.5 py-0.5 text-[10px] font-medium tabular-nums"
                            >{{ activites.length }}</span
                        ></Button
                    >
                    <Button
                        v-if="can_update && transfert.is_editable"
                        variant="outline"
                        size="sm"
                        as-child
                        ><Link
                            :href="`/backoffice/logistique/${transfert.id}/editer`"
                            ><Pencil class="mr-1.5 size-3.5" /> Modifier</Link
                        ></Button
                    >
                    <Button
                        v-if="can_organiser_transport"
                        variant="outline"
                        size="sm"
                        data-testid="transport-bouton"
                        @click="showTransportDialog = true"
                        ><Truck class="mr-1.5 size-3.5" /> Modifier le
                        transport</Button
                    >
                    <Button
                        v-if="can_enregistrer_retour"
                        variant="outline"
                        size="sm"
                        @click="showRetourDialog = true"
                        ><PackageMinus class="mr-1.5 size-3.5" /> Enregistrer un
                        retour</Button
                    >
                    <Button
                        v-if="can_changer_destination"
                        variant="outline"
                        size="sm"
                        data-testid="changer-destination-bouton"
                        @click="showChangerDestinationDialog = true"
                        ><Route class="mr-1.5 size-3.5" /> Changer la
                        destination</Button
                    >
                    <Button
                        v-if="can_annuler"
                        variant="outline"
                        size="sm"
                        class="text-destructive"
                        :disabled="processing"
                        @click="
                            dialogErrors = [];
                            showAnnulationDialog = true;
                        "
                        ><XCircle class="mr-1.5 size-3.5" /> Annuler</Button
                    >
                    <div id="logistique-desktop-action" />
                </div>
            </header>
            <div
                class="flex items-center justify-between gap-3 text-sm sm:hidden"
            >
                <span class="text-muted-foreground">État du transfert</span
                ><StatusDot
                    :label="transfert.statut_label"
                    :dot-class="transfert.statut_dot_class"
                />
            </div>

            <!-- Progression -->
            <section
                aria-label="Suivi du transfert"
                class="min-w-0 rounded-xl border bg-card p-4 shadow-sm sm:px-6"
            >
                <div
                    v-if="!transfert.is_annule && !transfert.is_retourne"
                    class="mb-3 flex items-center justify-between gap-2 sm:hidden"
                >
                    <h2 class="text-sm font-semibold">Suivi du transfert</h2>
                    <span class="text-xs text-muted-foreground tabular-nums"
                        >{{ currentStepIdx + 1 }} / {{ STEPS.length }}</span
                    >
                </div>
                <!-- Annulé -->
                <div
                    v-if="transfert.is_annule"
                    class="flex items-center gap-2 text-red-600 dark:text-red-400"
                >
                    <XCircle class="h-5 w-5" />
                    <span class="font-semibold"
                        >Ce transfert a été annulé.</span
                    >
                </div>

                <!-- Retourné : toute la marchandise est revenue au site source (ADR 0029) -->
                <div
                    v-else-if="transfert.is_retourne"
                    class="flex items-center gap-2 text-orange-600 dark:text-orange-400"
                >
                    <PackageMinus class="h-5 w-5" />
                    <span class="font-semibold"
                        >Toute la marchandise est revenue au site source
                        <template v-if="transfert.site_source_nom"
                            >({{ transfert.site_source_nom }})</template
                        >
                        : le transfert est retourné.</span
                    >
                </div>

                <!-- Progression normale -->
                <div
                    v-else
                    ref="stepScroller"
                    data-testid="logistique-jalons"
                    tabindex="0"
                    aria-label="Jalons du transfert, défilement horizontal"
                    class="relative min-w-0 snap-x snap-mandatory overflow-x-auto overscroll-x-contain pb-1 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:overflow-visible"
                >
                    <ol class="flex min-w-max items-center py-1 sm:min-w-0">
                        <template v-for="(step, idx) in STEPS" :key="step.key">
                            <!-- Étape -->
                            <li
                                class="flex w-[88px] shrink-0 snap-center flex-col items-center sm:w-20"
                                :data-step-index="idx"
                                :aria-current="
                                    idx === currentStepIdx ? 'step' : undefined
                                "
                            >
                                <div
                                    :data-testid="`stepper-step-${step.key}`"
                                    :class="[
                                        'flex h-9 w-9 items-center justify-center rounded-full transition-all',
                                        stepState(idx) === 'done'
                                            ? 'bg-emerald-500 text-white shadow-sm'
                                            : '',
                                        stepState(idx) === 'current'
                                            ? 'bg-blue-600 text-white shadow-md ring-4 ring-blue-100 dark:ring-blue-900/50'
                                            : '',
                                        stepState(idx) === 'future'
                                            ? 'bg-muted text-muted-foreground'
                                            : '',
                                    ]"
                                >
                                    <component
                                        :is="step.icon"
                                        class="h-4 w-4"
                                    />
                                </div>
                                <span
                                    :class="[
                                        'mt-1.5 text-center text-[11px] leading-tight font-medium',
                                        stepState(idx) === 'current'
                                            ? 'text-blue-600 dark:text-blue-400'
                                            : '',
                                        stepState(idx) === 'done'
                                            ? 'text-emerald-600 dark:text-emerald-400'
                                            : '',
                                        stepState(idx) === 'future'
                                            ? 'text-muted-foreground'
                                            : '',
                                    ]"
                                >
                                    {{ step.shortLabel }}
                                </span>
                            </li>
                            <!-- Connecteur -->
                            <li
                                aria-hidden="true"
                                v-if="idx < STEPS.length - 1"
                                :class="[
                                    'mb-5 h-0.5 w-5 shrink-0 transition-all sm:w-auto sm:flex-1',
                                    connectorIsActive(idx)
                                        ? 'bg-emerald-400'
                                        : 'bg-border',
                                ]"
                            />
                        </template>
                    </ol>
                </div>
                <p
                    v-if="!transfert.is_annule"
                    class="mt-2 text-xs text-muted-foreground sm:hidden"
                >
                    Balayez pour voir les étapes
                </p>
            </section>

            <!-- Navigation par onglets ──────────────────────────────────────── -->
            <div
                role="tablist"
                aria-label="Détails du transfert"
                class="flex min-w-0 overflow-x-auto border-b"
            >
                <button
                    class="min-h-11 shrink-0 px-4 py-2 text-sm font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :class="
                        activeDetailTab === 'informations'
                            ? 'border-b-2 border-primary text-primary'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    id="logistique-tab-informations"
                    role="tab"
                    :aria-selected="activeDetailTab === 'informations'"
                    aria-controls="logistique-detail-panel"
                    :tabindex="activeDetailTab === 'informations' ? 0 : -1"
                    @keydown="onTabKeydown($event, 'informations')"
                    @click="setActiveDetailTab('informations')"
                >
                    Informations
                </button>
                <button
                    class="min-h-11 shrink-0 px-4 py-2 text-sm font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :class="
                        activeDetailTab === 'lignes'
                            ? 'border-b-2 border-primary text-primary'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    id="logistique-tab-lignes"
                    role="tab"
                    :aria-selected="activeDetailTab === 'lignes'"
                    aria-controls="logistique-detail-panel"
                    :tabindex="activeDetailTab === 'lignes' ? 0 : -1"
                    @keydown="onTabKeydown($event, 'lignes')"
                    @click="setActiveDetailTab('lignes')"
                >
                    <span class="sm:hidden">Produits</span
                    ><span class="hidden sm:inline">Lignes produits</span>
                </button>
                <button
                    class="min-h-11 shrink-0 px-4 py-2 text-sm font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :class="[
                        activeDetailTab === 'commission'
                            ? 'border-b-2 border-primary text-primary'
                            : 'text-muted-foreground hover:text-foreground',
                        !showCommissionSection
                            ? 'cursor-not-allowed opacity-40'
                            : '',
                    ]"
                    :disabled="!showCommissionSection"
                    id="logistique-tab-commission"
                    role="tab"
                    :aria-selected="activeDetailTab === 'commission'"
                    aria-controls="logistique-detail-panel"
                    :tabindex="activeDetailTab === 'commission' ? 0 : -1"
                    @keydown="onTabKeydown($event, 'commission')"
                    @click="setActiveDetailTab('commission')"
                >
                    <span class="sm:hidden">Commission</span
                    ><span class="hidden sm:inline">Commission logistique</span>
                </button>
            </div>

            <div
                id="logistique-detail-panel"
                role="tabpanel"
                :aria-labelledby="`logistique-tab-${activeDetailTab}`"
                class="min-w-0 space-y-4"
            >
                <!-- Colonne gauche : Informations ────────────────────────────── -->
                <div
                    v-if="activeDetailTab === 'informations'"
                    class="min-w-0 space-y-4 rounded-xl border bg-card p-4 [overflow-wrap:anywhere] shadow-sm sm:p-5"
                >
                    <h2
                        class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Informations
                    </h2>

                    <!-- Trajet -->
                    <div
                        class="flex min-w-0 flex-wrap items-center gap-2 rounded-lg bg-muted/40 px-3 py-2.5"
                    >
                        <MapPin
                            class="h-4 w-4 shrink-0 text-muted-foreground"
                        />
                        <span class="min-w-0 text-sm font-medium break-words">{{
                            transfert.site_source_nom ?? '—'
                        }}</span>
                        <ChevronRight
                            class="h-4 w-4 shrink-0 text-muted-foreground"
                        />
                        <span class="min-w-0 text-sm font-medium break-words">{{
                            transfert.site_destination_nom ?? '—'
                        }}</span>
                    </div>

                    <div
                        class="grid min-w-0 grid-cols-2 gap-4 text-sm [&_p]:break-words [&>div]:min-w-0"
                    >
                        <div>
                            <p class="text-xs text-muted-foreground">
                                {{
                                    transfert.mode_transport === 'autre'
                                        ? transfert.mode_transport_label
                                        : 'Véhicule'
                                }}
                            </p>
                            <p class="mt-0.5 font-medium">
                                {{ transfert.vehicule_nom ?? 'À définir' }}
                            </p>
                            <p
                                v-if="transfert.transporteur_telephone"
                                class="text-xs text-muted-foreground"
                            >
                                Tél. : {{ transfert.transporteur_telephone }}
                            </p>
                            <p
                                v-if="transfert.transport_reference"
                                class="text-xs text-muted-foreground"
                            >
                                Réf. : {{ transfert.transport_reference }}
                            </p>
                            <p
                                v-if="transfert.immatriculation"
                                class="font-mono text-xs text-muted-foreground"
                            >
                                {{ transfert.immatriculation }}
                            </p>
                        </div>
                        <div>
                            <p class="text-xs text-muted-foreground">Équipe</p>
                            <p class="mt-0.5 font-medium">
                                {{ transfert.equipe_nom ?? '—' }}
                            </p>
                        </div>
                        <div>
                            <p class="text-xs text-muted-foreground">
                                Départ prévu
                            </p>
                            <p class="mt-0.5 font-medium">
                                {{ transfert.date_depart_prevue ?? '—' }}
                            </p>
                            <p
                                v-if="transfert.date_depart_reelle"
                                class="text-xs text-emerald-600 dark:text-emerald-400"
                            >
                                Réel : {{ transfert.date_depart_reelle }}
                            </p>
                        </div>
                        <div>
                            <p class="text-xs text-muted-foreground">
                                Arrivée prévue
                            </p>
                            <p class="mt-0.5 font-medium">
                                {{ transfert.date_arrivee_prevue ?? '—' }}
                            </p>
                            <p
                                v-if="transfert.date_arrivee_reelle"
                                class="text-xs text-emerald-600 dark:text-emerald-400"
                            >
                                Réelle : {{ transfert.date_arrivee_reelle }}
                            </p>
                        </div>
                    </div>

                    <div
                        v-if="transfert.notes"
                        class="rounded-lg bg-muted/30 px-3 py-2 text-sm text-muted-foreground"
                    >
                        {{ transfert.notes }}
                    </div>

                    <div v-if="transfert.controle_charge">
                        <p class="mb-1 text-xs text-muted-foreground">
                            {{
                                chargeFigee
                                    ? 'Charge du véhicule au départ'
                                    : 'Charge prévue du véhicule'
                            }}
                        </p>
                        <ControleCharge :controle="transfert.controle_charge" />
                    </div>
                </div>

                <!-- Colonne droite : Lignes produits ─────────────────────────── -->
                <div
                    v-if="activeDetailTab !== 'informations'"
                    class="space-y-4"
                >
                    <div
                        v-if="activeDetailTab === 'lignes'"
                        class="overflow-hidden rounded-xl border bg-card shadow-sm"
                    >
                        <div
                            class="flex items-center justify-between border-b px-5 py-3.5"
                        >
                            <h2
                                class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                Lignes produits
                            </h2>
                            <span class="text-xs text-muted-foreground"
                                >{{ transfert.lignes.length }} article(s)</span
                            >
                        </div>

                        <table data-mobile-cards class="w-full text-sm">
                            <thead>
                                <tr
                                    class="border-b bg-muted/30 text-xs text-muted-foreground"
                                >
                                    <th
                                        class="px-4 py-2.5 text-left font-medium"
                                    >
                                        Produit
                                    </th>
                                    <th
                                        class="px-4 py-2.5 text-center font-medium"
                                    >
                                        Demandé
                                    </th>
                                    <th
                                        v-if="
                                            [
                                                'transit',
                                                'reception',
                                                'cloture',
                                                'retourne',
                                            ].includes(transfert.statut)
                                        "
                                        class="px-4 py-2.5 text-center font-medium"
                                    >
                                        Chargé
                                    </th>
                                    <th
                                        v-if="aDesRetours"
                                        class="px-4 py-2.5 text-center font-medium"
                                    >
                                        Retourné
                                    </th>
                                    <th
                                        v-if="
                                            ['reception', 'cloture'].includes(
                                                transfert.statut,
                                            )
                                        "
                                        class="px-4 py-2.5 text-center font-medium"
                                    >
                                        Reçu
                                    </th>
                                    <th
                                        v-if="
                                            ['reception', 'cloture'].includes(
                                                transfert.statut,
                                            )
                                        "
                                        class="px-4 py-2.5 text-left font-medium"
                                    >
                                        Écart
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr
                                    v-for="ligne in transfert.lignes"
                                    :key="ligne.id"
                                    class="hover:bg-muted/10"
                                >
                                    <td data-label="Produit" class="px-4 py-3">
                                        <div class="flex items-center gap-3">
                                            <button
                                                type="button"
                                                :disabled="
                                                    !ligne.produit_image_url
                                                "
                                                :aria-label="`Voir la photo de ${ligne.produit_nom}`"
                                                class="h-11 w-11 shrink-0 overflow-hidden rounded-lg border bg-muted"
                                                :class="
                                                    ligne.produit_image_url
                                                        ? 'cursor-zoom-in'
                                                        : ''
                                                "
                                                @click="
                                                    ligne.produit_image_url &&
                                                    openProductLightbox(
                                                        ligne.produit_image_url,
                                                        ligne.produit_nom,
                                                    )
                                                "
                                            >
                                                <img
                                                    v-if="
                                                        ligne.produit_image_url
                                                    "
                                                    :src="
                                                        ligne.produit_image_url
                                                    "
                                                    :alt="ligne.produit_nom"
                                                    class="h-full w-full object-cover"
                                                />
                                                <div
                                                    v-else
                                                    class="flex h-full w-full items-center justify-center"
                                                >
                                                    <Package
                                                        class="h-5 w-5 text-muted-foreground/40"
                                                    />
                                                </div>
                                            </button>
                                            <div class="min-w-0">
                                                <p class="font-medium">
                                                    {{ ligne.produit_nom }}
                                                </p>
                                                <p
                                                    class="font-mono text-xs text-muted-foreground"
                                                >
                                                    {{
                                                        ligne.produit_code ??
                                                        '—'
                                                    }}
                                                </p>
                                            </div>
                                        </div>
                                    </td>
                                    <td
                                        data-label="Demandé"
                                        class="px-4 py-3 text-center tabular-nums"
                                    >
                                        {{ ligne.quantite_demandee }}
                                    </td>
                                    <td
                                        data-label="Chargé"
                                        v-if="
                                            [
                                                'transit',
                                                'reception',
                                                'cloture',
                                                'retourne',
                                            ].includes(transfert.statut)
                                        "
                                        class="px-4 py-3 text-center tabular-nums"
                                    >
                                        {{ ligne.quantite_chargee ?? '—' }}
                                    </td>
                                    <td
                                        data-label="Retourné"
                                        v-if="aDesRetours"
                                        class="px-4 py-3 text-center text-orange-600 tabular-nums dark:text-orange-400"
                                    >
                                        {{ ligne.quantite_retournee }}
                                    </td>
                                    <td
                                        data-label="Reçu"
                                        v-if="
                                            ['reception', 'cloture'].includes(
                                                transfert.statut,
                                            )
                                        "
                                        class="px-4 py-3 text-center tabular-nums"
                                    >
                                        {{ ligne.quantite_recue ?? '—' }}
                                    </td>
                                    <td
                                        data-label="Écart"
                                        v-if="
                                            ['reception', 'cloture'].includes(
                                                transfert.statut,
                                            )
                                        "
                                        class="px-4 py-3"
                                    >
                                        <div
                                            v-if="ligne.ecart_type"
                                            class="flex items-center gap-1.5"
                                        >
                                            <StatusDot
                                                :label="ligne.ecart_label"
                                                :dot-class="
                                                    ligne.ecart_dot_class
                                                "
                                                class="text-xs"
                                            />
                                            <span
                                                v-if="
                                                    ligne.ecart &&
                                                    ligne.ecart !== 0
                                                "
                                                class="text-xs text-muted-foreground tabular-nums"
                                            >
                                                ({{ ligne.ecart > 0 ? '+' : ''
                                                }}{{ ligne.ecart }})
                                            </span>
                                        </div>
                                        <span
                                            v-else
                                            class="text-muted-foreground"
                                            >—</span
                                        >
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Retours au site source (ADR 0029) -->
                    <div
                        v-if="
                            activeDetailTab === 'lignes' &&
                            transfert.retours.length
                        "
                        data-testid="logistique-retours"
                        class="overflow-hidden rounded-xl border bg-card shadow-sm"
                    >
                        <div
                            class="flex items-center justify-between border-b px-5 py-3.5"
                        >
                            <h2
                                class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                Retours au site source
                            </h2>
                            <span class="text-xs text-muted-foreground"
                                >{{ transfert.retours.length }} retour(s)</span
                            >
                        </div>
                        <ul class="divide-y">
                            <li
                                v-for="retour in transfert.retours"
                                :key="retour.id"
                                class="space-y-1.5 px-5 py-3 text-sm"
                            >
                                <div
                                    class="flex flex-wrap items-center justify-between gap-2"
                                >
                                    <span class="font-medium"
                                        >{{ retour.motif_label }}
                                        <span
                                            v-if="retour.retour_total"
                                            class="ml-1 text-xs font-normal text-orange-600 dark:text-orange-400"
                                            >— retour total</span
                                        ></span
                                    >
                                    <span
                                        class="text-xs text-muted-foreground tabular-nums"
                                        >{{ retour.created_at }}</span
                                    >
                                </div>
                                <p class="text-xs text-muted-foreground">
                                    {{ retour.quantite_totale }} unité(s)
                                    réintégrée(s)
                                    <template v-if="retour.site_nom"
                                        >à {{ retour.site_nom }}</template
                                    >
                                    <template v-if="retour.auteur_nom">
                                        · par {{ retour.auteur_nom }}</template
                                    >
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    <span
                                        v-for="(l, i) in retour.lignes"
                                        :key="l.transfert_ligne_id"
                                        >{{ i > 0 ? ' · ' : ''
                                        }}{{ l.libelle ?? 'Produit' }} :
                                        {{ l.quantite }}</span
                                    >
                                </p>
                                <p
                                    v-if="retour.commentaire"
                                    class="text-xs italic"
                                >
                                    « {{ retour.commentaire }} »
                                </p>
                            </li>
                        </ul>
                    </div>

                    <!-- Écarts à régulariser, décisions et compensations (ADR 0081) -->
                    <EcartsARegulariser
                        v-if="
                            activeDetailTab === 'lignes' &&
                            regularisations.parts.length
                        "
                        :transfert-id="transfert.id"
                        :regularisations="regularisations"
                        :site-source-nom="transfert.site_source_nom"
                        :site-destination-nom="transfert.site_destination_nom"
                    />

                    <!-- ══ Commission logistique ═══════════════════════════════════════ -->
                    <div
                        v-if="
                            activeDetailTab === 'commission' &&
                            showCommissionSection
                        "
                        class="overflow-hidden rounded-xl border bg-card shadow-sm"
                    >
                        <div
                            class="flex items-center justify-between border-b px-5 py-3.5"
                        >
                            <h2
                                class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                Commission logistique
                            </h2>
                        </div>

                        <!-- ── Panneau validation admin (avant décision) ──── -->
                        <div
                            v-if="
                                !transfert.commission_attendue &&
                                !transfert.commission &&
                                !transfert.commission_generique_genere
                            "
                            class="px-5 py-8 text-center text-sm text-muted-foreground"
                            data-testid="sans-commission"
                        >
                            {{
                                transfert.mode_transport === 'autre'
                                    ? 'Aucune commission : transport hors flotte.'
                                    : 'Aucune commission : le transfert ne contient aucun produit fabriqué.'
                            }}
                        </div>
                        <div
                            v-else-if="
                                (transfert.statut === 'reception' ||
                                    transfert.statut === 'cloture') &&
                                !transfert.commission
                            "
                        >
                            <!-- Moteur générique : commission déjà générée (n'est jamais écrite
                            dans transfert.commission, cf. TypeScript ci-dessus) — sans ce bloc,
                            cet onglet affichait "en attente" indéfiniment même après succès. -->
                            <div
                                v-if="transfert.commission_generique_genere"
                                class="m-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 dark:border-emerald-800 dark:bg-emerald-950/30"
                            >
                                <div
                                    class="flex items-center gap-2 text-emerald-700 dark:text-emerald-400"
                                >
                                    <CheckCircle2 class="h-4 w-4 shrink-0" />
                                    <span class="text-sm font-semibold"
                                        >Commission générée</span
                                    >
                                </div>
                                <p
                                    class="mt-1 text-xs text-emerald-700 dark:text-emerald-400"
                                >
                                    {{
                                        formatGNF(
                                            transfert.commission_generique_montant_total,
                                        )
                                    }}
                                    au total (tous bénéficiaires), selon le
                                    barème configuré (Paramètres > Commissions >
                                    Transferts logistiques).
                                </p>

                                <!-- Détail par livreur (moteur générique) -->
                                <div
                                    v-if="livreurPartsGeneriques.length > 0"
                                    class="mt-3 overflow-hidden rounded-xl border bg-card shadow-sm"
                                >
                                    <div
                                        class="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2.5"
                                    >
                                        <h3
                                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                        >
                                            Détail par livreur
                                        </h3>
                                        <p
                                            class="text-xs text-muted-foreground"
                                        >
                                            Part livreurs (total) :
                                            <span
                                                class="font-semibold text-foreground"
                                                >{{
                                                    formatGNF(
                                                        livreurGeneriqueTotal,
                                                    )
                                                }}</span
                                            >
                                        </p>
                                    </div>
                                    <div class="overflow-x-auto">
                                        <table
                                            data-mobile-cards
                                            class="w-full text-sm"
                                        >
                                            <thead>
                                                <tr
                                                    class="border-b bg-muted/40"
                                                >
                                                    <th
                                                        class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                                    >
                                                        Livreur
                                                    </th>
                                                    <th
                                                        class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                                                    >
                                                        Part unitaire
                                                    </th>
                                                    <th
                                                        class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                                                    >
                                                        Montant total gagné
                                                    </th>
                                                    <th
                                                        class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                                    >
                                                        Statut
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y">
                                                <tr
                                                    v-for="livreurPart in livreurPartsGeneriques"
                                                    :key="livreurPart.id"
                                                    class="transition-colors hover:bg-muted/10"
                                                >
                                                    <td
                                                        data-label="Livreur"
                                                        class="px-4 py-2.5 font-medium"
                                                    >
                                                        {{ livreurPart.nom }}
                                                    </td>
                                                    <td
                                                        data-label="Part unitaire"
                                                        class="px-4 py-2.5 text-right text-muted-foreground tabular-nums"
                                                    >
                                                        {{
                                                            formatGNF(
                                                                livreurPart.montant_unitaire,
                                                            )
                                                        }}
                                                    </td>
                                                    <td
                                                        data-label="Montant total gagné"
                                                        class="px-4 py-2.5 text-right font-semibold tabular-nums"
                                                    >
                                                        {{
                                                            formatGNF(
                                                                livreurPart.montant,
                                                            )
                                                        }}
                                                    </td>
                                                    <td
                                                        data-label="Statut"
                                                        class="px-4 py-2.5"
                                                    >
                                                        <StatusDot
                                                            :dot-class="
                                                                livreurPart.statut_dot_class
                                                            "
                                                            :label="
                                                                livreurPart.statut_label
                                                            "
                                                            class="text-xs text-muted-foreground"
                                                        />
                                                    </td>
                                                </tr>
                                            </tbody>
                                            <tfoot>
                                                <tr
                                                    class="border-t-2 bg-muted/20 text-sm font-semibold"
                                                >
                                                    <td
                                                        colspan="2"
                                                        class="px-4 py-2 text-xs font-bold text-muted-foreground uppercase"
                                                    >
                                                        Total
                                                    </td>
                                                    <td
                                                        class="px-4 py-2 text-right tabular-nums"
                                                    >
                                                        {{
                                                            formatGNF(
                                                                livreurGeneriqueTotal,
                                                            )
                                                        }}
                                                    </td>
                                                    <td />
                                                </tr>
                                            </tfoot>
                                        </table>
                                    </div>
                                </div>
                                <div
                                    v-else
                                    class="mt-3 rounded-lg border border-dashed px-4 py-3 text-xs text-muted-foreground"
                                >
                                    Aucune commission livreur applicable à ce
                                    transfert. Le détail complet (propriétaire,
                                    site, consultant) reste disponible dans
                                    Comptabilité > Commissions (filtre Processus
                                    = "Transferts logistiques").
                                </div>
                            </div>

                            <!-- Refus -->
                            <div
                                v-else-if="
                                    transfert.validation_reception === 'refus'
                                "
                                class="m-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-950/30"
                            >
                                <div
                                    class="flex items-center gap-2 text-red-700 dark:text-red-400"
                                >
                                    <ShieldX class="h-4 w-4 shrink-0" />
                                    <span class="text-sm font-semibold"
                                        >Réception refusée</span
                                    >
                                </div>
                                <p
                                    class="mt-1 text-xs text-red-600 dark:text-red-400"
                                >
                                    Par {{ transfert.validated_by_nom }} le
                                    {{ transfert.validated_at }}
                                </p>
                                <p
                                    v-if="transfert.validation_motif"
                                    class="mt-2 text-sm text-red-700 dark:text-red-300"
                                >
                                    Motif : {{ transfert.validation_motif }}
                                </p>
                                <p
                                    v-if="can_valider_reception_admin"
                                    class="mt-2 text-xs text-muted-foreground"
                                >
                                    Vous pouvez cliquer sur "Approuver la
                                    réception" pour valider et générer la
                                    commission.
                                </p>
                            </div>

                            <!-- En attente -->
                            <div
                                v-else
                                class="px-5 py-8 text-center text-sm text-muted-foreground"
                            >
                                <ShieldCheck
                                    class="mx-auto mb-2 h-8 w-8 opacity-30"
                                />
                                <p class="font-medium">
                                    En attente de validation admin
                                </p>
                                <p class="mt-1 text-xs">
                                    Un administrateur doit approuver cette
                                    réception pour que la commission soit
                                    générée automatiquement selon le barème
                                    configuré (Paramètres > Commissions).
                                </p>
                            </div>
                        </div>

                        <!-- Pas encore de commission (étapes avant réception) -->
                        <div
                            v-else-if="!transfert.commission"
                            class="px-5 py-8 text-center text-sm text-muted-foreground"
                        >
                            <ShieldCheck
                                class="mx-auto mb-2 h-8 w-8 opacity-30"
                            />
                            <p class="font-medium">
                                Commission pas encore générée
                            </p>
                            <p class="mt-1 text-xs">
                                La commission sera calculée automatiquement à la
                                réception du transfert.
                            </p>
                        </div>

                        <!-- Commission existante -->
                        <div v-else class="space-y-4 px-5 py-4">
                            <!-- Synthese style commission vente -->
                            <div
                                class="rounded-xl border bg-card p-5 shadow-sm"
                            >
                                <div
                                    class="flex flex-wrap items-center justify-between gap-4"
                                >
                                    <div>
                                        <p
                                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                        >
                                            Total commission
                                        </p>
                                        <p
                                            class="mt-1 text-2xl font-bold tabular-nums"
                                        >
                                            {{
                                                formatGNF(
                                                    transfert.commission
                                                        .montant_total,
                                                )
                                            }}
                                        </p>
                                    </div>
                                    <div class="text-right">
                                        <p
                                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                        >
                                            Part livreurs (total)
                                        </p>
                                        <p
                                            class="mt-1 text-2xl font-bold tabular-nums"
                                        >
                                            {{ formatGNF(partLivreurTotal) }}
                                        </p>
                                    </div>
                                </div>
                                <div class="mt-4 border-t pt-4">
                                    <StatusDot
                                        :label="
                                            transfert.commission.statut_label
                                        "
                                        :dot-class="
                                            transfert.commission
                                                .statut_dot_class
                                        "
                                        class="text-sm font-medium"
                                    />
                                </div>
                            </div>

                            <div
                                class="overflow-hidden rounded-xl border bg-card shadow-sm"
                            >
                                <div class="overflow-x-auto">
                                    <table
                                        data-mobile-cards
                                        class="w-full text-sm"
                                    >
                                        <thead>
                                            <tr class="border-b bg-muted/40">
                                                <th
                                                    class="px-4 py-3 text-left font-medium text-muted-foreground"
                                                >
                                                    Livreur
                                                </th>
                                                <th
                                                    class="px-4 py-3 text-right font-medium text-muted-foreground"
                                                >
                                                    Taux
                                                </th>
                                                <th
                                                    class="px-4 py-3 text-right font-medium text-muted-foreground"
                                                >
                                                    Montant
                                                </th>
                                                <th
                                                    class="px-4 py-3 text-left font-medium text-muted-foreground"
                                                >
                                                    Statut
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y">
                                            <tr
                                                v-for="part in livreurParts"
                                                :key="part.id"
                                                class="transition-colors hover:bg-muted/10"
                                            >
                                                <td
                                                    data-label="Livreur"
                                                    class="px-4 py-3 font-medium"
                                                >
                                                    {{ part.beneficiaire_nom }}
                                                </td>
                                                <td
                                                    data-label="Taux"
                                                    class="px-4 py-3 text-right text-muted-foreground tabular-nums"
                                                >
                                                    {{ part.taux_commission }}%
                                                </td>
                                                <td
                                                    data-label="Montant"
                                                    class="px-4 py-3 text-right font-semibold tabular-nums"
                                                >
                                                    {{
                                                        formatGNF(
                                                            part.montant_net,
                                                        )
                                                    }}
                                                </td>
                                                <td
                                                    data-label="Statut"
                                                    class="px-4 py-3"
                                                >
                                                    <StatusDot
                                                        :label="
                                                            part.statut_label
                                                        "
                                                        :dot-class="
                                                            part.statut_dot_class
                                                        "
                                                        class="text-xs text-muted-foreground"
                                                    />
                                                </td>
                                            </tr>
                                        </tbody>
                                        <tfoot>
                                            <tr
                                                class="border-t-2 bg-muted/20 text-sm font-semibold"
                                            >
                                                <td
                                                    colspan="2"
                                                    class="px-4 py-2.5 text-xs font-bold text-muted-foreground uppercase"
                                                >
                                                    Total
                                                </td>
                                                <td
                                                    class="px-4 py-2.5 text-right tabular-nums"
                                                >
                                                    {{
                                                        formatGNF(
                                                            livreurTotals.net,
                                                        )
                                                    }}
                                                </td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div
                        v-if="
                            activeDetailTab === 'commission' &&
                            !showCommissionSection
                        "
                        class="rounded-xl border bg-card px-5 py-8 text-center text-sm text-muted-foreground shadow-sm"
                    >
                        La commission logistique sera disponible après la
                        réception du transfert.
                    </div>
                </div>
            </div>
        </div>

        <div
            id="logistique-mobile-action"
            v-show="!!primaryActionLabel"
            data-testid="logistique-primary-bar"
            class="fixed inset-x-0 bottom-0 z-20 border-t bg-background/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur-sm sm:hidden"
        />
        <Teleport
            defer
            :to="
                isMobile
                    ? '#logistique-mobile-action'
                    : '#logistique-desktop-action'
            "
        >
            <Button
                v-if="primaryActionLabel"
                data-testid="logistique-primary-action"
                class="h-12 w-full sm:h-8 sm:w-auto"
                :disabled="processing || validationProcessing"
                @click="
                    approvalAction
                        ? (showValidationCommissionDialog = true)
                        : onMainAction()
                "
                ><ArrowRight class="mr-2 size-4" />{{
                    primaryActionLabel
                }}</Button
            >
        </Teleport>
        <Dialog
            v-model:visible="showAnnulationDialog"
            modal
            header="Annuler le transfert ?"
            class="logistique-dialog"
            :style="{ width: 'min(440px, 94vw)' }"
            :draggable="false"
        >
            <p class="text-sm text-muted-foreground">
                Confirmez l'annulation du transfert {{ transfert.reference }}.
            </p>
            <p
                v-for="error in dialogErrors"
                :key="error"
                class="mt-2 text-sm text-destructive"
            >
                {{ error }}
            </p>
            <template #footer
                ><Button
                    variant="outline"
                    :disabled="processing"
                    @click="showAnnulationDialog = false"
                    >Conserver le transfert</Button
                ><Button
                    variant="destructive"
                    :disabled="processing"
                    @click="annulerTransfert"
                    >{{
                        processing ? 'Annulation…' : 'Confirmer l’annulation'
                    }}</Button
                ></template
            >
        </Dialog>

        <!-- ══ Dialog : Versements d'un bénéficiaire de la commission ═════════ -->
        <Dialog
            class="logistique-dialog"
            v-model:visible="showHistoriqueDialog"
            modal
            :dismissable-mask="true"
            :header="`Historique — ${historiquePart?.beneficiaire_nom ?? ''}`"
            :style="{ width: 'min(760px, 96vw)' }"
        >
            <div
                v-if="historiquePart?.versements.length"
                class="overflow-x-auto"
            >
                <table data-mobile-cards class="w-full text-sm">
                    <thead>
                        <tr class="border-b bg-muted/40">
                            <th
                                class="px-3 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                Date versement
                            </th>
                            <th
                                class="px-3 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                Mode
                            </th>
                            <th
                                class="px-3 py-2.5 text-right font-medium text-muted-foreground"
                            >
                                Montant
                            </th>
                            <th
                                class="px-3 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                Note
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="versement in historiquePart.versements"
                            :key="versement.id"
                        >
                            <td
                                data-label="Date versement"
                                class="px-3 py-2.5 tabular-nums"
                            >
                                {{ versement.date_versement }}
                            </td>
                            <td
                                data-label="Mode"
                                class="px-3 py-2.5 text-muted-foreground"
                            >
                                {{
                                    formatModePaiement(versement.mode_paiement)
                                }}
                            </td>
                            <td
                                data-label="Montant"
                                class="px-3 py-2.5 text-right font-semibold tabular-nums"
                            >
                                {{ formatGNF(versement.montant) }}
                            </td>
                            <td
                                data-label="Note"
                                class="px-3 py-2.5 text-muted-foreground"
                            >
                                {{ versement.note || '—' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="py-3 text-sm text-muted-foreground">
                Aucun versement enregistre pour ce beneficiaire.
            </p>
        </Dialog>

        <!-- ══ Dialog : Valider le chargement ═════════════════════════════════ -->
        <ChargementDialog
            v-model:visible="showChargementDialog"
            :transfert-id="transfert.id"
            :lignes="transfert.lignes"
            :motifs-ecart="motifs_ecart"
        />

        <!-- ══ Dialog : Retour au site source (ADR 0029) ══════════════════════ -->
        <RetourTransfertDialog
            v-if="can_enregistrer_retour"
            v-model:visible="showRetourDialog"
            :transfert-id="transfert.id"
            :statut="transfert.statut"
            :site-source-nom="transfert.site_source_nom"
            :lignes="transfert.lignes"
            :motifs="motifs_retour"
        />

        <ChangerDestinationDialog
            v-if="can_changer_destination && transfert.site_destination_id"
            v-model:visible="showChangerDestinationDialog"
            :transfert-id="transfert.id"
            :reference="transfert.reference"
            :site-source-nom="transfert.site_source_nom"
            :destination-actuelle-id="transfert.site_destination_id"
            :destination-actuelle-nom="transfert.site_destination_nom"
            :date-arrivee-prevue="transfert.date_arrivee_prevue"
            :date-du-jour="date_du_jour"
            :destinations="destinations_possibles"
            :motifs="motifs_changement_destination"
        />

        <!-- ══ Dialog : Transport (ADR 0084, TRL-007) ═════════════════════════ -->
        <TransportDialog
            v-if="can_organiser_transport"
            v-model:visible="showTransportDialog"
            :transfert-id="transfert.id"
            :transport="transportActuel"
            :modes="modes_transport"
            :vehicules="vehicules_possibles"
        />

        <!-- ══ Dialog : Valider la réception ══════════════════════════════════ -->
        <ReceptionDialog
            v-model:visible="showReceptionDialog"
            :transfert-id="transfert.id"
            :destination-attendue-id="transfert.site_destination_id"
            :lignes="transfert.lignes"
            :motifs-ecart="motifs_ecart"
            :traitements-surplus="traitements_surplus"
        />

        <!-- ══ Dialog : Approuver la réception (validation admin, génère la
        commission automatiquement en cas d'accord) ══════════════ -->
        <Dialog
            class="logistique-dialog"
            v-model:visible="showValidationCommissionDialog"
            modal
            header="Approuver la réception"
            :style="{ width: 'min(700px, 94vw)' }"
            :draggable="false"
        >
            <!-- Erreurs -->
            <div
                v-if="validationErrors.length"
                class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-950"
            >
                <p
                    v-for="err in validationErrors"
                    :key="err"
                    class="text-sm text-red-700 dark:text-red-400"
                >
                    {{ err }}
                </p>
            </div>

            <!-- Tableau des lignes reçues (toujours visible) -->
            <table data-mobile-cards class="w-full text-sm">
                <thead>
                    <tr class="border-b text-xs text-muted-foreground">
                        <th class="pb-2 text-left font-medium">Produit</th>
                        <th class="pb-2 text-center font-medium">Chargé</th>
                        <th class="pb-2 text-center font-medium">Reçu</th>
                        <th class="px-2 pb-2 text-left font-medium">Écart</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="l in transfert.lignes"
                        :key="l.id"
                        class="align-middle"
                    >
                        <td data-label="Produit" class="py-2.5 font-medium">
                            {{ l.produit_nom }}
                        </td>
                        <td
                            data-label="Chargé"
                            class="py-2.5 text-center text-muted-foreground tabular-nums"
                        >
                            {{ l.quantite_chargee }}
                        </td>
                        <td
                            data-label="Reçu"
                            class="py-2.5 text-center font-semibold tabular-nums"
                        >
                            {{ l.quantite_recue }}
                        </td>
                        <td data-label="Écart" class="px-2 py-2.5">
                            <StatusDot
                                :label="l.ecart_label"
                                :dot-class="l.ecart_dot_class"
                                class="text-xs"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- Surplus : traitement proposé à la réception, exécuté avec l'accord -->
            <div
                v-if="surplusAApprouver.length"
                data-testid="surplus-a-approuver"
                class="mt-4 space-y-3 border-t pt-4"
            >
                <p class="text-sm text-muted-foreground">
                    Le traitement de chaque surplus est exécuté avec votre
                    approbation. Sans la permission de régulariser les écarts,
                    il reste dans « Écarts à régulariser ».
                </p>
                <div
                    v-for="p in surplusAApprouver"
                    :key="p.id"
                    :data-testid="`surplus-accord-${p.id}`"
                    class="rounded-md border p-3 text-sm"
                >
                    <p class="font-medium">
                        {{ p.produit }} · surplus de {{ p.quantite }} ·
                        {{ p.motif_label }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        Proposé à la réception :
                        {{ p.traitement_propose_label ?? 'aucun traitement' }}
                    </p>
                    <label
                        :for="`traitement-accord-${p.id}`"
                        class="mt-2 mb-1 block text-xs font-medium"
                        >Traitement retenu</label
                    >
                    <select
                        :id="`traitement-accord-${p.id}`"
                        v-model="traitementsAccord[p.id].traitement"
                        class="w-full rounded-md border bg-background px-2 py-1.5 text-sm"
                    >
                        <option :value="null">
                            Laisser en attente de régularisation
                        </option>
                        <option
                            v-for="option in traitements_surplus"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </select>
                    <div
                        v-if="traitementsAccord[p.id].traitement === 'classer'"
                        class="mt-2"
                    >
                        <Label
                            :for="`justification-accord-${p.id}`"
                            class="mb-1 text-xs"
                            required
                            >Justification du classement</Label
                        >
                        <Textarea
                            :id="`justification-accord-${p.id}`"
                            v-model="traitementsAccord[p.id].commentaire"
                            rows="2"
                            :maxlength="500"
                            required
                            class="w-full"
                        />
                    </div>
                </div>
            </div>

            <template #footer>
                <Button
                    variant="outline"
                    size="sm"
                    class="border-red-200 text-red-600 hover:bg-red-50 dark:border-red-800 dark:text-red-400"
                    :disabled="validationProcessing"
                    @click="submitValiderInvalider"
                >
                    <ShieldX class="mr-1.5 h-3.5 w-3.5" />
                    Non, renvoyer pour correction
                </Button>
                <Button
                    size="sm"
                    :disabled="
                        validationProcessing || traitementsAccordIncomplets
                    "
                    :title="
                        traitementsAccordIncomplets
                            ? 'Justifiez le classement sans suite de chaque surplus concerné.'
                            : undefined
                    "
                    @click="submitValiderAccord"
                >
                    <ShieldCheck
                        v-if="!validationProcessing"
                        class="mr-1.5 h-3.5 w-3.5"
                    />
                    <span
                        v-else
                        class="mr-2 inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-white border-t-transparent"
                    />
                    {{
                        validationProcessing ? 'Validation…' : 'Oui, approuver'
                    }}
                </Button>
            </template>
        </Dialog>

        <Dialog
            class="logistique-dialog"
            v-model:visible="showActivitesDialog"
            modal
            :dismissable-mask="true"
            :style="{ width: 'min(760px, 96vw)' }"
            :draggable="false"
        >
            <template #header>
                <div>
                    <p class="font-semibold">Historique du transfert</p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        {{ transfert.reference }} ·
                        {{ activites.length }} activité(s)
                    </p>
                </div>
            </template>

            <div class="min-w-0 pr-1 [overflow-wrap:anywhere]">
                <div
                    v-if="activitesTriees.length === 0"
                    class="py-2 text-sm text-muted-foreground italic"
                >
                    Aucune activité enregistrée.
                </div>

                <ol v-else>
                    <li
                        v-for="(activite, index) in activitesTriees"
                        :key="activite.id"
                        class="flex gap-3"
                    >
                        <!-- Colonne timeline : dot + connecteur vertical -->
                        <div class="flex w-5 flex-col items-center">
                            <span
                                class="mt-1.5 flex h-3.5 w-3.5 shrink-0 items-center justify-center rounded-full border border-border bg-background"
                            >
                                <span
                                    :class="[
                                        'h-1.5 w-1.5 rounded-full',
                                        activiteDotClass(activite.action),
                                    ]"
                                />
                            </span>
                            <span
                                v-if="index < activitesTriees.length - 1"
                                class="mt-1 w-px flex-1 bg-border"
                            />
                        </div>

                        <!-- Contenu -->
                        <div
                            class="min-w-0 flex-1 rounded-lg border border-border/70 bg-muted/20 px-3 py-2.5"
                            :class="
                                index < activitesTriees.length - 1 ? 'mb-3' : ''
                            "
                        >
                            <div
                                class="flex flex-wrap items-baseline gap-x-1.5"
                            >
                                <span class="text-sm font-semibold">{{
                                    activite.user_nom || 'Système'
                                }}</span>
                                <span class="text-sm text-muted-foreground">{{
                                    activite.action_label
                                }}</span>
                                <span
                                    v-if="
                                        activite.action ===
                                            'versement_effectue' &&
                                        activite.details
                                    "
                                    class="text-sm text-muted-foreground"
                                >
                                    —
                                    {{
                                        Number(
                                            activite.details.montant,
                                        ).toLocaleString('fr-FR')
                                    }}
                                    GNF
                                    <span v-if="activite.details.beneficiaire"
                                        >({{
                                            activite.details.beneficiaire
                                        }})</span
                                    >
                                </span>
                            </div>
                            <!-- Changement de destination (ADR 0077) : données figées au moment du changement -->
                            <dl
                                v-if="
                                    activite.action === 'destination_changee' &&
                                    activite.details
                                "
                                class="mt-1.5 space-y-0.5 text-xs"
                                data-testid="activite-destination-changee"
                            >
                                <div
                                    class="flex flex-wrap items-center gap-1.5"
                                >
                                    <span>{{
                                        activite.details.ancienne_destination ??
                                        '—'
                                    }}</span>
                                    <ArrowRight
                                        class="size-3 text-muted-foreground"
                                    />
                                    <span class="font-medium">{{
                                        activite.details.nouvelle_destination
                                    }}</span>
                                </div>
                                <div v-if="activite.details.statut_label">
                                    <dt class="inline text-muted-foreground">
                                        Statut au moment du changement :
                                    </dt>
                                    <dd class="inline">
                                        {{ activite.details.statut_label }}
                                    </dd>
                                </div>
                                <div
                                    v-if="
                                        activite.details
                                            .nouvelle_date_arrivee_prevue !==
                                        activite.details
                                            .ancienne_date_arrivee_prevue
                                    "
                                >
                                    <dt class="inline text-muted-foreground">
                                        Arrivée prévue :
                                    </dt>
                                    <dd class="inline">
                                        {{
                                            dateIso(
                                                activite.details
                                                    .ancienne_date_arrivee_prevue,
                                            )
                                        }}
                                        →
                                        {{
                                            dateIso(
                                                activite.details
                                                    .nouvelle_date_arrivee_prevue,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="inline text-muted-foreground">
                                        Motif :
                                    </dt>
                                    <dd class="inline whitespace-pre-line">
                                        {{ activite.details.motif }}
                                    </dd>
                                </div>
                                <div v-if="activite.details.commentaire">
                                    <dt class="inline text-muted-foreground">
                                        Commentaire :
                                    </dt>
                                    <dd
                                        class="inline [overflow-wrap:anywhere] whitespace-pre-line"
                                    >
                                        {{ activite.details.commentaire }}
                                    </dd>
                                </div>
                            </dl>
                            <p
                                v-else-if="
                                    activite.action ===
                                        'reception_saisie_effacee' &&
                                    activite.details
                                "
                                class="mt-1.5 text-xs text-muted-foreground"
                            >
                                Saisie commencée par
                                {{
                                    activite.details.ancienne_destination ??
                                    "l'ancienne destination"
                                }}
                                ({{ (activite.details.lignes ?? []).length }}
                                ligne(s)) effacée : la nouvelle destination
                                saisit sa propre réception.
                            </p>
                            <!-- Régularisation d'un écart ou sa compensation (ADR 0081) : détail figé -->
                            <p
                                v-if="
                                    (activite.action ===
                                        'regularisation_decidee' ||
                                        activite.action ===
                                            'regularisation_compensee') &&
                                    activite.details
                                "
                                class="mt-1.5 text-xs"
                                data-testid="activite-detail-regularisation"
                            >
                                {{ activite.details.produit }} ·
                                {{ activite.details.motif_ecart }} :
                                {{ activite.details.decision_label }}
                                ({{ activite.details.quantite }})
                                <span
                                    v-if="activite.details.commentaire"
                                    class="text-muted-foreground"
                                >
                                    —
                                    {{
                                        activite.action ===
                                        'regularisation_compensee'
                                            ? 'motif'
                                            : 'commentaire'
                                    }}
                                    : «
                                    {{ activite.details.commentaire }} »</span
                                >
                                <!-- Annulation après clôture (ADR 0084, TRL-039) -->
                                <span
                                    v-if="
                                        activite.details.statut_avant !==
                                        activite.details.statut_apres
                                    "
                                    class="block"
                                >
                                    Statut :
                                    {{ activite.details.statut_avant_label }} →
                                    {{ activite.details.statut_apres_label }}
                                </span>
                                <span
                                    v-if="activite.details.effet_valeur"
                                    class="block text-muted-foreground"
                                >
                                    Valeur du stock :
                                    {{
                                        formatGNF(
                                            activite.details.effet_valeur
                                                .valeur_avant,
                                        )
                                    }}
                                    →
                                    {{
                                        formatGNF(
                                            activite.details.effet_valeur
                                                .valeur_apres,
                                        )
                                    }}
                                </span>
                            </p>
                            <p
                                v-if="activite.action === 'transport_modifie'"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                {{
                                    activite.details?.ancien_transport ??
                                    'Aucun transport'
                                }}
                                →
                                {{ activite.details?.nouveau_transport ?? '—' }}
                            </p>
                            <ControleCharge
                                v-if="activite.details?.charge"
                                :controle="activite.details.charge"
                                class="mt-1"
                            />
                            <!-- Chargement, réception, réception annulée : détail figé par produit (JOURNAL-006) -->
                            <DetailEtapeActivite
                                :action="activite.action"
                                :details="activite.details"
                            />
                            <ul
                                v-if="
                                    (activite.action === 'retour_enregistre' ||
                                        activite.action === 'retourne') &&
                                    lignesRetour(activite.details?.lignes)
                                        .length
                                "
                                class="mt-1.5 space-y-0.5 text-xs tabular-nums"
                                data-testid="activite-detail-retour"
                            >
                                <li
                                    v-for="(l, i) in lignesRetour(
                                        activite.details?.lignes,
                                    )"
                                    :key="i"
                                >
                                    {{ texteRetour(l) }}
                                </li>
                                <li
                                    v-if="activite.details?.motif"
                                    class="text-muted-foreground"
                                >
                                    Motif : {{ activite.details.motif
                                    }}<span v-if="activite.details.commentaire">
                                        ({{
                                            activite.details.commentaire
                                        }})</span
                                    >
                                </li>
                            </ul>
                            <time
                                class="mt-1 block text-xs text-muted-foreground/80"
                                >{{ activite.created_at }}</time
                            >
                        </div>
                    </li>
                </ol>
            </div>
        </Dialog>

        <Teleport to="body">
            <div
                v-if="lightboxUrl"
                class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4"
                @click.self="closeProductLightbox"
            >
                <div class="relative max-h-full max-w-3xl">
                    <button
                        type="button"
                        aria-label="Fermer la photo"
                        class="absolute -top-3 -right-3 flex h-11 w-11 items-center justify-center rounded-full bg-white/10 text-white transition hover:bg-white/20"
                        @click="closeProductLightbox"
                    >
                        <X class="h-5 w-5" />
                    </button>
                    <img
                        :src="lightboxUrl"
                        :alt="lightboxAlt"
                        class="max-h-[80vh] max-w-full rounded-xl object-contain shadow-2xl"
                    />
                    <p class="mt-2 text-center text-sm text-white/70">
                        {{ lightboxAlt }}
                    </p>
                </div>
            </div>
        </Teleport>
    </AppLayout>
</template>
