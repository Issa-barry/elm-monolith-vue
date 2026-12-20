<script setup lang="ts">
/**
 * Astérisque rouge d'un champ obligatoire (standard A13). Seul indicateur autorisé : aucun
 * astérisque écrit à la main dans un libellé. Purement visuel (aria-hidden) : le champ porte
 * lui-même `required` ou `aria-required="true"`, que les lecteurs d'écran annoncent.
 */
withDefaults(defineProps<{ titre?: string }>(), {
    titre: 'Champ obligatoire',
});
</script>

<template>
    <span
        data-indicateur-obligatoire
        aria-hidden="true"
        :title="titre"
        class="font-semibold text-destructive select-none"
        >*</span
    >
</template>
