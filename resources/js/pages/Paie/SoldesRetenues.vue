<script setup lang="ts">
// RH → Soldes de retenues (ADR 0075, docs/paie.md PAIE-010) : consultation seule. Les filtres sont
// appliqués par le serveur (DataFilters en mode trigger-only, standard A2) ; l'onglet est dans l'URL.
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import InfoTooltip from '@/components/InfoTooltip.vue';
import ListPageActions from '@/components/ListPageActions.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useUrlTab } from '@/composables/useUrlTab';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatGNF } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';
import { History } from 'lucide-vue-next';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import { computed, ref } from 'vue';

interface Salarie {
    employe_id: string | null;
    salarie: string;
    matricule: string | null;
    agence: string | null;
    salarie_sorti: boolean;
}

interface EtapeHistorique {
    periode_label: string;
    validee: boolean;
    demande: number;
    retenu: number | null;
    reste: number | null;
}

interface Solde extends Salarie {
    id: string;
    libelle: string;
    type_label: string;
    date_origine: string | null;
    montant_initial: number;
    recupere: number;
    solde: number;
    situation: string;
    situation_label: string;
    periode_label: string;
    historique: EtapeHistorique[];
}

interface Excedent extends Salarie {
    id: string;
    periode_label: string;
    libelle: string;
    type_label: string;
    demande: number;
    retenu: number;
    excedent: number;
}

interface Option {
    value: string;
    label: string;
}

const props = defineProps<{
    soldes: Solde[];
    excedents: Excedent[];
    filters: { recherche?: string; situation?: string; site_ids?: string[] };
    sites: { id: string; nom: string }[];
    situations: Option[];
    report_actif: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Soldes de retenues', href: '/backoffice/soldes-retenues-paie' },
];

const ONGLETS = ['soldes', 'excedents'] as const;
const { onglet, choisir } = useUrlTab(ONGLETS, 'soldes');

const onglets = computed(() => [
    {
        key: 'soldes' as const,
        label: `Soldes à reporter (${props.soldes.length})`,
    },
    {
        key: 'excedents' as const,
        label: `Excédents non récupérés (${props.excedents.length})`,
    },
]);

const filterValues = computed(() => ({
    situation: props.filters.situation ?? '',
    recherche: props.filters.recherche ?? '',
    site_ids: props.filters.site_ids ?? [],
}));

// Ordre A2 : Agence (sélecteur de DataFilters) → Statut → Recherche.
const filterFields = computed<FilterField[]>(() => [
    {
        key: 'situation',
        label: 'Situation du solde',
        type: 'select',
        options: [
            { value: '', label: 'Toutes les situations' },
            ...props.situations,
        ],
    },
    {
        key: 'recherche',
        label: 'Salarié',
        type: 'text',
        placeholder: 'Nom, prénom ou matricule…',
    },
]);

const totalSoldes = computed(() =>
    props.soldes.reduce((t, s) => t + s.solde, 0),
);
const totalExcedents = computed(() =>
    props.excedents.reduce((t, e) => t + e.excedent, 0),
);

const sousTitre = computed(() =>
    onglet.value === 'soldes'
        ? `${props.soldes.length} solde${props.soldes.length > 1 ? 's' : ''} · ${formatGNF(totalSoldes.value)}`
        : `${props.excedents.length} excédent${props.excedents.length > 1 ? 's' : ''} · ${formatGNF(totalExcedents.value)}`,
);

const historique = ref<Solde | null>(null);
const historiqueOuvert = computed({
    get: () => historique.value !== null,
    set: (ouvert: boolean) => {
        if (!ouvert) historique.value = null;
    },
});

function ongletClass(o: (typeof ONGLETS)[number]): string {
    return onglet.value === o
        ? 'bg-primary text-primary-foreground'
        : 'text-muted-foreground hover:bg-muted';
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Soldes de retenues" />

        <div class="w-full space-y-5 p-4 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <div class="flex items-center gap-2">
                        <h1 class="text-xl font-semibold">
                            Soldes de retenues
                        </h1>
                        <InfoTooltip label="À propos des soldes de retenues">
                            Quand les avances et retenues d’une paie dépassent
                            le salaire, la part non retenue est un solde. S’il
                            est reporté, il est repris sur la paie ouverte
                            suivante, jamais sur une paie déjà validée. Le solde
                            d’un salarié sorti, ou d’une dépense qui n’est plus
                            validée, est gardé et se traite au cas par cas. Les
                            excédents non récupérés (avant le report, ou tant
                            qu’il est désactivé) sont seulement listés : ils ne
                            sont jamais prélevés automatiquement. Les absences
                            ne laissent jamais de solde.
                        </InfoTooltip>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        {{ sousTitre }}
                        <template v-if="!report_actif">
                            · report désactivé</template
                        >
                    </p>
                </div>
                <ListPageActions>
                    <template #filters>
                        <DataFilters
                            trigger-only
                            url="/backoffice/soldes-retenues-paie"
                            :values="filterValues"
                            :fields="filterFields"
                            :sites="sites"
                            :result-count="
                                onglet === 'soldes'
                                    ? soldes.length
                                    : excedents.length
                            "
                        />
                    </template>
                </ListPageActions>
            </div>

            <div
                class="flex gap-2 rounded-xl border bg-card p-2"
                role="tablist"
                aria-label="Sections des soldes de retenues"
            >
                <button
                    v-for="o in onglets"
                    :key="o.key"
                    type="button"
                    role="tab"
                    :aria-selected="onglet === o.key"
                    class="rounded-lg px-3 py-2 text-sm font-medium transition-colors"
                    :class="ongletClass(o.key)"
                    :data-testid="`soldes-retenues-${o.key}-tab`"
                    @click="choisir(o.key)"
                >
                    {{ o.label }}
                </button>
            </div>

            <template v-if="onglet === 'soldes'">
                <!-- Mobile : cartes -->
                <div class="space-y-3 sm:hidden" data-testid="soldes-mobile">
                    <button
                        v-for="s in soldes"
                        :key="s.id"
                        type="button"
                        class="w-full rounded-xl border bg-card p-4 text-left"
                        @click="historique = s"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="truncate font-medium">
                                    {{ s.salarie }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ s.libelle }}
                                </p>
                            </div>
                            <p
                                class="font-medium whitespace-nowrap tabular-nums"
                            >
                                {{ formatGNF(s.solde) }}
                            </p>
                        </div>
                        <div class="mt-2">
                            <StatusDot
                                :status="s.situation"
                                :label="s.situation_label"
                                size="sm"
                            />
                        </div>
                    </button>
                    <p
                        v-if="soldes.length === 0"
                        class="py-10 text-center text-sm text-muted-foreground"
                    >
                        Aucun solde à reporter pour ces filtres.
                    </p>
                </div>

                <!-- Tablette et ordinateur : tableau -->
                <div
                    class="hidden overflow-hidden rounded-xl border bg-card sm:block"
                >
                    <DataTable
                        :value="soldes"
                        data-key="id"
                        striped-rows
                        row-hover
                        scrollable
                        class="text-sm"
                        :pt="{ root: { class: 'w-full' } }"
                        data-testid="soldes-table"
                    >
                        <template #empty>
                            <p
                                class="py-8 text-center text-sm text-muted-foreground"
                            >
                                Aucun solde à reporter pour ces filtres.
                            </p>
                        </template>
                        <Column header="Salarié" style="min-width: 170px">
                            <template #body="{ data }">
                                <p class="font-medium">{{ data.salarie }}</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ data.matricule ?? '—' }}
                                    <template v-if="data.agence">
                                        · {{ data.agence }}</template
                                    >
                                </p>
                            </template>
                        </Column>
                        <Column
                            header="Retenue d’origine"
                            style="min-width: 180px"
                        >
                            <template #body="{ data }">
                                <p>{{ data.libelle }}</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ data.type_label }}
                                    <template v-if="data.date_origine">
                                        · {{ data.date_origine }}</template
                                    >
                                </p>
                            </template>
                        </Column>
                        <Column
                            header="Montant initial"
                            body-class="whitespace-nowrap tabular-nums text-right"
                            header-class="text-right"
                        >
                            <template #body="{ data }">{{
                                formatGNF(data.montant_initial)
                            }}</template>
                        </Column>
                        <Column
                            header="Récupéré"
                            body-class="whitespace-nowrap tabular-nums text-right"
                        >
                            <template #body="{ data }">{{
                                formatGNF(data.recupere)
                            }}</template>
                        </Column>
                        <Column
                            header="Solde"
                            body-class="whitespace-nowrap tabular-nums text-right font-medium"
                        >
                            <template #body="{ data }">{{
                                formatGNF(data.solde)
                            }}</template>
                        </Column>
                        <Column header="Paie" body-class="whitespace-nowrap">
                            <template #body="{ data }">{{
                                data.periode_label
                            }}</template>
                        </Column>
                        <Column
                            header="Situation"
                            body-class="whitespace-nowrap"
                        >
                            <template #body="{ data }">
                                <StatusDot
                                    :status="data.situation"
                                    :label="data.situation_label"
                                />
                            </template>
                        </Column>
                        <Column style="width: 3rem">
                            <template #body="{ data }">
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8"
                                    title="Historique de la retenue"
                                    :data-testid="`solde-historique-${data.id}`"
                                    @click="historique = data"
                                >
                                    <History class="h-4 w-4" />
                                </Button>
                            </template>
                        </Column>
                    </DataTable>
                </div>
            </template>

            <template v-else>
                <!-- Mobile : cartes -->
                <div class="space-y-3 sm:hidden" data-testid="excedents-mobile">
                    <div
                        v-for="e in excedents"
                        :key="e.id"
                        class="rounded-xl border bg-card p-4"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="truncate font-medium">
                                    {{ e.salarie }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ e.libelle }} · {{ e.periode_label }}
                                </p>
                            </div>
                            <p
                                class="font-medium whitespace-nowrap tabular-nums"
                            >
                                {{ formatGNF(e.excedent) }}
                            </p>
                        </div>
                    </div>
                    <p
                        v-if="excedents.length === 0"
                        class="py-10 text-center text-sm text-muted-foreground"
                    >
                        Aucun excédent non récupéré pour ces filtres.
                    </p>
                </div>

                <!-- Tablette et ordinateur : tableau -->
                <div
                    class="hidden overflow-hidden rounded-xl border bg-card sm:block"
                >
                    <DataTable
                        :value="excedents"
                        data-key="id"
                        striped-rows
                        row-hover
                        scrollable
                        class="text-sm"
                        :pt="{ root: { class: 'w-full' } }"
                        data-testid="excedents-table"
                    >
                        <template #empty>
                            <p
                                class="py-8 text-center text-sm text-muted-foreground"
                            >
                                Aucun excédent non récupéré pour ces filtres.
                            </p>
                        </template>
                        <Column header="Salarié" style="min-width: 170px">
                            <template #body="{ data }">
                                <p class="font-medium">
                                    {{ data.salarie }}
                                    <span
                                        v-if="data.salarie_sorti"
                                        class="text-xs font-normal text-muted-foreground"
                                        >(sorti)</span
                                    >
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ data.matricule ?? '—' }}
                                    <template v-if="data.agence">
                                        · {{ data.agence }}</template
                                    >
                                </p>
                            </template>
                        </Column>
                        <Column header="Paie" body-class="whitespace-nowrap">
                            <template #body="{ data }">{{
                                data.periode_label
                            }}</template>
                        </Column>
                        <Column header="Retenue" style="min-width: 180px">
                            <template #body="{ data }">
                                <p>{{ data.libelle }}</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ data.type_label }}
                                </p>
                            </template>
                        </Column>
                        <Column
                            header="Demandé"
                            body-class="whitespace-nowrap tabular-nums text-right"
                        >
                            <template #body="{ data }">{{
                                formatGNF(data.demande)
                            }}</template>
                        </Column>
                        <Column
                            header="Retenu"
                            body-class="whitespace-nowrap tabular-nums text-right"
                        >
                            <template #body="{ data }">{{
                                formatGNF(data.retenu)
                            }}</template>
                        </Column>
                        <Column
                            header="Non récupéré"
                            body-class="whitespace-nowrap tabular-nums text-right font-medium"
                        >
                            <template #body="{ data }">{{
                                formatGNF(data.excedent)
                            }}</template>
                        </Column>
                    </DataTable>
                </div>
            </template>
        </div>

        <Dialog v-model:open="historiqueOuvert">
            <DialogContent class="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Historique de la retenue</DialogTitle>
                    <DialogDescription v-if="historique">
                        {{ historique.salarie }} · {{ historique.libelle }} ·
                        montant initial
                        {{ formatGNF(historique.montant_initial) }}
                    </DialogDescription>
                </DialogHeader>
                <div v-if="historique" class="overflow-x-auto">
                    <table
                        class="w-full text-sm"
                        data-testid="solde-historique-table"
                    >
                        <thead class="text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="py-2 pr-3 font-medium">Paie</th>
                                <th class="py-2 pr-3 text-right font-medium">
                                    Demandé
                                </th>
                                <th class="py-2 pr-3 text-right font-medium">
                                    Retenu
                                </th>
                                <th class="py-2 text-right font-medium">
                                    Reste
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="(e, i) in historique.historique"
                                :key="i"
                                class="border-t"
                            >
                                <td class="py-2 pr-3 whitespace-nowrap">
                                    {{ e.periode_label }}
                                    <span
                                        v-if="!e.validee"
                                        class="text-xs text-muted-foreground"
                                        >(ouverte)</span
                                    >
                                </td>
                                <td class="py-2 pr-3 text-right tabular-nums">
                                    {{ formatGNF(e.demande) }}
                                </td>
                                <td class="py-2 pr-3 text-right tabular-nums">
                                    {{
                                        e.retenu === null
                                            ? 'À la validation'
                                            : formatGNF(e.retenu)
                                    }}
                                </td>
                                <td class="py-2 text-right tabular-nums">
                                    {{
                                        e.reste === null
                                            ? '—'
                                            : formatGNF(e.reste)
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
