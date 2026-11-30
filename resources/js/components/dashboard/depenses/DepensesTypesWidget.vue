<script setup lang="ts">
import type { PartDepenses } from '@/types/dashboard-depenses';
import DepensesBarresWidget from './DepensesBarresWidget.vue';

// Répartition par type de dépense : même carte de comparaison que « Comparaison des agences ». Une
// ligne par type de dépense, classée par le serveur du plus gros au plus petit, sans regroupement
// des petits montants ni fusion des types de même libellé ; le total des lignes est égal aux
// dépenses payées.
defineProps<{
    repartition: PartDepenses[];
}>();
</script>

<template>
    <DepensesBarresWidget
        titre="Répartition par type de dépense"
        :parts="repartition"
        testid-vide="types-vide"
    />
</template>
