<script setup lang="ts">
import { useChartTheme } from '@/composables/useChartTheme';
import {
    partEnPourcentage as pourcentage,
    totalParts,
} from '@/lib/pourcentages';
import type { PartDepenses } from '@/types/dashboard-depenses';
import Chart from 'primevue/chart';
import { computed, ref, watch } from 'vue';
import {
    CARTE_APOLLO,
    TITRE_GRAPHIQUE_APOLLO,
    montantCompact,
    montantGnf,
} from '../commissions/apollo';

// Carte de comparaison de Stat-Dépenses (agences, types de dépense) : une barre horizontale par
// part, dans l'ordre du serveur (du plus gros au plus petit), dans le style des barres d'Apollo
// (12 px, coins arrondis, primary-500). Montant et pourcentage des dépenses payées écrits au bout de
// chaque barre et repris dans l'infobulle. Sur téléphone, le graphique garde une largeur minimale et
// défile horizontalement plutôt que d'écraser les barres derrière les libellés. `qualificatif` :
// « payées » sur Stat-Dépenses, « validées » sur Stat-Carburant & Pneus.
const props = withDefaults(
    defineProps<{
        titre: string;
        parts: PartDepenses[];
        testidVide: string;
        qualificatif?: 'payées' | 'validées';
    }>(),
    { qualificatif: 'payées' },
);

const messageVide = computed(() =>
    props.qualificatif === 'validées'
        ? 'Aucune dépense validée sur la période'
        : 'Aucune dépense payée sur la période',
);

const { getPrimary, getSurface, isDarkTheme } = useChartTheme();

// Hauteur selon le nombre de parts : 44 px par barre, 160 px au moins.
const hauteur = computed(() => Math.max(160, props.parts.length * 44 + 40));

const barData = ref({});
const barOptions = ref({});
let couleurEtiquette = '';

function etiquette(montant: number): string {
    return `${montantCompact(montant)} · ${pourcentage(montant, totalParts(props.parts))}`;
}

// Montant et pourcentage écrits juste après chaque barre.
const valeursAuBoutDesBarres = {
    id: 'valeursAuBoutDesBarresDepenses',
    afterDatasetsDraw(chart: {
        ctx: CanvasRenderingContext2D;
        getDatasetMeta: (i: number) => {
            data: { x: number; y: number }[];
        };
    }) {
        const { ctx } = chart;
        ctx.save();
        ctx.font = '600 12px Poppins, sans-serif';
        ctx.textAlign = 'left';
        ctx.textBaseline = 'middle';
        ctx.fillStyle = couleurEtiquette;
        chart.getDatasetMeta(0).data.forEach((barre, i) => {
            const montant = props.parts[i]?.montant ?? 0;
            ctx.fillText(etiquette(montant), barre.x + 8, barre.y);
        });
        ctx.restore();
    },
};

function initChart() {
    const documentStyle = getComputedStyle(document.documentElement);
    const textColor = documentStyle.getPropertyValue('--p-text-color');
    const textColorSecondary = documentStyle.getPropertyValue(
        '--p-text-muted-color',
    );
    const surfaceBorder = documentStyle.getPropertyValue(
        '--p-content-border-color',
    );
    const total = totalParts(props.parts);
    couleurEtiquette = textColor;

    barData.value = {
        labels: props.parts.map((p) => p.label),
        datasets: [
            {
                label: `Dépenses ${props.qualificatif}`,
                backgroundColor:
                    documentStyle.getPropertyValue('--p-primary-500'),
                maxBarThickness: 12,
                borderRadius: 12,
                data: props.parts.map((p) => p.montant),
            },
        ],
    };

    // Marge à droite de l'axe : place pour l'étiquette de la plus longue barre.
    const max = Math.max(0, ...props.parts.map((p) => p.montant));

    barOptions.value = {
        indexAxis: 'y',
        animation: {
            duration: 0,
        },
        responsive: true,
        maintainAspectRatio: false,
        layout: {
            padding: { right: 110 },
        },
        plugins: {
            legend: {
                display: false,
            },
            tooltip: {
                callbacks: {
                    label(context: { parsed: { x: number } }) {
                        return `Dépenses ${props.qualificatif} : ${montantGnf(context.parsed.x)} (${pourcentage(context.parsed.x, total)})`;
                    },
                },
            },
        },
        scales: {
            x: {
                beginAtZero: true,
                suggestedMax: max,
                ticks: {
                    color: textColorSecondary,
                    callback: (valeur: number) => montantCompact(valeur),
                },
                grid: {
                    color: surfaceBorder,
                    drawBorder: false,
                },
            },
            y: {
                ticks: {
                    color: textColor,
                    // Un libellé par barre, jamais sauté.
                    autoSkip: false,
                    font: {
                        weight: 600,
                    },
                },
                grid: {
                    display: false,
                    drawBorder: false,
                },
            },
        },
    };
}

watch(
    [getPrimary, getSurface, isDarkTheme, () => props.parts],
    () => {
        initChart();
    },
    { immediate: true, deep: true },
);
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-7">
            {{ titre }}
        </div>
        <div v-if="parts.length" class="overflow-x-auto">
            <div class="min-w-[560px]">
                <Chart
                    type="bar"
                    :data="barData"
                    :height="hauteur"
                    :options="barOptions"
                    :plugins="[valeursAuBoutDesBarres]"
                ></Chart>
            </div>
        </div>
        <div
            v-else
            class="flex h-[160px] items-center justify-center text-center text-[var(--p-text-muted-color)]"
            :data-testid="testidVide"
        >
            {{ messageVide }}
        </div>
    </div>
</template>
