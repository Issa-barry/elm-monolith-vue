<script setup lang="ts">
import { usePermissions } from '@/composables/usePermissions';
import { partEnPourcentage } from '@/lib/pourcentages';
import type {
    RubriqueCarburantPneus,
    VehiculeCarburantPneus,
} from '@/types/dashboard-carburant-pneus';
import { Link } from '@inertiajs/vue3';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import {
    CARTE_APOLLO,
    TITRE_GRAPHIQUE_APOLLO,
    montantGnf,
} from '../commissions/apollo';
import { nombreTexte, pluriel } from '../vehicules/nombres';
import { dateFr } from './format';

// Classement des véhicules d'une section : dépenses validées sur la période, du plus gros montant
// au plus petit (ordre du serveur), une colonne par rubrique quand la section en a plusieurs
// (achats de pneus et « Pneumatique » restent séparés). Lien vers la fiche si l'utilisateur peut
// consulter les véhicules et si le véhicule existe encore.
const props = defineProps<{
    vehicules: VehiculeCarburantPneus[];
    rubriques: RubriqueCarburantPneus[];
    /** Total validé de la section : base du pourcentage. */
    total: number;
    /** Préfixe des `data-testid` (section). */
    prefixe: string;
}>();

const { can } = usePermissions();
const voitFiches = can('vehicules.read');
const plusieurs = props.rubriques.length > 1;
</script>

<template>
    <div :class="CARTE_APOLLO">
        <div :class="TITRE_GRAPHIQUE_APOLLO" class="mb-1">
            Classement des véhicules
        </div>
        <p class="mb-5 text-[13px] text-[var(--p-text-muted-color)]">
            Dépenses validées sur la période, imputées au véhicule.
        </p>
        <DataTable
            :value="vehicules"
            data-key="id"
            size="small"
            scrollable
            paginator
            :rows="10"
            :always-show-paginator="false"
            removable-sort
            :data-testid="`${prefixe}-vehicules`"
        >
            <Column field="nom" header="Véhicule" sortable frozen>
                <template #body="{ data }">
                    <Link
                        v-if="voitFiches && !data.supprime"
                        :href="`/backoffice/vehicules/${data.id}`"
                        class="text-[var(--p-primary-color)] hover:underline"
                        data-testid="vehicule-fiche"
                        >{{ data.nom }}</Link
                    >
                    <span v-else>{{ data.nom }}</span>
                    <span
                        v-if="data.immatriculation"
                        class="ml-1 text-[var(--p-text-muted-color)]"
                        >· {{ data.immatriculation }}</span
                    >
                </template>
            </Column>
            <template v-if="plusieurs">
                <Column
                    v-for="rubrique in rubriques"
                    :key="rubrique.cle"
                    :field="`rubriques.${rubrique.cle}.montant`"
                    :header="rubrique.libelle"
                    sortable
                    header-class="justify-end text-right"
                    body-class="text-right tabular-nums whitespace-nowrap"
                >
                    <template #body="{ data }">
                        <span
                            v-if="data.rubriques[rubrique.cle]?.nombre"
                            :title="
                                pluriel(
                                    data.rubriques[rubrique.cle].nombre,
                                    'dépense',
                                )
                            "
                            >{{
                                montantGnf(data.rubriques[rubrique.cle].montant)
                            }}</span
                        >
                        <span v-else class="text-[var(--p-text-muted-color)]"
                            >—</span
                        >
                    </template>
                </Column>
            </template>
            <Column
                field="montant"
                :header="plusieurs ? 'Total' : 'Montant validé'"
                sortable
                header-class="justify-end text-right"
                body-class="text-right tabular-nums whitespace-nowrap font-semibold"
            >
                <template #body="{ data }">{{
                    montantGnf(data.montant)
                }}</template>
            </Column>
            <Column
                field="montant"
                header="Part"
                header-class="justify-end text-right"
                body-class="text-right tabular-nums"
            >
                <template #body="{ data }">{{
                    partEnPourcentage(data.montant, total)
                }}</template>
            </Column>
            <Column
                field="nombre"
                header="Dépenses"
                sortable
                header-class="justify-end text-right"
                body-class="text-right tabular-nums"
            >
                <template #body="{ data }">{{
                    nombreTexte(data.nombre)
                }}</template>
            </Column>
            <Column field="dernier" header="Dernière dépense" sortable>
                <template #body="{ data }">{{ dateFr(data.dernier) }}</template>
            </Column>
            <template #empty>
                <div class="py-6 text-center text-[var(--p-text-muted-color)]">
                    Aucune dépense validée imputée à un véhicule sur la période
                </div>
            </template>
        </DataTable>
        <p
            v-if="vehicules.length"
            class="mt-3 text-[13px] text-[var(--p-text-muted-color)]"
        >
            {{ pluriel(vehicules.length, 'véhicule') }}
        </p>
    </div>
</template>
