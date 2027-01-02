<script setup lang="ts">
/**
 * Véhicule sélectionné mais bloqué : surplus de réception non régularisé (ADR 0081, révision du
 * 21/12/2026) ou retour de livraison non réceptionné (ADR 0082). Le titre reste général (RET-02) :
 * la cause est dans le message du serveur, qui refuse aussi l'opération. Le véhicule reste
 * sélectionnable, comme pour les factures impayées. N'affiche rien sans blocage.
 */
defineProps<{ message?: string | null }>();
</script>

<template>
    <div
        v-if="message"
        role="alert"
        data-testid="blocage-surplus-vehicule"
        class="mt-3 rounded-xl border border-red-300 bg-red-100 p-3 dark:border-red-700 dark:bg-red-950/50"
    >
        <p
            class="mb-1 text-xs font-bold tracking-wide text-red-800 uppercase dark:text-red-300"
        >
            Véhicule bloqué — à régulariser
        </p>
        <p class="text-sm text-red-900 dark:text-red-200">{{ message }}</p>
    </div>
</template>
