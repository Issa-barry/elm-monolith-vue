<script setup lang="ts">
import { useChartTheme } from '@/composables/useChartTheme';
import type { EvolutionEcarts } from '@/types/dashboard-ecarts';
import Chart from 'primevue/chart';
import { computed, ref, watch } from 'vue';
import { CARTE_APOLLO, TITRE_GRAPHIQUE_APOLLO } from '../commissions/apollo';
import { quantiteCompacte, quantiteTexte } from '../stock/quantites';

// Manquants et surplus de l'article par jour ou par mois (découpage du serveur, TranchesPeriode),
// en barres côte à côte dans le style d'Apollo (12 px, coins arrondis) : manquants en orange,
// surplus en couleur primaire. Une seule unité : celle de l'article choisi.
const props = defineProps<{
    evolution: EvolutionEcarts;
    article: string | null;
}>();

const { getPrimary, getSurface, isDarkTheme } = useChartTheme();

const barData = ref({});
const barOptions = ref({});

const vide = computed(
    () =>
        props.evolution.manquants.every((v) => v === 0) &&
        props.evolution.surplus.every((v) => v === 0),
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

    barData.value = {
        labels: props.evolution.tranches.map((t) => t.label),
        datasets: [
            {
                label: 'Manquants',
                backgroundColor:
                    documentStyle.getPropertyValue('--p-orange-500'),
                maxBarThickness: 12,
                borderRadius: 12,
                data: props.evolution.manquants,
            },
            {
                label: 'Surplus',
                backgroundColor:
                    documentStyle.getPropertyValue('--p-primary-500'),
                maxBarThickness: 12,
                borderRadius: 12,
                data: props.evolution.surplus,
            },
        ],
    };

    barOptions.value = {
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
                position: 'bottom',
            },
            tooltip: {
                callbacks: {
                    label(context: {
                        dataset: { label: string };
                        parsed: { y: number };
                    }) {
                        return `${context.dataset.label} : ${quantiteTexte(context.parsed.y)}`;
                    },
                },
            },
        },
        scales: {
            x: {
                ticks: { color: textColorSecondary },
                grid: { display: false, drawBorder: false },
            },
            y: {
                beginAtZero: true,
                ticks: {
                    color: textColorSecondary,
                    precision: 0,
                    callback: (valeur: number) => quantiteCompacte(valeur),
                },
                grid: { color: surfaceBorder, drawBorder: false },
            },
        },
    };
}

watch(
    [getPrimary, getSurface, isDarkTheme, () => props.evolution],
    () => initChart(),
    { immediate: true, deep: true },
);
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-7">
            Évolution des écarts
            <span
                class="text-[14px] font-normal text-[var(--p-text-muted-color)]"
                >· {{ article ?? '—' }}</span
            >
        </div>
        <Chart
            v-if="!vide"
            type="bar"
            :data="barData"
            :options="barOptions"
            class="h-[300px]"
            data-testid="ecarts-evolution"
        ></Chart>
        <div
            v-else
            class="flex h-[300px] items-center justify-center text-center text-[var(--p-text-muted-color)]"
            data-testid="ecarts-evolution-vide"
        >
            Aucun écart sur la période
        </div>
    </div>
</template>
