<script setup lang="ts">
import DerogationImpayesCard from '@/components/DerogationImpayesCard.vue';
import DetailHeader from '@/components/DetailHeader.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { useFlashToast } from '@/composables/useFlashToast';
import { usePermissions } from '@/composables/usePermissions';
import { queryDe, useUrlTab } from '@/composables/useUrlTab';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatPhoneDisplay } from '@/lib/utils';
import EquipeStepperModal from '@/pages/Vehicules/partials/EquipeStepperModal.vue';
import ParrainDialog from '@/pages/Vehicules/partials/ParrainDialog.vue';
import PartParrainEdition from '@/pages/Vehicules/partials/PartParrainEdition.vue';
import PiecesTab from '@/pages/Vehicules/partials/PiecesTab.vue';
import SituationTab from '@/pages/Vehicules/partials/SituationTab.vue';
import TransfertVehiculeDialog from '@/pages/Vehicules/partials/TransfertVehiculeDialog.vue';
import { type BreadcrumbItem } from '@/types';
import type { SituationPeriode, SituationVentesData } from '@/types/situation';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowLeftRight,
    Car,
    CheckCircle,
    CircleHelp,
    ExternalLink,
    PackageCheck,
    Pencil,
    Plus,
    Receipt,
    Settings,
    ShoppingCart,
    Trash2,
    TrendingUp,
    TriangleAlert,
    UserRound,
    Users,
    Wrench,
} from 'lucide-vue-next';
import SelectButton from 'primevue/selectbutton';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from 'primevue/usetoast';
import { computed, nextTick, onMounted, ref, watch } from 'vue';

interface EquipeMembre {
    livreur_id: string | null;
    livreur_nom: string | null;
    telephone: string | null;
    taux_commission: number;
    montant_par_pack: number;
    role: string;
    livreur_actif: boolean;
    livreur_a_un_compte: boolean;
}

interface DepenseRow {
    id: string;
    libelle: string;
    montant: number;
    date_depense: string | null;
    statut: string;
    commentaire: string | null;
}

interface MembreEquipeDetail {
    livreur_id: string | null;
    // Identité civile jamais utilisée côté Eau La Maman — voir
    // EquipeStepperModal.vue et EquipeLivraisonController.
    nom_complet: string | null;
    telephone: string;
    role: string;
    montant_par_pack: number;
    taux_commission: number;
    ordre: number;
}

/** V2 uniquement — partage Livreur déjà enregistré, groupé par catégorie (montants GNF fixes). */
interface PartageCategorieDetail {
    categorie_id: string;
    parts: Array<{ livreur_id: string; montant_unitaire: number }>;
    /** Part du parrain sur ce processus (null : pas de ligne parrain). */
    part_parrain?: number | null;
    /** PARRAIN-022 : part nulle confirmée par une personne. */
    part_parrain_confirmee?: boolean;
    /** PARRAIN-024 : date de début des droits du parrain en attente de cette répartition. */
    droits_parrain_depuis?: string | null;
}

interface EquipeData {
    id: string;
    is_active: boolean;
    commission_unitaire_par_pack: number;
    montant_par_pack_proprietaire: number | null;
    taux_commission_proprietaire: number | null;
    proprietaire_id: string | null;
    proprietaire_nom: string | null;
    membres: MembreEquipeDetail[];
    partages_categorie: PartageCategorieDetail[];
}

interface ProprietaireOption {
    value: string;
    label: string;
    telephone?: string;
}

interface CapaciteRow {
    categorie_id: string;
    categorie_nom: string;
    capacite_max: number;
}

interface VehiculeData {
    id: string;
    nom_vehicule: string;
    immatriculation: string;
    type_label: string;
    type_vehicule_id: string | null;
    capacites: CapaciteRow[];
    charge_utile_kg?: number | null;
    volume_utile_m3?: number | null;
    capacites_manquantes?: { categorie_id: string; categorie_nom: string }[];
    site_id: string | null;
    site_nom: string | null;
    categorie: 'interne' | 'partenaire';
    categorie_label: string;
    proprietaire_id: string | null;
    proprietaire_nom: string | null;
    proprietaire_nom_affichage: string | null;
    proprietaire_est_entreprise: boolean;
    proprietaire_telephone: string | null;
    // Parrainage (phase 1, sans commission ni historique — cf. docs/parrainage-vehicule.md).
    parrain_id: string | null;
    parrain_nom_complet: string | null;
    parrain_telephone: string | null;
    parrain_code_phone_pays: string | null;
    parrain_code_pays: string | null;
    parrain_pays: string | null;
    parrain_ville: string | null;
    parrain_adresse: string | null;
    equipe_id: string | null;
    equipe_membres: EquipeMembre[];
    livraison_vente: boolean;
    livraison_logistique: boolean;
    livraison_grossiste: boolean;
    photo_url: string | null;
    is_active: boolean;
    derogation_impayes_autorisee: boolean;
    seuil_derogation_impayes: number | null;
}

/** V2 uniquement — barème Propriétaire ET Livraison résolus par catégorie
 * (cf. décision AMOA post-Phase 2 : ni un montant Propriétaire unique ni un
 * partage Livraison unique ne sont valables pour tout le véhicule, chaque
 * catégorie ayant son propre barème sur chaque cible). Seule source de
 * vérité utilisée à la fois par cette fiche et par la popup équipe. */
interface BaremeCommissionCategorie {
    categorie_id: string;
    categorie_nom: string;
    montant_proprietaire: number;
    montant_livraison: number;
}

type StatutPartageCommission = 'fait' | 'a_faire' | 'a_repartir' | 'non_requis';

const props = defineProps<{
    vehicule: VehiculeData;
    distribution_chauffeur_motif: string | null;
    depenses: DepenseRow[] | null;
    equipe: EquipeData | null;
    situation_ventes: SituationVentesData | null;
    situation_periode: SituationPeriode;
    proprietaires: ProprietaireOption[];
    default_proprietaire_id: string | null;
    seuil_global_impayes: number;
    baremes_commission_categories: BaremeCommissionCategorie[];
    statuts_partage_commission: Record<
        string,
        Record<string, StatutPartageCommission>
    >;
    processus_actif:
        | 'vente'
        | 'distribution_client'
        | 'logistique_transfert'
        | 'transfert_grossiste';
    processus_options: { value: string; label: string }[];
    /** Part actuelle du parrain par processus et catégorie (ADR 0035). */
    parrain_remuneration: Array<{
        processus_code: string;
        processus_label: string;
        categorie_nom: string;
        montant: number;
        /** PARRAIN-022 : 0 GNF jamais confirmé par une personne. */
        a_repartir: boolean;
        /** PARRAIN-023 : date de début de la part en vigueur (AAAA-MM-JJ). */
        depuis: string | null;
        /** PARRAIN-024 : date de début des droits en attente de la répartition de l'équipe. */
        droits_en_attente?: string | null;
    }>;
    /** Parrain exigé dans la répartition du processus actif, null sinon. */
    parrain_partage: { id: string; nom_complet: string } | null;
    /**
     * Part du parrain à définir / définie (PARRAIN-021/022), déduite des partages. À partir de
     * `repartition_obligatoire_du` (réglage de l'organisation, null = pas encore activé), une
     * vente est refusée sur un partage « À répartir ». statut null sans parrain.
     */
    parrain_part: {
        statut: 'a_definir' | 'definie' | null;
        repartition_obligatoire_du: string | null;
    };
}>();

const page = usePage();
type Onglet =
    | 'informations'
    | 'equipe'
    | 'parrain'
    | 'situation'
    | 'depenses'
    | 'pieces';

// Situation et Dépenses : uniquement avec le droit de lire les ventes, resp. les dépenses (prop
// null sinon, décidé par le serveur).
// Pièces (ADR 0079, STK-068) : sorties remises vers le véhicule, avec `sorties-stock.read` (le
// serveur vérifie aussi `vehicules.read` et le périmètre de consultation des sorties).
const ONGLETS: Onglet[] = [
    'informations',
    'equipe',
    'parrain',
    ...(props.situation_ventes ? (['situation'] as const) : []),
    ...(props.depenses ? (['depenses'] as const) : []),
    ...(usePermissions().can('sorties-stock.read')
        ? (['pieces'] as const)
        : []),
];
const { onglet: activeTab, choisir: choisirOnglet } = useUrlTab<Onglet>(
    ONGLETS,
    'informations',
);

// Les barèmes/partages restent résolus côté serveur pour le processus demandé, mais l'état
// local de la fiche doit être conservé : changer Vente/Distribution/Transfert ne doit jamais
// renvoyer l'utilisateur vers l'onglet Informations ni déplacer sa position dans la page.
function onProcessusChange(code: string | null): void {
    if (!code || code === props.processus_actif) {
        return;
    }
    router.get(
        `/backoffice/vehicules/${props.vehicule.id}`,
        { ...queryDe(page.url), tab: activeTab.value, processus: code },
        {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        },
    );
}

function statutPartage(
    categorieId: string,
    processusCode: string,
): StatutPartageCommission {
    return (
        props.statuts_partage_commission[categorieId]?.[processusCode] ??
        'non_requis'
    );
}

function libelleColonnePartage(processusCode: string): string {
    const labels: Record<string, string> = {
        vente: 'Partage vente',
        logistique_transfert: 'Partage logistique',
        transfert_grossiste: 'Partage grossiste',
        distribution_client: 'Partage distribution',
    };

    return labels[processusCode] ?? 'Partage';
}

const { can } = usePermissions();
const toast = useToast();
const confirm = useConfirm();
const deleting = ref(false);
function supprimerVehicule() {
    confirm.require({
        message: `Supprimer « ${props.vehicule.nom_vehicule} (${props.vehicule.immatriculation}) » ? Cette action est irréversible.`,
        header: 'Confirmer la suppression',
        icon: 'pi pi-exclamation-triangle',
        rejectLabel: 'Annuler',
        acceptLabel: 'Supprimer',
        acceptClass: 'p-button-danger',
        accept: () => {
            deleting.value = true;
            router.delete(`/backoffice/vehicules/${props.vehicule.id}`, {
                onFinish: () => {
                    deleting.value = false;
                },
            });
        },
    });
}

const tabNav = ref<HTMLElement | null>(null);
const detailTabs = computed(() =>
    (
        [
            {
                key: 'informations',
                label: 'Informations',
                icon: CircleHelp,
                count: null,
            },
            {
                key: 'equipe',
                label: 'Équipe',
                icon: Users,
                count: props.vehicule.equipe_membres.length,
            },
            { key: 'parrain', label: 'Parrain', icon: UserRound, count: null },
            {
                key: 'situation',
                label: 'Situation',
                icon: TrendingUp,
                count: null,
            },
            {
                key: 'depenses',
                label: 'Dépenses',
                icon: Receipt,
                count: props.depenses?.length ?? 0,
            },
            { key: 'pieces', label: 'Pièces', icon: Wrench, count: null },
        ] as const
    ).filter((tab) => ONGLETS.includes(tab.key)),
);
async function centrerOnglet() {
    await nextTick();
    const nav = tabNav.value;
    if (!nav || !window.matchMedia('(max-width: 639px)').matches) return;
    const tab = nav.querySelector<HTMLElement>('[aria-selected="true"]');
    if (tab)
        nav.scrollLeft =
            tab.offsetLeft - (nav.clientWidth - tab.offsetWidth) / 2;
}
watch(activeTab, centrerOnglet);
onMounted(centrerOnglet);
function naviguerOnglets(event: KeyboardEvent, key: Onglet) {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const index = ONGLETS.indexOf(key);
    const next =
        event.key === 'Home'
            ? 0
            : event.key === 'End'
              ? ONGLETS.length - 1
              : (index +
                    (event.key === 'ArrowRight' ? 1 : -1) +
                    ONGLETS.length) %
                ONGLETS.length;
    choisirOnglet(ONGLETS[next]);
    nextTick(() =>
        document.getElementById(`vehicule-tab-${ONGLETS[next]}`)?.focus(),
    );
}
useFlashToast();

const STATUTS_EDITABLES = ['brouillon', 'rejete', 'annule'];

function editerDepense(d: DepenseRow) {
    if (!STATUTS_EDITABLES.includes(d.statut)) {
        const label = statutLabel[d.statut] ?? d.statut;
        toast.add({
            severity: 'warn',
            summary: 'Modification impossible',
            detail: `Cette dépense est "${label}" et ne peut plus être modifiée. Seules les dépenses en brouillon, rejetées ou annulées sont éditables.`,
            life: 5000,
            group: 'top',
        });
        return;
    }
    router.visit(`/backoffice/depenses/${d.id}/edit`);
}
const showStepperModal = ref(false);
const showTransfertDialog = ref(false);
const livreurATransferer = ref<string | null>(null);
function ouvrirTransfert(livreurId: string | null) {
    if (!livreurId) return;
    livreurATransferer.value = livreurId;
    showTransfertDialog.value = true;
}
const processusActifLabel = computed(
    () =>
        props.processus_options.find(
            (option) => option.value === props.processus_actif,
        )?.label ?? props.processus_actif,
);

const partageProcessusConfigure = computed(() =>
    Boolean(
        props.equipe?.partages_categorie.some(
            (categorie) => categorie.parts.length > 0,
        ),
    ),
);

/** Ordre métier des processus, le même partout (onglets Équipe, onglet Parrain, grilles). */
const ORDRE_PROCESSUS = [
    'vente',
    'logistique_transfert',
    'transfert_grossiste',
    'distribution_client',
];

/**
 * Ligne « Parrain du véhicule » du tableau de l'équipe (hors équipe : aucune action de livreur) :
 * sa part par catégorie sur le processus affiché, prise sur l'enveloppe des livreurs.
 */
const partsParrainProcessusActif = computed(() =>
    (props.equipe?.partages_categorie ?? [])
        .filter(
            (pc) => pc.part_parrain !== null && pc.part_parrain !== undefined,
        )
        .map((pc) => ({
            categorie:
                props.baremes_commission_categories.find(
                    (b) => b.categorie_id === pc.categorie_id,
                )?.categorie_nom ?? 'Catégorie non disponible',
            montant: pc.part_parrain as number,
            a_repartir: pc.part_parrain === 0 && !pc.part_parrain_confirmee,
        })),
);

/** Total réparti (livreurs + parrain) face au barème Livreur, par catégorie. */
const totauxRepartition = computed(() =>
    (props.equipe?.partages_categorie ?? [])
        .map((pc) => {
            const bareme = props.baremes_commission_categories.find(
                (b) => b.categorie_id === pc.categorie_id,
            );
            return {
                categorie: bareme?.categorie_nom ?? 'Catégorie non disponible',
                bareme: bareme?.montant_livraison ?? 0,
                total:
                    pc.parts.reduce((s, p) => s + p.montant_unitaire, 0) +
                    (pc.part_parrain ?? 0),
            };
        })
        .filter((t) => t.bareme > 0),
);

/**
 * Onglet Parrain : ses parts dans l'ordre métier — tous les processus qui le rémunèrent, transferts
 * entre sites compris depuis PARRAIN-025.
 */
const lignesPartParrain = computed(() =>
    [...props.parrain_remuneration].sort(
        (a, b) =>
            ORDRE_PROCESSUS.indexOf(a.processus_code) -
            ORDRE_PROCESSUS.indexOf(b.processus_code),
    ),
);

function partsCommissionMembre(livreurId: string | null) {
    if (!livreurId || !props.equipe) return [];

    return props.equipe.partages_categorie.flatMap((partageCategorie) => {
        const part = partageCategorie.parts.find(
            (partage) => partage.livreur_id === livreurId,
        );
        if (!part) return [];

        const categorie = props.baremes_commission_categories.find(
            (bareme) => bareme.categorie_id === partageCategorie.categorie_id,
        );

        return [
            {
                categorie:
                    categorie?.categorie_nom ?? 'Catégorie non disponible',
                montant: part.montant_unitaire,
            },
        ];
    });
}

const showParrainDialog = ref(false);
/** Saisie en place de la part du parrain dans l'onglet Parrain (PARRAIN-024). */
const editionPartParrain = ref(false);
/** AAAA-MM-JJ → JJ/MM/AAAA. */
const enFr = (iso: string) => iso.split('-').reverse().join('/');

// Partages à refaire dans l'onglet Équipe après la saisie de la part du parrain : avertissement
// orange (opération autorisée, attention requise).
const flashWarning = computed(
    () => (page.props as any).flash?.warning as string | undefined,
);
watch(flashWarning, (msg) => {
    if (!msg) return;
    toast.add({
        group: 'top',
        severity: 'warn',
        summary: 'Attention',
        detail: msg,
        life: 8000,
    });
});
const partParrainADefinir = computed(
    () => props.parrain_part?.statut === 'a_definir',
);
const peutDefinirPartParrain = computed(
    () => can('equipes-livraison.update') && !!props.vehicule.equipe_id,
);
/** Effet de la part « à répartir » sur les ventes, selon la date d'activation (PARRAIN-022). */
const messageBlocagePartParrain = computed(() => {
    const debut = props.parrain_part?.repartition_obligatoire_du;
    if (!debut) {
        return 'Les ventes continuent normalement pour le moment.';
    }
    const [annee, mois, jour] = debut.split('-').map(Number);
    const date = new Date(annee, mois - 1, jour);
    const aujourdhui = new Date();
    aujourdhui.setHours(0, 0, 0, 0);
    return date <= aujourdhui
        ? 'Les ventes concernées sont refusées tant qu’elle n’est pas répartie.'
        : `Les ventes concernées seront refusées à partir du ${date.toLocaleDateString('fr-FR')} si elle n’est pas répartie.`;
});
const parrainDialogMode = ref<'ajouter' | 'changer' | 'modifier' | 'retirer'>(
    'ajouter',
);

function ouvrirAjoutParrain() {
    parrainDialogMode.value = props.vehicule.parrain_id ? 'changer' : 'ajouter';
    showParrainDialog.value = true;
}

function ouvrirModifierParrain() {
    parrainDialogMode.value = 'modifier';
    showParrainDialog.value = true;
}

function ouvrirRetraitParrain() {
    parrainDialogMode.value = 'retirer';
    showParrainDialog.value = true;
}

// Remplacer ou retirer un parrain qui reçoit une part impose de refaire la
// répartition des commissions de l'équipe : même droit que la modale Équipe,
// vérifié aussi par le serveur (ADR 0035). Jamais une action visible qui échouerait.
const parrainAUnePart = computed(() =>
    props.parrain_remuneration.some((r) => r.montant > 0),
);
const peutChangerParrain = computed(
    () =>
        can('vehicules.update') &&
        (!parrainAUnePart.value || can('equipes-livraison.update')),
);

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Véhicules', href: '/backoffice/vehicules' },
    { title: props.vehicule.nom_vehicule, href: '#' },
];

const statutLabel: Record<string, string> = {
    brouillon: 'Brouillon',
    soumis: 'Soumis',
    approuve: 'Approuvé',
    valide: 'Validé',
    rejete: 'Rejeté',
};

const totalApprouve = computed(() =>
    (props.depenses ?? [])
        .filter((d) => d.statut === 'approuve')
        .reduce((s, d) => s + d.montant, 0),
);

function formatGNF(val: number): string {
    return new Intl.NumberFormat('fr-FR').format(val) + ' GNF';
}
</script>

<template>
    <Head :title="`${vehicule.nom_vehicule} — Détail`" />

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <!-- Header mobile -->
        <header
            data-testid="vehicule-mobile-header"
            class="fixed inset-x-0 top-0 z-20 grid grid-cols-[2.75rem_minmax(0,1fr)_2.75rem] items-center gap-2 border-b bg-background px-4 pt-[max(0.5rem,env(safe-area-inset-top))] pb-2 sm:hidden"
        >
            <Link
                href="/backoffice/vehicules"
                aria-label="Retour aux véhicules"
                class="inline-flex size-11 items-center justify-center rounded-full text-muted-foreground hover:bg-muted"
            >
                <ArrowLeft class="h-4 w-4" />
            </Link>
            <div class="min-w-0 text-center">
                <h1 class="truncate text-base leading-tight font-semibold">
                    Détail du véhicule
                </h1>
            </div>
            <div aria-hidden="true" />
        </header>

        <div
            class="vehicule-detail w-full min-w-0 space-y-4 px-4 pt-[calc(77px+env(safe-area-inset-top))] sm:space-y-6 sm:p-6"
            :class="
                can('vehicules.update')
                    ? 'pb-[calc(6rem+env(safe-area-inset-bottom))]'
                    : 'pb-[max(1rem,env(safe-area-inset-bottom))]'
            "
        >
            <div
                data-testid="vehicule-identity"
                class="min-w-0 [overflow-wrap:anywhere]"
            >
                <DetailHeader
                    eyebrow="Véhicule"
                    :title="vehicule.nom_vehicule"
                    :icon="Car"
                    :photo-url="vehicule.photo_url"
                    avatar-shape="square"
                    :status-label="vehicule.is_active ? 'Actif' : 'Inactif'"
                    :status-dot-class="
                        vehicule.is_active
                            ? 'bg-emerald-500'
                            : 'bg-zinc-400 dark:bg-zinc-500'
                    "
                >
                    <template #subtitle>
                        <p
                            class="mt-0.5 font-mono text-sm text-muted-foreground"
                        >
                            {{ vehicule.immatriculation }}
                        </p>
                        <div class="mt-1.5 flex flex-wrap items-center gap-2">
                            <span
                                class="inline-flex items-center rounded-full bg-muted px-2.5 py-0.5 text-xs font-medium"
                            >
                                {{ vehicule.type_label }}
                            </span>
                            <span
                                v-for="c in vehicule.capacites"
                                :key="c.categorie_id"
                                class="text-xs text-muted-foreground"
                            >
                                {{ c.categorie_nom }} : {{ c.capacite_max }}
                            </span>
                        </div>
                    </template>
                    <template #actions>
                        <Link
                            v-if="vehicule.proprietaire_id"
                            :href="`/backoffice/proprietaires/${vehicule.proprietaire_id}`"
                            target="_blank"
                            data-testid="voir-fiche-proprietaire-btn"
                        >
                            <Button variant="outline" size="sm">
                                <ExternalLink class="mr-1.5 h-4 w-4" />
                                Fiche propriétaire
                            </Button>
                        </Link>
                        <Link href="/backoffice/vehicules">
                            <Button variant="outline" size="sm">
                                <ArrowLeft class="mr-1.5 h-4 w-4" />
                                Liste de véhicules
                            </Button>
                        </Link>
                    </template>
                </DetailHeader>
            </div>

            <!-- Tab layout -->
            <div
                class="grid min-w-0 gap-4 sm:gap-6 lg:grid-cols-[220px_minmax(0,1fr)]"
            >
                <nav
                    ref="tabNav"
                    role="tablist"
                    aria-label="Rubriques du véhicule"
                    data-testid="vehicule-tabs"
                    class="vehicule-tabs relative flex min-w-0 gap-1 overflow-x-auto border-b lg:h-fit lg:flex-col lg:rounded-xl lg:border lg:bg-card lg:p-2"
                >
                    <button
                        v-for="tab in detailTabs"
                        :key="tab.key"
                        :id="'vehicule-tab-' + tab.key"
                        type="button"
                        role="tab"
                        :data-testid="tab.key + '-tab-btn'"
                        :aria-selected="activeTab === tab.key"
                        aria-controls="vehicule-tabpanel"
                        :tabindex="activeTab === tab.key ? 0 : -1"
                        class="flex min-h-11 shrink-0 items-center justify-between gap-2 border-b-2 px-3 py-2 text-sm font-medium whitespace-nowrap transition-colors lg:w-full lg:rounded-lg lg:border-b-0"
                        :class="
                            activeTab === tab.key
                                ? 'border-primary text-primary lg:bg-primary lg:text-primary-foreground'
                                : 'border-transparent text-muted-foreground hover:bg-muted'
                        "
                        @click="choisirOnglet(tab.key)"
                        @keydown="naviguerOnglets($event, tab.key)"
                    >
                        <span class="inline-flex items-center gap-2"
                            ><component
                                :is="tab.icon"
                                class="hidden size-4 lg:block"
                            />{{ tab.label }}</span
                        >
                        <span
                            v-if="tab.count !== null"
                            class="inline-flex size-5 items-center justify-center rounded-full text-[11px]"
                            :class="
                                activeTab === tab.key
                                    ? 'bg-primary/10 text-primary lg:bg-white/20 lg:text-primary-foreground'
                                    : 'bg-muted text-muted-foreground'
                            "
                            >{{ tab.count }}</span
                        >
                    </button>
                </nav>
                <div
                    id="vehicule-tabpanel"
                    role="tabpanel"
                    :aria-labelledby="'vehicule-tab-' + activeTab"
                    class="min-w-0 [overflow-wrap:anywhere]"
                >
                    <!-- Informations tab -->
                    <template v-if="activeTab === 'informations'">
                        <div class="rounded-xl border bg-card p-4 sm:p-6">
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <h2
                                    class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                                >
                                    Informations du véhicule
                                </h2>
                                <Link
                                    v-if="can('vehicules.update')"
                                    :href="`/backoffice/vehicules/${vehicule.id}/edit`"
                                    class="hidden sm:block"
                                >
                                    <Button size="sm" variant="outline">
                                        <Pencil class="mr-1.5 h-4 w-4" />
                                        Modifier
                                    </Button>
                                </Link>
                            </div>
                            <div
                                data-info-grid
                                class="mt-4 grid gap-4 sm:mt-5 sm:grid-cols-2"
                            >
                                <div
                                    class="hidden rounded-lg border bg-background p-4 sm:block"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Nom du véhicule
                                    </p>
                                    <p class="mt-1 text-sm font-medium">
                                        {{ vehicule.nom_vehicule }}
                                    </p>
                                </div>
                                <div
                                    class="hidden rounded-lg border bg-background p-4 sm:block"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Immatriculation
                                    </p>
                                    <p
                                        class="mt-1 font-mono text-sm font-medium"
                                    >
                                        {{ vehicule.immatriculation }}
                                    </p>
                                </div>
                                <div
                                    class="rounded-lg border bg-background p-4"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Type
                                    </p>
                                    <p class="mt-1 text-sm font-medium">
                                        {{ vehicule.type_label }}
                                    </p>
                                </div>
                                <div
                                    class="rounded-lg border bg-background p-4"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Catégorie
                                    </p>
                                    <p class="mt-1 text-sm font-medium">
                                        {{ vehicule.categorie_label }}
                                    </p>
                                </div>
                                <div
                                    class="rounded-lg border bg-background p-4"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Usages
                                    </p>
                                    <p class="mt-1 flex flex-wrap gap-1.5">
                                        <span
                                            v-if="vehicule.livraison_vente"
                                            class="inline-flex items-center rounded-full bg-blue-50 px-2 py-0.5 text-xs font-medium text-blue-700 dark:bg-blue-950 dark:text-blue-300"
                                            >Vente</span
                                        >
                                        <span
                                            v-if="vehicule.livraison_logistique"
                                            class="inline-flex items-center rounded-full bg-orange-50 px-2 py-0.5 text-xs font-medium text-orange-700 dark:bg-orange-950 dark:text-orange-300"
                                            >Logistique</span
                                        >
                                        <span
                                            v-if="vehicule.livraison_grossiste"
                                            class="inline-flex items-center rounded-full bg-violet-50 px-2 py-0.5 text-xs font-medium text-violet-700 dark:bg-violet-950 dark:text-violet-300"
                                            >Grossiste</span
                                        >
                                        <span
                                            v-if="
                                                !vehicule.livraison_vente &&
                                                !vehicule.livraison_logistique &&
                                                !vehicule.livraison_grossiste
                                            "
                                            class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 dark:bg-amber-950 dark:text-amber-300"
                                        >
                                            <TriangleAlert class="h-3 w-3" />
                                            Usage non défini
                                        </span>
                                    </p>
                                    <p
                                        v-if="
                                            !vehicule.livraison_vente &&
                                            !vehicule.livraison_logistique &&
                                            !vehicule.livraison_grossiste
                                        "
                                        class="mt-1.5 text-xs text-muted-foreground"
                                    >
                                        Ce véhicule existe mais ne peut être
                                        utilisé pour aucune opération tant qu'un
                                        usage n'est pas défini.
                                    </p>
                                </div>
                                <div
                                    class="rounded-lg border bg-background p-4"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Capacités maximales de chargement
                                    </p>
                                    <p
                                        v-if="
                                            vehicule.capacites.length === 0 &&
                                            !vehicule.capacites_manquantes
                                                ?.length
                                        "
                                        class="mt-1 text-sm font-medium"
                                    >
                                        — (non plafonné)
                                    </p>
                                    <p
                                        v-for="c in vehicule.capacites"
                                        :key="c.categorie_id"
                                        class="mt-1 text-sm font-medium"
                                    >
                                        {{ c.categorie_nom }} :
                                        {{ c.capacite_max }}
                                    </p>
                                    <p
                                        v-if="vehicule.charge_utile_kg"
                                        class="mt-1 text-sm font-medium"
                                    >
                                        Charge utile :
                                        {{
                                            vehicule.charge_utile_kg.toLocaleString(
                                                'fr-FR',
                                            )
                                        }}
                                        kg
                                    </p>
                                    <p
                                        v-if="vehicule.volume_utile_m3"
                                        class="mt-1 text-sm font-medium"
                                    >
                                        Volume utile :
                                        {{
                                            vehicule.volume_utile_m3.toLocaleString(
                                                'fr-FR',
                                                { maximumFractionDigits: 5 },
                                            )
                                        }}
                                        m³
                                    </p>
                                    <p
                                        v-for="m in vehicule.capacites_manquantes ??
                                        []"
                                        :key="`manquante-${m.categorie_id}`"
                                        class="mt-1 text-xs font-medium text-amber-600 dark:text-amber-400"
                                    >
                                        {{ m.categorie_nom }} : à renseigner —
                                        obligatoire pour vendre cette catégorie
                                    </p>
                                </div>
                                <div
                                    class="rounded-lg border bg-background p-4"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Site
                                    </p>
                                    <p class="mt-1 text-sm font-medium">
                                        {{ vehicule.site_nom ?? '—' }}
                                    </p>
                                </div>
                                <div
                                    class="rounded-lg border bg-background p-4"
                                >
                                    <p class="text-xs text-muted-foreground">
                                        Propriétaire
                                    </p>
                                    <template v-if="vehicule.proprietaire_id">
                                        <div
                                            class="mt-1 flex flex-wrap items-center gap-1.5"
                                        >
                                            <Link
                                                :href="`/backoffice/proprietaires/${vehicule.proprietaire_id}`"
                                                class="text-sm font-medium"
                                                data-testid="proprietaire-nom"
                                            >
                                                {{
                                                    vehicule.proprietaire_nom_affichage ??
                                                    vehicule.proprietaire_nom
                                                }}
                                            </Link>
                                            <span
                                                v-if="
                                                    vehicule.proprietaire_est_entreprise
                                                "
                                                class="inline-flex items-center rounded-full bg-indigo-50 px-1.5 py-0.5 text-[10px] font-medium text-indigo-700 dark:bg-indigo-950 dark:text-indigo-300"
                                                >Entreprise</span
                                            >
                                        </div>
                                        <p
                                            class="mt-0.5 font-mono text-xs text-muted-foreground"
                                            data-testid="proprietaire-telephone"
                                        >
                                            {{
                                                formatPhoneDisplay(
                                                    vehicule.proprietaire_telephone,
                                                )
                                            }}
                                        </p>
                                    </template>
                                    <template v-else>
                                        <p
                                            class="mt-1 text-sm text-muted-foreground"
                                        >
                                            Aucun propriétaire rattaché
                                        </p>
                                    </template>
                                </div>
                                <DerogationImpayesCard
                                    data-derogation
                                    :active="
                                        vehicule.derogation_impayes_autorisee
                                    "
                                    :seuil="vehicule.seuil_derogation_impayes"
                                    :seuil-global="seuil_global_impayes"
                                    :update-url="`/backoffice/vehicules/${vehicule.id}/derogation-impayes`"
                                    :can-update="can('vehicules.update')"
                                    entite-label="ce véhicule"
                                />
                            </div>
                            <Button
                                v-if="can('vehicules.delete')"
                                variant="ghost"
                                class="mt-4 min-h-11 w-full text-destructive sm:hidden"
                                :disabled="deleting"
                                @click="supprimerVehicule"
                                ><Trash2 class="mr-2 size-4" />Supprimer le
                                véhicule</Button
                            >
                        </div>
                    </template>

                    <!-- Equipe tab -->
                    <div
                        v-else-if="activeTab === 'equipe'"
                        class="rounded-xl border bg-card p-4 sm:p-6"
                    >
                        <div
                            class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div>
                                <h2
                                    class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                                >
                                    Équipe de livraison
                                </h2>
                                <p class="mt-1 text-sm text-muted-foreground">
                                    {{ vehicule.equipe_membres.length }}
                                    membre{{
                                        vehicule.equipe_membres.length > 1
                                            ? 's'
                                            : ''
                                    }}
                                </p>
                            </div>
                            <Button
                                v-if="
                                    can('equipes-livraison.update') &&
                                    vehicule.equipe_id
                                "
                                size="sm"
                                @click="showStepperModal = true"
                            >
                                <Settings class="mr-1.5 h-4 w-4" />
                                Gérer l'équipe
                            </Button>
                            <Button
                                v-else-if="can('equipes-livraison.create')"
                                size="sm"
                                @click="showStepperModal = true"
                            >
                                <Plus class="mr-1.5 h-4 w-4" />
                                Ajouter une équipe
                            </Button>
                        </div>

                        <div class="space-y-5">
                            <div
                                v-if="partParrainADefinir"
                                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300"
                                data-testid="equipe-rappel-part-parrain"
                            >
                                <p class="flex items-start gap-2">
                                    <TriangleAlert
                                        class="mt-0.5 h-4 w-4 shrink-0"
                                    />
                                    <span>
                                        Parrain
                                        {{ vehicule.parrain_nom_complet }} :
                                        part à définir (0 GNF).
                                        {{ messageBlocagePartParrain }}
                                    </span>
                                </p>
                                <button
                                    type="button"
                                    class="text-xs font-medium underline-offset-2 hover:underline"
                                    @click="choisirOnglet('parrain')"
                                >
                                    Voir l'onglet Parrain
                                </button>
                            </div>

                            <div
                                v-if="distribution_chauffeur_motif"
                                class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300"
                            >
                                <TriangleAlert
                                    class="mt-0.5 h-4 w-4 shrink-0"
                                />
                                <p>
                                    Distributions impossibles avec ce véhicule :
                                    {{ distribution_chauffeur_motif }}
                                </p>
                            </div>

                            <div
                                class="flex flex-col gap-3 rounded-lg border bg-muted/20 px-3 py-2.5 lg:flex-row lg:items-center lg:justify-between"
                            >
                                <div>
                                    <p
                                        class="text-sm font-medium text-foreground"
                                    >
                                        Processus affiché
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        Met à jour les parts de l'équipe et les
                                        commissions par catégorie.
                                    </p>
                                </div>
                                <div class="overflow-x-auto">
                                    <SelectButton
                                        :model-value="processus_actif"
                                        :options="processus_options"
                                        option-label="label"
                                        option-value="value"
                                        class="w-max [&_.p-togglebutton]:h-10 [&_.p-togglebutton]:px-4"
                                        @update:model-value="onProcessusChange"
                                    >
                                        <template #option="slotProps">
                                            <span
                                                class="flex items-center gap-2 whitespace-nowrap"
                                            >
                                                <ShoppingCart
                                                    v-if="
                                                        slotProps.option
                                                            .value === 'vente'
                                                    "
                                                    class="h-4 w-4"
                                                />
                                                <PackageCheck
                                                    v-else-if="
                                                        slotProps.option
                                                            .value ===
                                                        'distribution_client'
                                                    "
                                                    class="h-4 w-4"
                                                />
                                                <ArrowLeftRight
                                                    v-else
                                                    class="h-4 w-4"
                                                />
                                                {{ slotProps.option.label }}
                                            </span>
                                        </template>
                                    </SelectButton>
                                </div>
                            </div>

                            <div
                                v-if="vehicule.equipe_membres.length === 0"
                                class="rounded-lg border border-dashed py-10 text-center"
                            >
                                <p class="text-sm text-muted-foreground">
                                    Aucun membre dans l'équipe.
                                </p>
                            </div>

                            <div
                                v-else
                                class="overflow-x-auto rounded-lg border"
                            >
                                <table
                                    data-mobile-cards="membres"
                                    class="w-full min-w-[820px] table-fixed text-sm"
                                >
                                    <colgroup>
                                        <col class="w-[22%]" />
                                        <col class="w-[20%]" />
                                        <col class="w-[14%]" />
                                        <col class="w-[28%]" />
                                        <col class="w-[16%]" />
                                    </colgroup>
                                    <thead
                                        class="bg-muted/30 text-left text-muted-foreground"
                                    >
                                        <tr>
                                            <th class="px-4 py-3 font-medium">
                                                Livreur
                                            </th>
                                            <th class="px-4 py-3 font-medium">
                                                Téléphone
                                            </th>
                                            <th class="px-4 py-3 font-medium">
                                                Rôle
                                            </th>
                                            <th class="px-4 py-3 font-medium">
                                                Part — {{ processusActifLabel }}
                                            </th>
                                            <th class="px-4 py-3 font-medium">
                                                Actions
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y">
                                        <tr
                                            v-for="(
                                                m, i
                                            ) in vehicule.equipe_membres"
                                            :key="i"
                                            class="hover:bg-muted/20"
                                        >
                                            <td
                                                data-label="Livreur"
                                                class="px-4 py-3 font-medium"
                                            >
                                                {{ m.livreur_nom ?? '—' }}
                                                <StatusDot
                                                    v-if="
                                                        m.livreur_id &&
                                                        !m.livreur_actif
                                                    "
                                                    :status="
                                                        m.livreur_a_un_compte
                                                            ? 'en_attente'
                                                            : 'inactif'
                                                    "
                                                    :label="
                                                        m.livreur_a_un_compte
                                                            ? 'En attente d’approbation'
                                                            : 'Inactif'
                                                    "
                                                    class="mt-0.5 flex font-normal text-muted-foreground"
                                                />
                                            </td>
                                            <td
                                                data-label="Téléphone"
                                                class="px-4 py-3 font-mono text-xs text-muted-foreground"
                                            >
                                                {{
                                                    m.telephone
                                                        ? formatPhoneDisplay(
                                                              m.telephone,
                                                          )
                                                        : '—'
                                                }}
                                            </td>
                                            <td
                                                data-label="Rôle"
                                                class="px-4 py-3"
                                            >
                                                <span
                                                    v-if="
                                                        m.role === 'principal'
                                                    "
                                                    class="inline-flex items-center rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary"
                                                    >Principal</span
                                                >
                                                <span
                                                    v-else
                                                    class="text-muted-foreground capitalize"
                                                    >{{ m.role }}</span
                                                >
                                            </td>
                                            <td
                                                :data-label="
                                                    'Part — ' +
                                                    processusActifLabel
                                                "
                                                data-wide
                                                class="px-4 py-3"
                                            >
                                                <span
                                                    v-if="
                                                        !partageProcessusConfigure
                                                    "
                                                    class="inline-flex items-center gap-1.5 text-xs font-medium text-orange-600"
                                                >
                                                    <TriangleAlert
                                                        class="h-3.5 w-3.5 shrink-0"
                                                    />
                                                    Partage à faire
                                                </span>
                                                <div
                                                    v-else-if="
                                                        partsCommissionMembre(
                                                            m.livreur_id,
                                                        ).length > 0
                                                    "
                                                    class="space-y-1"
                                                >
                                                    <p
                                                        v-for="part in partsCommissionMembre(
                                                            m.livreur_id,
                                                        )"
                                                        :key="part.categorie"
                                                        class="flex items-baseline justify-between gap-3 text-xs"
                                                    >
                                                        <span
                                                            class="truncate text-muted-foreground"
                                                            :title="
                                                                part.categorie
                                                            "
                                                        >
                                                            {{ part.categorie }}
                                                        </span>
                                                        <span
                                                            class="shrink-0 font-mono font-semibold text-foreground tabular-nums"
                                                        >
                                                            {{
                                                                formatGNF(
                                                                    part.montant,
                                                                )
                                                            }}
                                                            / unité
                                                        </span>
                                                    </p>
                                                </div>
                                                <span
                                                    v-else
                                                    class="text-xs text-muted-foreground"
                                                >
                                                    Aucune part
                                                </span>
                                            </td>
                                            <td data-wide class="px-4 py-3">
                                                <Button
                                                    v-if="
                                                        can(
                                                            'equipes-livraison.update',
                                                        ) && m.livreur_id
                                                    "
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    @click="
                                                        ouvrirTransfert(
                                                            m.livreur_id,
                                                        )
                                                    "
                                                >
                                                    <ArrowLeftRight
                                                        class="mr-1.5 h-3.5 w-3.5"
                                                    />
                                                    Changer de véhicule
                                                </Button>
                                            </td>
                                        </tr>
                                        <template v-if="vehicule.parrain_id">
                                            <tr class="bg-muted/20">
                                                <td
                                                    colspan="5"
                                                    class="px-4 pt-3 pb-1 text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                                >
                                                    Parrain du véhicule — hors
                                                    équipe, sa part est prise
                                                    sur l'enveloppe des livreurs
                                                </td>
                                            </tr>
                                            <tr
                                                class="bg-muted/10"
                                                data-testid="equipe-ligne-parrain"
                                            >
                                                <td
                                                    data-label="Parrain"
                                                    class="px-4 py-3 font-medium"
                                                >
                                                    {{
                                                        vehicule.parrain_nom_complet
                                                    }}
                                                </td>
                                                <td
                                                    data-label="Téléphone"
                                                    class="px-4 py-3 font-mono text-xs text-muted-foreground"
                                                >
                                                    {{
                                                        vehicule.parrain_telephone
                                                            ? formatPhoneDisplay(
                                                                  vehicule.parrain_telephone,
                                                              )
                                                            : '—'
                                                    }}
                                                </td>
                                                <td
                                                    data-label="Rôle"
                                                    class="px-4 py-3 text-muted-foreground"
                                                >
                                                    Parrain
                                                </td>
                                                <td
                                                    :data-label="
                                                        'Part — ' +
                                                        processusActifLabel
                                                    "
                                                    data-wide
                                                    class="px-4 py-3"
                                                >
                                                    <span
                                                        v-if="!parrain_partage"
                                                        class="text-xs text-muted-foreground"
                                                    >
                                                        Non rémunéré sur ce
                                                        processus
                                                    </span>
                                                    <div
                                                        v-else-if="
                                                            partsParrainProcessusActif.length >
                                                            0
                                                        "
                                                        class="space-y-1"
                                                    >
                                                        <p
                                                            v-for="part in partsParrainProcessusActif"
                                                            :key="
                                                                part.categorie
                                                            "
                                                            class="flex items-baseline justify-between gap-3 text-xs"
                                                        >
                                                            <span
                                                                class="truncate text-muted-foreground"
                                                                :title="
                                                                    part.categorie
                                                                "
                                                            >
                                                                {{
                                                                    part.categorie
                                                                }}
                                                            </span>
                                                            <span
                                                                class="shrink-0 font-mono font-semibold text-foreground tabular-nums"
                                                            >
                                                                <span
                                                                    v-if="
                                                                        part.a_repartir
                                                                    "
                                                                    class="mr-1.5 font-sans font-medium text-orange-600"
                                                                    >À
                                                                    répartir</span
                                                                >
                                                                {{
                                                                    formatGNF(
                                                                        part.montant,
                                                                    )
                                                                }}
                                                                / unité
                                                            </span>
                                                        </p>
                                                    </div>
                                                    <span
                                                        v-else
                                                        class="text-xs text-muted-foreground"
                                                    >
                                                        Aucune part
                                                    </span>
                                                </td>
                                                <td data-wide class="px-4 py-3">
                                                    <button
                                                        type="button"
                                                        class="text-xs font-medium text-primary hover:underline"
                                                        @click="
                                                            choisirOnglet(
                                                                'parrain',
                                                            )
                                                        "
                                                    >
                                                        Voir l'onglet Parrain
                                                    </button>
                                                </td>
                                            </tr>
                                        </template>
                                        <tr
                                            v-if="
                                                partageProcessusConfigure &&
                                                totauxRepartition.length > 0
                                            "
                                            class="border-t bg-muted/20"
                                            data-testid="equipe-total-reparti"
                                        >
                                            <td
                                                colspan="3"
                                                data-label="Total"
                                                class="px-4 py-3 text-sm font-semibold"
                                            >
                                                Total réparti
                                            </td>
                                            <td
                                                data-label="Total réparti / barème"
                                                data-wide
                                                class="px-4 py-3"
                                            >
                                                <p
                                                    v-for="t in totauxRepartition"
                                                    :key="t.categorie"
                                                    class="flex items-baseline justify-between gap-3 text-xs"
                                                >
                                                    <span
                                                        class="truncate text-muted-foreground"
                                                        >{{ t.categorie }}</span
                                                    >
                                                    <span
                                                        class="shrink-0 font-mono font-semibold tabular-nums"
                                                        :class="
                                                            t.total === t.bareme
                                                                ? 'text-emerald-600'
                                                                : 'text-orange-600'
                                                        "
                                                    >
                                                        {{ formatGNF(t.total) }}
                                                        / barème
                                                        {{
                                                            formatGNF(t.bareme)
                                                        }}
                                                    </span>
                                                </p>
                                            </td>
                                            <td />
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Barèmes de commission — un montant Propriétaire et un
                             montant Livraison PAR CATÉGORIE, jamais un total blended :
                             les barèmes peuvent différer d'une catégorie à l'autre
                             (ex. Sachet = 300 GNF, Bouteille = 1000 GNF Livraison).
                             Même source que la popup équipe (baremes_commission_categories). -->
                            <div
                                v-if="
                                    equipe && vehicule.equipe_membres.length > 0
                                "
                                class="space-y-2"
                            >
                                <p
                                    class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                >
                                    Commissions par catégorie
                                </p>
                                <div
                                    v-if="
                                        baremes_commission_categories.length ===
                                        0
                                    "
                                    class="rounded-lg border border-dashed p-4 text-center text-xs text-muted-foreground"
                                >
                                    Aucun barème de commission actif pour ce
                                    véhicule.
                                </div>
                                <div
                                    v-else
                                    class="overflow-x-auto rounded-lg border"
                                >
                                    <table
                                        data-mobile-cards="baremes"
                                        class="w-full min-w-[900px] text-left text-xs"
                                    >
                                        <thead
                                            class="border-b bg-muted/40 text-muted-foreground"
                                        >
                                            <tr>
                                                <th
                                                    class="px-4 py-3 font-medium"
                                                >
                                                    Catégorie
                                                </th>
                                                <th
                                                    class="px-4 py-3 font-medium"
                                                >
                                                    Part propriétaire
                                                </th>
                                                <th
                                                    class="px-4 py-3 font-medium"
                                                >
                                                    Part équipe de livraison
                                                </th>
                                                <th
                                                    v-for="option in processus_options"
                                                    :key="option.value"
                                                    class="px-4 py-3 font-medium"
                                                >
                                                    {{
                                                        libelleColonnePartage(
                                                            option.value,
                                                        )
                                                    }}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y">
                                            <tr
                                                v-for="cat in baremes_commission_categories"
                                                :key="cat.categorie_id"
                                                class="hover:bg-muted/20"
                                            >
                                                <td
                                                    data-label="Catégorie"
                                                    class="px-4 py-3 font-semibold text-foreground"
                                                >
                                                    {{ cat.categorie_nom }}
                                                </td>
                                                <td
                                                    data-label="Part propriétaire"
                                                    class="px-4 py-3 font-mono font-semibold text-primary tabular-nums"
                                                >
                                                    {{
                                                        formatGNF(
                                                            cat.montant_proprietaire,
                                                        )
                                                    }}
                                                    <span
                                                        class="font-sans font-normal text-muted-foreground"
                                                    >
                                                        / unité</span
                                                    >
                                                </td>
                                                <td
                                                    data-label="Part équipe de livraison"
                                                    class="px-4 py-3 font-mono font-semibold text-foreground tabular-nums"
                                                >
                                                    {{
                                                        formatGNF(
                                                            cat.montant_livraison,
                                                        )
                                                    }}
                                                    <span
                                                        class="font-sans font-normal text-muted-foreground"
                                                    >
                                                        / unité</span
                                                    >
                                                </td>
                                                <td
                                                    v-for="option in processus_options"
                                                    :key="option.value"
                                                    :data-label="
                                                        libelleColonnePartage(
                                                            option.value,
                                                        )
                                                    "
                                                    :data-testid="`statut-partage-${option.value}-${cat.categorie_id}`"
                                                    class="px-4 py-3"
                                                >
                                                    <span
                                                        v-if="
                                                            statutPartage(
                                                                cat.categorie_id,
                                                                option.value,
                                                            ) === 'fait'
                                                        "
                                                        class="inline-flex items-center gap-1.5 font-medium text-emerald-600"
                                                    >
                                                        <CheckCircle
                                                            class="h-3.5 w-3.5"
                                                        />
                                                        Fait
                                                    </span>
                                                    <span
                                                        v-else-if="
                                                            statutPartage(
                                                                cat.categorie_id,
                                                                option.value,
                                                            ) === 'a_faire'
                                                        "
                                                        class="inline-flex items-center gap-1.5 font-medium text-orange-600"
                                                    >
                                                        <TriangleAlert
                                                            class="h-3.5 w-3.5"
                                                        />
                                                        À faire
                                                    </span>
                                                    <span
                                                        v-else-if="
                                                            statutPartage(
                                                                cat.categorie_id,
                                                                option.value,
                                                            ) === 'a_repartir'
                                                        "
                                                        class="inline-flex items-center gap-1.5 font-medium text-orange-600"
                                                        title="Part du parrain à 0 GNF jamais confirmée"
                                                    >
                                                        <TriangleAlert
                                                            class="h-3.5 w-3.5"
                                                        />
                                                        À répartir
                                                    </span>
                                                    <span
                                                        v-else
                                                        class="inline-flex items-center gap-1.5 text-muted-foreground"
                                                    >
                                                        <CircleHelp
                                                            class="h-3.5 w-3.5"
                                                        />
                                                        Non requis
                                                    </span>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Parrain tab — sa part est prise sur l'enveloppe Livreur, cf.
                docs/parrainage-vehicule.md (ADR 0035) -->
                    <div
                        v-else-if="activeTab === 'parrain'"
                        class="rounded-xl border bg-card p-4 sm:p-6"
                    >
                        <h2
                            class="mb-4 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Parrain
                        </h2>

                        <div
                            v-if="!vehicule.parrain_id"
                            class="rounded-lg border border-dashed py-10 text-center"
                        >
                            <p class="text-sm text-muted-foreground">
                                Aucun parrain associé à ce véhicule.
                            </p>
                            <Button
                                v-if="can('vehicules.update')"
                                data-testid="ajouter-parrain-btn"
                                size="sm"
                                class="mt-4"
                                @click="ouvrirAjoutParrain"
                            >
                                <Plus class="mr-1.5 h-4 w-4" />
                                Ajouter un parrain
                            </Button>
                        </div>

                        <div v-else class="space-y-4">
                            <div class="rounded-lg border bg-background p-4">
                                <p
                                    class="text-sm font-medium"
                                    data-testid="parrain-nom"
                                >
                                    {{ vehicule.parrain_nom_complet }}
                                </p>
                                <p
                                    class="mt-0.5 font-mono text-xs text-muted-foreground"
                                    data-testid="parrain-telephone"
                                >
                                    {{
                                        formatPhoneDisplay(
                                            vehicule.parrain_telephone,
                                        )
                                    }}
                                </p>
                                <p
                                    v-if="
                                        vehicule.parrain_ville ||
                                        vehicule.parrain_pays
                                    "
                                    class="mt-0.5 text-xs text-muted-foreground"
                                >
                                    {{
                                        [
                                            vehicule.parrain_ville,
                                            vehicule.parrain_pays,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')
                                    }}
                                </p>
                                <div
                                    v-if="can('vehicules.update')"
                                    class="mt-4 flex flex-wrap gap-2"
                                >
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        data-testid="modifier-parrain-btn"
                                        @click="ouvrirModifierParrain"
                                    >
                                        Modifier
                                    </Button>
                                    <Button
                                        v-if="peutChangerParrain"
                                        variant="outline"
                                        size="sm"
                                        data-testid="changer-parrain-btn"
                                        @click="ouvrirAjoutParrain"
                                    >
                                        Changer de parrain
                                    </Button>
                                    <Button
                                        v-if="peutChangerParrain"
                                        variant="outline"
                                        size="sm"
                                        data-testid="retirer-parrain-btn"
                                        @click="ouvrirRetraitParrain"
                                    >
                                        Retirer le parrain
                                    </Button>
                                </div>
                            </div>

                            <div class="rounded-lg border bg-background">
                                <div
                                    class="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3"
                                >
                                    <div>
                                        <p class="text-sm font-semibold">
                                            Part des commissions
                                        </p>
                                        <p
                                            class="text-xs text-muted-foreground"
                                        >
                                            Prise sur l'enveloppe des livreurs,
                                            par pack, sur chaque processus.
                                        </p>
                                    </div>
                                    <Button
                                        v-if="
                                            peutDefinirPartParrain &&
                                            !editionPartParrain
                                        "
                                        :variant="
                                            partParrainADefinir
                                                ? 'default'
                                                : 'outline'
                                        "
                                        size="sm"
                                        data-testid="parrain-definir-part-onglet-btn"
                                        @click="editionPartParrain = true"
                                    >
                                        Modifier les parts
                                    </Button>
                                </div>
                                <PartParrainEdition
                                    v-if="editionPartParrain"
                                    :vehicule-id="vehicule.id"
                                    @fermer="editionPartParrain = false"
                                />
                                <p
                                    v-if="
                                        !editionPartParrain &&
                                        parrain_remuneration.length === 0
                                    "
                                    class="px-4 py-4 text-xs text-muted-foreground"
                                >
                                    Aucune part configurée : le véhicule n'a pas
                                    encore d'équipe ou de répartition.
                                </p>
                                <table
                                    v-else-if="!editionPartParrain"
                                    class="w-full text-sm"
                                    data-testid="parrain-remuneration"
                                >
                                    <thead>
                                        <tr
                                            class="border-b text-left text-xs text-muted-foreground"
                                        >
                                            <th class="px-4 py-2 font-medium">
                                                Processus
                                            </th>
                                            <th class="px-4 py-2 font-medium">
                                                Catégorie
                                            </th>
                                            <th class="px-4 py-2 font-medium">
                                                Date début
                                            </th>
                                            <th
                                                class="px-4 py-2 text-right font-medium"
                                            >
                                                GNF / pack
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y">
                                        <tr
                                            v-for="r in lignesPartParrain"
                                            :key="`${r.processus_code}|${r.categorie_nom}`"
                                            :data-testid="`parrain-ligne-${r.processus_code}`"
                                        >
                                            <td class="px-4 py-2.5">
                                                {{ r.processus_label }}
                                            </td>
                                            <td class="px-4 py-2.5">
                                                {{ r.categorie_nom }}
                                            </td>
                                            <td
                                                class="px-4 py-2.5 tabular-nums"
                                                data-testid="parrain-date-debut"
                                            >
                                                <template
                                                    v-if="r.droits_en_attente"
                                                >
                                                    <span
                                                        class="font-medium text-orange-600"
                                                        >{{
                                                            enFr(
                                                                r.droits_en_attente,
                                                            )
                                                        }}</span
                                                    >
                                                    <span
                                                        class="block text-[11px] text-orange-600"
                                                        data-testid="parrain-droits-en-attente"
                                                        >en attente de la
                                                        répartition (onglet
                                                        Équipe)</span
                                                    >
                                                </template>
                                                <template v-else-if="r.depuis">
                                                    {{ enFr(r.depuis) }}
                                                </template>
                                                <template v-else>—</template>
                                            </td>
                                            <td
                                                class="px-4 py-2.5 text-right font-mono tabular-nums"
                                            >
                                                <span
                                                    v-if="r.a_repartir"
                                                    class="mr-2 font-sans text-xs font-medium text-orange-600"
                                                    >À répartir</span
                                                >
                                                {{ formatGNF(r.montant) }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- Situation tab -->
                    <SituationTab
                        v-else-if="
                            activeTab === 'situation' && situation_ventes
                        "
                        :vehicule-id="vehicule.id"
                        :vehicule-recherche="vehicule.immatriculation"
                        :ventes="situation_ventes"
                        :periode="situation_periode"
                    />

                    <!-- Pièces tab (ADR 0079, STK-068) -->
                    <PiecesTab
                        v-else-if="activeTab === 'pieces'"
                        :vehicule-id="vehicule.id"
                    />

                    <!-- Dépenses tab -->
                    <div
                        v-else-if="activeTab === 'depenses' && depenses"
                        class="rounded-xl border bg-card p-4 sm:p-6"
                    >
                        <div
                            class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                        >
                            <div>
                                <h2
                                    class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                                >
                                    Dépenses du véhicule
                                </h2>
                                <p class="mt-1 text-xs text-muted-foreground">
                                    Dépenses opérationnelles gérées via le
                                    module Dépenses.
                                </p>
                            </div>
                            <span
                                v-if="totalApprouve > 0"
                                class="shrink-0 rounded-lg bg-amber-50 px-3 py-1 text-sm font-semibold text-amber-700 tabular-nums"
                            >
                                Approuvés : {{ formatGNF(totalApprouve) }}
                            </span>
                        </div>

                        <div
                            v-if="!depenses.length"
                            class="rounded-lg border border-dashed py-10 text-center"
                        >
                            <p class="text-sm text-muted-foreground">
                                Aucune dépense enregistrée pour ce véhicule.
                            </p>
                        </div>

                        <div v-else class="divide-y rounded-lg border">
                            <div
                                v-for="d in depenses"
                                :key="d.id"
                                class="flex items-center gap-4 px-4 py-3 hover:bg-muted/30"
                            >
                                <div class="min-w-0 flex-1">
                                    <div
                                        class="text-sm font-semibold tabular-nums"
                                    >
                                        {{ formatGNF(d.montant) }}
                                    </div>
                                    <div class="text-xs text-muted-foreground">
                                        {{ d.libelle }}
                                        <span v-if="d.commentaire">
                                            · {{ d.commentaire }}</span
                                        >
                                    </div>
                                </div>
                                <div
                                    class="hidden text-xs text-muted-foreground sm:block"
                                >
                                    {{ d.date_depense ?? '—' }}
                                </div>
                                <StatusDot
                                    :status="d.statut"
                                    :label="statutLabel[d.statut] ?? d.statut"
                                    class="shrink-0"
                                />
                                <template v-if="can('depenses.update')">
                                    <button
                                        v-if="
                                            STATUTS_EDITABLES.includes(d.statut)
                                        "
                                        class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
                                        @click="editerDepense(d)"
                                    >
                                        <Pencil class="h-3.5 w-3.5" />
                                    </button>
                                    <span
                                        v-else
                                        class="inline-flex h-8 w-8 shrink-0 cursor-default items-center justify-center rounded-md"
                                        :class="
                                            d.statut === 'valide'
                                                ? 'text-green-500/70'
                                                : 'text-blue-400/70'
                                        "
                                        :title="`Dépense ${statutLabel[d.statut] ?? d.statut} — non modifiable`"
                                    >
                                        <CheckCircle class="h-3.5 w-3.5" />
                                    </span>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div
            v-if="can('vehicules.update')"
            data-testid="vehicule-mobile-actions"
            class="fixed inset-x-0 bottom-0 z-20 border-t bg-background/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur-sm sm:hidden"
        >
            <Button as-child class="h-12 w-full"
                ><Link :href="'/backoffice/vehicules/' + vehicule.id + '/edit'"
                    ><Pencil class="mr-2 size-4" />Modifier le véhicule</Link
                ></Button
            >
        </div>
    </AppLayout>
    <EquipeStepperModal
        v-model:visible="showStepperModal"
        :vehicule="{
            id: vehicule.id,
            nom_vehicule: vehicule.nom_vehicule,
            immatriculation: vehicule.immatriculation,
            proprietaire_id: vehicule.proprietaire_id,
            proprietaire_nom:
                vehicule.proprietaire_nom_affichage ??
                vehicule.proprietaire_nom,
            proprietaire_est_entreprise: vehicule.proprietaire_est_entreprise,
        }"
        :equipe="equipe"
        :proprietaires="proprietaires"
        :baremes-commission-categories="baremes_commission_categories"
        :processus-actif="processus_actif"
        :processus-options="processus_options"
        :parrain="parrain_partage"
    />

    <TransfertVehiculeDialog
        v-if="livreurATransferer"
        v-model:visible="showTransfertDialog"
        :livreur-id="livreurATransferer"
    />

    <ParrainDialog
        v-model:visible="showParrainDialog"
        :vehicule-id="vehicule.id"
        :mode="parrainDialogMode"
        :part-positive="parrainAUnePart"
        :peut-definir-part="can('equipes-livraison.update')"
        :a-une-equipe="!!vehicule.equipe_id"
        @definir-part="editionPartParrain = true"
        :parrain-actuel="
            vehicule.parrain_id
                ? {
                      nom_complet: vehicule.parrain_nom_complet,
                      telephone: vehicule.parrain_telephone,
                      code_pays: vehicule.parrain_code_pays,
                      code_phone_pays: vehicule.parrain_code_phone_pays,
                      ville: vehicule.parrain_ville,
                      pays: vehicule.parrain_pays,
                      adresse: vehicule.parrain_adresse,
                  }
                : null
        "
    />
</template>

<style scoped>
@media (max-width: 639px) {
    .vehicule-detail [data-info-grid] {
        gap: 0;
    }
    .vehicule-detail
        [data-info-grid]
        > div:not(.hidden):not([data-derogation]) {
        display: grid;
        grid-template-columns: 7rem minmax(0, 1fr);
        align-items: start;
        gap: 0.25rem 0.75rem;
        border: 0;
        border-top: 1px solid var(--border);
        border-radius: 0;
        padding: 0.875rem 0;
        background: transparent;
    }
    .vehicule-detail
        [data-info-grid]
        > div:not([data-derogation])
        > :first-child {
        grid-column: 1;
    }
    .vehicule-detail
        [data-info-grid]
        > div:not([data-derogation])
        > :not(:first-child) {
        grid-column: 2;
        margin-top: 0;
    }
    .vehicule-detail [data-info-grid] > [data-derogation] {
        margin-top: 0.75rem;
    }
    .vehicule-detail [data-mobile-cards],
    .vehicule-detail [data-mobile-cards] tbody {
        display: block;
        min-width: 0;
        table-layout: auto;
    }
    .vehicule-detail [data-mobile-cards] colgroup,
    .vehicule-detail [data-mobile-cards] thead {
        display: none;
    }
    .vehicule-detail [data-mobile-cards] tbody tr {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 0.75rem;
        padding: 1rem;
    }
    .vehicule-detail [data-mobile-cards] td {
        display: block;
        min-width: 0;
        padding: 0;
        overflow-wrap: anywhere;
    }
    .vehicule-detail [data-mobile-cards] td::before {
        content: attr(data-label);
        display: block;
        margin-bottom: 0.25rem;
        color: var(--muted-foreground);
        font: 400 0.75rem var(--font-sans);
    }
    .vehicule-detail [data-mobile-cards] td:first-child,
    .vehicule-detail [data-mobile-cards] td[data-wide] {
        grid-column: 1 / -1;
    }
    .vehicule-detail [data-mobile-cards] td:first-child::before,
    .vehicule-detail [data-mobile-cards] td:not([data-label])::before {
        display: none;
    }
    .vehicule-detail :deep(button:not([role='switch'])) {
        min-height: 44px;
    }
}
</style>
