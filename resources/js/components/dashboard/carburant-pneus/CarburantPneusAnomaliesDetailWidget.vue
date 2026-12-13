<script setup lang="ts">
import StatusDot from '@/components/StatusDot.vue';
import { usePermissions } from '@/composables/usePermissions';
import { queryDe } from '@/composables/useUrlTab';
import type {
    ClasseAnomalieRavitaillement,
    DetailAnomaliesRavitaillement,
    MotifIndetermine,
} from '@/types/dashboard-carburant-pneus';
import { Link, router, usePage } from '@inertiajs/vue3';
import Column from 'primevue/column';
import DataTable, { type DataTablePageEvent } from 'primevue/datatable';
import { ref } from 'vue';
import { montantGnf } from '../commissions/apollo';
import { nombreTexte, pluriel } from '../vehicules/nombres';
import { dateFr } from './format';

// Détail de la carte « Anomalies de ravitaillement », paginé par le serveur (`page_anomalies`) :
// changer de page ne recharge que ce détail, sans les statistiques. Classe en couleur (A8) : rouge
// pour une anomalie avérée, ambre pour un écart potentiel, gris pour un plein indéterminé. Chaque
// ligne renvoie à sa dépense.
const props = defineProps<{
    detail: DetailAnomaliesRavitaillement;
    url: string;
}>();

const CLASSES: Record<
    ClasseAnomalieRavitaillement,
    { libelle: string; couleur: string }
> = {
    averee: {
        libelle: 'Anomalie avérée',
        couleur: 'text-red-600 dark:text-red-400',
    },
    potentielle: {
        libelle: 'Écart potentiel',
        couleur: 'text-amber-600 dark:text-amber-400',
    },
    indeterminee: {
        libelle: 'Indéterminé',
        couleur: 'text-[var(--p-text-muted-color)]',
    },
};

const MOTIFS: Record<MotifIndetermine, string> = {
    sans_commande: 'plein sans commande rattachée',
    precedent_sans_commande: 'plein précédent sans commande',
    annulation_apres: 'vente annulée après le plein',
};

const page = usePage();
const { can } = usePermissions();
const voitVehicules = can('vehicules.read');
const chargement = ref(false);

function changerPage(evenement: DataTablePageEvent): void {
    const requete: Record<string, string> = {
        ...queryDe(page.url),
        page_anomalies: String(evenement.page + 1),
    };
    if (evenement.page === 0) delete requete.page_anomalies;

    router.get(props.url, requete, {
        only: ['anomalies_detail'],
        preserveState: true,
        preserveScroll: true,
        onStart: () => (chargement.value = true),
        onFinish: () => (chargement.value = false),
    });
}
</script>

<template>
    <DataTable
        :value="detail.lignes"
        data-key="depense_id"
        size="small"
        scrollable
        lazy
        paginator
        :rows="detail.par_page"
        :total-records="detail.total"
        :first="(detail.page - 1) * detail.par_page"
        :always-show-paginator="false"
        :loading="chargement"
        data-testid="anomalies-detail"
        @page="changerPage"
    >
        <Column header="Date" body-class="whitespace-nowrap">
            <template #body="{ data }">
                <Link
                    :href="`/backoffice/depenses/${data.depense_id}`"
                    class="text-[var(--p-primary-color)] hover:underline"
                    title="Voir la dépense"
                    data-testid="anomalie-depense"
                    >{{ dateFr(data.date) }}</Link
                >
            </template>
        </Column>
        <Column header="Véhicule">
            <template #body="{ data }">
                <template v-if="data.vehicule">
                    <Link
                        v-if="voitVehicules && !data.vehicule.supprime"
                        :href="`/backoffice/vehicules/${data.vehicule.id}`"
                        class="hover:underline"
                        >{{ data.vehicule.nom }}</Link
                    >
                    <span v-else>{{ data.vehicule.nom }}</span>
                    <span
                        v-if="data.vehicule.immatriculation"
                        class="ml-1 text-[var(--p-text-muted-color)]"
                        >· {{ data.vehicule.immatriculation }}</span
                    >
                </template>
                <span v-else class="text-[var(--p-text-muted-color)]">—</span>
            </template>
        </Column>
        <Column field="agence" header="Agence" />
        <Column header="Commande">
            <template #body="{ data }">
                <span class="font-mono text-[13px]">{{
                    data.reference ?? '—'
                }}</span>
            </template>
        </Column>
        <Column
            header="Commandes depuis le plein précédent"
            header-class="justify-end text-right"
            body-class="text-right tabular-nums"
        >
            <template #body="{ data }">{{
                data.compte === null ? '—' : nombreTexte(data.compte)
            }}</template>
        </Column>
        <Column
            header="Seuil"
            header-class="justify-end text-right"
            body-class="text-right tabular-nums"
        >
            <template #body="{ data }">{{ nombreTexte(data.seuil) }}</template>
        </Column>
        <Column
            header="Écart"
            header-class="justify-end text-right"
            body-class="text-right whitespace-nowrap tabular-nums"
        >
            <template #body="{ data }">{{
                data.ecart === null
                    ? '—'
                    : `${pluriel(data.ecart, 'manquante', 'manquantes')}`
            }}</template>
        </Column>
        <Column header="Classe">
            <template #body="{ data }">
                <span
                    class="text-[13px] font-medium whitespace-nowrap"
                    :class="
                        CLASSES[data.classe as ClasseAnomalieRavitaillement]
                            .couleur
                    "
                    data-testid="anomalie-classe"
                    >{{
                        CLASSES[data.classe as ClasseAnomalieRavitaillement]
                            .libelle
                    }}</span
                >
                <span
                    v-if="data.motif"
                    class="block text-[12px] text-[var(--p-text-muted-color)]"
                    >{{ MOTIFS[data.motif as MotifIndetermine] }}</span
                >
            </template>
        </Column>
        <Column header="Statut">
            <template #body="{ data }">
                <StatusDot :status="data.statut" :label="data.statut_label" />
            </template>
        </Column>
        <Column
            header="Montant"
            header-class="justify-end text-right"
            body-class="text-right tabular-nums whitespace-nowrap"
        >
            <template #body="{ data }">{{ montantGnf(data.montant) }}</template>
        </Column>
    </DataTable>
    <p
        v-if="detail.total"
        class="mt-3 text-[13px] text-[var(--p-text-muted-color)]"
    >
        {{ pluriel(detail.total, 'plein') }}
    </p>
</template>
