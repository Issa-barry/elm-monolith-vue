<script setup lang="ts">
/**
 * Motifs d'un écart de quantité (ADR 0081, ECLOG-004). Par défaut, un seul motif couvre tout
 * l'écart à qualifier, comme avant ; « Ajouter un motif » répartit l'écart entre plusieurs motifs,
 * chacun avec sa quantité, et affiche le reste à répartir. Le serveur refait tous ces contrôles.
 */
import MotifEcartSelect from '@/components/stock/MotifEcartSelect.vue';
import {
    type MotifEcartOption,
    type PartSaisie,
    partVide,
} from '@/lib/saisieQuantites';
import { Plus, X } from 'lucide-vue-next';
import InputNumber from 'primevue/inputnumber';
import { computed, watch } from 'vue';

const props = defineProps<{
    /** Motifs permis pour l'étape et le sens en cours ; vide sans écart. */
    options: MotifEcartOption[];
    article: string;
    /** Un écart reste à qualifier. */
    obligatoire: boolean;
    /** Quantité de l'écart à couvrir par les motifs (hors part posée par le serveur). */
    aQualifier: number;
}>();

const parts = defineModel<PartSaisie[]>('parts', { required: true });

const repartie = computed(() => parts.value.length >= 2);

const reste = computed(
    () =>
        props.aQualifier -
        parts.value.reduce((s, p) => s + (p.quantite ?? 0), 0),
);

/** Première part sans motif ou sans quantité (numéro affiché) ; null si toutes sont complètes. */
const partIncomplete = computed(() => {
    const index = parts.value.findIndex(
        (p) => !p.motif || !p.quantite || p.quantite <= 0,
    );
    return index === -1 ? null : index + 1;
});

/** Un motif déjà choisi dans une autre part n'est plus proposé (ECLOG-004). */
function optionsDe(index: number): MotifEcartOption[] {
    const pris = new Set(
        parts.value
            .filter((p, i) => i !== index && p.motif)
            .map((p) => p.motif),
    );
    return props.options.filter((o) => !pris.has(o.value));
}

const peutAjouter = computed(
    () =>
        props.obligatoire &&
        parts.value.every((p) => p.motif) &&
        parts.value.length < props.options.length &&
        parts.value.length < props.aQualifier,
);

function ajouter(): void {
    const suivantes = parts.value.map((p) => ({ ...p }));
    // La première part couvrait tout l'écart : elle garde cette quantité, à diminuer ensuite.
    if (suivantes.length === 1) suivantes[0].quantite = props.aQualifier;
    parts.value = [...suivantes, partVide()];
}

function retirer(index: number): void {
    parts.value = parts.value.filter((_, i) => i !== index);
}

// Le sens a changé ou la ligne est redevenue conforme : la répartition ne vaut plus.
watch(
    () => props.options.map((o) => o.value).join('|'),
    () => {
        if (repartie.value) parts.value = [partVide()];
    },
);
watch(
    () => props.obligatoire,
    (obligatoire) => {
        if (!obligatoire && repartie.value) parts.value = [partVide()];
    },
);
</script>

<template>
    <div class="flex flex-col gap-2">
        <template v-if="!repartie">
            <MotifEcartSelect
                v-model:motif="parts[0].motif"
                v-model:commentaire="parts[0].commentaire"
                :options="options"
                :article="article"
                :obligatoire="obligatoire"
            />
        </template>
        <template v-else>
            <div
                v-for="(part, index) in parts"
                :key="index"
                data-testid="part-ecart"
                class="repartition-part flex items-start gap-2"
            >
                <InputNumber
                    v-model="parts[index].quantite"
                    :aria-label="`Quantité du motif ${index + 1} : ${article}`"
                    :min="1"
                    :max="aQualifier"
                    :use-grouping="false"
                    class="repartition-part-quantite w-20 shrink-0"
                    input-class="w-full text-center"
                />
                <div class="min-w-0 flex-1">
                    <MotifEcartSelect
                        v-model:motif="parts[index].motif"
                        v-model:commentaire="parts[index].commentaire"
                        :options="optionsDe(index)"
                        :article="article"
                        :obligatoire="true"
                    />
                </div>
                <button
                    type="button"
                    class="mt-2 shrink-0 rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    :aria-label="`Retirer le motif ${index + 1} : ${article}`"
                    title="Retirer ce motif"
                    @click="retirer(index)"
                >
                    <X class="h-4 w-4" />
                </button>
            </div>
            <p
                data-testid="reste-a-repartir"
                class="text-xs"
                :class="
                    reste === 0 && partIncomplete === null
                        ? 'text-muted-foreground'
                        : 'text-amber-600 dark:text-amber-500'
                "
            >
                <!-- Une part incomplète bloque la validation : la signaler avant le reste à répartir. -->
                {{
                    partIncomplete !== null
                        ? `Motif ${partIncomplete} incomplet : indiquez sa quantité et son motif, ou retirez-le.`
                        : reste === 0
                          ? `Écart entièrement réparti (${aQualifier}).`
                          : reste > 0
                            ? `Reste à répartir : ${reste} sur ${aQualifier}.`
                            : `Les motifs dépassent l'écart de ${-reste}.`
                }}
            </p>
        </template>
        <button
            v-if="peutAjouter"
            type="button"
            class="inline-flex w-fit items-center gap-1 text-xs font-medium text-primary hover:underline"
            @click="ajouter"
        >
            <Plus class="h-3.5 w-3.5" />
            Ajouter un motif
        </button>
    </div>
</template>
