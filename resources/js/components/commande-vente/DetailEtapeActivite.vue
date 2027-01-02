<script setup lang="ts">
/**
 * Détail d'une étape logistique au journal d'activité d'une vente ou à l'historique d'un transfert
 * (chargement, réception, réception annulée) : quantités par produit, écart et motifs, montant
 * recalculé pour une vente, et le commentaire général facultatif de l'étape (ECLOG-005 révisée le
 * 20/12/2026), qui ne remplace aucun motif. Les valeurs viennent de la trace figée à la validation
 * (TracabiliteEtapesVente, TracabiliteEtapesTransfert), jamais de l'état actuel des lignes.
 */
import {
    etapeDeLAction,
    lignesEtape,
    texteEcart,
    texteMontantRecalcule,
    texteQuantites,
} from '@/lib/activiteVente';
import { computed } from 'vue';

const props = defineProps<{
    action: string;
    details: Record<string, unknown> | null;
}>();

const etape = computed(() => etapeDeLAction(props.action, props.details));
const lignes = computed(() => lignesEtape(props.details?.lignes));
const montant = computed(() => texteMontantRecalcule(props.details));
const commentaire = computed(() => {
    const valeur = props.details?.commentaire;
    return typeof valeur === 'string' && valeur.trim() !== ''
        ? valeur.trim()
        : null;
});
</script>

<template>
    <p
        v-if="etape && commentaire"
        class="mt-1 text-xs text-muted-foreground"
        data-testid="activite-commentaire-etape"
    >
        Commentaire : <span class="text-foreground">{{ commentaire }}</span>
    </p>
    <details
        v-if="etape && lignes.length"
        class="mt-1 text-xs"
        data-testid="activite-detail-etape"
    >
        <summary
            class="cursor-pointer text-muted-foreground select-none hover:text-foreground"
        >
            Détail par produit
        </summary>
        <ul class="mt-1.5 space-y-1.5 pl-1">
            <li v-for="(l, i) in lignes" :key="i" class="tabular-nums">
                <p class="text-foreground">{{ texteQuantites(l, etape) }}</p>
                <p
                    v-if="texteEcart(l)"
                    :class="l.ecart < 0 ? 'text-red-600' : 'text-amber-600'"
                >
                    {{ texteEcart(l) }}
                </p>
                <p v-else class="text-muted-foreground">Conforme</p>
            </li>
        </ul>
        <p v-if="montant" class="mt-1.5 text-foreground tabular-nums">
            {{ montant }}
        </p>
    </details>
</template>
