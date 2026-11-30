<script setup lang="ts">
import { useChartTheme } from '@/composables/useChartTheme';
import type { AgenceEcarts } from '@/types/dashboard-ecarts';
import Chart from 'primevue/chart';
import { computed, ref, watch } from 'vue';
import { CARTE_APOLLO, TITRE_GRAPHIQUE_APOLLO } from '../commissions/apollo';
import { quantiteCompacte, quantiteTexte } from '../stock/quantites';

// Manquants et surplus de l'article par agence de réception, en barres horizontales, classées par
// le serveur du plus grand manquant au plus petit. La liste défile dans la carte au-delà de la
// hauteur du graphique voisin.
const props = defineProps<{
    agences: AgenceEcarts[];
    article: string | null;
}>();

const { getPrimary, getSurface, isDarkTheme } = useChartTheme();

const hauteur = computed(() => Math.max(160, props.agences.length * 40 + 70));

const barData = ref({});
const barOptions = ref({});

function initChart() {
    const documentStyle = getComputedStyle(document.documentElement);
    const textColor = documentStyle.getPropertyValue('--p-text-color');
    const textColorSecondary = documentStyle.getPropertyValue(
        '--p-text-muted-color',
    );
    const surfaceBorder = documentStyle.getPropertyValue(
        '--p-content-border-color',
    );

    barData.value = {
        labels: props.agences.map((a) => a.label),
        datasets: [
            {
                label: 'Manquants',
                backgroundColor:
                    documentStyle.getPropertyValue('--p-orange-500'),
                maxBarThickness: 12,
                borderRadius: 12,
                data: props.agences.map((a) => a.manquants),
            },
            {
                label: 'Surplus',
                backgroundColor:
                    documentStyle.getPropertyValue('--p-primary-500'),
                maxBarThickness: 12,
                borderRadius: 12,
                data: props.agences.map((a) => a.surplus),
            },
        ],
    };

    barOptions.value = {
        indexAxis: 'y',
        animation: { duration: 0 },
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: {
                labels: {
                    color: textColor,
                    usePointStyle: true,
                    font: { weight: 700 },
                    padding: 20,
                },
                position: 'top',
            },
            tooltip: {
                callbacks: {
                    label(context: {
                        dataset: { label: string };
                        parsed: { x: number };
                    }) {
                        return `${context.dataset.label} : ${quantiteTexte(context.parsed.x)}`;
                    },
                    footer(elements: { dataIndex: number }[]) {
                        const agence =
                            props.agences[elements[0]?.dataIndex ?? -1];

                        return agence
                            ? `${agence.lignes} ligne(s) en écart`
                            : '';
                    },
                },
            },
        },
        scales: {
            x: {
                beginAtZero: true,
                ticks: {
                    color: textColorSecondary,
                    precision: 0,
                    callback: (valeur: number) => quantiteCompacte(valeur),
                },
                grid: { color: surfaceBorder, drawBorder: false },
            },
            y: {
                ticks: { color: textColor, font: { weight: 600 } },
                grid: { display: false, drawBorder: false },
            },
        },
    };
}

watch(
    [getPrimary, getSurface, isDarkTheme, () => props.agences],
    () => initChart(),
    { immediate: true, deep: true },
);
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-7">
            Écarts par agence de réception
            <span
                class="text-[14px] font-normal text-[var(--p-text-muted-color)]"
                >· {{ article ?? '—' }}</span
            >
        </div>
        <div
            v-if="agences.length"
            class="max-h-[300px] overflow-y-auto"
            data-testid="ecarts-agences"
        >
            <Chart
                type="bar"
                :data="barData"
                :height="hauteur"
                :options="barOptions"
            ></Chart>
        </div>
        <div
            v-else
            class="flex h-[300px] items-center justify-center text-center text-[var(--p-text-muted-color)]"
            data-testid="ecarts-agences-vide"
        >
            Aucun écart sur la période
        </div>
    </div>
</template>
