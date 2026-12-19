<script setup lang="ts">
import { Input } from '@/components/ui/input';
import { formatGNF } from '@/lib/utils';
import type { PeriodeFiltre, PeriodeOption } from '@/types/periode';
import { Link, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import Button from 'primevue/button';
import Select from 'primevue/select';
import { computed, onMounted, ref } from 'vue';

/**
 * Onglet « Pièces » de la fiche véhicule (ADR 0079, STK-068) : lignes des bons de sortie remis vers
 * ce véhicule, avec la valeur et le propriétaire figés à la remise. La liste, la pagination et la
 * période (date d'intervention) sont résolues par le serveur ; le navigateur ne calcule aucune date.
 */
const props = defineProps<{ vehiculeId: string }>();

interface LignePiece {
    id: string;
    sortie_id: string;
    numero: string;
    date_intervention: string | null;
    produit: string;
    reference: string | null;
    numero_serie: string | null;
    repere: string | null;
    quantite: number;
    qte_retournee: number;
    valeur: number | null;
    proprietaire_nom: string | null;
    retenue: string | null;
}

interface ReponsePieces {
    data: LignePiece[];
    total: number;
    par_page: number;
    page: number;
    periode: PeriodeFiltre;
}

const PERSONNALISEE = 'personnalisee';
const page = usePage();

const lignes = ref<LignePiece[]>([]);
const total = ref(0);
const parPage = ref(20);
const pageCourante = ref(1);
const options = ref<PeriodeOption[]>(page.props.periodes ?? []);
const periodeChoisie = ref('tout');
const dateDebut = ref('');
const dateFin = ref('');
const chargement = ref(false);
const erreur = ref<string | null>(null);

const nbPages = computed(() =>
    Math.max(1, Math.ceil(total.value / parPage.value)),
);

function parametresPeriode(): Record<string, string> {
    if (periodeChoisie.value !== PERSONNALISEE) {
        return { periode: periodeChoisie.value };
    }

    return { date_debut: dateDebut.value, date_fin: dateFin.value };
}

async function charger(numeroPage = 1): Promise<void> {
    chargement.value = true;
    erreur.value = null;
    try {
        const { data } = await axios.get<ReponsePieces>(
            `/backoffice/vehicules/${props.vehiculeId}/pieces`,
            { params: { ...parametresPeriode(), page: numeroPage } },
        );
        lignes.value = data.data;
        total.value = data.total;
        parPage.value = data.par_page;
        pageCourante.value = data.page;
        options.value = data.periode.options;
    } catch (e: unknown) {
        const reponse = (
            e as {
                response?: {
                    status?: number;
                    data?: { errors?: Record<string, string[]> };
                };
            }
        ).response;
        const messages = Object.values(reponse?.data?.errors ?? {}).flat();
        erreur.value =
            messages[0] ??
            (reponse?.status === 403
                ? 'Vous n’avez pas accès aux pièces de ce véhicule.'
                : 'Impossible de charger les pièces du véhicule.');
    } finally {
        chargement.value = false;
    }
}

function onPeriode(valeur: string | null): void {
    if (!valeur) {
        return;
    }
    periodeChoisie.value = valeur;
    // Une période personnalisée n'interroge le serveur qu'une fois les deux dates saisies.
    if (valeur !== PERSONNALISEE) {
        void charger(1);
    }
}

function appliquerDates(): void {
    if (dateDebut.value && dateFin.value) {
        void charger(1);
    }
}

onMounted(() => charger(1));
</script>

<template>
    <div class="rounded-xl border bg-card p-4 sm:p-6" data-testid="pieces-tab">
        <div
            class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
        >
            <div>
                <h2
                    class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                >
                    Pièces du véhicule
                </h2>
                <p class="mt-1 text-xs text-muted-foreground">
                    Bons de sortie remis vers ce véhicule, à la valeur figée à
                    la remise.
                </p>
            </div>
            <div class="flex flex-col gap-2 sm:items-end">
                <Select
                    :model-value="periodeChoisie"
                    :options="options"
                    option-label="label"
                    option-value="value"
                    aria-label="Période"
                    class="w-full sm:w-56"
                    data-testid="pieces-periode"
                    @update:model-value="onPeriode"
                />
                <div
                    v-if="periodeChoisie === PERSONNALISEE"
                    class="flex items-center gap-2"
                >
                    <Input
                        v-model="dateDebut"
                        type="date"
                        aria-label="Date de début"
                        class="h-9"
                    />
                    <Input
                        v-model="dateFin"
                        type="date"
                        aria-label="Date de fin"
                        class="h-9"
                    />
                    <Button
                        label="Appliquer"
                        size="small"
                        :disabled="!dateDebut || !dateFin || chargement"
                        @click="appliquerDates"
                    />
                </div>
            </div>
        </div>

        <p
            v-if="erreur"
            class="mb-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"
            role="alert"
        >
            {{ erreur }}
        </p>

        <div
            v-if="chargement && !lignes.length"
            class="py-10 text-center text-sm text-muted-foreground"
        >
            Chargement…
        </div>

        <div
            v-else-if="!lignes.length && !erreur"
            class="rounded-lg border border-dashed py-10 text-center"
        >
            <p class="text-sm text-muted-foreground">
                Aucune pièce remise vers ce véhicule sur cette période.
            </p>
        </div>

        <div
            v-else-if="lignes.length"
            class="divide-y rounded-lg border"
            :class="{ 'opacity-60': chargement }"
        >
            <div
                v-for="l in lignes"
                :key="l.id"
                class="flex flex-col gap-1 px-4 py-3 hover:bg-muted/30 sm:flex-row sm:items-center sm:gap-4"
                data-testid="piece-ligne"
            >
                <div class="min-w-0 flex-1">
                    <div class="text-sm font-semibold">
                        {{ l.produit }}
                        <span class="font-normal text-muted-foreground">
                            × {{ l.quantite }}</span
                        >
                    </div>
                    <div class="text-xs text-muted-foreground">
                        <Link
                            :href="`/backoffice/stock/sorties/${l.sortie_id}`"
                            class="font-medium text-primary hover:underline"
                            >{{ l.numero }}</Link
                        >
                        · intervention du {{ l.date_intervention ?? '—' }}
                        <span v-if="l.repere"> · {{ l.repere }}</span>
                        <span v-if="l.numero_serie">
                            · N° série {{ l.numero_serie }}</span
                        >
                    </div>
                    <div
                        v-if="l.qte_retournee > 0"
                        class="text-xs text-muted-foreground"
                    >
                        Retournée : {{ l.qte_retournee }}
                    </div>
                    <div
                        v-if="l.retenue"
                        class="text-xs text-muted-foreground"
                        data-testid="piece-retenue"
                    >
                        {{ l.retenue }}
                    </div>
                </div>
                <div
                    class="text-xs text-muted-foreground sm:w-48 sm:text-right"
                >
                    {{ l.proprietaire_nom ?? '—' }}
                </div>
                <div
                    class="text-sm font-semibold tabular-nums sm:w-32 sm:text-right"
                >
                    {{ l.valeur !== null ? formatGNF(l.valeur) : '—' }}
                </div>
            </div>
        </div>

        <div
            v-if="nbPages > 1"
            class="mt-4 flex items-center justify-between text-sm text-muted-foreground"
        >
            <span>Page {{ pageCourante }} sur {{ nbPages }}</span>
            <div class="flex gap-2">
                <Button
                    label="Précédente"
                    size="small"
                    severity="secondary"
                    outlined
                    :disabled="pageCourante <= 1 || chargement"
                    @click="charger(pageCourante - 1)"
                />
                <Button
                    label="Suivante"
                    size="small"
                    severity="secondary"
                    outlined
                    :disabled="pageCourante >= nbPages || chargement"
                    @click="charger(pageCourante + 1)"
                />
            </div>
        </div>
    </div>
</template>
