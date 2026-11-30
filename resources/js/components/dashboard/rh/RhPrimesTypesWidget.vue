<script setup lang="ts">
import { partEnPourcentage } from '@/lib/pourcentages';
import { formatGNF } from '@/lib/utils';
import type { PrimeTypeRh } from '@/types/dashboard-rh';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import { computed } from 'vue';
import { CARTE_APOLLO, TITRE_GRAPHIQUE_APOLLO } from '../commissions/apollo';
import { nombreTexte } from './nombres';

// Primes et avantages par type sur les mois de paie de la période (lot R2), du plus gros montant au
// plus petit (serveur), avec leur part dans le total des primes et avantages. Seuls les types qui
// ont un montant sur la période apparaissent.
const props = defineProps<{
    lignes: PrimeTypeRh[];
}>();

const total = computed(() =>
    props.lignes.reduce((somme, l) => somme + l.montant, 0),
);
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-1">Primes par type</div>
        <p class="mb-5 text-[13px] text-[var(--p-text-muted-color)]">
            Montants des mois de paie de la période ; les avantages en nature
            sont valorisés, hors net à payer.
        </p>
        <DataTable
            :value="lignes"
            data-key="cle"
            size="small"
            scrollable
            data-testid="rh-primes-types"
        >
            <Column header="Type">
                <template #body="{ data }">
                    {{ data.libelle }}
                    <span
                        v-if="data.code"
                        class="ml-1.5 text-[11px] text-[var(--p-text-muted-color)] uppercase"
                        >{{ data.code }}</span
                    >
                </template>
            </Column>
            <Column header="Versement">
                <template #body="{ data }">{{
                    data.versement === 'valorise'
                        ? 'Avantage en nature'
                        : 'Versée'
                }}</template>
            </Column>
            <Column
                header="Bénéficiaires"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums"
            >
                <template #body="{ data }">{{
                    nombreTexte(data.beneficiaires)
                }}</template>
            </Column>
            <Column
                header="Montant"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums whitespace-nowrap"
            >
                <template #body="{ data }">{{
                    formatGNF(data.montant)
                }}</template>
            </Column>
            <Column
                header="Part"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums whitespace-nowrap"
            >
                <template #body="{ data }">{{
                    partEnPourcentage(data.montant, total)
                }}</template>
            </Column>
            <template #empty>
                <div class="py-6 text-center text-[var(--p-text-muted-color)]">
                    Aucune prime sur la période
                </div>
            </template>
        </DataTable>
    </div>
</template>
