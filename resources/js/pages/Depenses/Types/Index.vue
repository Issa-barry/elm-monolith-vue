<script setup lang="ts">
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import ListPageActions from '@/components/ListPageActions.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    ChevronDown,
    Download,
    FileSpreadsheet,
    FileText,
    Pencil,
    Plus,
    Power,
    Tags,
    Trash2,
    Upload,
} from 'lucide-vue-next';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import Dialog from 'primevue/dialog';
import { useToast } from 'primevue/usetoast';
import { computed, ref, watch } from 'vue';
import DepenseTypeImportDialog from './partials/DepenseTypeImportDialog.vue';

interface Option {
    value: string;
    label: string;
}
interface DepenseType {
    id: string;
    reference: number | null;
    libelle: string;
    description: string | null;
    categorie: string;
    categorie_label: string;
    commentaire_obligatoire: boolean;
    justificatif_obligatoire: boolean;
    commande_obligatoire: boolean;
    type_paie: string | null;
    is_active: boolean;
    depenses_count: number;
}

const props = defineProps<{
    types: DepenseType[];
    categories: Option[];
    // Retenues sur salaire possibles pour un type « Employé » (une dépense ne crée jamais de prime).
    type_paie_options: Option[];
}>();

const toast = useToast();
const { can } = usePermissions();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Dépenses', href: '/backoffice/depenses' },
    { title: 'Types de dépense', href: '/backoffice/depenses/types' },
];

// ── Filtres ──────────────────────────────────────────────────────────────────

const selectedCategorie = ref('');
const selectedStatut = ref('');

const filterFields = computed((): FilterField[] => [
    {
        key: 'statut',
        label: 'Statut',
        type: 'select',
        options: [
            { value: 'actif', label: 'Actif' },
            { value: 'inactif', label: 'Inactif' },
        ],
    },
    {
        key: 'categorie',
        label: 'Concerné',
        type: 'select',
        options: props.categories,
    },
]);

function handleApply(values: Record<string, unknown>) {
    selectedCategorie.value = (values.categorie as string[])?.[0] ?? '';
    selectedStatut.value = (values.statut as string[])?.[0] ?? '';
}

function resetFilters() {
    selectedCategorie.value = '';
    selectedStatut.value = '';
}

const filtered = computed(() => {
    let data = props.types;
    if (selectedCategorie.value) {
        data = data.filter((t) => t.categorie === selectedCategorie.value);
    }
    if (selectedStatut.value) {
        data = data.filter((t) =>
            selectedStatut.value === 'actif' ? t.is_active : !t.is_active,
        );
    }
    return data;
});

// ── Export (respecte les filtres actifs — jamais seulement la page affichée) ──

function buildExportParams(): URLSearchParams {
    const params = new URLSearchParams();
    if (selectedCategorie.value)
        params.set('categorie', selectedCategorie.value);
    if (selectedStatut.value) params.set('statut', selectedStatut.value);
    return params;
}

function exportExcel() {
    window.open(
        `/backoffice/depenses/types/export/excel?${buildExportParams()}`,
        '_blank',
    );
}

function exportPdf() {
    window.open(
        `/backoffice/depenses/types/export/pdf?${buildExportParams()}`,
        '_blank',
    );
}

// ── Import ───────────────────────────────────────────────────────────────────

const importDialogVisible = ref(false);

function onImported() {
    router.reload({ only: ['types'] });
}

// ── Dialog Create / Edit ──────────────────────────────────────────────────────

const showDialog = ref(false);
const editingType = ref<DepenseType | null>(null);

const dialogTitle = computed(() =>
    editingType.value ? 'Modifier le type' : 'Nouveau type de dépense',
);

const form = useForm({
    libelle: '',
    description: '',
    categorie: 'interne',
    commentaire_obligatoire: false,
    justificatif_obligatoire: false,
    commande_obligatoire: false,
    type_paie: '' as string,
    is_active: true,
});

// Seul un type véhicule peut exiger une commande (ADR 0031).
watch(
    () => form.categorie,
    (categorie) => {
        if (categorie !== 'vehicule') form.commande_obligatoire = false;
        // Seul un type « Employé » peut retenir sur le salaire.
        if (categorie !== 'employe') form.type_paie = '';
    },
);

function openCreate() {
    editingType.value = null;
    form.reset();
    form.is_active = true;
    form.categorie = 'interne';
    showDialog.value = true;
}

function openEdit(type: DepenseType) {
    editingType.value = type;
    form.libelle = type.libelle;
    form.description = type.description ?? '';
    form.categorie = type.categorie;
    form.commentaire_obligatoire = type.commentaire_obligatoire;
    form.justificatif_obligatoire = type.justificatif_obligatoire;
    form.commande_obligatoire = type.commande_obligatoire;
    form.type_paie = type.type_paie ?? '';
    form.is_active = type.is_active;
    showDialog.value = true;
}

function handleSubmit() {
    if (editingType.value) {
        form.put(`/backoffice/depenses/types/${editingType.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showDialog.value = false;
                toast.add({
                    severity: 'success',
                    summary: 'Type mis à jour',
                    life: 3000,
                });
            },
        });
    } else {
        form.post('/backoffice/depenses/types', {
            preserveScroll: true,
            onSuccess: () => {
                showDialog.value = false;
                form.reset();
                toast.add({
                    severity: 'success',
                    summary: 'Type créé',
                    life: 3000,
                });
            },
        });
    }
}

// ── Actions ───────────────────────────────────────────────────────────────────

function toggle(type: DepenseType) {
    router.patch(
        `/backoffice/depenses/types/${type.id}/toggle`,
        {},
        { preserveScroll: true },
    );
}

function destroy(type: DepenseType) {
    if (type.depenses_count > 0) {
        toast.add({
            severity: 'warn',
            summary: 'Suppression impossible',
            detail: `Ce type est utilisé dans ${type.depenses_count} dépense${type.depenses_count > 1 ? 's' : ''}. Désactivez-le plutôt.`,
            life: 5000,
        });
        return;
    }
    if (!confirm(`Supprimer le type « ${type.libelle} » ?`)) return;
    router.delete(`/backoffice/depenses/types/${type.id}`, {
        preserveScroll: true,
    });
}

const categorieColors: Record<string, string> = {
    interne:
        'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300',
    employe: 'bg-blue-100 text-blue-700 dark:bg-blue-900 dark:text-blue-300',
    livreur:
        'bg-amber-100 text-amber-700 dark:bg-amber-900 dark:text-amber-300',
    proprietaire:
        'bg-purple-100 text-purple-700 dark:bg-purple-900 dark:text-purple-300',
    vehicule:
        'bg-green-100 text-green-700 dark:bg-green-900 dark:text-green-300',
    prestataire:
        'bg-teal-100 text-teal-700 dark:bg-teal-900 dark:text-teal-300',
    consultant: 'bg-teal-100 text-teal-700 dark:bg-teal-900 dark:text-teal-300',
    parrain: 'bg-rose-100 text-rose-700 dark:bg-rose-900 dark:text-rose-300',
};
</script>

<template>
    <Head title="Types de dépense" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 sm:p-6">
            <!-- En-tête -->
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">
                        Types de dépense
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Classement des dépenses par concerné : véhicule,
                        livreur, salarié, propriétaire ou interne.
                    </p>
                </div>
                <ListPageActions>
                    <template #export>
                        <DropdownMenu>
                            <DropdownMenuTrigger as-child>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    data-testid="depense-types-export-trigger"
                                >
                                    <Download class="mr-1.5 h-3.5 w-3.5" />
                                    Exporter
                                    <ChevronDown class="ml-1.5 h-3.5 w-3.5" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" class="w-48">
                                <DropdownMenuItem
                                    class="cursor-pointer"
                                    data-testid="depense-types-export-excel"
                                    @click="exportExcel"
                                >
                                    <FileSpreadsheet class="h-4 w-4" />
                                    Excel
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    class="cursor-pointer"
                                    data-testid="depense-types-export-pdf"
                                    @click="exportPdf"
                                >
                                    <FileText class="h-4 w-4" />
                                    PDF
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </template>
                    <template v-if="can('parametres.update')" #import>
                        <DropdownMenu>
                            <DropdownMenuTrigger as-child>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    data-testid="depense-types-import-trigger"
                                >
                                    <Upload class="mr-1.5 h-3.5 w-3.5" />
                                    Importer
                                    <ChevronDown class="ml-1.5 h-3.5 w-3.5" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" class="w-56">
                                <DropdownMenuItem
                                    class="cursor-pointer"
                                    data-testid="depense-types-import-open"
                                    @click="importDialogVisible = true"
                                >
                                    <Upload class="h-4 w-4" />
                                    Importer des types
                                </DropdownMenuItem>
                                <DropdownMenuItem as-child>
                                    <a
                                        href="/backoffice/depenses/types/import/modele"
                                        class="flex w-full items-center gap-2"
                                    >
                                        <Download class="h-4 w-4" />
                                        Télécharger le modèle
                                    </a>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </template>
                    <template #filters>
                        <DataFilters
                            trigger-only
                            :fields="filterFields"
                            :values="{
                                categorie: selectedCategorie,
                                statut: selectedStatut,
                            }"
                            :result-count="filtered.length"
                            :hide-agence-selector="true"
                            @apply="handleApply"
                            @reset="resetFilters"
                        />
                    </template>
                    <template v-if="can('parametres.update')" #primary>
                        <Button size="sm" @click="openCreate">
                            <Plus class="mr-1.5 h-3.5 w-3.5" />
                            Nouveau type
                        </Button>
                    </template>
                </ListPageActions>
            </div>

            <!-- DataTable -->
            <div class="overflow-hidden rounded-xl border bg-card">
                <DataTable
                    :value="filtered"
                    :paginator="filtered.length > 15"
                    :rows="15"
                    data-key="id"
                    striped-rows
                    removable-sort
                    class="text-sm"
                    :pt="{
                        root: { class: 'w-full' },
                        tbody: { class: 'divide-y' },
                    }"
                >
                    <!-- Référence (attribuée par le serveur, 1 à n par organisation) -->
                    <Column
                        field="reference"
                        header="Réf."
                        sortable
                        style="width: 80px"
                    >
                        <template #body="{ data }">
                            <span
                                class="text-muted-foreground tabular-nums"
                                :class="{ 'opacity-50': !data.is_active }"
                                >{{ data.reference ?? '—' }}</span
                            >
                        </template>
                    </Column>

                    <!-- Libellé -->
                    <Column
                        field="libelle"
                        header="Libellé"
                        sortable
                        style="min-width: 220px"
                    >
                        <template #body="{ data }">
                            <div
                                class="flex items-center gap-3"
                                :class="{ 'opacity-50': !data.is_active }"
                            >
                                <div
                                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border bg-muted/30"
                                >
                                    <Tags
                                        class="h-4 w-4 text-muted-foreground"
                                    />
                                </div>
                                <span class="font-medium">{{
                                    data.libelle
                                }}</span>
                            </div>
                        </template>
                    </Column>

                    <!-- Concerné (catégorie, pas un statut — fond coloré autorisé) -->
                    <Column
                        field="categorie_label"
                        header="Concerné"
                        sortable
                        style="width: 140px"
                    >
                        <template #body="{ data }">
                            <span
                                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                                :class="
                                    categorieColors[data.categorie] ??
                                    'bg-muted text-muted-foreground'
                                "
                            >
                                {{ data.categorie_label }}
                            </span>
                        </template>
                    </Column>

                    <!-- Commentaire obligatoire -->
                    <Column
                        header="Commentaire"
                        style="width: 120px; text-align: center"
                    >
                        <template #body="{ data }">
                            <div class="flex justify-center">
                                <span
                                    v-if="data.commentaire_obligatoire"
                                    class="text-xs font-medium text-amber-600"
                                    >Requis</span
                                >
                                <span
                                    v-else
                                    class="text-xs text-muted-foreground"
                                    >—</span
                                >
                            </div>
                        </template>
                    </Column>

                    <!-- Justificatif obligatoire -->
                    <Column
                        header="Justificatif"
                        style="width: 120px; text-align: center"
                    >
                        <template #body="{ data }">
                            <div class="flex justify-center">
                                <span
                                    v-if="data.justificatif_obligatoire"
                                    class="text-xs font-medium text-amber-600"
                                    >Requis</span
                                >
                                <span
                                    v-else
                                    class="text-xs text-muted-foreground"
                                    >—</span
                                >
                            </div>
                        </template>
                    </Column>

                    <!-- Statut -->
                    <Column
                        field="is_active"
                        header="Statut"
                        sortable
                        style="width: 110px"
                    >
                        <template #body="{ data }">
                            <StatusDot
                                :status="data.is_active ? 'actif' : 'inactif'"
                                :label="data.is_active ? 'Actif' : 'Inactif'"
                            />
                        </template>
                    </Column>

                    <!-- Actions -->
                    <Column
                        v-if="can('parametres.update')"
                        header=""
                        style="width: 110px"
                    >
                        <template #body="{ data }">
                            <div class="flex justify-end gap-0.5">
                                <button
                                    type="button"
                                    :title="
                                        data.is_active
                                            ? 'Désactiver'
                                            : 'Activer'
                                    "
                                    class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                    @click="toggle(data)"
                                >
                                    <Power class="h-3.5 w-3.5" />
                                </button>
                                <button
                                    type="button"
                                    title="Modifier"
                                    class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                    @click="openEdit(data)"
                                >
                                    <Pencil class="h-3.5 w-3.5" />
                                </button>
                                <button
                                    type="button"
                                    title="Supprimer"
                                    class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-destructive/10 hover:text-destructive"
                                    @click="destroy(data)"
                                >
                                    <Trash2 class="h-3.5 w-3.5" />
                                </button>
                            </div>
                        </template>
                    </Column>

                    <template #empty>
                        <div
                            class="flex flex-col items-center gap-3 py-12 text-muted-foreground"
                        >
                            <Tags class="h-10 w-10 opacity-30" />
                            <p class="text-sm">Aucun type de dépense.</p>
                            <Button
                                v-if="can('parametres.update')"
                                variant="outline"
                                size="sm"
                                @click="openCreate"
                            >
                                <Plus class="mr-2 h-4 w-4" />
                                Créer le premier type
                            </Button>
                        </div>
                    </template>
                </DataTable>
            </div>
        </div>
    </AppLayout>

    <!-- Dialog Create / Edit -->
    <Dialog
        v-model:visible="showDialog"
        modal
        :header="dialogTitle"
        :style="{ width: 'min(560px, 95vw)' }"
        :dismissable-mask="true"
    >
        <form class="space-y-4 pt-2 pb-1" @submit.prevent="handleSubmit">
            <!-- Libellé -->
            <div>
                <Label
                    for="dt-libelle"
                    class="mb-1.5 block text-xs font-medium"
                >
                    Libellé <span class="text-destructive">*</span>
                </Label>
                <Input
                    id="dt-libelle"
                    v-model="form.libelle"
                    placeholder="ex: Carburant véhicule"
                    :class="{ 'border-destructive': form.errors.libelle }"
                />
                <p
                    v-if="form.errors.libelle"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ form.errors.libelle }}
                </p>
            </div>

            <!-- Concerné -->
            <div>
                <Label
                    for="dt-categorie"
                    class="mb-1.5 block text-xs font-medium"
                >
                    Concerné <span class="text-destructive">*</span>
                </Label>
                <select
                    id="dt-categorie"
                    v-model="form.categorie"
                    class="flex h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm"
                    :class="{ 'border-destructive': form.errors.categorie }"
                >
                    <option
                        v-for="c in categories"
                        :key="c.value"
                        :value="c.value"
                    >
                        {{ c.label }}
                    </option>
                </select>
                <p
                    v-if="form.errors.categorie"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ form.errors.categorie }}
                </p>
            </div>

            <!-- Effet sur la paie (type « Employé » seulement) -->
            <div v-if="form.categorie === 'employe'">
                <Label
                    for="dt-type-paie"
                    class="mb-1.5 block text-xs font-medium"
                >
                    Effet sur la paie
                </Label>
                <select
                    id="dt-type-paie"
                    v-model="form.type_paie"
                    data-testid="depense-type-type-paie"
                    class="flex h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm"
                    :class="{ 'border-destructive': form.errors.type_paie }"
                >
                    <option value="">Aucun — hors paie</option>
                    <option
                        v-for="t in type_paie_options"
                        :key="t.value"
                        :value="t.value"
                    >
                        Retenu sur le salaire : {{ t.label }}
                    </option>
                </select>
                <p class="mt-1 text-xs text-muted-foreground">
                    Une dépense ne peut que retenir sur le salaire (ex. avance).
                    Les primes se gèrent dans RH ; un remboursement de frais
                    reste « hors paie ».
                </p>
                <p
                    v-if="form.errors.type_paie"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ form.errors.type_paie }}
                </p>
            </div>

            <!-- Description -->
            <div>
                <Label
                    for="dt-description"
                    class="mb-1.5 block text-xs font-medium"
                    >Description</Label
                >
                <textarea
                    id="dt-description"
                    v-model="form.description"
                    placeholder="Description optionnelle…"
                    rows="2"
                    class="flex min-h-[60px] w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                />
            </div>

            <!-- Options -->
            <div class="space-y-2.5 rounded-lg border bg-muted/30 p-3">
                <p class="text-xs font-medium text-muted-foreground">Options</p>
                <div class="flex items-center gap-3">
                    <Checkbox
                        id="dt-comment"
                        :model-value="form.commentaire_obligatoire"
                        @update:model-value="
                            form.commentaire_obligatoire = $event === true
                        "
                    />
                    <div>
                        <Label
                            for="dt-comment"
                            class="cursor-pointer text-sm font-medium"
                            >Commentaire obligatoire</Label
                        >
                        <p class="text-xs text-muted-foreground">
                            Un commentaire devra être saisi.
                        </p>
                    </div>
                </div>
                <div class="flex items-center gap-3">
                    <Checkbox
                        id="dt-justif"
                        :model-value="form.justificatif_obligatoire"
                        @update:model-value="
                            form.justificatif_obligatoire = $event === true
                        "
                    />
                    <div>
                        <Label
                            for="dt-justif"
                            class="cursor-pointer text-sm font-medium"
                            >Justificatif obligatoire</Label
                        >
                        <p class="text-xs text-muted-foreground">
                            Un justificatif (reçu, photo) devra être fourni.
                        </p>
                    </div>
                </div>
                <div
                    v-if="form.categorie === 'vehicule'"
                    class="flex items-center gap-3"
                >
                    <Checkbox
                        id="dt-commande"
                        :model-value="form.commande_obligatoire"
                        @update:model-value="
                            form.commande_obligatoire = $event === true
                        "
                    />
                    <div>
                        <Label
                            for="dt-commande"
                            class="cursor-pointer text-sm font-medium"
                            >Commande obligatoire</Label
                        >
                        <p class="text-xs text-muted-foreground">
                            Rattachement à une vente ou un transfert logistique
                            du véhicule, ou exception motivée (carburant).
                        </p>
                    </div>
                </div>
                <div class="flex items-center gap-3">
                    <Checkbox
                        id="dt-active"
                        :model-value="form.is_active"
                        @update:model-value="form.is_active = $event === true"
                    />
                    <div>
                        <Label
                            for="dt-active"
                            class="cursor-pointer text-sm font-medium"
                            >Actif</Label
                        >
                        <p class="text-xs text-muted-foreground">
                            Un type inactif ne peut pas être utilisé sur une
                            nouvelle dépense.
                        </p>
                    </div>
                </div>
            </div>

            <div class="flex justify-between pt-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="showDialog = false"
                    >Annuler</Button
                >
                <Button type="submit" size="sm" :disabled="form.processing">
                    {{
                        form.processing
                            ? 'Enregistrement…'
                            : editingType
                              ? 'Enregistrer'
                              : 'Créer'
                    }}
                </Button>
            </div>
        </form>
    </Dialog>

    <!-- Dialog Import -->
    <DepenseTypeImportDialog
        v-model:visible="importDialogVisible"
        @imported="onImported"
    />
</template>
