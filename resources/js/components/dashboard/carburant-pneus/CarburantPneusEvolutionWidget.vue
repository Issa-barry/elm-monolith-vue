<script setup lang="ts">
import { useChartTheme } from '@/composables/useChartTheme';
import type {
    RubriqueCarburantPneus,
    TrancheCarburantPneus,
} from '@/types/dashboard-carburant-pneus';
import Chart from 'primevue/chart';
import { computed, ref, watch } from 'vue';
import {
    CARTE_APOLLO,
    TITRE_GRAPHIQUE_APOLLO,
    montantCompact,
    montantGnf,
} from '../commissions/apollo';

// Évolution des dépenses validées d'une section, sur le graphique de Stat-Dépenses (barres d'Apollo
// de 12 px, primary-500 puis primary-200, légende en bas, hauteur 260) : une barre par jour jusqu'à
// 31 jours, par mois au-delà (découpage du serveur). Une série par rubrique, empilées ; une seule
// rubrique : pas de légende.
const props = defineProps<{
    rubriques: RubriqueCarburantPneus[];
    tranches: TrancheCarburantPneus[];
}>();

const COULEURS = ['--p-primary-500', '--p-primary-200'];

const { getPrimary, getSurface, isDarkTheme } = useChartTheme();

const barData = ref({});
const barOptions = ref({});

const series = computed(() => ({
    labels: props.tranches.map((t) => t.label),
    rubriques: props.rubriques.map((r) => ({
        libelle: r.libelle,
        montants: props.tranches.map((t) => t.montants[r.cle] ?? 0),
    })),
}));

// Le serveur renvoie toutes les tranches de la période, même à zéro : sans aucun montant, le message
// remplace un axe vide.
const aDesMontants = computed(() =>
    series.value.rubriques.some((r) => r.montants.some((m) => m > 0)),
);

function initChart() {
    const documentStyle = getComputedStyle(document.documentElement);
    const textColor = documentStyle.getPropertyValue('--p-text-color');
    const textColorSecondary = documentStyle.getPropertyValue(
        '--p-text-muted-color',
    );
    const surfaceBorder = documentStyle.getPropertyValue(
        '--p-content-border-color',
    );
    const plusieurs = series.value.rubriques.length > 1;

    barData.value = {
        labels: series.value.labels,
        datasets: series.value.rubriques.map((r, i) => ({
            label: r.libelle,
            backgroundColor: documentStyle.getPropertyValue(
                COULEURS[i % COULEURS.length],
            ),
            maxBarThickness: 12,
            borderRadius: 12,
            data: r.montants,
        })),
    };

    barOptions.value = {
        animation: {
            duration: 0,
        },
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: {
                display: plusieurs,
                labels: {
                    color: textColor,
                    usePointStyle: true,
                    font: {
                        weight: 700,
                    },
                    padding: 28,
                },
                position: 'bottom',
            },
            tooltip: {
                mode: 'index',
                callbacks: {
                    label(context: {
                        dataset: { label: string };
                        parsed: { y: number };
                    }) {
                        return `${context.dataset.label} : ${montantGnf(context.parsed.y)}`;
                    },
                },
            },
        },
        scales: {
            x: {
                stacked: true,
                ticks: {
                    color: textColorSecondary,
                    font: {
                        weight: 500,
                    },
                },
                grid: {
                    display: false,
                    drawBorder: false,
                },
            },
            y: {
                stacked: true,
                ticks: {
                    color: textColorSecondary,
                    callback: (valeur: number) => montantCompact(valeur),
                },
                grid: {
                    color: surfaceBorder,
                    drawBorder: false,
                },
            },
        },
    };
}

watch(
    [getPrimary, getSurface, isDarkTheme, series],
    () => {
        initChart();
    },
    { immediate: true },
);
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div
            class="mb-5 flex min-h-[33px] items-start justify-between gap-4"
        >
            <h2 :class="TITRE_GRAPHIQUE_APOLLO">
                Évolution des dépenses validées
            </h2>
        </div>
        <Chart
            v-if="aDesMontants"
            type="bar"
            :height="260"
            :data="barData"
            :options="barOptions"
        ></Chart>
        <div
            v-else
            class="flex min-h-32 flex-col items-center justify-center gap-2 rounded-lg border border-dashed border-surface-300 bg-surface-50/50 px-5 py-6 text-center dark:border-surface-700 dark:bg-surface-900/30"
            data-testid="evolution-vide"
        >
            <i
                class="pi pi-chart-bar text-xl text-[var(--p-text-muted-color)]"
                aria-hidden="true"
            ></i>
            <p class="text-sm font-medium text-[var(--p-text-color)]">
                Aucune dépense validée sur la période
            </p>
            <p class="text-xs text-[var(--p-text-muted-color)]">
                Les données apparaîtront ici lorsqu’une dépense sera validée.
            </p>
        </div>
    </div>
</template>
