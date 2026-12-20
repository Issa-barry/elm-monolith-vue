<script setup lang="ts">
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import ListPageActions from '@/components/ListPageActions.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { useFlashToast } from '@/composables/useFlashToast';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowRightLeft, Plus } from 'lucide-vue-next';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import Paginator, { type PageState } from 'primevue/paginator';

interface Transfert {
    id: string;
    numero: string;
    statut: string;
    statut_label: string;
    cree_le: string;
    date_expedition: string | null;
    date_reception: string | null;
    jours_en_transit: number | null;
    site_source_nom: string | null;
    site_destination_nom: string | null;
    nb_articles: number;
    demandeur: string | null;
}
interface Option {
    value: string;
    label: string;
}

const props = defineProps<{
    transferts: {
        data: Transfert[];
        total: number;
        par_page: number;
        page: number;
    };
    filters: Record<string, unknown>;
    statuts: Option[];
    sites: { id: string; nom: string }[];
}>();

const { can } = usePermissions();
useFlashToast();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Produits', href: '/backoffice/produits' },
    { title: 'Transferts de stock', href: '/backoffice/stock/transferts' },
];

// Ordre A2 : Agence (sélecteur de DataFilters : site de départ ou destinataire) → Statut →
// Recherche → Période.
const filterFields: FilterField[] = [
    {
        key: 'statut',
        label: 'Statut',
        type: 'select',
        options: props.statuts,
        placeholder: 'Tous statuts',
    },
    {
        key: 'recherche',
        label: 'Recherche',
        type: 'text',
        placeholder: 'N° de transfert, produit…',
    },
    { key: 'periode', label: 'Période', type: 'period', defaultValue: 'tout' },
];

function changerPage(event: PageState) {
    router.get(
        '/backoffice/stock/transferts',
        { ...props.filters, page: event.page + 1 },
        { preserveState: true, preserveScroll: true },
    );
}
</script>

<template>
    <Head><title>Transferts de stock</title></Head>
    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <div class="flex flex-col gap-6 p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">
                        Transferts de stock
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ transferts.total }} transfert{{
                            transferts.total !== 1 ? 's' : ''
                        }}
                        entre sites
                    </p>
                </div>
                <ListPageActions>
                    <template #filters>
                        <DataFilters
                            trigger-only
                            url="/backoffice/stock/transferts"
                            :values="filters"
                            :fields="filterFields"
                            :sites="sites"
                            :result-count="transferts.total"
                        />
                    </template>
                    <template v-if="can('transferts-stock.create')" #primary>
                        <Link href="/backoffice/stock/transferts/create">
                            <Button
                                ><Plus class="mr-2 h-4 w-4" />Nouveau
                                transfert</Button
                            >
                        </Link>
                    </template>
                </ListPageActions>
            </div>

            <div class="overflow-hidden rounded-xl border bg-card">
                <DataTable
                    :value="transferts.data"
                    data-key="id"
                    striped-rows
                    class="text-sm"
                    table-class="w-full min-w-[900px]"
                >
                    <Column header="Transfert" style="min-width: 150px">
                        <template #body="{ data }">
                            <Link
                                :href="`/backoffice/stock/transferts/${data.id}`"
                                class="font-mono font-medium hover:underline"
                                >{{ data.numero }}</Link
                            >
                            <div class="text-xs text-muted-foreground">
                                Demandé le {{ data.cree_le }}
                            </div>
                        </template>
                    </Column>
                    <Column header="Statut" style="width: 170px">
                        <template #body="{ data }">
                            <StatusDot
                                :status="data.statut"
                                :label="data.statut_label"
                            />
                            <div
                                v-if="data.jours_en_transit !== null"
                                class="text-xs text-muted-foreground"
                                data-testid="anciennete-transit"
                            >
                                depuis {{ data.jours_en_transit }} jour{{
                                    data.jours_en_transit > 1 ? 's' : ''
                                }}
                            </div>
                        </template>
                    </Column>
                    <Column field="site_source_nom" header="Départ" />
                    <Column field="site_destination_nom" header="Destination" />
                    <Column header="Articles" style="width: 100px">
                        <template #body="{ data }">
                            <span class="tabular-nums">{{
                                data.nb_articles
                            }}</span>
                        </template>
                    </Column>
                    <Column header="Expédié / reçu" style="width: 170px">
                        <template #body="{ data }">
                            <div>{{ data.date_expedition ?? '—' }}</div>
                            <div class="text-xs text-muted-foreground">
                                {{ data.date_reception ?? '—' }}
                            </div>
                        </template>
                    </Column>
                    <Column field="demandeur" header="Demandé par" />

                    <template #empty>
                        <div
                            class="flex flex-col items-center gap-3 py-12 text-muted-foreground"
                        >
                            <ArrowRightLeft class="h-10 w-10 opacity-30" />
                            <p class="text-sm">Aucun transfert trouvé.</p>
                        </div>
                    </template>
                </DataTable>
                <Paginator
                    v-if="transferts.total > transferts.par_page"
                    :rows="transferts.par_page"
                    :total-records="transferts.total"
                    :first="(transferts.page - 1) * transferts.par_page"
                    @page="changerPage"
                />
            </div>
        </div>
    </AppLayout>
</template>
