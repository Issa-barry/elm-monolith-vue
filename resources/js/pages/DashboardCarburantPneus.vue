<script setup lang="ts">
import CarburantPneusSection from '@/components/dashboard/carburant-pneus/CarburantPneusSection.vue';
import SelecteurAgence from '@/components/filters/SelecteurAgence.vue';
import SelecteurVehicule from '@/components/filters/SelecteurVehicule.vue';
import InfoTooltip from '@/components/InfoTooltip.vue';
import SelecteurPeriode from '@/components/periodes/SelecteurPeriode.vue';
import { useUrlTab } from '@/composables/useUrlTab';
import AppLayout from '@/layouts/AppLayout.vue';
import { parametresPeriode } from '@/lib/periodes';
import { type BreadcrumbItem } from '@/types';
import type {
    AnomaliesRavitaillement,
    CleSectionCarburantPneus,
    DetailAnomaliesRavitaillement,
    FrequenceRavitaillement,
    HistoriqueCarburantPneus,
    IntervallesRavitaillement,
    SectionCarburantPneus,
} from '@/types/dashboard-carburant-pneus';
import type { PeriodeFiltre } from '@/types/periode';
import { Head } from '@inertiajs/vue3';
import { CircleDot, Fuel, Zap } from 'lucide-vue-next';
import { computed } from 'vue';

// Tableau de bord Stat-Carburant & Pneus (docs/tableau-de-bord-carburant-pneus.md), sur la grille et
// les cartes Apollo des autres tableaux de bord. Trois sections en onglets (onglet dans l'adresse) :
// carburant des véhicules, carburant du groupe électrogène, pneumatiques. Tous les chiffres
// viennent du serveur, déjà limités au périmètre de la liste des dépenses (DepensePerimetre).
// Filtres : période, agence, et véhicule pour les sections par véhicule ; chacun conserve les
// autres et l'onglet.
const props = defineProps<{
    periode: PeriodeFiltre;
    agences: { value: string; label: string }[];
    agence: string | null;
    vehicules: { value: string; label: string }[];
    vehicule: string | null;
    perimetre_limite: boolean;
    carburant: SectionCarburantPneus;
    groupe: SectionCarburantPneus;
    pneus: SectionCarburantPneus;
    historique_carburant: HistoriqueCarburantPneus;
    historique_groupe: HistoriqueCarburantPneus;
    historique_pneus: HistoriqueCarburantPneus;
    /** Fréquence de ravitaillement du véhicule choisi ; null sans véhicule. */
    frequence: FrequenceRavitaillement | null;
    frequence_intervalles: IntervallesRavitaillement | null;
    /** Anomalies de ravitaillement, tous véhicules (onglet Carburant véhicules). */
    anomalies: AnomaliesRavitaillement;
    anomalies_detail: DetailAnomaliesRavitaillement | null;
}>();

const URL = '/backoffice/tableau-de-bord/carburant-pneus';

const ONGLETS = ['carburant', 'groupe', 'pneus'] as const;
const { onglet, choisir } = useUrlTab<CleSectionCarburantPneus>(
    ONGLETS,
    'carburant',
);

const onglets = [
    { key: 'carburant' as const, label: 'Carburant véhicules', icon: Fuel },
    { key: 'groupe' as const, label: 'Groupe électrogène', icon: Zap },
    { key: 'pneus' as const, label: 'Pneumatiques', icon: CircleDot },
];

function ongletClass(o: CleSectionCarburantPneus): string {
    return onglet.value === o
        ? 'bg-primary text-primary-foreground'
        : 'text-muted-foreground hover:bg-muted/70 hover:text-foreground';
}

const section = computed(() => props[onglet.value]);
const historique = computed(() => props[`historique_${onglet.value}`]);

const libelleAgences = computed(() => {
    if (props.agence !== null) {
        const choisie = props.agences.find((a) => a.value === props.agence);
        return `Agence : ${choisie?.label ?? '—'}`;
    }
    if (!props.perimetre_limite) return 'Toutes les agences';

    return props.agences.length > 0
        ? `Vos agences : ${props.agences.map((a) => a.label).join(', ')}`
        : 'Vos dépenses';
});

const libelleVehicule = computed(() => {
    if (props.vehicule === null || !section.value.par_vehicule) return null;

    return (
        props.vehicules.find((v) => v.value === props.vehicule)?.label ?? '—'
    );
});

// Paramètres conservés par chaque filtre : les autres filtres et l'onglet.
const filtrePeriode = computed(() => parametresPeriode(props.periode));
const filtreAgence = computed(
    (): Record<string, string> =>
        props.agence !== null ? { site_id: props.agence } : {},
);
const filtreVehicule = computed(
    (): Record<string, string> =>
        props.vehicule !== null ? { vehicule_id: props.vehicule } : {},
);
const filtreOnglet = computed(() => ({ tab: onglet.value }));

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Stat-Carburant & Pneus', href: URL },
];
</script>

<template>
    <Head><title>Tableau de bord — Carburant et pneus</title></Head>

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-4 p-4 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div
                    class="flex min-w-0 items-center gap-1.5"
                    data-testid="dashboard-carburant-pneus-contexte"
                >
                    <p class="text-sm font-medium">
                        <span data-testid="dashboard-carburant-pneus-periode">
                            {{ periode.libelle }}</span
                        >
                        <span
                            class="text-muted-foreground"
                            data-testid="dashboard-carburant-pneus-agences"
                        >
                            · {{ libelleAgences }}</span
                        >
                        <span
                            v-if="libelleVehicule"
                            class="text-muted-foreground"
                            data-testid="dashboard-carburant-pneus-vehicule"
                        >
                            · {{ libelleVehicule }}</span
                        >
                    </p>
                    <InfoTooltip label="Lecture du tableau de bord">
                        <span data-testid="dashboard-carburant-pneus-aide">
                            Montants : dépenses validées, datées dans la
                            période, agence de la dépense. Les dépenses soumises
                            sont comptées à part. Aucune quantité (litres,
                            nombre de pneus) n’est enregistrée : ni prix au
                            litre ni prix par pneu.
                            <template v-if="perimetre_limite">
                                Périmètre de la liste des dépenses : vos
                                agences, celles où vous validez et les dépenses
                                que vous avez saisies.
                            </template>
                        </span>
                    </InfoTooltip>
                </div>
                <div class="flex max-w-full flex-wrap items-start gap-2">
                    <SelecteurVehicule
                        v-if="section.par_vehicule && vehicules.length > 0"
                        :url="URL"
                        :vehicules="vehicules"
                        :vehicule="vehicule"
                        :parametres="{
                            ...filtrePeriode,
                            ...filtreAgence,
                            ...filtreOnglet,
                        }"
                    />
                    <SelecteurAgence
                        v-if="agences.length > 1"
                        :url="URL"
                        :agences="agences"
                        :agence="agence"
                        :parametres="{
                            ...filtrePeriode,
                            ...filtreVehicule,
                            ...filtreOnglet,
                        }"
                    />
                    <SelecteurPeriode
                        :url="URL"
                        :periode="periode"
                        :parametres="{
                            ...filtreAgence,
                            ...filtreVehicule,
                            ...filtreOnglet,
                        }"
                    />
                </div>
            </div>

            <nav
                class="flex gap-2 overflow-x-auto"
                aria-label="Sections du tableau de bord"
            >
                <button
                    v-for="o in onglets"
                    :key="o.key"
                    type="button"
                    class="flex min-h-10 shrink-0 items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:outline-none"
                    :class="ongletClass(o.key)"
                    :aria-current="onglet === o.key ? 'page' : undefined"
                    :data-testid="`onglet-${o.key}`"
                    @click="choisir(o.key)"
                >
                    <component :is="o.icon" class="h-4 w-4" />
                    {{ o.label }}
                </button>
            </nav>

            <p
                v-if="vehicule !== null && !section.par_vehicule"
                class="-mt-2 text-sm text-[var(--p-text-muted-color)]"
                data-testid="filtre-vehicule-sans-objet"
            >
                Le filtre véhicule ne s’applique pas au groupe électrogène.
            </p>

            <CarburantPneusSection
                :key="section.cle"
                :section="section"
                :historique="historique"
                :url="URL"
                :frequence="section.cle === 'carburant' ? frequence : null"
                :frequence-intervalles="
                    section.cle === 'carburant' ? frequence_intervalles : null
                "
                :anomalies="section.cle === 'carburant' ? anomalies : null"
                :anomalies-detail="
                    section.cle === 'carburant' ? anomalies_detail : null
                "
            />
        </div>
    </AppLayout>
</template>
