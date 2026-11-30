<script setup lang="ts">
import AuditDrawer from '@/components/AuditDrawer.vue';
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import ListPageActions from '@/components/ListPageActions.vue';
import PaymentCard from '@/components/payment/PaymentCard.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { usePaiementSalaire } from '@/composables/usePaiementSalaire';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import type { TresorerieFiche } from '@/types/commission';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    CircleCheck,
    Download,
    Eye,
    FileText,
    HandCoins,
    History,
    ListTree,
    MoreHorizontal,
    RefreshCw,
    Users,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface ElementTransmis {
    libelle: string;
    du: string;
    au: string;
    jours: number;
    detail_calcul: string;
    montant: number;
    avantage_nature: boolean;
}

interface VersionTransmission {
    id: string;
    version: number;
    statut: string;
    nb_salaries: number;
    total_verse: number;
    total_valorise: number;
    transmise_le?: string | null;
    reprise_le?: string | null;
    reprise_par?: string | null;
}

interface LignePaie {
    id: string;
    employe_id: string;
    employe_nom: string;
    poste: string;
    site: string;
    salaire_base: number;
    brut: number;
    total_primes: number;
    total_avantages_nature: number;
    total_avances: number;
    total_retenues: number;
    deductions: number;
    net: number;
    deja_paye: number;
    reste_a_payer: number;
    statut: string;
    statut_label: string;
    peut_payer: boolean;
    // Moyens de l'agence et caisse du payeur ; null si l'utilisateur ne peut pas payer cette ligne.
    tresorerie: TresorerieFiche | null;
    elements: ElementTransmis[];
}

const props = defineProps<{
    lignes: LignePaie[];
    kpis: {
        nb_salaries: number;
        total_brut: number;
        total_net: number;
        total_avantages_nature: number;
        total_paye: number;
        total_reste: number;
    };
    periode: {
        id: string;
        mois: number;
        annee: number;
        /** 0 = mois entier, 1 ou 2 au rythme « deux fois par mois » (ADR 0073). */
        quinzaine?: number;
        label: string;
        statut: string | null;
        statut_label: string | null;
        payable: boolean;
    } | null;
    reprise: {
        courante: VersionTransmission | null;
        reprise: VersionTransmission | null;
        // Brouillon RH en lecture seule : provisoire, jamais repris ni payé (ADR 0047).
        brouillon: {
            version: number;
            nb_salaries: number;
            total_verse: number;
            total_valorise: number;
            nb_anomalies_bloquantes: number;
            a_jour: boolean;
            preparee_le: string | null;
        } | null;
        a_jour: boolean;
        a_reprendre: boolean;
        etape: { code: string; label: string };
    };
    can_reprendre: boolean;
    can_valider_periode: boolean;
    periodes_disponibles: {
        mois: number;
        annee: number;
        quinzaine?: number;
        label: string;
    }[];
    filtre_mois: number;
    filtre_annee: number;
    /** Quinzaine affichée (0 = mois entier). */
    filtre_quinzaine?: number;
    /** Quinzaines du mois s'il est payé deux fois ; vide pour un mois payé une fois. */
    quinzaines?: { value: string; label: string }[];
    filtre_statut: string;
    filtre_site_ids: string[];
    search: string;
    sites: { id: string; nom: string }[];
    can_payer: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Comptabilité' },
    { title: 'Paiement salaire', href: '/backoffice/comptabilite/salaires' },
];

const MOIS_LABELS = [
    '',
    'Janvier',
    'Février',
    'Mars',
    'Avril',
    'Mai',
    'Juin',
    'Juillet',
    'Août',
    'Septembre',
    'Octobre',
    'Novembre',
    'Décembre',
];
const MOIS_OPTIONS = MOIS_LABELS.slice(1).map((label, i) => ({
    value: i + 1,
    label,
}));
const ANNEES = Array.from({ length: 5 }, (_, i) => {
    const y = new Date().getFullYear() - i;
    return { value: y, label: String(y) };
});

// Ordre du tiroir (standard A2) : Agence (DataFilters) → Statut → période de paie (mois, année,
// quinzaine si le mois est payé deux fois, ADR 0073).
const filterFields = computed((): FilterField[] => [
    {
        key: 'statut',
        label: 'Statut',
        type: 'select' as const,
        options: [
            { value: 'en_attente', label: 'En attente' },
            { value: 'calcule', label: 'Calculé' },
            { value: 'partiellement_paye', label: 'Part. payé' },
            { value: 'paye', label: 'Payé' },
        ],
    },
    {
        key: 'mois',
        label: 'Mois',
        type: 'select',
        options: MOIS_OPTIONS.map((m) => ({
            value: String(m.value),
            label: m.label,
        })),
    },
    {
        key: 'annee',
        label: 'Année',
        type: 'select',
        options: ANNEES.map((a) => ({
            value: String(a.value),
            label: a.label,
        })),
    },
    ...((props.quinzaines ?? []).length > 0
        ? [
              {
                  key: 'quinzaine',
                  label: 'Quinzaine',
                  type: 'select' as const,
                  options: props.quinzaines ?? [],
              },
          ]
        : []),
]);

const currentFilters = computed(() => ({
    mois: String(props.filtre_mois),
    annee: String(props.filtre_annee),
    quinzaine: props.filtre_quinzaine ? String(props.filtre_quinzaine) : '',
    statut: props.filtre_statut ?? '',
    site_ids: props.filtre_site_ids ?? [],
}));

// Les exports reprennent les filtres de l'écran ; le serveur applique en plus le périmètre d'agences.
function buildParams() {
    const p = new URLSearchParams();
    p.set('mois', String(props.filtre_mois));
    p.set('annee', String(props.filtre_annee));
    if (props.filtre_quinzaine)
        p.set('quinzaine', String(props.filtre_quinzaine));
    if (props.filtre_statut) p.set('statut', props.filtre_statut);
    (props.filtre_site_ids ?? []).forEach((id) => p.append('site_ids[]', id));
    return p;
}

const showValidation = ref(false);
const validationEnCours = ref(false);
const validationErreur = ref('');
const CROIX_INACTIVE =
    '[&>button:last-child]:pointer-events-none [&>button:last-child]:opacity-40';

function ouvrirValidation() {
    validationErreur.value = '';
    showValidation.value = true;
}

function validerPeriode() {
    if (!props.periode) return;
    validationEnCours.value = true;
    validationErreur.value = '';
    router.post(
        `/backoffice/comptabilite/salaires/periodes/${props.periode.id}/valider`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                showValidation.value = false;
            },
            onError: (e) => {
                validationErreur.value =
                    (e as Record<string, string>).periode ??
                    'La période n’a pas pu être validée.';
            },
            onFinish: () => {
                validationEnCours.value = false;
            },
        },
    );
}

const showReprise = ref(false);
const repriseEnCours = ref(false);
const repriseErreur = ref('');

function ouvrirReprise() {
    repriseErreur.value = '';
    showReprise.value = true;
}

function reprendreTransmission() {
    if (!props.periode || !props.reprise.courante) return;
    repriseEnCours.value = true;
    repriseErreur.value = '';
    router.post(
        `/backoffice/comptabilite/salaires/periodes/${props.periode.id}/reprendre`,
        { transmission_id: props.reprise.courante.id },
        {
            preserveScroll: true,
            onSuccess: () => {
                showReprise.value = false;
            },
            onError: (e) => {
                repriseErreur.value =
                    (e as Record<string, string>).reprise ??
                    'La transmission n’a pas pu être reprise.';
            },
            onFinish: () => {
                repriseEnCours.value = false;
            },
        },
    );
}

const showElements = ref(false);
const elementsLigne = ref<LignePaie | null>(null);

function openElements(l: LignePaie) {
    elementsLigne.value = l;
    showElements.value = true;
}

function exportExcel() {
    window.open(
        '/backoffice/comptabilite/salaires/export/excel?' + buildParams(),
        '_blank',
    );
}
function exportPdf() {
    window.open(
        '/backoffice/comptabilite/salaires/export/pdf?' + buildParams(),
        '_blank',
    );
}

// Menu d'une ligne : PDF de la période affichée entière, quinzaine comprise (ADR 0073).
const urlPdfPeriode = computed(
    () =>
        `/backoffice/comptabilite/salaires/export/pdf?mois=${props.filtre_mois}&annee=${props.filtre_annee}` +
        (props.filtre_quinzaine ? `&quinzaine=${props.filtre_quinzaine}` : ''),
);

const paiement = usePaiementSalaire();

const showAudit = ref(false);
const auditLigneId = ref('');
const auditLigneNom = ref('');

function openAudit(l: LignePaie) {
    auditLigneId.value = l.id;
    auditLigneNom.value = l.employe_nom;
    showAudit.value = true;
}

function openPaiement(ligne: LignePaie) {
    if (!ligne.tresorerie) return;
    paiement.open({
        url: `/backoffice/comptabilite/salaires/${ligne.id}/payer`,
        beneficiaire_nom: ligne.employe_nom,
        periode: props.periode?.label,
        montant_du: ligne.net,
        deja_paye: ligne.deja_paye,
        reste: ligne.reste_a_payer,
        tresorerie: ligne.tresorerie,
    });
}

function statutDotClass(s: string) {
    return (
        (
            {
                paye: 'bg-emerald-500',
                partiellement_paye: 'bg-amber-500',
                calcule: 'bg-blue-500',
                en_attente: 'bg-zinc-400 dark:bg-zinc-500',
            } as Record<string, string>
        )[s] ?? 'bg-zinc-400 dark:bg-zinc-500'
    );
}

function fmt(val: number | null | undefined) {
    return (
        new Intl.NumberFormat('fr-FR').format(
            Math.round(Math.abs(Number(val ?? 0))),
        ) + ' GNF'
    );
}

const kpiDeductions = computed(() =>
    props.lignes.reduce((s, l) => s + (l.deductions ?? 0), 0),
);

// Libellé de la période affichée : le mois, ou le mois et sa quinzaine (ADR 0073).
const periodeCourante = computed(
    () =>
        props.periode?.label ??
        `${MOIS_LABELS[props.filtre_mois]} ${props.filtre_annee}`,
);
</script>

<template>
    <Head title="Paiement salaire — Comptabilité" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-6 p-6">
            <!-- En-tête -->
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">
                        Paiement salaire
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ periodeCourante }} · {{ kpis.nb_salaries }} salarié{{
                            kpis.nb_salaries !== 1 ? 's' : ''
                        }}
                    </p>
                    <div
                        v-if="periode?.statut"
                        class="mt-2 flex flex-wrap items-center gap-2 text-sm"
                        data-testid="salaire-periode-statut"
                    >
                        <StatusDot
                            :status="periode.statut"
                            :label="periode.statut_label ?? periode.statut"
                        />
                        <span
                            v-if="!periode.payable"
                            class="text-xs text-muted-foreground"
                        >
                            Les salaires seront payables une fois la période
                            validée.
                        </span>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <Button
                        v-if="can_reprendre"
                        data-testid="salaire-reprendre-transmission"
                        @click="ouvrirReprise"
                    >
                        <RefreshCw class="mr-1.5 h-4 w-4" />
                        Reprendre la transmission RH
                    </Button>
                    <Button
                        v-if="can_valider_periode"
                        data-testid="salaire-valider-periode"
                        @click="ouvrirValidation"
                    >
                        <CircleCheck class="mr-1.5 h-4 w-4" />
                        Valider la période
                    </Button>
                    <ListPageActions>
                        <template #export>
                            <button
                                type="button"
                                class="inline-flex items-center gap-2 rounded-lg border bg-card px-3 py-2 text-sm hover:bg-muted/50 disabled:opacity-40"
                                :disabled="!periode"
                                @click="exportExcel"
                            >
                                <Download class="h-4 w-4" />
                                Excel
                            </button>
                            <button
                                type="button"
                                class="inline-flex items-center gap-2 rounded-lg border bg-card px-3 py-2 text-sm hover:bg-muted/50 disabled:opacity-40"
                                :disabled="!periode"
                                @click="exportPdf"
                            >
                                <FileText class="h-4 w-4" />
                                PDF
                            </button>
                        </template>
                        <template #filters>
                            <DataFilters
                                trigger-only
                                url="/backoffice/comptabilite/salaires"
                                :values="currentFilters"
                                :fields="filterFields"
                                :sites="sites"
                                :result-count="lignes.length"
                            />
                        </template>
                    </ListPageActions>
                </div>
            </div>

            <!-- Paie RH du mois : étape et brouillon provisoire (ADR 0047) -->
            <div
                class="flex flex-wrap items-center gap-2 text-sm"
                data-testid="salaire-etape-paie"
            >
                <span class="text-muted-foreground"
                    >Paie RH de la période :</span
                >
                <StatusDot
                    :status="reprise.etape.code"
                    :label="reprise.etape.label"
                />
            </div>
            <div
                v-if="!reprise.courante && reprise.brouillon"
                class="rounded-lg border bg-muted/40 px-4 py-3 text-sm"
                data-testid="salaire-brouillon-rh"
            >
                <p>
                    <strong>Provisoire</strong> — version
                    {{ reprise.brouillon.version }} en brouillon côté RH :
                    {{ reprise.brouillon.nb_salaries }} salarié{{
                        reprise.brouillon.nb_salaries !== 1 ? 's' : ''
                    }}, {{ fmt(reprise.brouillon.total_verse) }} à
                    verser<template v-if="reprise.brouillon.total_valorise > 0"
                        >,
                        {{ fmt(reprise.brouillon.total_valorise) }} d’avantages
                        en nature</template
                    >.
                </p>
                <p class="mt-1 text-xs text-muted-foreground">
                    <template v-if="!reprise.brouillon.a_jour"
                        >Des données RH ont changé depuis le dernier calcul :
                        les RH doivent le recalculer. </template
                    ><template
                        v-else-if="
                            reprise.brouillon.nb_anomalies_bloquantes > 0
                        "
                        >{{
                            reprise.brouillon.nb_anomalies_bloquantes
                        }}
                        anomalie(s) bloquante(s) à corriger côté RH. </template
                    >Ces montants ne peuvent être ni repris ni payés avant leur
                    validation par les RH.
                </p>
            </div>
            <div
                v-else-if="!reprise.courante"
                class="rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100"
                data-testid="salaire-transmission-etat"
            >
                Aucune paie RH pour {{ periodeCourante }}. La paie se prépare à
                partir de la version validée par les RH (RH → Transmission de
                paie) : elle apparaît ici dès sa validation.
            </div>
            <div
                v-else-if="reprise.a_reprendre"
                class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100"
                data-testid="salaire-transmission-etat"
            >
                <template v-if="reprise.reprise">
                    Les RH ont validé la version
                    {{ reprise.courante.version }} le
                    {{ reprise.courante.transmise_le }}. La paie affichée vient
                    encore de la version {{ reprise.reprise.version }} :
                    reprenez la nouvelle version avant de valider la période.
                </template>
                <template v-else>
                    Version {{ reprise.courante.version }} validée par les RH le
                    {{ reprise.courante.transmise_le }} :
                    {{ reprise.courante.nb_salaries }} salarié{{
                        reprise.courante.nb_salaries !== 1 ? 's' : ''
                    }}, {{ fmt(reprise.courante.total_verse) }} à verser. Elle
                    doit être reprise pour préparer la paie.
                </template>
            </div>
            <div
                v-else-if="reprise.reprise"
                class="rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100"
                data-testid="salaire-transmission-etat"
            >
                Paie préparée à partir de la version
                {{ reprise.reprise.version }} validée par les RH, reprise le
                {{ reprise.reprise.reprise_le
                }}{{
                    reprise.reprise.reprise_par
                        ? ' par ' + reprise.reprise.reprise_par
                        : ''
                }}. Les montants transmis ne se modifient pas ici.
            </div>

            <!-- KPIs -->
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
                <div class="rounded-xl border bg-card p-5 shadow-sm">
                    <p class="text-sm text-muted-foreground">Salaire brut</p>
                    <p
                        class="mt-2 text-2xl font-bold text-foreground tabular-nums"
                    >
                        {{ fmt(kpis.total_brut) }}
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        {{ lignes.length }} salarié{{
                            lignes.length !== 1 ? 's' : ''
                        }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5 shadow-sm">
                    <p class="text-sm text-muted-foreground">Déductions</p>
                    <p
                        class="mt-2 text-2xl font-bold text-red-600 tabular-nums dark:text-red-400"
                    >
                        {{
                            kpiDeductions > 0
                                ? '-' + fmt(kpiDeductions)
                                : fmt(0)
                        }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5 shadow-sm">
                    <p class="text-sm text-muted-foreground">Net à payer</p>
                    <p
                        class="mt-2 text-2xl font-bold text-foreground tabular-nums"
                    >
                        {{ fmt(kpis.total_net) }}
                    </p>
                    <p
                        v-if="kpis.total_avantages_nature > 0"
                        class="mt-0.5 text-xs text-muted-foreground"
                    >
                        Avantages en nature, hors net :
                        {{ fmt(kpis.total_avantages_nature) }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5 shadow-sm">
                    <p class="text-sm text-muted-foreground">Déjà payé</p>
                    <p
                        class="mt-2 text-2xl font-bold text-foreground tabular-nums"
                    >
                        {{ fmt(kpis.total_paye) }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5 shadow-sm">
                    <p class="text-sm text-muted-foreground">Reste à payer</p>
                    <p
                        class="mt-2 text-2xl font-bold text-foreground tabular-nums"
                    >
                        {{ fmt(kpis.total_reste) }}
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        {{ lignes.filter((l) => l.reste_a_payer > 0).length }}
                        impayé{{
                            lignes.filter((l) => l.reste_a_payer > 0).length !==
                            1
                                ? 's'
                                : ''
                        }}
                    </p>
                </div>
            </div>

            <!-- Tableau -->
            <div class="overflow-hidden rounded-xl border bg-card shadow-sm">
                <!-- Aucun résultat -->
                <div
                    v-if="lignes.length === 0"
                    class="flex flex-col items-center gap-3 py-16 text-muted-foreground"
                >
                    <Users class="h-12 w-12 opacity-30" />
                    <p v-if="!reprise.reprise" class="text-sm">
                        Aucune paie préparée : reprenez d'abord la transmission
                        RH de la période.
                    </p>
                    <p v-else class="text-sm">
                        Aucune fiche de paie pour ce filtre.
                    </p>
                </div>

                <div v-else-if="lignes.length > 0" class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b bg-muted/40">
                                <th
                                    class="px-5 py-3.5 text-left font-medium text-muted-foreground"
                                >
                                    Salarié
                                </th>
                                <th
                                    class="px-5 py-3.5 text-left font-medium text-muted-foreground"
                                >
                                    Agence
                                </th>
                                <th
                                    class="px-5 py-3.5 text-right font-medium text-muted-foreground"
                                >
                                    Salaire brut
                                </th>
                                <th
                                    class="px-5 py-3.5 text-right font-medium text-muted-foreground"
                                >
                                    Primes
                                </th>
                                <th
                                    class="px-5 py-3.5 text-right font-medium text-muted-foreground"
                                    title="Valorisés, jamais compris dans le net à payer"
                                >
                                    Avantages en nature
                                </th>
                                <th
                                    class="px-5 py-3.5 text-right font-medium text-muted-foreground"
                                >
                                    Déductions
                                </th>
                                <th
                                    class="px-5 py-3.5 text-right font-medium text-muted-foreground"
                                >
                                    Net à payer
                                </th>
                                <th
                                    class="px-5 py-3.5 text-right font-medium text-muted-foreground"
                                >
                                    Déjà payé
                                </th>
                                <th
                                    class="px-5 py-3.5 text-right font-medium text-muted-foreground"
                                >
                                    Reste à payer
                                </th>
                                <th
                                    class="px-5 py-3.5 text-left font-medium text-muted-foreground"
                                >
                                    Statut
                                </th>
                                <th class="w-10 px-4 py-3.5" />
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="l in lignes"
                                :key="l.id"
                                class="transition-colors even:bg-muted/20 hover:bg-muted/10"
                            >
                                <td class="px-5 py-3">
                                    <p class="font-semibold">
                                        {{ l.employe_nom }}
                                    </p>
                                    <p
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {{ l.poste }}
                                    </p>
                                </td>
                                <td
                                    class="px-5 py-3 text-sm text-muted-foreground"
                                >
                                    {{ l.site }}
                                </td>
                                <td
                                    class="px-5 py-3 text-right text-muted-foreground tabular-nums"
                                >
                                    {{ fmt(l.brut) }}
                                </td>
                                <td
                                    class="px-5 py-3 text-right text-muted-foreground tabular-nums"
                                >
                                    {{
                                        l.total_primes > 0
                                            ? '+' + fmt(l.total_primes)
                                            : '—'
                                    }}
                                </td>
                                <td
                                    class="px-5 py-3 text-right text-muted-foreground tabular-nums"
                                >
                                    {{
                                        l.total_avantages_nature > 0
                                            ? fmt(l.total_avantages_nature)
                                            : '—'
                                    }}
                                </td>
                                <td
                                    class="px-5 py-3 text-right font-semibold text-red-600 tabular-nums dark:text-red-400"
                                >
                                    {{
                                        l.deductions > 0
                                            ? '-' + fmt(l.deductions)
                                            : '—'
                                    }}
                                </td>
                                <td
                                    class="px-5 py-3 text-right text-muted-foreground tabular-nums"
                                >
                                    {{ fmt(l.net) }}
                                </td>
                                <td
                                    class="px-5 py-3 text-right text-muted-foreground tabular-nums"
                                >
                                    {{ fmt(l.deja_paye) }}
                                </td>
                                <td
                                    class="px-5 py-3 text-right font-bold tabular-nums"
                                >
                                    {{ fmt(l.reste_a_payer) }}
                                </td>
                                <td class="px-5 py-3">
                                    <StatusDot
                                        :label="l.statut_label"
                                        :dot-class="statutDotClass(l.statut)"
                                    />
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <DropdownMenu>
                                        <DropdownMenuTrigger as-child>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                class="h-7 w-7"
                                            >
                                                <MoreHorizontal
                                                    class="h-4 w-4"
                                                />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            align="end"
                                            class="w-48"
                                        >
                                            <DropdownMenuItem as-child>
                                                <Link
                                                    :href="`/backoffice/comptabilite/salaires/employes/${l.employe_id}`"
                                                    class="flex w-full cursor-pointer items-center"
                                                >
                                                    <Eye class="mr-2 h-4 w-4" />
                                                    Voir détail
                                                </Link>
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                v-if="l.elements.length > 0"
                                                class="cursor-pointer"
                                                @click="openElements(l)"
                                            >
                                                <ListTree
                                                    class="mr-2 h-4 w-4"
                                                />
                                                Détail transmis par les RH
                                            </DropdownMenuItem>
                                            <DropdownMenuSeparator />
                                            <template
                                                v-if="
                                                    can_payer &&
                                                    l.peut_payer &&
                                                    l.tresorerie &&
                                                    l.reste_a_payer > 0
                                                "
                                            >
                                                <DropdownMenuItem
                                                    class="cursor-pointer"
                                                    @click="openPaiement(l)"
                                                >
                                                    <HandCoins
                                                        class="mr-2 h-4 w-4"
                                                    />
                                                    Payer
                                                </DropdownMenuItem>
                                                <DropdownMenuSeparator />
                                            </template>
                                            <DropdownMenuItem
                                                class="cursor-pointer"
                                                @click="openAudit(l)"
                                            >
                                                <History class="mr-2 h-4 w-4" />
                                                Historique
                                            </DropdownMenuItem>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem as-child>
                                                <a
                                                    :href="urlPdfPeriode"
                                                    data-testid="salaire-ligne-pdf"
                                                    target="_blank"
                                                    class="flex w-full cursor-pointer items-center"
                                                >
                                                    <FileText
                                                        class="mr-2 h-4 w-4"
                                                    />
                                                    Exporter PDF
                                                </a>
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>

    <PaymentCard
        v-if="paiement.salaire.value"
        v-model:visible="paiement.visible.value"
        title="Payer un salaire"
        :info-rows="paiement.infoRows.value"
        sens="decaissement"
        solde-label="Reste à payer"
        :solde="paiement.salaire.value.reste"
        :moyens="paiement.salaire.value.tresorerie.moyens"
        :especes-disponibles="
            paiement.salaire.value.tresorerie.especes_disponibles
        "
        :solde-especes="paiement.salaire.value.tresorerie.solde_especes"
        :processing="paiement.processing.value"
        :errors="paiement.errors.value"
        @submit="paiement.submit"
    />

    <Dialog
        :open="showValidation"
        @update:open="
            (ouvert: boolean) => {
                if (!ouvert && !validationEnCours) showValidation = false;
            }
        "
    >
        <DialogContent
            class="sm:max-w-md"
            :class="{ [CROIX_INACTIVE]: validationEnCours }"
        >
            <DialogHeader>
                <DialogTitle
                    >Valider la période {{ periode?.label }} ?</DialogTitle
                >
                <DialogDescription>
                    Les montants affichés deviennent définitifs : les variables
                    de paie ne pourront plus être modifiées et les salaires
                    pourront être payés.
                </DialogDescription>
            </DialogHeader>
            <p
                v-if="validationErreur"
                class="text-sm text-red-600 dark:text-red-400"
            >
                {{ validationErreur }}
            </p>
            <DialogFooter>
                <Button
                    variant="outline"
                    :disabled="validationEnCours"
                    @click="showValidation = false"
                >
                    Annuler
                </Button>
                <Button
                    :disabled="validationEnCours"
                    :aria-busy="validationEnCours"
                    data-testid="salaire-valider-periode-confirmer"
                    @click="validerPeriode"
                >
                    <Spinner v-if="validationEnCours" class="mr-1.5" />
                    Valider
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="showReprise"
        @update:open="
            (ouvert: boolean) => {
                if (!ouvert && !repriseEnCours) showReprise = false;
            }
        "
    >
        <DialogContent
            class="sm:max-w-md"
            :class="{ [CROIX_INACTIVE]: repriseEnCours }"
        >
            <DialogHeader>
                <DialogTitle>
                    Reprendre la version {{ reprise.courante?.version }} ?
                </DialogTitle>
                <DialogDescription>
                    Les montants transmis par les RH ({{
                        reprise.courante?.nb_salaries
                    }}
                    salarié{{ reprise.courante?.nb_salaries !== 1 ? 's' : '' }},
                    {{ fmt(reprise.courante?.total_verse) }} à verser) sont
                    copiés tels quels dans la paie de {{ periodeCourante }},
                    puis les retenues issues des dépenses validées sont
                    déduites. Les avantages en nature restent hors du net à
                    payer.
                    <template v-if="reprise.reprise">
                        Les lignes de la version
                        {{ reprise.reprise.version }} sont remplacées.
                    </template>
                </DialogDescription>
            </DialogHeader>
            <p
                v-if="repriseErreur"
                class="text-sm text-red-600 dark:text-red-400"
            >
                {{ repriseErreur }}
            </p>
            <DialogFooter>
                <Button
                    variant="outline"
                    :disabled="repriseEnCours"
                    @click="showReprise = false"
                >
                    Annuler
                </Button>
                <Button
                    :disabled="repriseEnCours"
                    :aria-busy="repriseEnCours"
                    data-testid="salaire-reprendre-transmission-confirmer"
                    @click="reprendreTransmission"
                >
                    <Spinner v-if="repriseEnCours" class="mr-1.5" />
                    Reprendre
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="showElements">
        <DialogContent class="sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>
                    Détail transmis — {{ elementsLigne?.employe_nom }}
                </DialogTitle>
                <DialogDescription>
                    Version {{ reprise.reprise?.version }} transmise par les RH,
                    figée. Les avantages en nature sont valorisés, hors net à
                    payer.
                </DialogDescription>
            </DialogHeader>
            <div class="max-h-[60vh] overflow-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b text-left text-muted-foreground">
                            <th class="py-2 pr-3 font-medium">Élément</th>
                            <th class="py-2 pr-3 font-medium">Période</th>
                            <th class="py-2 pr-3 font-medium">Calcul</th>
                            <th class="py-2 text-right font-medium">Montant</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="(e, i) in elementsLigne?.elements ?? []"
                            :key="i"
                        >
                            <td class="py-2 pr-3">
                                {{ e.libelle }}
                                <span
                                    v-if="e.avantage_nature"
                                    class="block text-xs text-muted-foreground"
                                >
                                    Avantage en nature — hors net
                                </span>
                            </td>
                            <td class="py-2 pr-3 whitespace-nowrap">
                                {{ e.du }} → {{ e.au }} ({{ e.jours }} j)
                            </td>
                            <td class="py-2 pr-3 text-xs text-muted-foreground">
                                {{ e.detail_calcul }}
                            </td>
                            <td class="py-2 text-right tabular-nums">
                                {{ fmt(e.montant) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </DialogContent>
    </Dialog>

    <AuditDrawer
        v-model:visible="showAudit"
        :title="`Historique — ${auditLigneNom}`"
        auditable-type="App\Models\PaieLigne"
        :auditable-id="auditLigneId"
        module="salaires"
    />
</template>
