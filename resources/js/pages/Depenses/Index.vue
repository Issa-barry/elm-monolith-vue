<script setup lang="ts">
import AuditDrawer from '@/components/AuditDrawer.vue';
import ConcerneDetailDialog from '@/components/Depenses/ConcerneDetailDialog.vue';
import VehiculeDetailDialog from '@/components/Depenses/VehiculeDetailDialog.vue';
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import ListPageActions from '@/components/ListPageActions.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatGNF, formatPhoneDisplay } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import {
    estImputationStock,
    type LigneListeDepenses,
    type OrigineDepenses,
} from '@/types/depense';
import { Head, Link, router } from '@inertiajs/vue3';
import { useMediaQuery } from '@vueuse/core';
import {
    AlertTriangle,
    ArrowLeft,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Download,
    ExternalLink,
    Eye,
    FileSpreadsheet,
    MoreHorizontal,
    Plus,
    Printer,
    Receipt,
} from 'lucide-vue-next';
import { useToast } from 'primevue/usetoast';
import { computed, ref } from 'vue';
import DepenseActions from './partials/DepenseActions.vue';
import MobileDepenseList from './partials/MobileDepenseList.vue';

interface Option {
    value: string;
    label: string;
}

interface Paginator {
    data: LigneListeDepenses[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
    total: number;
}

interface TypeOption {
    id: string;
    libelle: string;
    categorie: string;
}

const props = defineProps<{
    depenses: Paginator;
    types: TypeOption[];
    sites: { id: string; nom: string }[];
    voit_toutes_agences: boolean;
    proprietaires: { value: string; label: string; recherche: string }[];
    vehicules: {
        value: string;
        label: string;
        proprietaire_id: string | null;
    }[];
    categories: Option[];
    statuts: Option[];
    filters: {
        search?: string;
        type?: string;
        statut?: string;
        categorie?: string;
        site_ids?: string[];
        periode?: string;
        date_debut?: string;
        date_fin?: string;
        vehicule?: string;
        proprietaire_id?: string;
        vehicule_ids?: string[];
        concerne?: string;
        telephone_concerne?: string;
        montant?: string;
        origine?: OrigineDepenses;
        statut_imputation?: string;
    };
    stats: {
        total: number;
        montant_total: number;
        en_attente: number;
        validees: number;
    };
    can_create: boolean;
    // ADR 0083 : origine de la liste et imputations issues du stock (lecture seule).
    origine: OrigineDepenses;
    peut_voir_imputations_stock: boolean;
    statuts_imputation: Option[];
    stats_imputations_stock: {
        total: number;
        valeur_remise: number;
        valeur_retournee: number;
        net_imputable: number;
    } | null;
}>();

// `saisies` : la liste actuelle, à l'identique (DEPIMP-001). `stock` et `toutes` ajoutent les
// colonnes des imputations (DEPIMP-030) ; les deux familles ne sont jamais additionnées.
const consolidee = computed(() => props.origine !== 'saisies');
const vueStock = computed(() => props.origine === 'stock');
// Colonne Origine : seulement en « Toutes » ; en « Issues du stock », toutes les lignes ont la même.
const colonneOrigine = computed(() => props.origine === 'toutes');
const nombreColonnes = computed(() => {
    if (!consolidee.value) return 9;
    return colonneOrigine.value ? 15 : 14;
});

const libelleTotal = computed(() => {
    const n = props.depenses.total;
    const s = n !== 1 ? 's' : '';
    if (props.origine === 'stock') return `${n} sortie${s} de stock`;
    if (props.origine === 'toutes') return `${n} ligne${s}`;
    return `${n} dépense${s}`;
});

const statsStock = computed(
    () =>
        props.stats_imputations_stock ?? {
            total: 0,
            valeur_remise: 0,
            valeur_retournee: 0,
            net_imputable: 0,
        },
);

function lienBon(sortieId: string): string {
    return `/backoffice/stock/sorties/${sortieId}`;
}

const toast = useToast();
const isMobile = useMediaQuery('(max-width: 639px)');

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Dépenses', href: '/backoffice/depenses' },
];

function currentParams() {
    return {
        search: props.filters.search || undefined,
        type: props.filters.type || undefined,
        statut: props.filters.statut || undefined,
        categorie: props.filters.categorie || undefined,
        // Clé seule pour une période rapide ; dates seules pour une période personnalisée.
        periode:
            props.filters.periode &&
            !['tout', 'personnalisee'].includes(props.filters.periode)
                ? props.filters.periode
                : undefined,
        date_debut: props.filters.date_debut || undefined,
        date_fin: props.filters.date_fin || undefined,
        vehicule: props.filters.vehicule || undefined,
        proprietaire_id: props.filters.proprietaire_id || undefined,
        concerne: props.filters.concerne || undefined,
        telephone_concerne: props.filters.telephone_concerne || undefined,
        montant: props.filters.montant || undefined,
        origine: props.origine !== 'saisies' ? props.origine : undefined,
        statut_imputation: props.filters.statut_imputation || undefined,
    };
}

const filterValues = computed(() => ({
    search: props.filters.search ?? '',
    type: props.filters.type ?? '',
    statut: props.filters.statut ?? '',
    categorie: props.filters.categorie ?? '',
    site_ids: props.filters.site_ids ?? [],
    periode: props.filters.periode ?? 'tout',
    date_debut: props.filters.date_debut ?? '',
    date_fin: props.filters.date_fin ?? '',
    vehicule: props.filters.vehicule ?? '',
    proprietaire_id: props.filters.proprietaire_id ?? '',
    vehicule_ids: props.filters.vehicule_ids ?? [],
    concerne: props.filters.concerne ?? '',
    telephone_concerne: props.filters.telephone_concerne ?? '',
    montant: props.filters.montant ?? '',
    // « Dépenses saisies » = valeur vide : aucune origine dans l'adresse, comme aujourd'hui.
    origine: props.origine !== 'saisies' ? props.origine : '',
    statut_imputation: props.filters.statut_imputation ?? '',
}));

const STATUT_IMPUTATION_REQUIERT = ['stock', 'toutes'];

const filterFields = computed<FilterField[]>(() => [
    {
        key: 'statut',
        label: 'Statut',
        type: 'select',
        options: [
            { value: '', label: 'Tous les statuts' },
            ...props.statuts.map((s) => ({ value: s.value, label: s.label })),
        ],
    },
    {
        key: 'search',
        label: 'Rechercher',
        type: 'text',
        placeholder: 'Rechercher...',
    },
    { key: 'periode', label: 'Période', type: 'period', defaultValue: 'tout' },
    // Origine (ADR 0083, DEPIMP-023) : proposée seulement avec la permission des bons de sortie ;
    // le serveur applique la même règle.
    ...(props.peut_voir_imputations_stock
        ? [
              {
                  key: 'origine',
                  label: 'Origine',
                  type: 'select' as const,
                  placeholder: 'Dépenses saisies',
                  options: [
                      { value: '', label: 'Dépenses saisies' },
                      { value: 'stock', label: 'Issues du stock' },
                      { value: 'toutes', label: 'Toutes' },
                  ],
              },
          ]
        : []),
    {
        key: 'concerne',
        label: 'Concerné',
        type: 'autocomplete',
        placeholder: 'Nom ou prénom…',
        suggestionsUrl: '/backoffice/depenses/suggestions',
        suggestionsField: 'concerne',
    },
    {
        key: 'telephone_concerne',
        label: 'Téléphone',
        type: 'autocomplete',
        placeholder: 'Ex: 622…',
        suggestionsUrl: '/backoffice/depenses/suggestions',
        suggestionsField: 'telephone_concerne',
    },
    // Propriétaire → véhicules : indépendant du concerné de la dépense, il ne sert qu'à
    // restreindre la liste des véhicules (cf. docs/depenses-filtres.md).
    {
        key: 'proprietaire_id',
        label: 'Propriétaire du véhicule',
        type: 'select',
        searchable: true,
        placeholder: 'Nom, prénom ou téléphone…',
        options: props.proprietaires,
        aide: props.peut_voir_imputations_stock
            ? 'Dépenses saisies : véhicules que le propriétaire possède aujourd’hui. Sorties de stock : propriétaire enregistré au moment de la remise, même si le véhicule a changé de propriétaire depuis.'
            : undefined,
    },
    {
        key: 'vehicule_ids',
        label: 'Véhicule',
        type: 'multi-select',
        searchable: true,
        placeholder: 'Tous les véhicules',
        optionsFrom: (values) => {
            const proprietaireId = (values.proprietaire_id as string[])?.[0];
            return proprietaireId
                ? props.vehicules.filter(
                      (v) => v.proprietaire_id === proprietaireId,
                  )
                : props.vehicules;
        },
    },
    {
        key: 'type',
        label: 'Type de dépense',
        type: 'select',
        options: [
            { value: '', label: 'Tous les types' },
            ...props.types.map((t) => ({ value: t.id, label: t.libelle })),
        ],
    },
    {
        key: 'categorie',
        label: 'Catégorie concerné',
        type: 'select',
        options: [
            { value: '', label: 'Toutes les catégories' },
            ...props.categories.map((c) => ({
                value: c.value,
                label: c.label,
            })),
        ],
    },
    {
        key: 'montant',
        label: 'Montant exact (GNF)',
        type: 'number',
        placeholder: '0',
    },
    // Statut d'imputation (ADR 0083) : ne concerne que les lignes issues du stock ; ses choix
    // n'apparaissent qu'avec l'origine « Issues du stock » ou « Toutes » (un choix devenu
    // impossible est retiré par DataFilters, jamais envoyé en silence).
    ...(props.peut_voir_imputations_stock
        ? [
              {
                  key: 'statut_imputation',
                  label: 'Statut d’imputation (sorties de stock)',
                  type: 'select' as const,
                  placeholder: 'Tous les statuts d’imputation',
                  optionsFrom: (values: Record<string, unknown>) => {
                      const origine = (
                          values.origine as string[] | undefined
                      )?.[0];
                      return origine &&
                          STATUT_IMPUTATION_REQUIERT.includes(origine)
                          ? [
                                {
                                    value: '',
                                    label: 'Tous les statuts d’imputation',
                                },
                                ...props.statuts_imputation,
                            ]
                          : [];
                  },
              },
          ]
        : []),
]);

function buildExportParams(): URLSearchParams {
    const params = new URLSearchParams();
    const p = currentParams();
    Object.entries(p).forEach(([k, v]) => {
        if (v) params.set(k, v);
    });
    (props.filters.site_ids ?? []).forEach((id) => {
        params.append('site_ids[]', id);
    });
    (props.filters.vehicule_ids ?? []).forEach((id) => {
        params.append('vehicule_ids[]', id);
    });
    return params;
}

function exportExcel() {
    const params = buildExportParams();
    window.location.href = `/backoffice/depenses/export/excel?${params.toString()}`;
}

function imprimer() {
    const params = buildExportParams();
    window.open(`/backoffice/depenses/imprimer?${params.toString()}`, '_blank');
}

// ── Popup concerné ──────────────────────────────────────────────────────────
const showConcerneDialog = ref(false);
const popupConcerneType = ref<string | null>(null);
const popupConcerneId = ref<string | null>(null);

function openConcerneDialog(d: LigneListeDepenses) {
    if (
        !d.beneficiaire_id ||
        !d.beneficiaire_type ||
        d.beneficiaire_type === 'vehicule'
    )
        return;
    popupConcerneType.value = d.beneficiaire_type;
    popupConcerneId.value = d.beneficiaire_id;
    showConcerneDialog.value = true;
}

// ── Popup véhicule ──────────────────────────────────────────────────────────
const showVehiculeDialog = ref(false);
const popupVehiculeId = ref<string | null>(null);

function openVehiculeDialog(d: LigneListeDepenses) {
    if (!d.vehicule_id) return;
    popupVehiculeId.value = d.vehicule_id;
    showVehiculeDialog.value = true;
}

// ── Rejet ──────────────────────────────────────────────────────────────────
const rejectingDepenseId = ref<string | null>(null);
const rejectMotif = ref('');
const rejectCommentaire = ref('');
const rejectErrors = ref<{ motif?: string; commentaire?: string }>({});
const rejectProcessing = ref(false);

const showAudit = ref(false);
const auditDepenseId = ref('');

function openAudit(id: string) {
    auditDepenseId.value = id;
    showAudit.value = true;
}

function soumettre(id: string) {
    router.patch(
        `/backoffice/depenses/${id}/soumettre`,
        {},
        {
            preserveScroll: true,
            onSuccess: () =>
                toast.add({
                    severity: 'success',
                    summary: 'Soumise',
                    detail: 'Dépense soumise pour validation.',
                    life: 3000,
                }),
        },
    );
}

function valider(id: string) {
    router.patch(
        `/backoffice/depenses/${id}/valider`,
        {},
        {
            preserveScroll: true,
            onSuccess: () =>
                toast.add({
                    severity: 'success',
                    summary: 'Validée',
                    detail: 'Dépense validée avec succès.',
                    life: 3000,
                }),
        },
    );
}

function rejeter(id: string) {
    rejectingDepenseId.value = id;
    rejectMotif.value = '';
    rejectCommentaire.value = '';
    rejectErrors.value = {};
}

function fermerModalRejet() {
    if (rejectProcessing.value) return;
    rejectingDepenseId.value = null;
    rejectMotif.value = '';
    rejectCommentaire.value = '';
    rejectErrors.value = {};
}

function confirmerRejet() {
    rejectErrors.value = {};

    if (!rejectMotif.value) {
        rejectErrors.value.motif = 'Le motif de rejet est obligatoire.';
        return;
    }
    if (rejectMotif.value === 'Autre') {
        const trim = rejectCommentaire.value.trim();
        if (!trim) {
            rejectErrors.value.commentaire =
                'Le commentaire est obligatoire pour le motif "Autre".';
            return;
        }
        if (trim.length < 5) {
            rejectErrors.value.commentaire =
                'Le commentaire doit faire au moins 5 caractères.';
            return;
        }
    }

    rejectProcessing.value = true;
    router.patch(
        `/backoffice/depenses/${rejectingDepenseId.value}/rejeter`,
        {
            motif_rejet: rejectMotif.value,
            commentaire_rejet:
                rejectMotif.value === 'Autre'
                    ? rejectCommentaire.value.trim()
                    : null,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                rejectingDepenseId.value = null;
                toast.add({
                    severity: 'warn',
                    summary: 'Rejetée',
                    detail: 'Dépense rejetée.',
                    life: 3000,
                });
            },
            onError: (errors) => {
                if (errors.motif_rejet)
                    rejectErrors.value.motif = errors.motif_rejet;
                if (errors.commentaire_rejet)
                    rejectErrors.value.commentaire = errors.commentaire_rejet;
            },
            onFinish: () => {
                rejectProcessing.value = false;
            },
        },
    );
}

function destroy(id: string) {
    if (!confirm('Supprimer cette dépense en brouillon ?')) return;
    router.delete(`/backoffice/depenses/${id}`, { preserveScroll: true });
}

function fmt(n: number) {
    return (
        n.toLocaleString('fr-FR', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 0,
        }) + ' GNF'
    );
}

function formatPaginationLabel(label: string) {
    const el = document.createElement('div');
    el.innerHTML = label;
    return el.textContent?.trim() ?? label.trim();
}

const categorieColors: Record<string, string> = {
    interne: 'bg-muted text-muted-foreground',
    employe: 'bg-muted text-muted-foreground',
    livreur: 'bg-muted text-muted-foreground',
    proprietaire: 'bg-muted text-muted-foreground',
    vehicule: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <Head title="Dépenses" />

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <div
            class="flex min-w-0 flex-col gap-4 pt-[77px] sm:gap-6 sm:p-6"
            :class="
                props.can_create
                    ? 'pb-[calc(5.5rem+env(safe-area-inset-bottom))]'
                    : 'pb-[max(1rem,env(safe-area-inset-bottom))]'
            "
        >
            <!-- En-tête -->
            <header
                data-testid="depenses-header"
                class="fixed inset-x-0 top-0 z-20 flex flex-col gap-3 border-b bg-background px-4 py-2 sm:static sm:flex-row sm:flex-wrap sm:items-start sm:justify-between sm:border-0 sm:p-0"
            >
                <div
                    class="relative flex min-h-11 items-center justify-center sm:justify-start"
                >
                    <Link
                        href="/backoffice/dashboard"
                        aria-label="Retour au tableau de bord"
                        class="absolute left-0 flex size-11 items-center justify-center rounded-lg text-muted-foreground hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:hidden"
                        ><ArrowLeft class="size-5"
                    /></Link>
                    <div class="px-12 text-center sm:px-0 sm:text-left">
                        <h1
                            class="text-base font-semibold tracking-tight sm:text-2xl"
                        >
                            Dépenses
                        </h1>
                        <p
                            class="hidden text-xs text-muted-foreground sm:mt-1 sm:block sm:text-sm"
                            data-testid="depenses-total"
                        >
                            {{ libelleTotal }}
                        </p>
                    </div>
                    <div
                        id="depenses-mobile-tools"
                        class="absolute right-0 sm:hidden"
                    />
                </div>
                <ListPageActions
                    class="depenses-page-actions hidden w-full sm:flex sm:w-auto"
                >
                    <template #export>
                        <Teleport
                            to="#depenses-mobile-tools"
                            :disabled="!isMobile"
                            defer
                        >
                            <DropdownMenu>
                                <DropdownMenuTrigger as-child>
                                    <Button
                                        :variant="
                                            isMobile ? 'ghost' : 'outline'
                                        "
                                        size="sm"
                                        class="h-11 w-11 px-0 sm:h-8 sm:w-auto sm:px-3"
                                        :aria-label="
                                            isMobile
                                                ? 'Actions de la liste'
                                                : 'Exporter'
                                        "
                                        data-testid="depenses-export-trigger"
                                    >
                                        <MoreHorizontal
                                            class="size-5 sm:hidden"
                                        />
                                        <Download
                                            class="mr-1.5 hidden h-3.5 w-3.5 sm:block"
                                        />
                                        <span class="hidden sm:inline"
                                            >Exporter</span
                                        >
                                        <ChevronDown
                                            class="ml-1.5 hidden h-3.5 w-3.5 sm:block"
                                        />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end" class="w-48">
                                    <DropdownMenuLabel class="sm:hidden"
                                        >Exporter les
                                        dépenses</DropdownMenuLabel
                                    >
                                    <DropdownMenuItem
                                        class="min-h-11 cursor-pointer sm:min-h-0"
                                        data-testid="depenses-export-excel"
                                        @click="exportExcel"
                                    >
                                        <FileSpreadsheet class="h-4 w-4" />
                                        Excel
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        class="min-h-11 cursor-pointer sm:min-h-0"
                                        data-testid="depenses-export-imprimer"
                                        @click="imprimer"
                                    >
                                        <Printer class="h-4 w-4" />
                                        Imprimer
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </Teleport>
                    </template>
                    <template #filters>
                        <Teleport
                            to="#depenses-mobile-filters"
                            :disabled="!isMobile"
                            defer
                        >
                            <DataFilters
                                trigger-only
                                url="/backoffice/depenses"
                                :values="filterValues"
                                :sites="sites"
                                :toutes-agences="voit_toutes_agences"
                                :result-count="depenses.total"
                                :fields="filterFields"
                            />
                        </Teleport>
                    </template>
                    <template v-if="props.can_create" #primary>
                        <Teleport
                            to="#depenses-mobile-primary"
                            :disabled="!isMobile"
                            defer
                        >
                            <Button
                                as-child
                                class="h-12 rounded-full px-5 shadow-lg sm:h-9 sm:rounded-md sm:px-4 sm:shadow-xs"
                            >
                                <Link
                                    href="/backoffice/depenses/create"
                                    aria-label="Nouvelle dépense"
                                >
                                    <Plus class="size-5 sm:size-4" />
                                    Nouvelle dépense
                                </Link>
                            </Button>
                        </Teleport>
                    </template>
                </ListPageActions>
            </header>

            <!-- Stats -->
            <section
                data-testid="depenses-mobile-summary"
                class="mx-4 rounded-2xl border bg-card p-4 sm:hidden"
                aria-label="Résumé des dépenses"
            >
                <template v-if="vueStock">
                    <p class="text-xs text-muted-foreground">Net imputable</p>
                    <p
                        class="mt-1 text-2xl font-semibold break-words tabular-nums"
                    >
                        {{ formatGNF(statsStock.net_imputable) }}
                    </p>
                    <dl
                        class="mt-3 grid grid-cols-2 gap-3 border-t pt-3 text-sm"
                    >
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                Valeur remise
                            </dt>
                            <dd class="font-semibold break-words tabular-nums">
                                {{ formatGNF(statsStock.valeur_remise) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                Valeur retournée
                            </dt>
                            <dd class="font-semibold break-words tabular-nums">
                                {{ formatGNF(statsStock.valeur_retournee) }}
                            </dd>
                        </div>
                    </dl>
                </template>
                <template v-else>
                    <p class="text-xs text-muted-foreground">
                        {{
                            consolidee
                                ? 'Montant total des dépenses saisies'
                                : 'Montant total'
                        }}
                    </p>
                    <p
                        class="mt-1 text-2xl font-semibold break-words tabular-nums"
                    >
                        {{ fmt(stats.montant_total) }}
                    </p>
                    <div
                        class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t pt-3 text-sm"
                    >
                        <div class="flex items-center gap-2">
                            <StatusDot
                                status="soumis"
                                label="En attente"
                                size="sm"
                            />
                            <p class="font-semibold tabular-nums">
                                {{ stats.en_attente }}
                            </p>
                        </div>
                        <div class="flex items-center gap-2">
                            <StatusDot
                                status="valide"
                                label="Validées"
                                size="sm"
                            />
                            <p class="font-semibold tabular-nums">
                                {{ stats.validees }}
                            </p>
                        </div>
                    </div>
                </template>
            </section>
            <div
                v-if="vueStock"
                data-testid="depenses-indicateurs-stock"
                class="hidden grid-cols-4 gap-4 sm:grid"
            >
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">Sorties</p>
                    <p class="mt-1 text-3xl font-bold">
                        {{ statsStock.total }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">Valeur remise</p>
                    <p class="mt-1 text-xl font-bold tabular-nums">
                        {{ formatGNF(statsStock.valeur_remise) }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">
                        Valeur retournée
                    </p>
                    <p class="mt-1 text-xl font-bold tabular-nums">
                        {{ formatGNF(statsStock.valeur_retournee) }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">Net imputable</p>
                    <p class="mt-1 text-xl font-bold tabular-nums">
                        {{ formatGNF(statsStock.net_imputable) }}
                    </p>
                </div>
            </div>
            <div
                v-else
                data-testid="depenses-indicateurs"
                class="hidden grid-cols-4 gap-4 sm:grid"
            >
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">
                        {{
                            consolidee
                                ? 'Total dépenses saisies'
                                : 'Total dépenses'
                        }}
                    </p>
                    <p class="mt-1 text-3xl font-bold">{{ stats.total }}</p>
                </div>
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">
                        {{
                            consolidee
                                ? 'Montant total des dépenses saisies'
                                : 'Montant total'
                        }}
                    </p>
                    <p class="mt-1 text-xl font-bold tabular-nums">
                        {{ fmt(stats.montant_total) }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">
                        {{
                            consolidee
                                ? 'Dépenses saisies en attente de validation'
                                : 'En attente de validation'
                        }}
                    </p>
                    <p class="mt-1 text-3xl font-bold text-blue-500">
                        {{ stats.en_attente }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">
                        {{
                            consolidee
                                ? 'Dépenses saisies validées'
                                : 'Validées'
                        }}
                    </p>
                    <p class="mt-1 text-3xl font-bold text-emerald-500">
                        {{ stats.validees }}
                    </p>
                </div>
            </div>

            <div
                data-testid="depenses-mobile-toolbar"
                class="mx-4 flex min-h-11 items-center justify-between gap-3 sm:hidden"
            >
                <p class="text-sm text-muted-foreground" aria-live="polite">
                    {{ libelleTotal }}
                </p>
                <div
                    id="depenses-mobile-filters"
                    class="depenses-mobile-filters"
                />
            </div>
            <div
                v-if="props.can_create"
                id="depenses-mobile-primary"
                class="fixed right-4 bottom-[calc(1rem+env(safe-area-inset-bottom))] z-20 sm:hidden"
            />

            <!-- Tableau -->
            <div
                data-testid="depenses-table"
                class="hidden overflow-x-auto rounded-xl border bg-card sm:block"
            >
                <!-- Vue consolidée : marges resserrées pour garder les colonnes utiles à l'écran -->
                <table
                    class="w-full text-sm"
                    :class="{ '[&_td]:px-3 [&_th]:px-3': consolidee }"
                >
                    <thead>
                        <tr class="border-b bg-muted/40">
                            <th
                                class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                Date
                            </th>
                            <th
                                v-if="colonneOrigine"
                                class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                Origine
                            </th>
                            <th
                                class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                :class="{ 'min-w-36': consolidee }"
                            >
                                Type
                            </th>
                            <th
                                class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                Concerné
                            </th>
                            <th
                                class="hidden px-4 py-2.5 text-left font-medium text-muted-foreground lg:table-cell"
                            >
                                Véhicule
                            </th>
                            <th
                                class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                            >
                                Montant
                            </th>
                            <template v-if="consolidee">
                                <th
                                    class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                                >
                                    Net imputable
                                </th>
                                <th
                                    class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                >
                                    Document source
                                </th>
                                <th
                                    class="hidden px-4 py-2.5 text-right font-medium text-muted-foreground min-[1920px]:table-cell"
                                >
                                    Valeur remise
                                </th>
                                <th
                                    class="hidden px-4 py-2.5 text-right font-medium text-muted-foreground min-[1920px]:table-cell"
                                >
                                    Valeur retournée
                                </th>
                                <th
                                    class="hidden px-4 py-2.5 text-left font-medium text-muted-foreground lg:table-cell"
                                >
                                    Statut d'imputation
                                </th>
                            </template>
                            <!-- Vue consolidée : Site et Saisi par à partir de 1 920 px ; l'agence figure sinon sous la date -->
                            <th
                                class="hidden px-4 py-2.5 text-left font-medium text-muted-foreground"
                                :class="
                                    consolidee
                                        ? 'min-[1920px]:table-cell'
                                        : 'lg:table-cell'
                                "
                            >
                                Site
                            </th>
                            <th
                                class="hidden px-4 py-2.5 text-left font-medium text-muted-foreground"
                                :class="
                                    consolidee
                                        ? 'min-[1920px]:table-cell'
                                        : 'xl:table-cell'
                                "
                            >
                                Saisi par
                            </th>
                            <th
                                class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                            >
                                Statut
                            </th>
                            <th
                                class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                            >
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="d in depenses.data"
                            :key="d.cle ?? d.id"
                            :data-origine="d.origine ?? 'saisie'"
                            class="border-b transition-colors last:border-b-0 hover:bg-muted/20"
                        >
                            <!-- Date : date de remise pour une sortie de stock (DEPIMP-008) -->
                            <td
                                class="px-4 py-3 text-sm whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{ d.date_depense }}
                                <div
                                    v-if="
                                        estImputationStock(d) &&
                                        d.date_intervention
                                    "
                                    class="mt-0.5 text-xs"
                                >
                                    Intervention :<br />{{
                                        d.date_intervention
                                    }}
                                </div>
                                <div
                                    v-if="consolidee"
                                    class="mt-0.5 text-xs min-[1920px]:hidden"
                                    data-testid="depense-site-sous-date"
                                >
                                    {{ d.site?.nom ?? '—' }}
                                </div>
                                <!-- « Saisi par » : sous la date tant que sa colonne est masquée (retour à la ligne pour ne pas élargir la date) -->
                                <div
                                    v-if="consolidee"
                                    class="mt-0.5 text-xs whitespace-normal min-[1920px]:hidden"
                                    data-testid="depense-saisi-par-sous-date"
                                >
                                    Saisi par {{ d.user?.name ?? '—' }}
                                </div>
                            </td>

                            <!-- Origine -->
                            <td
                                v-if="colonneOrigine"
                                class="px-4 py-3 text-xs text-muted-foreground"
                            >
                                {{ d.origine_label ?? 'Saisie' }}
                            </td>

                            <!-- Type -->
                            <td
                                class="px-4 py-3"
                                :class="{ 'min-w-36': consolidee }"
                            >
                                <div class="font-medium">
                                    {{ d.type?.libelle ?? '—' }}
                                </div>
                                <span
                                    v-if="d.type"
                                    class="mt-0.5 inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium"
                                    :class="
                                        categorieColors[d.type.categorie] ??
                                        'bg-muted text-muted-foreground'
                                    "
                                >
                                    {{ d.type.categorie_label }}
                                </span>
                                <template v-if="estImputationStock(d)">
                                    <div
                                        v-if="d.materiel"
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {{ d.materiel }}
                                    </div>
                                    <div
                                        v-if="d.quantite_remise !== null"
                                        class="mt-0.5 text-xs text-muted-foreground tabular-nums"
                                    >
                                        Remis : {{ d.quantite_remise }} ·
                                        Retourné :
                                        {{ d.quantite_retournee ?? 0 }}
                                    </div>
                                    <div
                                        v-if="d.etat_retour"
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {{ d.etat_retour }}
                                    </div>
                                </template>
                                <template v-else>
                                    <div
                                        v-if="d.sans_commande"
                                        class="mt-0.5 flex items-center gap-1 text-xs font-medium text-amber-700 dark:text-amber-400"
                                    >
                                        <AlertTriangle
                                            class="h-3 w-3 shrink-0"
                                        />
                                        Sans commande
                                    </div>
                                    <div
                                        v-else-if="d.commande_reference"
                                        class="mt-0.5 font-mono text-xs text-muted-foreground"
                                    >
                                        {{ d.commande_reference }}
                                    </div>
                                    <div
                                        v-if="d.commentaire"
                                        class="mt-0.5 truncate text-xs text-muted-foreground"
                                        style="max-width: 200px"
                                    >
                                        {{ d.commentaire }}
                                    </div>
                                </template>
                            </td>

                            <!-- Concerné -->
                            <td class="px-4 py-3">
                                <button
                                    v-if="
                                        d.beneficiaire_id &&
                                        d.beneficiaire_type !== 'vehicule'
                                    "
                                    type="button"
                                    class="text-left"
                                    @click="openConcerneDialog(d)"
                                >
                                    <div
                                        class="flex items-center gap-1 font-medium hover:underline"
                                    >
                                        {{ d.beneficiaire_label ?? '—' }}
                                        <ExternalLink
                                            class="h-3 w-3 shrink-0 text-primary"
                                        />
                                    </div>
                                    <div
                                        v-if="d.beneficiaire_telephone"
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {{
                                            formatPhoneDisplay(
                                                d.beneficiaire_telephone,
                                            )
                                        }}
                                    </div>
                                </button>
                                <div v-else>
                                    <div class="text-sm font-medium">
                                        {{ d.beneficiaire_label ?? '—' }}
                                    </div>
                                    <div
                                        v-if="d.beneficiaire_telephone"
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {{
                                            formatPhoneDisplay(
                                                d.beneficiaire_telephone,
                                            )
                                        }}
                                    </div>
                                </div>
                            </td>

                            <!-- Véhicule -->
                            <td class="hidden px-4 py-3 lg:table-cell">
                                <button
                                    v-if="d.vehicule_id"
                                    type="button"
                                    class="text-left"
                                    @click="openVehiculeDialog(d)"
                                >
                                    <div
                                        class="flex items-center gap-1 text-sm font-medium hover:underline"
                                    >
                                        {{ d.vehicule_nom ?? '—' }}
                                        <ExternalLink
                                            class="h-3 w-3 shrink-0 text-muted-foreground"
                                        />
                                    </div>
                                    <div
                                        v-if="d.vehicule_immatriculation"
                                        class="mt-0.5 font-mono text-xs text-muted-foreground"
                                    >
                                        {{ d.vehicule_immatriculation }}
                                    </div>
                                </button>
                                <span
                                    v-else
                                    class="text-xs text-muted-foreground"
                                    >—</span
                                >
                            </td>

                            <!-- Montant -->
                            <td
                                class="px-4 py-3 text-right font-mono font-medium whitespace-nowrap"
                            >
                                <!-- Sortie de stock : aucun montant de dépense, ses valeurs sont dans les colonnes suivantes -->
                                {{ d.montant === null ? '—' : fmt(d.montant) }}
                            </td>

                            <template v-if="consolidee">
                                <td
                                    class="px-4 py-3 text-right font-mono font-medium whitespace-nowrap"
                                    data-colonne="net-imputable"
                                >
                                    {{
                                        d.net_imputable === null ||
                                        d.net_imputable === undefined
                                            ? '—'
                                            : formatGNF(d.net_imputable)
                                    }}
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <template v-if="estImputationStock(d)">
                                        <Link
                                            :href="lienBon(d.sortie_stock_id)"
                                            class="font-mono text-xs font-medium text-primary hover:underline"
                                            >{{ d.numero }}</Link
                                        >
                                        <div
                                            class="mt-0.5 text-xs text-muted-foreground"
                                        >
                                            {{ d.nombre_produits }} produit{{
                                                d.nombre_produits !== 1
                                                    ? 's'
                                                    : ''
                                            }}
                                        </div>
                                    </template>
                                    <span
                                        v-else
                                        class="text-xs text-muted-foreground"
                                        >—</span
                                    >
                                </td>

                                <td
                                    class="hidden px-4 py-3 text-right font-mono whitespace-nowrap min-[1920px]:table-cell"
                                >
                                    {{
                                        estImputationStock(d)
                                            ? formatGNF(d.valeur_remise)
                                            : '—'
                                    }}
                                </td>
                                <td
                                    class="hidden px-4 py-3 text-right font-mono whitespace-nowrap min-[1920px]:table-cell"
                                >
                                    {{
                                        estImputationStock(d)
                                            ? formatGNF(d.valeur_retournee)
                                            : '—'
                                    }}
                                </td>
                                <td
                                    class="hidden px-4 py-3 text-xs text-muted-foreground lg:table-cell"
                                    style="max-width: 220px"
                                >
                                    {{
                                        estImputationStock(d)
                                            ? (d.statut_imputation_label ?? '—')
                                            : '—'
                                    }}
                                </td>
                            </template>

                            <!-- Site -->
                            <td
                                class="hidden px-4 py-3 text-xs text-muted-foreground"
                                :class="
                                    consolidee
                                        ? 'min-[1920px]:table-cell'
                                        : 'lg:table-cell'
                                "
                            >
                                {{ d.site?.nom ?? '—' }}
                            </td>

                            <!-- Saisi par -->
                            <td
                                class="hidden px-4 py-3 text-xs text-muted-foreground"
                                :class="
                                    consolidee
                                        ? 'min-[1920px]:table-cell'
                                        : 'xl:table-cell'
                                "
                            >
                                {{ d.user?.name ?? '—' }}
                            </td>

                            <!-- Statut -->
                            <td class="px-4 py-3">
                                <StatusDot
                                    :label="d.statut_label"
                                    :status="d.statut"
                                />
                            </td>

                            <!-- Actions -->
                            <td class="px-4 py-3">
                                <div class="flex justify-end">
                                    <!-- Sortie de stock : lecture seule, un seul lien vers la fiche du bon -->
                                    <Button
                                        v-if="estImputationStock(d)"
                                        as-child
                                        variant="ghost"
                                        size="icon"
                                        class="h-8 w-8"
                                    >
                                        <Link
                                            :href="lienBon(d.sortie_stock_id)"
                                            :aria-label="`Voir le bon de sortie ${d.numero}`"
                                            :title="`Voir le bon de sortie ${d.numero}`"
                                            ><Eye class="h-4 w-4"
                                        /></Link>
                                    </Button>
                                    <DepenseActions
                                        v-else
                                        :d="d"
                                        @audit="openAudit"
                                        @soumettre="soumettre"
                                        @valider="valider"
                                        @rejeter="rejeter"
                                        @supprimer="destroy"
                                    />
                                </div>
                            </td>
                        </tr>

                        <tr v-if="depenses.data.length === 0">
                            <td
                                :colspan="nombreColonnes"
                                class="px-4 py-16 text-center text-sm text-muted-foreground"
                            >
                                <div class="flex flex-col items-center gap-3">
                                    <Receipt class="h-12 w-12 opacity-20" />
                                    <p v-if="vueStock">
                                        Aucune sortie de stock imputée à
                                        afficher.
                                    </p>
                                    <p v-else-if="consolidee">
                                        Aucune dépense ni sortie de stock à
                                        afficher.
                                    </p>
                                    <p v-else>Aucune dépense enregistrée.</p>
                                    <Link
                                        v-if="props.can_create && !vueStock"
                                        href="/backoffice/depenses/create"
                                    >
                                        <Button variant="outline" size="sm">
                                            <Plus class="mr-2 h-4 w-4" />
                                            Enregistrer une dépense
                                        </Button>
                                    </Link>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <MobileDepenseList
                :depenses="depenses.data"
                :consolidee="consolidee"
                @audit="openAudit"
                @soumettre="soumettre"
                @valider="valider"
                @rejeter="rejeter"
                @supprimer="destroy"
            />

            <!-- Pagination -->
            <div
                v-if="depenses.last_page > 1"
                class="flex flex-wrap items-center justify-center gap-1 px-4 sm:px-0"
            >
                <template v-for="link in depenses.links" :key="link.label">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        class="inline-flex h-11 min-w-11 items-center justify-center rounded-md border px-2 text-sm transition-colors hover:bg-muted sm:h-8 sm:min-w-8"
                        :class="{
                            'border-primary bg-primary text-primary-foreground hover:bg-primary/90':
                                link.active,
                        }"
                    >
                        <ChevronLeft
                            v-if="
                                link.label.includes('Précédent') ||
                                link.label.includes('&laquo')
                            "
                            class="h-4 w-4"
                        />
                        <ChevronRight
                            v-else-if="
                                link.label.includes('Suivant') ||
                                link.label.includes('&raquo')
                            "
                            class="h-4 w-4"
                        />
                        <span v-else>{{
                            formatPaginationLabel(link.label)
                        }}</span>
                    </Link>
                    <span
                        v-else
                        class="inline-flex h-11 min-w-11 items-center justify-center rounded-md border px-2 text-sm opacity-40 sm:h-8 sm:min-w-8"
                    >
                        <ChevronLeft
                            v-if="
                                link.label.includes('Précédent') ||
                                link.label.includes('&laquo')
                            "
                            class="h-4 w-4"
                        />
                        <ChevronRight
                            v-else-if="
                                link.label.includes('Suivant') ||
                                link.label.includes('&raquo')
                            "
                            class="h-4 w-4"
                        />
                        <span v-else>{{
                            formatPaginationLabel(link.label)
                        }}</span>
                    </span>
                </template>
            </div>
        </div>

        <!-- Reject dialog -->
        <Dialog
            :open="!!rejectingDepenseId"
            @update:open="
                (v: boolean) => {
                    if (!v) fermerModalRejet();
                }
            "
        >
            <DialogContent
                class="depense-reject-dialog flex max-h-[90dvh] flex-col overflow-hidden sm:max-w-md max-sm:[&>button]:size-11"
            >
                <DialogHeader class="shrink-0 pr-8 text-left">
                    <DialogTitle
                        class="flex items-center gap-2 text-destructive"
                    >
                        <AlertTriangle class="h-5 w-5" />
                        Rejeter la dépense
                    </DialogTitle>
                </DialogHeader>

                <div class="min-h-0 space-y-4 overflow-y-auto py-2">
                    <!-- Motif -->
                    <div class="space-y-1.5">
                        <Label for="idx-reject-motif">
                            Motif de rejet
                            <span class="text-destructive">*</span>
                        </Label>
                        <select
                            id="idx-reject-motif"
                            v-model="rejectMotif"
                            class="h-11 w-full rounded-md border border-input bg-background px-3 py-2 text-base ring-offset-background focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:text-sm"
                        >
                            <option value="" disabled>
                                Sélectionner un motif…
                            </option>
                            <option value="Non conforme">Non conforme</option>
                            <option value="Autre">Autre</option>
                        </select>
                        <p
                            v-if="rejectErrors.motif"
                            class="text-sm text-destructive"
                        >
                            {{ rejectErrors.motif }}
                        </p>
                    </div>

                    <!-- Commentaire (Autre seulement) -->
                    <div v-if="rejectMotif === 'Autre'" class="space-y-1.5">
                        <Label for="idx-reject-commentaire">
                            Commentaire <span class="text-destructive">*</span>
                        </Label>
                        <textarea
                            id="idx-reject-commentaire"
                            v-model="rejectCommentaire"
                            rows="3"
                            placeholder="Veuillez préciser le motif du rejet…"
                            class="flex min-h-[80px] w-full rounded-md border border-input bg-background px-3 py-2 text-base ring-offset-background placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:text-sm"
                        />
                        <p
                            v-if="rejectErrors.commentaire"
                            class="text-sm text-destructive"
                        >
                            {{ rejectErrors.commentaire }}
                        </p>
                    </div>
                </div>

                <DialogFooter
                    class="shrink-0 [&_button]:min-h-11 sm:[&_button]:min-h-9"
                >
                    <Button
                        variant="outline"
                        :disabled="rejectProcessing"
                        @click="fermerModalRejet"
                    >
                        Annuler
                    </Button>
                    <Button
                        variant="destructive"
                        :disabled="rejectProcessing"
                        @click="confirmerRejet"
                    >
                        <span v-if="rejectProcessing">Rejet en cours…</span>
                        <span v-else>Rejeter la dépense</span>
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <!-- Popup concerné -->
        <ConcerneDetailDialog
            v-model:visible="showConcerneDialog"
            :beneficiaire-type="popupConcerneType"
            :beneficiaire-id="popupConcerneId"
        />

        <!-- Popup véhicule -->
        <VehiculeDetailDialog
            v-model:visible="showVehiculeDialog"
            :vehicule-id="popupVehiculeId"
        />

        <AuditDrawer
            class="depenses-audit"
            v-model:visible="showAudit"
            title="Historique de la dépense"
            auditable-type="App\Models\Depense"
            :auditable-id="auditDepenseId"
            module="depenses"
        />
    </AppLayout>
</template>

<style scoped>
@media (max-width: 639px) {
    .depenses-mobile-filters :deep(button) {
        min-height: 44px;
    }

    :global(.depenses-audit.p-drawer) {
        max-width: 100vw;
        height: 100dvh;
    }

    :global(.depenses-audit .p-drawer-content) {
        min-height: 0;
        height: auto;
        overflow-wrap: anywhere;
        padding-bottom: max(1rem, env(safe-area-inset-bottom));
    }

    :global(.depenses-audit .p-drawer-close-button) {
        width: 44px;
        height: 44px;
    }
}
</style>
