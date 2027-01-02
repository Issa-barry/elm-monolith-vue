<script setup lang="ts">
/**
 * Résultat du contrôle de la charge totale (ADR 0084, TRL-014, TRL-015) : poids et volume séparés,
 * produits à compléter nommés. « Non contrôlé » n'est jamais présenté comme conforme.
 */
import {
    texteManquant,
    texteMesure,
    type ControleCharge,
    type ResultatCharge,
} from '@/lib/transportTransfert';

defineProps<{ controle: ControleCharge }>();

const COULEURS: Record<ResultatCharge, string> = {
    conforme: 'text-emerald-600 dark:text-emerald-400',
    incomplet: 'text-amber-600 dark:text-amber-400',
    depassement: 'text-destructive',
    non_controle: 'text-muted-foreground',
};
</script>

<template>
    <div class="space-y-1 text-xs" data-testid="controle-charge">
        <p
            :class="COULEURS[controle.poids.resultat]"
            data-testid="controle-poids"
        >
            Poids : {{ texteMesure(controle.poids, 'kg') }}
        </p>
        <p
            :class="COULEURS[controle.volume.resultat]"
            data-testid="controle-volume"
        >
            Volume : {{ texteMesure(controle.volume, 'm³') }}
        </p>
        <p
            v-if="controle.manquants.length"
            class="text-amber-600 dark:text-amber-400"
            data-testid="controle-manquants"
        >
            À compléter dans la fiche produit :
            {{ controle.manquants.map(texteManquant).join(' ; ') }}
        </p>
    </div>
</template>
