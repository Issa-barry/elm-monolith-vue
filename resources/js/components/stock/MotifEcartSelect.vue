<script setup lang="ts">
/**
 * Motif d'un écart de quantité (ADR 0081) : choisi dans la liste des motifs permis pour l'étape et
 * le sens calculé, jamais saisi librement. « Autre » exige un commentaire (ECLOG-005) ; les autres
 * motifs acceptent un commentaire facultatif. Sans écart, aucun motif n'est attendu.
 */
import { MOTIF_AUTRE, type MotifEcartOption } from '@/lib/saisieQuantites';
import InputText from 'primevue/inputtext';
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
const commentaire = defineModel<string>('commentaire', { required: true });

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
    <div class="flex flex-col gap-1.5">
        <Select
            v-model="motif"
            :options="options"
            option-label="label"
            option-value="value"
            :placeholder="obligatoire ? 'Sélectionner un motif' : '—'"
            :disabled="!obligatoire"
            :aria-label="`Motif : ${article}`"
            append-to="self"
            :overlay-style="{ width: '100%', maxWidth: 'calc(100vw - 2rem)' }"
            :pt="{
                optionLabel: {
                    class: 'whitespace-normal [overflow-wrap:anywhere]',
                },
            }"
            class="w-full"
        />
        <InputText
            v-if="obligatoire && motif"
            v-model="commentaire"
            :aria-label="`Commentaire : ${article}`"
            :placeholder="
                motif === MOTIF_AUTRE
                    ? 'Précisez le motif (obligatoire)…'
                    : 'Commentaire (facultatif)…'
            "
            :maxlength="500"
            class="w-full"
        />
    </div>
</template>
