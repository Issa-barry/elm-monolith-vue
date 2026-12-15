<script setup lang="ts">
import { queryDe } from '@/composables/useUrlTab';
import type {
    IntervallesRavitaillement,
    PleinJournalier,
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
import { nombreTexte, pluriel } from '../vehicules/nombres';
import { dateFr } from './format';

// Historique des intervalles de ravitaillement du véhicule choisi, du plus récent au plus ancien,
// paginé par le serveur (`page_intervalles`) : changer de page ne recharge que cet historique, sans
// les statistiques. Les intervalles longs ou sans voyage sont signalés en ambre (A8 : rien n'est
// exclu ni bloqué). Chaque plein renvoie à sa dépense.
const props = defineProps<{
    intervalles: IntervallesRavitaillement;
    url: string;
    seuilJours: number;
}>();

const page = usePage();
const chargement = ref(false);

function changerPage(evenement: DataTablePageEvent): void {
    const requete: Record<string, string> = {
        ...queryDe(page.url),
        page_intervalles: String(evenement.page + 1),
    };
    if (evenement.page === 0) delete requete.page_intervalles;

    router.get(props.url, requete, {
        only: ['frequence_intervalles'],
        preserveState: true,
        preserveScroll: true,
        onStart: () => (chargement.value = true),
        onFinish: () => (chargement.value = false),
    });
}

function regroupes(plein: PleinJournalier): string | null {
    return plein.nombre > 1
        ? `${nombreTexte(plein.nombre)} pleins regroupés`
        : null;
}
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-1">
            Historique des intervalles
        </div>
        <p class="mb-5 text-[13px] text-[var(--p-text-muted-color)]">
            Entre deux jours de plein validés, les plus récents d’abord.
        </p>
        <DataTable
            :value="intervalles.lignes"
            data-key="suivant.date"
            size="small"
            scrollable
            lazy
            paginator
            :rows="intervalles.par_page"
            :total-records="intervalles.total"
            :first="(intervalles.page - 1) * intervalles.par_page"
            :always-show-paginator="false"
            :loading="chargement"
            data-testid="frequence-intervalles"
            @page="changerPage"
        >
            <Column
                v-for="cote in ['precedent', 'suivant'] as const"
                :key="cote"
                :header="
                    cote === 'precedent' ? 'Plein précédent' : 'Plein suivant'
                "
                body-class="whitespace-nowrap"
            >
                <template #body="{ data }">
                    <Link
                        :href="`/backoffice/depenses/${data[cote].depense_id}`"
                        class="text-[var(--p-primary-color)] hover:underline"
                        title="Voir la dépense"
                        data-testid="intervalle-plein"
                        >{{ dateFr(data[cote].date) }}</Link
                    >
                    <span class="ml-2 tabular-nums">{{
                        montantGnf(data[cote].montant)
                    }}</span>
                    <span
                        v-if="regroupes(data[cote])"
                        class="ml-2 text-[12px] text-[var(--p-text-muted-color)]"
                        data-testid="intervalle-regroupes"
                        >· {{ regroupes(data[cote]) }}</span
                    >
                </template>
            </Column>
            <Column
                header="Jours"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums"
            >
                <template #body="{ data }">{{
                    nombreTexte(data.jours)
                }}</template>
            </Column>
            <Column
                header="Voyages"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums font-semibold"
            >
                <template #body="{ data }">{{
                    nombreTexte(data.voyages)
                }}</template>
            </Column>
            <Column header="Signalement">
                <template #body="{ data }">
                    <span
                        v-if="data.long || data.sans_voyage"
                        class="text-[13px] text-amber-600 dark:text-amber-400"
                        data-testid="intervalle-signale"
                        >{{
                            [
                                data.long
                                    ? `plus de ${seuilJours} jours`
                                    : null,
                                data.sans_voyage
                                    ? 'aucun voyage enregistré'
                                    : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')
                        }}</span
                    >
                    <span v-else class="text-[var(--p-text-muted-color)]"
                        >—</span
                    >
                </template>
            </Column>
            <template #empty>
                <div class="py-6 text-center text-[var(--p-text-muted-color)]">
                    Aucun intervalle sur la période
                </div>
            </template>
        </DataTable>
        <p
            v-if="intervalles.total"
            class="mt-3 text-[13px] text-[var(--p-text-muted-color)]"
        >
            {{ pluriel(intervalles.total, 'intervalle') }}
        </p>
    </div>
</template>
