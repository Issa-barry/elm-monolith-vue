<script setup lang="ts">
/**
 * Sens d'un écart de quantité (ADR 0081, ECLOG-001) : calculé à partir des quantités pendant la
 * saisie, affiché en lecture seule. Le serveur recalcule le sens à la validation.
 */
import StatusDot from '@/components/StatusDot.vue';
import { libelleSens, qualifierEcart } from '@/lib/saisieQuantites';
import { computed } from 'vue';

const props = defineProps<{
    /** Quantité saisie − quantité de référence ; null tant que la quantité est vide. */
    ecart: number | null;
}>();

const sens = computed(() => qualifierEcart(props.ecart));
</script>

<template>
    <StatusDot
        v-if="sens"
        data-testid="sens-ecart"
        :status="sens"
        :label="libelleSens(sens)"
    />
    <span v-else data-testid="sens-ecart" class="text-xs text-muted-foreground"
        >—</span
    >
</template>
