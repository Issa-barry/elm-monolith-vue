<script setup lang="ts">
import type { PartDepenses } from '@/types/dashboard-depenses';
import DepensesBarresWidget from './DepensesBarresWidget.vue';

// Comparaison des agences : dépenses validées par agence de saisie, classées par le serveur du plus
// gros au plus petit (carte de comparaison commune avec la répartition par type).
defineProps<{
    agences: PartDepenses[];
}>();
</script>

<template>
    <DepensesBarresWidget
        titre="Comparaison des agences"
        :parts="agences"
        testid-vide="agences-vide"
    />
</template>
