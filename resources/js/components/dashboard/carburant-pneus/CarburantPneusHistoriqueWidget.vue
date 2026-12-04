<script setup lang="ts">
import StatusDot from '@/components/StatusDot.vue';
import { usePermissions } from '@/composables/usePermissions';
import { queryDe } from '@/composables/useUrlTab';
import type {
    CleSectionCarburantPneus,
    HistoriqueCarburantPneus,
} from '@/types/dashboard-carburant-pneus';
import { Link, router, usePage } from '@inertiajs/vue3';
import Column from 'primevue/column';
import DataTable, { type DataTablePageEvent } from 'primevue/datatable';
import { ref } from 'vue';
import {
    CARTE_APOLLO,
    TITRE_GRAPHIQUE_APOLLO,
    montantGnf,
} from '../commissions/apollo';
import { pluriel } from '../vehicules/nombres';
import { dateFr } from './format';

// Historique d'une section : dépenses validées et soumises de la période, les plus récentes
// d'abord, paginées par le serveur (`page_<section>`). Changer de page ne recharge que cet
// historique (rechargement partiel) et garde les autres paramètres de l'adresse. Chaque ligne
// renvoie à sa fiche dans le module Dépenses.
const props = defineProps<{
    section: CleSectionCarburantPneus;
    historique: HistoriqueCarburantPneus;
    url: string;
    /** Colonne Type : section à plusieurs rubriques. */
    avecType: boolean;
    avecVehicule: boolean;
    avecCommande: boolean;
}>();

const page = usePage();
const { can } = usePermissions();
const voitFiches = can('vehicules.read');
const chargement = ref(false);

function changerPage(evenement: DataTablePageEvent): void {
    const parametre = `page_${props.section}`;
    const requete: Record<string, string> = {
        ...queryDe(page.url),
        [parametre]: String(evenement.page + 1),
    };
    if (evenement.page === 0) delete requete[parametre];

    router.get(props.url, requete, {
        only: [`historique_${props.section}`],
        preserveState: true,
        preserveScroll: true,
        onStart: () => (chargement.value = true),
        onFinish: () => (chargement.value = false),
    });
}
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-1">Historique</div>
        <p class="mb-5 text-[13px] text-[var(--p-text-muted-color)]">
            Dépenses validées et soumises de la période, les plus récentes
            d’abord.
        </p>
        <DataTable
            :value="historique.lignes"
            data-key="id"
            size="small"
            scrollable
            lazy
            paginator
            :rows="historique.par_page"
            :total-records="historique.total"
            :first="(historique.page - 1) * historique.par_page"
            :always-show-paginator="false"
            :loading="chargement"
            :data-testid="`${section}-historique`"
            @page="changerPage"
        >
            <Column header="Date" body-class="whitespace-nowrap">
                <template #body="{ data }">
                    <Link
                        :href="`/backoffice/depenses/${data.id}`"
                        class="text-[var(--p-primary-color)] hover:underline"
                        title="Voir la dépense"
                        data-testid="depense-fiche"
                        >{{ dateFr(data.date) }}</Link
                    >
                </template>
            </Column>
            <Column v-if="avecType" field="type" header="Type" />
            <Column v-if="avecVehicule" header="Véhicule">
                <template #body="{ data }">
                    <template v-if="data.vehicule">
                        <Link
                            v-if="voitFiches && !data.vehicule.supprime"
                            :href="`/backoffice/vehicules/${data.vehicule.id}`"
                            class="hover:underline"
                            >{{ data.vehicule.nom }}</Link
                        >
                        <span v-else>{{ data.vehicule.nom }}</span>
                        <span
                            v-if="data.vehicule.immatriculation"
                            class="ml-1 text-[var(--p-text-muted-color)]"
                            >· {{ data.vehicule.immatriculation }}</span
                        >
                    </template>
                    <span v-else class="text-[var(--p-text-muted-color)]"
                        >—</span
                    >
                </template>
            </Column>
            <Column field="agence" header="Agence" />
            <Column v-if="avecCommande" header="Commande">
                <template #body="{ data }">
                    <span class="font-mono text-[13px]">{{
                        data.commande ?? '—'
                    }}</span>
                </template>
            </Column>
            <Column header="Commentaire">
                <template #body="{ data }">
                    <span
                        class="line-clamp-2 max-w-72 text-[var(--p-text-muted-color)]"
                        :title="data.commentaire ?? undefined"
                        >{{ data.commentaire || '—' }}</span
                    >
                </template>
            </Column>
            <Column header="Statut">
                <template #body="{ data }">
                    <StatusDot
                        :status="data.statut"
                        :label="data.statut_label"
                    />
                </template>
            </Column>
            <Column
                header="Montant"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums whitespace-nowrap"
            >
                <template #body="{ data }">{{
                    montantGnf(data.montant)
                }}</template>
            </Column>
            <template #empty>
                <div class="py-6 text-center text-[var(--p-text-muted-color)]">
                    Aucune dépense sur la période
                </div>
            </template>
        </DataTable>
        <p
            v-if="historique.total"
            class="mt-3 text-[13px] text-[var(--p-text-muted-color)]"
        >
            {{ pluriel(historique.total, 'dépense') }}
        </p>
    </div>
</template>
