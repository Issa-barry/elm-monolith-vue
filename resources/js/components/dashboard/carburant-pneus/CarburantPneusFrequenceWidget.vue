<script setup lang="ts">
import InfoTooltip from '@/components/InfoTooltip.vue';
import { useChartTheme } from '@/composables/useChartTheme';
import { partEnPourcentage } from '@/lib/pourcentages';
import type { FrequenceRavitaillement } from '@/types/dashboard-carburant-pneus';
import Chart from 'primevue/chart';
import { computed, ref, watch } from 'vue';
import { CARTE_APOLLO, TITRE_GRAPHIQUE_APOLLO } from '../commissions/apollo';
import type { CarteIndicateur, LigneIndicateurs } from '../shared/indicateurs';
import LignesIndicateursApollo from '../shared/LignesIndicateursApollo.vue';
import { decimaleTexte, nombreTexte, pluriel } from '../vehicules/nombres';
import { dateFr } from './format';

// Fréquence de ravitaillement du véhicule choisi (FREQ-001 à FREQ-008) : voyages entre deux pleins
// enregistrés dans Dépenses, jamais une mesure de consommation. Médiane en avant, moyenne en second
// (sensible aux intervalles très longs) ; répartition de toutes les valeurs constatées ; intervalles
// longs et sans voyage signalés, toujours comptés. Hors droits ou hors périmètre, le serveur n'envoie
// aucun chiffre : seul le message s'affiche.
const props = defineProps<{ frequence: FrequenceRavitaillement }>();

const TITRE = 'Fréquence de ravitaillement';
const PRECISION =
    'voyages entre deux pleins enregistrés dans Dépenses, pas la consommation du véhicule';

const statistiques = computed(() =>
    props.frequence.etat === 'ok' ? props.frequence : null,
);

const message = computed((): string | null => {
    if (props.frequence.etat === 'droits') {
        return 'La fréquence de ravitaillement compte des ventes et des transferts : elle demande aussi les droits de lecture des ventes et de la logistique, avec ces modules actifs.';
    }
    if (props.frequence.etat === 'hors_perimetre') {
        return 'Ce véhicule a aussi été ravitaillé ou a roulé dans des agences hors de votre périmètre : la fréquence ne peut pas être calculée sans ces données, elle n’est donc pas affichée.';
    }
    if (statistiques.value && statistiques.value.intervalles === 0) {
        return 'Pas assez de pleins validés sur la période pour former un intervalle : il en faut au moins deux, à des jours différents.';
    }

    return null;
});

function voyagesTexte(valeur: number): string {
    return Number.isInteger(valeur)
        ? nombreTexte(valeur)
        : decimaleTexte(valeur);
}

const lignes = computed((): LigneIndicateurs[] => {
    const s = statistiques.value;
    const cartes: CarteIndicateur[] = [];

    if (s && s.intervalles > 0) {
        cartes.push(
            {
                id: 'frequence-mediane',
                titre: 'Médiane',
                icone: 'pi-sync',
                definition:
                    'Nombre de voyages entre deux pleins le plus représentatif : la moitié des intervalles en compte moins, l’autre moitié plus.',
                valeur: s.mediane === null ? '—' : voyagesTexte(s.mediane),
                detail: 'voyages entre deux pleins',
            },
            {
                id: 'frequence-intervalles',
                titre: 'Intervalles analysés',
                icone: 'pi-list',
                definition: `Intervalles entre deux jours de plein validés successifs, dont le plein de fin est dans la période. L’intervalle en cours n’est pas compté.${s.longs + s.sans_voyage > 0 ? ` Signalés, toujours comptés : ${signalesTexte(s)}.` : ''}`,
                valeur: nombreTexte(s.intervalles),
                // Une ligne : le détail des signalements est dans l'infobulle et l'historique.
                detail:
                    s.longs + s.sans_voyage > 0
                        ? `${pluriel(s.longs + s.sans_voyage, 'signalé')} dans l’historique`
                        : 'aucun intervalle signalé',
                ton: s.longs + s.sans_voyage > 0 ? 'avertissement' : 'neutre',
            },
            {
                id: 'frequence-moyenne',
                titre: 'Moyenne',
                icone: 'pi-calculator',
                definition:
                    'Moyenne des voyages entre deux pleins. Elle est tirée vers le haut par les intervalles exceptionnellement longs : la médiane est plus représentative.',
                valeur: s.moyenne === null ? '—' : decimaleTexte(s.moyenne),
                detail: 'sensible aux longs écarts',
            },
        );
    }

    return [{ id: 'frequence', titre: TITRE, precision: PRECISION, cartes }];
});

function signalesTexte(s: {
    longs: number;
    sans_voyage: number;
    seuil_jours: number;
}): string {
    const parties: string[] = [];
    if (s.longs > 0)
        parties.push(
            `${nombreTexte(s.longs)} de plus de ${s.seuil_jours} jours`,
        );
    if (s.sans_voyage > 0)
        parties.push(`${nombreTexte(s.sans_voyage)} sans voyage`);

    return parties.join(', ');
}

const repartition = computed(() => {
    const s = statistiques.value;
    if (!s) return [];

    return s.repartition.map((r) => ({
        ...r,
        libelle: pluriel(r.voyages, 'voyage'),
        part: partEnPourcentage(r.nombre, s.intervalles),
    }));
});

const { getPrimary, getSurface, isDarkTheme } = useChartTheme();
const barData = ref({});
const barOptions = ref({});

function initChart() {
    const documentStyle = getComputedStyle(document.documentElement);
    const textColorSecondary = documentStyle.getPropertyValue(
        '--p-text-muted-color',
    );
    const surfaceBorder = documentStyle.getPropertyValue(
        '--p-content-border-color',
    );
    const total = statistiques.value?.intervalles ?? 0;

    barData.value = {
        labels: repartition.value.map((r) => nombreTexte(r.voyages)),
        datasets: [
            {
                label: 'Intervalles',
                backgroundColor:
                    documentStyle.getPropertyValue('--p-primary-500'),
                maxBarThickness: 24,
                borderRadius: 6,
                data: repartition.value.map((r) => r.nombre),
            },
        ],
    };

    barOptions.value = {
        animation: { duration: 0 },
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: { display: false },
            tooltip: {
                callbacks: {
                    title(elements: { dataIndex: number }[]) {
                        const r =
                            repartition.value[elements[0]?.dataIndex ?? 0];
                        return r ? r.libelle : '';
                    },
                    label(context: { parsed: { y: number } }) {
                        return `${pluriel(context.parsed.y, 'fois', 'fois')} (${partEnPourcentage(context.parsed.y, total)})`;
                    },
                },
            },
        },
        scales: {
            x: {
                title: {
                    display: true,
                    text: 'Voyages entre deux pleins',
                    color: textColorSecondary,
                },
                ticks: { color: textColorSecondary },
                grid: { display: false, drawBorder: false },
            },
            y: {
                beginAtZero: true,
                ticks: { color: textColorSecondary, precision: 0 },
                grid: { color: surfaceBorder, drawBorder: false },
            },
        },
    };
}

watch(
    [getPrimary, getSurface, isDarkTheme, repartition],
    () => {
        initChart();
    },
    { immediate: true },
);
</script>

<template>
    <LignesIndicateursApollo :lignes="lignes" prefixe="carburant-pneus" />

    <div
        v-if="message"
        class="col-span-12 rounded-md border border-[var(--p-content-border-color)] bg-[var(--p-content-background)] px-4 py-3 text-sm text-[var(--p-text-muted-color)]"
        data-testid="frequence-message"
    >
        {{ message }}
    </div>

    <div
        v-if="statistiques && statistiques.en_cours"
        class="col-span-12 -mt-3 text-[13px] text-[var(--p-text-muted-color)]"
        data-testid="frequence-en-cours"
    >
        Depuis le dernier plein du {{ dateFr(statistiques.en_cours.depuis) }} :
        {{ pluriel(statistiques.en_cours.voyages, 'voyage') }} en
        {{ pluriel(statistiques.en_cours.jours, 'jour') }} (intervalle en cours,
        non compté).
    </div>

    <div
        v-if="statistiques && statistiques.intervalles > 0"
        class="col-span-12"
    >
        <div :class="CARTE_APOLLO">
            <div class="mb-6 flex items-center gap-2">
                <div :class="TITRE_GRAPHIQUE_APOLLO">
                    Répartition des intervalles
                </div>
                <InfoTooltip label="Lecture de la fréquence de ravitaillement">
                    <span data-testid="frequence-aide">
                        Un voyage est une vente partie avec ce véhicule ou un
                        transfert parti, comme dans Stat-Véhicules ; des ventes
                        chargées ensemble comptent chacune. Les dépenses n’ayant
                        pas d’heure, le plein d’un jour couvre les voyages de ce
                        jour : le nombre d’un intervalle peut varier d’un ou
                        deux voyages. Plusieurs pleins le même jour forment un
                        seul ravitaillement. Le filtre agence ne s’applique pas
                        ici : tous les pleins et voyages du véhicule sont
                        comptés. Les dépenses de carburant de catégorie Interne
                        (type de code carburant_2) ne sont pas rattachées à un
                        véhicule : elles ne peuvent pas entrer dans ce calcul
                        individuel.
                    </span>
                </InfoTooltip>
            </div>
            <div class="grid grid-cols-12 gap-7">
                <div class="col-span-12 lg:col-span-7">
                    <Chart
                        type="bar"
                        :height="260"
                        :data="barData"
                        :options="barOptions"
                    ></Chart>
                </div>
                <div class="col-span-12 lg:col-span-5">
                    <table
                        class="w-full text-sm"
                        data-testid="frequence-repartition"
                    >
                        <thead>
                            <tr
                                class="border-b border-[var(--p-content-border-color)] text-left"
                            >
                                <th class="py-2 font-semibold">
                                    Voyages entre deux pleins
                                </th>
                                <th
                                    class="py-2 pl-4 text-right font-semibold whitespace-nowrap"
                                >
                                    <span class="sm:hidden">Fois</span>
                                    <span class="hidden sm:inline"
                                        >Nombre de fois</span
                                    >
                                </th>
                                <th
                                    class="py-2 pl-4 text-right font-semibold whitespace-nowrap"
                                >
                                    Part
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="r in repartition"
                                :key="r.voyages"
                                class="border-b border-[var(--p-content-border-color)] last:border-0"
                            >
                                <td class="py-1.5">{{ r.libelle }}</td>
                                <td
                                    class="py-1.5 pl-4 text-right whitespace-nowrap tabular-nums"
                                >
                                    {{ nombreTexte(r.nombre) }}
                                </td>
                                <td
                                    class="py-1.5 pl-4 text-right whitespace-nowrap tabular-nums"
                                >
                                    {{ r.part }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</template>
