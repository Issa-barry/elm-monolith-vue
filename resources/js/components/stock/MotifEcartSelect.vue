<script setup lang="ts">
/**
 * Motif d'un écart de quantité (ADR 0081) : un seul par ligne (D8 révisée le 20/12/2026), choisi
 * dans la liste des motifs permis pour l'étape et le sens calculé, jamais saisi librement. Le motif
 * suffit, « Autre » compris : aucun commentaire par ligne (ECLOG-005 révisée le 20/12/2026), la
 * fenêtre propose un commentaire général facultatif. Sans écart, aucun motif n'est attendu.
 * Champ obligatoire (standard A13) : l'astérisque est posé sur la ligne, tant qu'un écart reste à
 * qualifier, jamais dans l'en-tête de la colonne.
 */
import IndicateurObligatoire from '@/components/IndicateurObligatoire.vue';
import { type MotifEcartOption } from '@/lib/saisieQuantites';
import Select from 'primevue/select';
import { watch } from 'vue';

const props = defineProps<{
    /** Motifs permis pour l'étape et le sens en cours ; vide sans écart. */
    options: MotifEcartOption[];
    article: string;
    /** Un écart reste à qualifier. */
    obligatoire: boolean;
}>();

const motif = defineModel<string | null>('motif', { required: true });

// La quantité a changé de sens (ou est redevenue conforme) : un motif qui n'est plus permis est
// retiré au lieu d'être envoyé.
watch(
    () => props.options,
    (options) => {
        if (
            motif.value !== null &&
            !options.some((o) => o.value === motif.value)
        ) {
            motif.value = null;
        }
    },
);
</script>

<template>
    <div data-champ class="flex min-w-0 items-center gap-1">
        <Select
            v-model="motif"
            :options="options"
            option-label="label"
            option-value="value"
            :placeholder="obligatoire ? 'Choisir le motif' : 'Aucun écart'"
            :disabled="!obligatoire"
            :aria-label="`Motif : ${article}`"
            append-to="body"
            :overlay-style="{ maxWidth: 'calc(100vw - 2rem)' }"
            :pt="{
                label: {
                    'aria-required': obligatoire ? 'true' : undefined,
                },
                optionLabel: {
                    class: 'whitespace-normal [overflow-wrap:anywhere]',
                },
            }"
            class="min-w-0 flex-1"
        />
        <IndicateurObligatoire v-if="obligatoire" titre="Motif obligatoire" />
    </div>
</template>
