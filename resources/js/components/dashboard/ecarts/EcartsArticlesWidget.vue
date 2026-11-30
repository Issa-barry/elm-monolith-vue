<script setup lang="ts">
import type { ArticleEcarts } from '@/types/dashboard-ecarts';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import { CARTE_APOLLO, TITRE_GRAPHIQUE_APOLLO } from '../commissions/apollo';
import { quantiteTexte } from '../stock/quantites';

// Articles concernés, côte à côte, classés par le serveur du plus grand manquant au plus petit.
// Volontairement sans ligne de total : les unités diffèrent d'un article à l'autre.
defineProps<{
    articles: ArticleEcarts[];
    /** Article choisi, mis en évidence. */
    article: string | null;
}>();

const COLONNES: { champ: keyof ArticleEcarts; titre: string }[] = [
    { champ: 'lignes', titre: 'Lignes en écart' },
    { champ: 'manquants', titre: 'Manquants' },
    { champ: 'surplus', titre: 'Surplus' },
    { champ: 'informatiques', titre: 'Anomalies informatiques' },
];
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-1">
            Écarts par article
        </div>
        <p class="mb-5 text-[13px] text-[var(--p-text-muted-color)]">
            Quantités en unités de chaque article : jamais additionnées entre
            articles.
        </p>
        <DataTable
            :value="articles"
            data-key="id"
            size="small"
            scrollable
            :row-class="
                (a: ArticleEcarts) => (a.id === article ? 'font-semibold' : '')
            "
            data-testid="ecarts-articles"
        >
            <Column field="label" header="Article" frozen />
            <Column
                v-for="c in COLONNES"
                :key="c.champ"
                :header="c.titre"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums whitespace-nowrap"
            >
                <template #body="{ data }">
                    {{ quantiteTexte(Number(data[c.champ])) }}
                </template>
            </Column>
            <template #empty>
                <div class="py-6 text-center text-[var(--p-text-muted-color)]">
                    Aucun écart sur la période
                </div>
            </template>
        </DataTable>
    </div>
</template>
