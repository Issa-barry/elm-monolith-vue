<script setup lang="ts">
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { flattenCategorieTree } from '@/lib/categorieTree';
import {
    chargerApercu,
    libelleResolution,
    resumeApercuCategorie,
    type ApercuCategorie,
    type ResolutionDestination,
} from '@/lib/destinationsSortie';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { FolderTree, Pencil, Plus, Power, Trash2 } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import Dropdown from 'primevue/dropdown';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from 'primevue/usetoast';
import { computed, ref, watch } from 'vue';

interface Categorie {
    id: string;
    nom: string;
    reference: string;
    description: string | null;
    statut: string;
    statut_label: string;
    parent_id: string | null;
    position: number;
    produits_count: number;
    capacite_vehicule_obligatoire: boolean;
    vehicules_sans_capacite_count: number;
    sorties_autorisees: string | null;
    sorties_resolues: ResolutionDestination;
}

const props = defineProps<{
    categories: Categorie[];
    statuts: { value: string; label: string }[];
    destinations_sortie: { value: string; label: string }[];
}>();

const toast = useToast();
const confirm = useConfirm();
const { can } = usePermissions();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Produits', href: '/backoffice/produits' },
    { title: 'Catégories', href: '/backoffice/produits/categories' },
];

// ── Filtres ──────────────────────────────────────────────────────────────────

const search = ref('');
const selectedStatut = ref('');

const filterFields = computed((): FilterField[] => [
    {
        key: 'search',
        label: 'Recherche',
        type: 'text',
        placeholder: 'Nom, description…',
        inline: true,
    },
    {
        key: 'statut',
        label: 'Statut',
        type: 'select',
        options: props.statuts,
        inline: true,
    },
]);

function handleApply(values: Record<string, unknown>) {
    search.value = (values.search as string) ?? '';
    selectedStatut.value = (values.statut as string[])?.[0] ?? '';
}

function resetFilters() {
    search.value = '';
    selectedStatut.value = '';
}

// Toutes les catégories aplaties (ordre arbre) — la recherche/le statut filtrent ensuite
// cette liste sans casser l'indentation des nœuds restants.
const arbre = computed(() =>
    flattenCategorieTree(props.categories).map((flat) => ({
        ...flat,
        source: props.categories.find((c) => c.id === flat.id)!,
    })),
);

const filtered = computed(() => {
    let data = arbre.value;
    if (selectedStatut.value) {
        data = data.filter((c) => c.source.statut === selectedStatut.value);
    }
    const q = search.value.trim().toLowerCase();
    if (q) {
        data = data.filter(
            (c) =>
                c.displayLabel.toLowerCase().includes(q) ||
                (c.source.description ?? '').toLowerCase().includes(q),
        );
    }

    return data;
});

// ── Dialog Create / Edit ──────────────────────────────────────────────────────

const showDialog = ref(false);
const editingCategorie = ref<Categorie | null>(null);

const dialogTitle = computed(() =>
    editingCategorie.value ? 'Modifier la catégorie' : 'Créer une catégorie',
);

const form = useForm({
    nom: '',
    parent_id: null as string | null,
    description: null as string | null,
    statut: 'actif',
    capacite_vehicule_obligatoire: false,
    sorties_autorisees: null as string | null,
});

// Une catégorie ne peut pas devenir son propre parent ni celui d'un de ses descendants
// (même garde-fou que UpdateCategorieRequest côté serveur — évitée ici pour ne pas
// proposer un choix qui échouera de toute façon).
const parentOptions = computed(() => {
    if (!editingCategorie.value) return flattenCategorieTree(props.categories);
    const interdits = new Set<string>([editingCategorie.value.id]);
    let changed = true;
    while (changed) {
        changed = false;
        for (const c of props.categories) {
            if (
                c.parent_id &&
                interdits.has(c.parent_id) &&
                !interdits.has(c.id)
            ) {
                interdits.add(c.id);
                changed = true;
            }
        }
    }

    return flattenCategorieTree(
        props.categories.filter((c) => !interdits.has(c.id)),
    );
});

function openCreate() {
    editingCategorie.value = null;
    form.reset();
    form.parent_id = null;
    form.statut = 'actif';
    form.capacite_vehicule_obligatoire = false;
    form.sorties_autorisees = null;
    showDialog.value = true;
}

function openEdit(categorie: Categorie) {
    editingCategorie.value = categorie;
    form.nom = categorie.nom;
    form.parent_id = categorie.parent_id;
    form.description = categorie.description;
    form.statut = categorie.statut;
    form.capacite_vehicule_obligatoire =
        categorie.capacite_vehicule_obligatoire;
    form.sorties_autorisees = categorie.sorties_autorisees;
    showDialog.value = true;
}

// ── Aperçu des sorties autorisées (ADR 0079, STK-014) ───────────────────────────
// Avant d'enregistrer un changement de réglage ou de parent : produits concernés (sous-catégories
// comprises) et quantité en stock. Information seulement : le serveur applique la règle.

const apercu = ref<ApercuCategorie | null>(null);
const apercuEnCours = ref(false);
let apercuDemande = 0;

const reglageModifie = computed(
    () =>
        !!editingCategorie.value &&
        (form.sorties_autorisees !==
            editingCategorie.value.sorties_autorisees ||
            form.parent_id !== editingCategorie.value.parent_id),
);

watch(
    () => [form.sorties_autorisees, form.parent_id, showDialog.value],
    async () => {
        apercu.value = null;
        if (
            !showDialog.value ||
            !reglageModifie.value ||
            !editingCategorie.value
        )
            return;

        const demande = ++apercuDemande;
        apercuEnCours.value = true;
        try {
            const resultat = await chargerApercu<ApercuCategorie>(
                `/backoffice/produits/categories/${editingCategorie.value.id}/apercu-sorties`,
                {
                    sorties_autorisees: form.sorties_autorisees,
                    parent_id: form.parent_id,
                },
            );
            if (demande === apercuDemande) apercu.value = resultat;
        } finally {
            if (demande === apercuDemande) apercuEnCours.value = false;
        }
    },
);

function handleSubmit() {
    if (editingCategorie.value) {
        form.put(
            `/backoffice/produits/categories/${editingCategorie.value.id}`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    showDialog.value = false;
                    toast.add({
                        severity: 'success',
                        summary: 'Catégorie mise à jour',
                        life: 3000,
                    });
                },
            },
        );
    } else {
        form.post('/backoffice/produits/categories', {
            preserveScroll: true,
            onSuccess: () => {
                showDialog.value = false;
                form.reset();
                toast.add({
                    severity: 'success',
                    summary: 'Catégorie créée',
                    life: 3000,
                });
            },
        });
    }
}

// ── Actions ───────────────────────────────────────────────────────────────────

function toggle(categorie: Categorie) {
    router.patch(
        `/backoffice/produits/categories/${categorie.id}/toggle`,
        {},
        { preserveScroll: true },
    );
}

function destroy(categorie: Categorie) {
    if (categorie.produits_count > 0) {
        toast.add({
            severity: 'warn',
            summary: 'Suppression impossible',
            detail: `Cette catégorie est utilisée par ${categorie.produits_count} produit${categorie.produits_count > 1 ? 's' : ''}. Désactivez-la plutôt.`,
            life: 5000,
        });
        return;
    }
    if (props.categories.some((c) => c.parent_id === categorie.id)) {
        toast.add({
            severity: 'warn',
            summary: 'Suppression impossible',
            detail: "Cette catégorie a des sous-catégories. Déplacez-les ou supprimez-les d'abord.",
            life: 5000,
        });
        return;
    }
    confirm.require({
        message: `Supprimer la catégorie « ${categorie.nom} » ?`,
        header: 'Confirmer la suppression',
        icon: 'pi pi-exclamation-triangle',
        rejectLabel: 'Annuler',
        acceptLabel: 'Supprimer',
        acceptClass: 'p-button-danger',
        accept: () => {
            router.delete(`/backoffice/produits/categories/${categorie.id}`, {
                preserveScroll: true,
                onSuccess: () =>
                    toast.add({
                        severity: 'success',
                        summary: 'Supprimée',
                        detail: `« ${categorie.nom} » a été supprimée.`,
                        life: 3000,
                    }),
                // Le backend reste l'autorité finale (ex: catégorie utilisée comme référence de
                // capacité véhicule — non détectable côté client, cf. DestroyCategorieController).
                // Sans ce handler, un rejet backend échouait silencieusement : la ligne restait en
                // place sans aucun message visible pour l'utilisateur.
                onError: (errors) =>
                    toast.add({
                        severity: 'warn',
                        summary: 'Suppression impossible',
                        detail:
                            errors.delete ??
                            'Cette catégorie ne peut pas être supprimée.',
                        life: 5000,
                    }),
            });
        },
    });
}
</script>

<template>
    <Head title="Catégories" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">
                        Catégories
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Classement du catalogue produits — hiérarchie libre, sur
                        plusieurs niveaux.
                    </p>
                </div>
                <Button
                    v-if="can('categories.create')"
                    size="sm"
                    @click="openCreate"
                >
                    <Plus class="mr-1.5 h-3.5 w-3.5" />
                    Nouvelle catégorie
                </Button>
            </div>

            <!-- Filtres -->
            <DataFilters
                :fields="filterFields"
                :values="{ search, statut: selectedStatut }"
                :result-count="filtered.length"
                :hide-agence-selector="true"
                @apply="handleApply"
                @reset="resetFilters"
            />

            <!-- Liste -->
            <div class="overflow-hidden rounded-xl border bg-card">
                <div v-if="filtered.length === 0" class="p-4">
                    <div
                        class="flex flex-col items-center gap-3 py-12 text-muted-foreground"
                    >
                        <FolderTree class="h-10 w-10 opacity-30" />
                        <p class="text-sm">
                            {{
                                categories.length === 0
                                    ? 'Aucune catégorie créée.'
                                    : 'Aucune catégorie ne correspond à ces filtres.'
                            }}
                        </p>
                        <Button
                            v-if="
                                categories.length === 0 &&
                                can('categories.create')
                            "
                            variant="outline"
                            size="sm"
                            @click="openCreate"
                        >
                            <Plus class="mr-2 h-4 w-4" />
                            Créer la première catégorie
                        </Button>
                    </div>
                </div>

                <table v-else class="w-full text-sm">
                    <thead>
                        <tr class="border-b text-xs text-muted-foreground">
                            <th class="px-4 py-2.5 text-left font-medium">
                                Nom
                            </th>
                            <th class="px-4 py-2.5 text-left font-medium">
                                Description
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                Produits
                            </th>
                            <th class="px-4 py-2.5 text-left font-medium">
                                Statut
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                <span class="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border/50">
                        <tr
                            v-for="c in filtered"
                            :key="c.id"
                            :class="{
                                'opacity-50': c.source.statut !== 'actif',
                            }"
                        >
                            <td class="px-4 py-2.5">
                                <div
                                    :style="{
                                        paddingLeft: `${c.depth * 20}px`,
                                    }"
                                >
                                    <span class="font-medium">
                                        <span
                                            v-if="c.depth > 0"
                                            class="mr-1 text-muted-foreground"
                                            >└</span
                                        >{{ c.displayLabel }}
                                    </span>
                                    <!-- Référence machine stable (cf. Categorie::reference) — utile pour
                                    préparer un fichier d'import (ex: colonne capacite_BOUTEILLE_EAU),
                                    jamais modifiable ici. -->
                                    <div
                                        class="font-mono text-xs text-muted-foreground"
                                    >
                                        Réf. {{ c.source.reference }}
                                    </div>
                                    <div
                                        v-if="
                                            c.source
                                                .capacite_vehicule_obligatoire
                                        "
                                        class="mt-0.5 text-xs"
                                    >
                                        <span class="text-muted-foreground"
                                            >Capacité véhicule obligatoire</span
                                        >
                                        <span
                                            v-if="
                                                c.source
                                                    .vehicules_sans_capacite_count >
                                                0
                                            "
                                            class="text-amber-600 dark:text-amber-400"
                                        >
                                            ·
                                            {{
                                                c.source
                                                    .vehicules_sans_capacite_count
                                            }}
                                            {{
                                                c.source
                                                    .vehicules_sans_capacite_count >
                                                1
                                                    ? 'véhicules'
                                                    : 'véhicule'
                                            }}
                                            sans capacité
                                        </span>
                                    </div>
                                    <div
                                        v-if="
                                            c.source.sorties_resolues
                                                .destination !== 'aucune' ||
                                            c.source.sorties_autorisees
                                        "
                                        class="mt-0.5 text-xs text-muted-foreground"
                                        data-testid="categorie-sorties"
                                    >
                                        Sorties :
                                        {{
                                            libelleResolution(
                                                c.source.sorties_resolues,
                                            )
                                        }}
                                    </div>
                                </div>
                            </td>
                            <td
                                class="max-w-xs truncate px-4 py-2.5 text-muted-foreground"
                            >
                                {{ c.source.description || '—' }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ c.source.produits_count }}
                            </td>
                            <td class="px-4 py-2.5">
                                <StatusDot
                                    :status="c.source.statut"
                                    :label="c.source.statut_label"
                                />
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                <div class="flex justify-end gap-0.5">
                                    <button
                                        v-if="can('categories.update')"
                                        type="button"
                                        :title="
                                            c.source.statut === 'actif'
                                                ? 'Désactiver'
                                                : 'Activer'
                                        "
                                        class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                        @click="toggle(c.source)"
                                    >
                                        <Power class="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                        v-if="can('categories.update')"
                                        type="button"
                                        title="Modifier"
                                        class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                        @click="openEdit(c.source)"
                                    >
                                        <Pencil class="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                        v-if="can('categories.delete')"
                                        type="button"
                                        title="Supprimer"
                                        class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-destructive/10 hover:text-destructive"
                                        @click="destroy(c.source)"
                                    >
                                        <Trash2 class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>

    <!-- Dialog Create / Edit -->
    <Dialog
        v-model:visible="showDialog"
        modal
        :header="dialogTitle"
        :style="{ width: 'min(28rem, 95vw)' }"
        :draggable="false"
        @hide="form.clearErrors()"
    >
        <div class="space-y-4">
            <div class="space-y-1.5">
                <Label for="cat-nom"
                    >Nom <span class="text-destructive">*</span></Label
                >
                <InputText
                    id="cat-nom"
                    v-model="form.nom"
                    class="w-full"
                    :class="form.errors.nom ? 'p-invalid' : ''"
                    autofocus
                />
                <p v-if="form.errors.nom" class="text-xs text-destructive">
                    {{ form.errors.nom }}
                </p>
            </div>

            <div class="space-y-1.5">
                <Label for="cat-parent">Catégorie parente</Label>
                <Dropdown
                    v-model="form.parent_id"
                    input-id="cat-parent"
                    :options="parentOptions"
                    option-label="label"
                    option-value="id"
                    filter
                    show-clear
                    placeholder="Aucune (catégorie racine)"
                    class="w-full"
                    :class="form.errors.parent_id ? 'p-invalid' : ''"
                >
                    <template #option="{ option }">
                        <span
                            :style="{ paddingLeft: `${option.depth * 16}px` }"
                            >{{ option.displayLabel }}</span
                        >
                    </template>
                </Dropdown>
                <p
                    v-if="form.errors.parent_id"
                    class="text-xs text-destructive"
                >
                    {{ form.errors.parent_id }}
                </p>
            </div>

            <div class="space-y-1.5">
                <Label for="cat-sorties">Sorties autorisées</Label>
                <Dropdown
                    v-model="form.sorties_autorisees"
                    input-id="cat-sorties"
                    :options="destinations_sortie"
                    option-label="label"
                    option-value="value"
                    show-clear
                    placeholder="Hériter de la catégorie parente"
                    class="w-full"
                    :class="form.errors.sorties_autorisees ? 'p-invalid' : ''"
                    :pt="{
                        root: { 'data-testid': 'categorie-sorties-select' },
                    }"
                />
                <p class="text-xs text-muted-foreground">
                    Destinations vers lesquelles les produits de cette catégorie
                    peuvent sortir du stock. Vide : hérite de la catégorie
                    parente ; une catégorie racine sans réglage n’autorise
                    aucune sortie.
                </p>
                <p
                    v-if="form.errors.sorties_autorisees"
                    class="text-xs text-destructive"
                >
                    {{ form.errors.sorties_autorisees }}
                </p>
                <p
                    v-if="reglageModifie && apercuEnCours"
                    class="text-xs text-muted-foreground"
                >
                    Calcul de l’effet du changement…
                </p>
                <p
                    v-else-if="reglageModifie && apercu"
                    class="text-xs"
                    :class="
                        apercu.change && apercu.produits_concernes > 0
                            ? 'text-amber-600 dark:text-amber-400'
                            : 'text-muted-foreground'
                    "
                    data-testid="categorie-sorties-apercu"
                >
                    {{ resumeApercuCategorie(apercu) }}
                </p>
            </div>

            <div class="space-y-1.5">
                <Label for="cat-description">Description</Label>
                <Textarea
                    id="cat-description"
                    v-model="form.description"
                    placeholder="Facultatif"
                    rows="2"
                    class="w-full"
                    auto-resize
                />
            </div>

            <div class="flex items-center gap-3">
                <Checkbox
                    id="cat-active"
                    :model-value="form.statut === 'actif'"
                    @update:model-value="
                        form.statut = $event === true ? 'actif' : 'inactif'
                    "
                />
                <div>
                    <Label for="cat-active" class="cursor-pointer font-medium"
                        >Catégorie active</Label
                    >
                    <p class="text-xs text-muted-foreground">
                        Une catégorie inactive n'est plus proposée à la
                        sélection sur un produit.
                    </p>
                </div>
            </div>

            <div class="flex items-start gap-3">
                <Checkbox
                    id="cat-capacite-obligatoire"
                    class="mt-0.5"
                    :model-value="form.capacite_vehicule_obligatoire"
                    @update:model-value="
                        form.capacite_vehicule_obligatoire = $event === true
                    "
                />
                <div>
                    <Label
                        for="cat-capacite-obligatoire"
                        class="cursor-pointer font-medium"
                        >Capacité véhicule obligatoire pour vendre</Label
                    >
                    <p class="text-xs text-muted-foreground">
                        Un véhicule ne peut vendre les produits de cette
                        catégorie que si sa capacité maximale est renseignée
                        pour elle (fiche véhicule).
                    </p>
                    <p
                        v-if="
                            form.capacite_vehicule_obligatoire &&
                            editingCategorie &&
                            !editingCategorie.capacite_vehicule_obligatoire &&
                            editingCategorie.vehicules_sans_capacite_count > 0
                        "
                        class="mt-1 text-xs text-amber-600 dark:text-amber-400"
                    >
                        {{ editingCategorie.vehicules_sans_capacite_count }}
                        {{
                            editingCategorie.vehicules_sans_capacite_count > 1
                                ? 'véhicules actifs n’ont'
                                : 'véhicule actif n’a'
                        }}
                        pas encore de capacité pour cette catégorie : ils ne
                        pourront plus en vendre tant qu'elle n'est pas
                        renseignée.
                    </p>
                </div>
            </div>
        </div>

        <template #footer>
            <div class="flex justify-end gap-2">
                <Button variant="outline" @click="showDialog = false"
                    >Annuler</Button
                >
                <Button :disabled="form.processing" @click="handleSubmit">
                    {{ editingCategorie ? 'Enregistrer' : 'Créer' }}
                </Button>
            </div>
        </template>
    </Dialog>
</template>
