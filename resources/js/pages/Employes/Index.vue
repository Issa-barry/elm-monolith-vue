<script setup lang="ts">
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import ListPageActions from '@/components/ListPageActions.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatPhoneDisplay } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    Briefcase,
    Eye,
    History,
    MoreVertical,
    Pencil,
    Plus,
    Trash2,
    Upload,
    UserRound,
} from 'lucide-vue-next';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from 'primevue/usetoast';

interface ContratActif {
    id: string;
    type_contrat: string;
    type_contrat_label: string;
    date_debut: string | null;
    date_fin: string | null;
}

interface Employe {
    id: string;
    // Modifier / supprimer / nouveau contrat : agence de rattachement (calculé par le serveur).
    dans_perimetre_ecriture: boolean;
    matricule: string | null;
    nom_complet: string;
    nom: string;
    prenom: string;
    email: string | null;
    telephone: string | null;
    type_employe: string;
    type_employe_label: string;
    statut: string;
    statut_label: string;
    site: string | null;
    service_libelle: string | null;
    fonction_libelle: string | null;
    contrat_actif: ContratActif | null;
}

interface Option {
    value: string;
    label: string;
}

type Filters = {
    statut?: string;
    type_employe?: string;
    type_contrat?: string;
    fonction_rh_id?: string;
    service_rh_id?: string;
    site_ids?: string[];
    search?: string;
    primes?: string;
};

const props = defineProps<{
    employes: Employe[];
    filters: Filters;
    // Agences du filtre : toutes, ou celles de l'utilisateur (périmètre appliqué par le serveur).
    sites: { id: string; nom: string }[];
    statut_options: Option[];
    type_employe_options: Option[];
    type_contrat_options: Option[];
    fonction_options: Option[];
    service_options: Option[];
    // null sans le droit de voir les primes : ni bandeau ni filtre.
    nb_primes_a_valider: number | null;
}>();

const { can } = usePermissions();
const confirm = useConfirm();
const toast = useToast();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Employés', href: '/backoffice/employes' },
];

// Ordre A2 : Agence (sélecteur de DataFilters) → Statut → autres filtres. Filtrage par le serveur.
// Service n'est proposé que si l'organisation en a défini (pas de liste vide).
const filterFields: FilterField[] = [
    {
        key: 'statut',
        label: 'Statut',
        type: 'select',
        options: props.statut_options,
    },
    {
        key: 'fonction_rh_id',
        label: 'Fonction',
        type: 'select',
        options: props.fonction_options,
    },
    ...(props.service_options.length > 0
        ? [
              {
                  key: 'service_rh_id',
                  label: 'Service',
                  type: 'select' as const,
                  options: props.service_options,
              },
          ]
        : []),
    {
        key: 'type_employe',
        label: 'Type',
        type: 'select',
        options: props.type_employe_options,
    },
    {
        key: 'type_contrat',
        label: 'Contrat',
        type: 'select',
        options: props.type_contrat_options,
    },
    ...(props.nb_primes_a_valider !== null
        ? [
              {
                  key: 'primes',
                  label: 'Primes',
                  type: 'select' as const,
                  options: [{ value: 'a_valider', label: 'À valider' }],
              },
          ]
        : []),
];

// ── Couleurs ──────────────────────────────────────────────────────────────────
const STATUT_DOT: Record<string, string> = {
    actif: 'bg-emerald-500',
    suspendu: 'bg-amber-400',
    sorti: 'bg-zinc-400 dark:bg-zinc-500',
};

const TYPE_EMPLOYE_CLASS: Record<string, string> = {
    interne: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    externe:
        'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400',
};

const TYPE_CONTRAT_CLASS: Record<string, string> = {
    cdi: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-400',
    cdd: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
};

function dotClass(statut: string) {
    return STATUT_DOT[statut] ?? 'bg-zinc-400';
}
function typeEmployeClass(type: string) {
    return TYPE_EMPLOYE_CLASS[type] ?? 'bg-muted text-muted-foreground';
}
function typeContratClass(type: string) {
    return TYPE_CONTRAT_CLASS[type] ?? 'bg-muted text-muted-foreground';
}

function initials(name: string) {
    return name
        .trim()
        .split(/\s+/)
        .map((w) => w[0])
        .slice(0, 2)
        .join('')
        .toUpperCase();
}

// ── Suppression ───────────────────────────────────────────────────────────────
function confirmDelete(e: Employe) {
    confirm.require({
        message: `Supprimer l'employé ${e.nom_complet} ? Cette action est irréversible.`,
        header: 'Confirmer la suppression',
        icon: 'pi pi-exclamation-triangle',
        rejectLabel: 'Annuler',
        acceptLabel: 'Supprimer',
        acceptClass: 'p-button-danger',
        accept: () => {
            router.delete(`/backoffice/employes/${e.id}`, {
                onSuccess: () =>
                    toast.add({
                        severity: 'success',
                        summary: 'Supprimé',
                        detail: `${e.nom_complet} a été supprimé.`,
                        life: 3000,
                    }),
                onError: (errors) =>
                    toast.add({
                        severity: 'error',
                        summary: 'Suppression refusée',
                        detail: Object.values(errors)[0],
                        life: 7000,
                    }),
            });
        },
    });
}
</script>

<template>
    <Head><title>Employés</title></Head>
    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <div class="flex flex-col gap-6 p-6">
            <!-- Header -->
            <div class="flex items-center justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">
                        Employés
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ employes.length }} résultat{{
                            employes.length !== 1 ? 's' : ''
                        }}
                    </p>
                </div>
                <ListPageActions>
                    <!-- Import des dossiers et contrats : mêmes droits que côté serveur (ImportRhPolicy) -->
                    <template #import>
                        <Link
                            v-if="can('imports-rh.read')"
                            href="/backoffice/employes/imports"
                        >
                            <Button variant="outline">
                                <History class="mr-2 h-4 w-4" />Imports
                            </Button>
                        </Link>
                        <Link
                            v-if="
                                can('imports-rh.create') &&
                                can('rh-employes.update')
                            "
                            href="/backoffice/employes/imports/nouveau"
                        >
                            <Button variant="outline">
                                <Upload class="mr-2 h-4 w-4" />Mettre à jour par
                                fichier
                            </Button>
                        </Link>
                    </template>
                    <template #filters>
                        <DataFilters
                            trigger-only
                            url="/backoffice/employes"
                            :values="filters"
                            :fields="filterFields"
                            :sites="sites"
                            :result-count="employes.length"
                        />
                    </template>
                    <template v-if="can('rh-employes.create')" #primary>
                        <Link href="/backoffice/employes/create">
                            <Button
                                ><Plus class="mr-2 h-4 w-4" />Nouvel
                                employé</Button
                            >
                        </Link>
                    </template>
                </ListPageActions>
            </div>

            <!-- Primes à valider : les valideurs retrouvent ici les fiches concernées (ADR 0052) -->
            <div
                v-if="nb_primes_a_valider"
                class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
                data-testid="primes-a-valider"
            >
                <span>
                    {{ nb_primes_a_valider }}
                    {{
                        nb_primes_a_valider > 1
                            ? 'primes attendent une validation'
                            : 'prime attend une validation'
                    }}
                    : tant que ce n’est pas fait, le montant ne s’applique pas
                    et la transmission du mois concerné reste bloquée.
                </span>
                <Link
                    href="/backoffice/employes?primes=a_valider"
                    class="font-medium underline underline-offset-2"
                >
                    Voir les salariés concernés
                </Link>
            </div>

            <!-- Table -->
            <div class="overflow-hidden rounded-xl border bg-card">
                <DataTable
                    :value="employes"
                    :paginator="employes.length > 25"
                    :rows="25"
                    data-key="id"
                    striped-rows
                    removable-sort
                    class="text-sm"
                    table-class="w-full"
                >
                    <!-- Employé -->
                    <Column
                        field="nom_complet"
                        header="Employé"
                        sortable
                        style="min-width: 220px"
                    >
                        <template #body="{ data }">
                            <Link
                                :href="`/backoffice/employes/${data.id}`"
                                class="flex items-center gap-3"
                            >
                                <div
                                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary"
                                >
                                    {{ initials(data.nom_complet) }}
                                </div>
                                <div>
                                    <div class="font-medium">
                                        {{ data.nom_complet }}
                                    </div>
                                    <div class="text-xs text-muted-foreground">
                                        {{ data.email }}
                                        <span
                                            v-if="data.email && data.telephone"
                                            >·</span
                                        >
                                        <span v-if="data.telephone">{{
                                            formatPhoneDisplay(data.telephone)
                                        }}</span>
                                    </div>
                                </div>
                            </Link>
                        </template>
                    </Column>

                    <!-- Fonction RH (le matricule reste visible sur la fiche et sert toujours à la recherche) -->
                    <Column
                        field="fonction_libelle"
                        header="Fonction"
                        sortable
                        style="width: 170px"
                    >
                        <template #body="{ data }">
                            <span class="text-sm">{{
                                data.fonction_libelle ?? '—'
                            }}</span>
                        </template>
                    </Column>

                    <!-- Type employé -->
                    <Column
                        field="type_employe_label"
                        header="Type"
                        sortable
                        style="width: 120px"
                    >
                        <template #body="{ data }">
                            <span
                                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                                :class="typeEmployeClass(data.type_employe)"
                            >
                                {{ data.type_employe_label }}
                            </span>
                        </template>
                    </Column>

                    <!-- Contrat actif -->
                    <Column header="Contrat actif" style="width: 140px">
                        <template #body="{ data }">
                            <span
                                v-if="data.contrat_actif"
                                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                                :class="
                                    typeContratClass(
                                        data.contrat_actif.type_contrat,
                                    )
                                "
                            >
                                <Briefcase class="mr-1 h-3 w-3" />
                                {{ data.contrat_actif.type_contrat_label }}
                            </span>
                            <span v-else class="text-xs text-muted-foreground"
                                >—</span
                            >
                        </template>
                    </Column>

                    <!-- Site -->
                    <Column
                        field="site"
                        header="Site"
                        sortable
                        style="width: 160px"
                    >
                        <template #body="{ data }">
                            <span class="text-sm text-muted-foreground">{{
                                data.site ?? '—'
                            }}</span>
                        </template>
                    </Column>

                    <!-- Service -->
                    <Column
                        field="service_libelle"
                        header="Service"
                        sortable
                        style="width: 150px"
                    >
                        <template #body="{ data }">
                            <span class="text-sm text-muted-foreground">{{
                                data.service_libelle ?? '—'
                            }}</span>
                        </template>
                    </Column>

                    <!-- Statut -->
                    <Column
                        field="statut_label"
                        header="Statut"
                        sortable
                        style="width: 110px"
                    >
                        <template #body="{ data }">
                            <StatusDot
                                :label="data.statut_label"
                                :dot-class="dotClass(data.statut)"
                                class="text-muted-foreground"
                            />
                        </template>
                    </Column>

                    <!-- Actions -->
                    <Column header="" style="width: 56px">
                        <template #body="{ data }">
                            <div class="flex justify-end">
                                <DropdownMenu>
                                    <DropdownMenuTrigger as-child>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            class="h-8 w-8"
                                        >
                                            <MoreVertical class="h-4 w-4" />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent
                                        align="end"
                                        class="w-44"
                                    >
                                        <DropdownMenuItem as-child>
                                            <Link
                                                :href="`/backoffice/employes/${data.id}`"
                                                class="flex w-full items-center gap-2"
                                            >
                                                <Eye class="h-4 w-4" />Voir
                                            </Link>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            v-if="
                                                can('rh-employes.update') &&
                                                data.dans_perimetre_ecriture
                                            "
                                            as-child
                                        >
                                            <Link
                                                :href="`/backoffice/employes/${data.id}/edit`"
                                                class="flex w-full items-center gap-2"
                                            >
                                                <Pencil
                                                    class="h-4 w-4"
                                                />Modifier
                                            </Link>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            v-if="
                                                can('rh-contrats.create') &&
                                                data.dans_perimetre_ecriture &&
                                                data.statut !== 'sorti'
                                            "
                                            as-child
                                        >
                                            <Link
                                                :href="`/backoffice/contrats/create?employe_id=${data.id}`"
                                                class="flex w-full items-center gap-2"
                                            >
                                                <Briefcase
                                                    class="h-4 w-4"
                                                />Nouveau contrat
                                            </Link>
                                        </DropdownMenuItem>
                                        <DropdownMenuSeparator
                                            v-if="
                                                can('rh-employes.delete') &&
                                                data.dans_perimetre_ecriture
                                            "
                                        />
                                        <DropdownMenuItem
                                            v-if="
                                                can('rh-employes.delete') &&
                                                data.dans_perimetre_ecriture
                                            "
                                            class="cursor-pointer text-destructive focus:text-destructive"
                                            @click="confirmDelete(data)"
                                        >
                                            <Trash2 class="h-4 w-4" />Supprimer
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </div>
                        </template>
                    </Column>

                    <template #empty>
                        <div
                            class="flex flex-col items-center gap-3 py-16 text-muted-foreground"
                        >
                            <UserRound class="h-12 w-12 opacity-30" />
                            <p class="text-sm">Aucun employé trouvé.</p>
                            <Link
                                v-if="can('rh-employes.create')"
                                href="/backoffice/employes/create"
                            >
                                <Button variant="outline" size="sm">
                                    <Plus class="mr-2 h-4 w-4" />Créer le
                                    premier employé
                                </Button>
                            </Link>
                        </div>
                    </template>
                </DataTable>
            </div>
        </div>
    </AppLayout>
</template>
