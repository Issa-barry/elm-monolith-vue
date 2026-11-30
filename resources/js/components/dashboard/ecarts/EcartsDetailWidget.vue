<script setup lang="ts">
import {
    usePaginationServeur,
    type PaginationServeur,
} from '@/composables/usePaginationServeur';
import type { LigneEcart, TypeEcartFiltre } from '@/types/dashboard-ecarts';
import { Link, router } from '@inertiajs/vue3';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import Select from 'primevue/select';
import { ref } from 'vue';
import { CARTE_APOLLO, TITRE_GRAPHIQUE_APOLLO } from '../commissions/apollo';
import { quantiteTexte } from '../stock/quantites';

// Détail des lignes en écart, tous articles, paginé par le serveur : quantités, intervenants
// (chargement, réception, approbation), véhicule et livreurs commissionnés. La ligne dépliée montre
// les motifs, l'historique du transfert (réceptions, invalidations) et les mouvements de stock.
const props = defineProps<{
    lignes: LigneEcart[];
    pagination: PaginationServeur;
    type: TypeEcartFiltre | null;
    /** Adresse de la page et filtres à conserver quand le type change. */
    url: string;
    parametres: Record<string, string>;
}>();

const TYPES: { value: TypeEcartFiltre | null; label: string }[] = [
    { value: null, label: 'Tous les écarts' },
    { value: 'manquant', label: 'Manquants' },
    { value: 'surplus', label: 'Surplus' },
    { value: 'informatique', label: 'Anomalies informatiques' },
];

const { changerPage, tableauServeur } = usePaginationServeur(
    () => props.pagination,
);

const lignesDepliees = ref<Record<string, boolean>>({});

function choisirType(valeur: TypeEcartFiltre | null): void {
    if (valeur === props.type) return;
    router.get(
        props.url,
        { ...props.parametres, ...(valeur ? { type: valeur } : {}) },
        { preserveState: true, preserveScroll: true },
    );
}

function classeEcart(ecart: number): string {
    if (ecart < 0) return 'text-amber-600 dark:text-amber-400';
    if (ecart > 0) return 'text-blue-600 dark:text-blue-400';

    return '';
}

const signe = (n: number) => (n > 0 ? '+' : '') + quantiteTexte(n);
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-1">
                    Détail des écarts
                </div>
                <p class="text-[13px] text-[var(--p-text-muted-color)]">
                    Tous articles · {{ pagination.total }} ligne(s). Dépliez une
                    ligne pour voir l’historique et les mouvements de stock.
                </p>
            </div>
            <Select
                :model-value="type"
                :options="TYPES"
                option-label="label"
                option-value="value"
                placeholder="Tous les écarts"
                class="w-full sm:w-64"
                aria-label="Type d’écart"
                data-testid="ecarts-filtre-type"
                @update:model-value="choisirType"
            />
        </div>

        <DataTable
            v-model:expanded-rows="lignesDepliees"
            :value="lignes"
            data-key="id"
            size="small"
            scrollable
            v-bind="tableauServeur"
            data-testid="ecarts-detail"
            @page="changerPage"
        >
            <Column expander class="w-8" />
            <Column header="Arrivée" body-class="whitespace-nowrap">
                <template #body="{ data }">{{ data.date_arrivee }}</template>
            </Column>
            <Column header="Transfert" body-class="whitespace-nowrap">
                <template #body="{ data }">
                    <Link
                        :href="`/backoffice/logistique/${data.transfert_id}`"
                        class="font-medium text-[var(--p-primary-color)] hover:underline"
                        >{{ data.reference }}</Link
                    >
                    <div class="text-xs text-[var(--p-text-muted-color)]">
                        {{ data.source }} → {{ data.destination }}
                    </div>
                </template>
            </Column>
            <Column field="article" header="Article" />
            <Column
                header="Chargé"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums"
            >
                <template #body="{ data }">{{
                    quantiteTexte(data.chargee)
                }}</template>
            </Column>
            <Column
                header="Reçu"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums"
            >
                <template #body="{ data }">
                    {{ quantiteTexte(data.recue) }}
                    <div
                        v-if="data.retournee > 0"
                        class="text-xs text-[var(--p-text-muted-color)]"
                    >
                        + {{ quantiteTexte(data.retournee) }} retourné(s)
                    </div>
                </template>
            </Column>
            <Column
                header="Écart"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums whitespace-nowrap"
            >
                <template #body="{ data }">
                    <span
                        :class="classeEcart(data.ecart)"
                        class="font-semibold"
                        >{{ signe(data.ecart) }}</span
                    >
                    <i
                        v-if="data.anomalies.length"
                        class="pi pi-exclamation-circle ml-1 text-red-600 dark:text-red-400"
                        :title="data.anomalies.join(' · ')"
                        data-testid="ecart-anomalie"
                    ></i>
                </template>
            </Column>
            <Column header="Déclaré" body-class="whitespace-nowrap">
                <template #body="{ data }">
                    {{ data.ecart_type_label ?? '—' }}
                    <div
                        v-if="!data.ecart_motif && data.ecart !== 0"
                        class="text-xs text-amber-600 dark:text-amber-400"
                    >
                        Sans motif
                    </div>
                </template>
            </Column>
            <Column header="Intervenants">
                <template #body="{ data }">
                    <div class="text-xs leading-5">
                        <div>
                            <span class="text-[var(--p-text-muted-color)]"
                                >Chargement :</span
                            >
                            {{ data.charge_par ?? '—' }}
                        </div>
                        <div>
                            <span class="text-[var(--p-text-muted-color)]"
                                >Réception :</span
                            >
                            {{ data.recu_par ?? '—' }}
                        </div>
                        <div>
                            <span class="text-[var(--p-text-muted-color)]"
                                >Approbation :</span
                            >
                            {{ data.valide_par ?? data.validation ?? '—' }}
                        </div>
                    </div>
                </template>
            </Column>
            <Column header="Véhicule et livreurs">
                <template #body="{ data }">
                    <div class="text-xs leading-5">
                        <div>{{ data.vehicule ?? '—' }}</div>
                        <div class="text-[var(--p-text-muted-color)]">
                            {{
                                data.livreurs.length
                                    ? data.livreurs.join(', ')
                                    : 'Aucun livreur commissionné'
                            }}
                        </div>
                    </div>
                </template>
            </Column>

            <template #expansion="{ data }">
                <div
                    class="grid gap-6 p-3 text-sm md:grid-cols-3"
                    :data-testid="`ecart-fiche-${data.id}`"
                >
                    <div>
                        <h4 class="mb-2 font-semibold">Quantités et motifs</h4>
                        <dl class="space-y-1 text-[13px]">
                            <div>
                                <dt
                                    class="inline text-[var(--p-text-muted-color)]"
                                >
                                    Demandé :
                                </dt>
                                {{
                                    data.demandee !== null
                                        ? quantiteTexte(data.demandee)
                                        : '—'
                                }}
                            </div>
                            <div>
                                <dt
                                    class="inline text-[var(--p-text-muted-color)]"
                                >
                                    Motif à la réception :
                                </dt>
                                {{ data.ecart_motif ?? 'aucun' }}
                            </div>
                            <div>
                                <dt
                                    class="inline text-[var(--p-text-muted-color)]"
                                >
                                    Décision :
                                </dt>
                                {{ data.validation ?? 'en attente' }}
                            </div>
                            <div>
                                <dt
                                    class="inline text-[var(--p-text-muted-color)]"
                                >
                                    Motif de la décision :
                                </dt>
                                {{ data.validation_motif ?? 'aucun' }}
                            </div>
                            <div>
                                <dt
                                    class="inline text-[var(--p-text-muted-color)]"
                                >
                                    Réceptions invalidées :
                                </dt>
                                {{ data.invalidations }}
                            </div>
                        </dl>
                        <ul
                            v-if="data.anomalies.length"
                            class="mt-3 space-y-1 text-[13px] text-red-600 dark:text-red-400"
                        >
                            <li v-for="(a, i) in data.anomalies" :key="i">
                                {{ a }}
                            </li>
                        </ul>
                    </div>
                    <div>
                        <h4 class="mb-2 font-semibold">
                            Historique du transfert
                        </h4>
                        <ol class="space-y-1 text-[13px]">
                            <li v-for="(a, i) in data.historique" :key="i">
                                <span
                                    class="text-[var(--p-text-muted-color)]"
                                    >{{ a.le }}</span
                                >
                                · {{ a.par ?? 'Système' }} {{ a.label }}
                            </li>
                            <li
                                v-if="!data.historique.length"
                                class="text-[var(--p-text-muted-color)]"
                            >
                                Aucun historique
                            </li>
                        </ol>
                    </div>
                    <div>
                        <h4 class="mb-2 font-semibold">Mouvements de stock</h4>
                        <ol class="space-y-1 text-[13px]">
                            <li
                                v-for="(m, i) in data.mouvements"
                                :key="i"
                                :class="
                                    m.annule ? 'line-through opacity-60' : ''
                                "
                            >
                                <span
                                    class="text-[var(--p-text-muted-color)]"
                                    >{{ m.le }}</span
                                >
                                · {{ m.type }} {{ m.site }}
                                {{ quantiteTexte(m.quantite) }}
                                <span v-if="m.annule"> (annulée)</span>
                                <span v-if="m.contre_mouvement">
                                    (annulation)</span
                                >
                            </li>
                            <li
                                v-if="!data.mouvements.length"
                                class="text-red-600 dark:text-red-400"
                            >
                                Aucun mouvement de stock
                            </li>
                        </ol>
                    </div>
                </div>
            </template>

            <template #empty>
                <div class="py-6 text-center text-[var(--p-text-muted-color)]">
                    Aucun écart sur la période
                </div>
            </template>
        </DataTable>
    </div>
</template>
