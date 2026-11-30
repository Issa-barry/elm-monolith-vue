<script setup lang="ts">
import EcartsAgencesWidget from '@/components/dashboard/ecarts/EcartsAgencesWidget.vue';
import EcartsArticlesWidget from '@/components/dashboard/ecarts/EcartsArticlesWidget.vue';
import EcartsCartesWidget from '@/components/dashboard/ecarts/EcartsCartesWidget.vue';
import EcartsDetailWidget from '@/components/dashboard/ecarts/EcartsDetailWidget.vue';
import EcartsEvolutionWidget from '@/components/dashboard/ecarts/EcartsEvolutionWidget.vue';
import SelecteurArticle from '@/components/dashboard/stock/SelecteurArticle.vue';
import SelecteurAgence from '@/components/filters/SelecteurAgence.vue';
import InfoTooltip from '@/components/InfoTooltip.vue';
import SelecteurPeriode from '@/components/periodes/SelecteurPeriode.vue';
import type { PaginationServeur } from '@/composables/usePaginationServeur';
import AppLayout from '@/layouts/AppLayout.vue';
import { parametresPeriode } from '@/lib/periodes';
import { dashboard } from '@/routes';
import { ecarts } from '@/routes/dashboard';
import { type BreadcrumbItem } from '@/types';
import type {
    AgenceEcarts,
    ArticleEcarts,
    CartesEcarts,
    EvolutionEcarts,
    LigneEcart,
    TypeEcartFiltre,
} from '@/types/dashboard-ecarts';
import type { ArticleStock } from '@/types/dashboard-stock';
import type { PeriodeFiltre } from '@/types/periode';
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';

// Tableau de bord des écarts de stock, Stat-Écarts (docs/tableau-de-bord-ecarts.md) : strictement
// consultatif. Tous les chiffres viennent du serveur, limités aux agences de l'utilisateur (départ
// ou réception). Filtres en tête de page : agence, article (les quantités ne s'additionnent jamais
// entre articles) et période ; chacun conserve les autres. La liste détaillée se filtre en plus par
// type d'écart.
const props = defineProps<{
    periode: PeriodeFiltre;
    agences: { value: string; label: string }[];
    agence: string | null;
    perimetre_limite: boolean;
    articles: ArticleStock[];
    article: string | null;
    type: TypeEcartFiltre | null;
    cartes: CartesEcarts;
    evolution: EvolutionEcarts;
    par_agence: AgenceEcarts[];
    par_article: ArticleEcarts[];
    lignes: LigneEcart[];
    pagination: PaginationServeur;
}>();

const libelleArticle = computed(
    () => props.articles.find((a) => a.value === props.article)?.label ?? null,
);

const libelleAgences = computed(() => {
    if (props.agence !== null) {
        const choisie = props.agences.find((a) => a.value === props.agence);
        return `Agence : ${choisie?.label ?? '—'}`;
    }
    if (!props.perimetre_limite) return 'Toutes les agences';

    return props.agences.length > 0
        ? `Vos agences : ${props.agences.map((a) => a.label).join(', ')}`
        : 'Aucune agence';
});

const filtreAgence = computed(
    (): Record<string, string> =>
        props.agence !== null ? { site_id: props.agence } : {},
);
const filtreArticle = computed(
    (): Record<string, string> =>
        props.article !== null ? { article: props.article } : {},
);
const filtreType = computed(
    (): Record<string, string> => (props.type ? { type: props.type } : {}),
);

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: dashboard().url },
    { title: 'Stat-Écarts', href: ecarts().url },
];
</script>

<template>
    <Head><title>Tableau de bord — Écarts de stock</title></Head>

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-4 p-4 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div
                    class="flex min-w-0 items-center gap-1.5"
                    data-testid="dashboard-ecarts-contexte"
                >
                    <p class="text-sm font-medium">
                        {{ periode.libelle }}
                        <span
                            class="text-muted-foreground"
                            data-testid="dashboard-ecarts-agences"
                        >
                            · {{ libelleAgences }}</span
                        >
                    </p>
                    <InfoTooltip label="Lecture du tableau de bord">
                        <span data-testid="dashboard-ecarts-aide">
                            Transferts reçus sur la période. Écart = reçu +
                            retourné − chargé, ligne par ligne : un écart n’est
                            jamais remis en stock automatiquement. Une anomalie
                            informatique signale un journal de stock qui ne
                            correspond pas aux quantités déclarées. Les
                            quantités sont en unités de l’article choisi.
                            <template v-if="perimetre_limite">
                                Périmètre : transferts partis de vos agences ou
                                reçus par elles.
                            </template>
                        </span>
                    </InfoTooltip>
                </div>
                <div class="flex max-w-full flex-wrap items-start gap-2">
                    <SelecteurAgence
                        v-if="agences.length > 1"
                        :url="ecarts().url"
                        :agences="agences"
                        :agence="agence"
                        :parametres="{
                            ...parametresPeriode(periode),
                            ...filtreArticle,
                            ...filtreType,
                        }"
                    />
                    <SelecteurArticle
                        v-if="articles.length"
                        :url="ecarts().url"
                        :articles="articles"
                        :article="article"
                        :parametres="{
                            ...parametresPeriode(periode),
                            ...filtreAgence,
                            ...filtreType,
                        }"
                    />
                    <SelecteurPeriode
                        :url="ecarts().url"
                        :periode="periode"
                        :parametres="{ ...filtreAgence, ...filtreType }"
                    />
                </div>
            </div>

            <div class="grid grid-cols-12 gap-7">
                <EcartsCartesWidget
                    :cartes="cartes"
                    :article="libelleArticle"
                />

                <div class="col-span-12 xl:col-span-7">
                    <EcartsEvolutionWidget
                        :evolution="evolution"
                        :article="libelleArticle"
                    />
                </div>
                <div class="col-span-12 xl:col-span-5">
                    <EcartsAgencesWidget
                        :agences="par_agence"
                        :article="libelleArticle"
                    />
                </div>
                <div class="col-span-12">
                    <EcartsArticlesWidget
                        :articles="par_article"
                        :article="article"
                    />
                </div>
                <div class="col-span-12">
                    <EcartsDetailWidget
                        :lignes="lignes"
                        :pagination="pagination"
                        :type="type"
                        :url="ecarts().url"
                        :parametres="{
                            ...parametresPeriode(periode),
                            ...filtreAgence,
                            ...filtreArticle,
                        }"
                    />
                </div>
            </div>
        </div>
    </AppLayout>
</template>
