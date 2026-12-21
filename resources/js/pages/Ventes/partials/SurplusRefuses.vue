<script setup lang="ts">
/**
 * Surplus refusés par le client à la réception (ADR 0081, révision du 20/12/2026) : ni facturés ni
 * sortis du stock, ils reviennent à l'agence avec le livreur. Leur arrivée se confirme ici (simple
 * trace, aucun mouvement de stock). D'ici là, le véhicule ne peut pas préparer de nouveau
 * chargement ; l'encaissement, lui, reste possible (révision du 21/12/2026).
 */
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/vue3';
import { PackageCheck } from 'lucide-vue-next';
import { useToast } from 'primevue/usetoast';
import { computed, ref } from 'vue';

export interface SurplusRefuse {
    id: string;
    produit: string;
    quantite: number;
    motif_label: string;
    traitement_label: string | null;
    statut: string | null;
    statut_label: string | null;
    regularisation_id: string | null;
    arrivee_confirmee_at: string | null;
    peut_confirmer_arrivee: boolean;
}

const props = defineProps<{
    commandeId: string;
    surplus: SurplusRefuse[];
}>();

const toast = useToast();
const enCours = ref<string | null>(null);
const resteARevenir = computed(() =>
    props.surplus.some((s) => s.arrivee_confirmee_at === null),
);

function confirmerArrivee(s: SurplusRefuse): void {
    if (enCours.value !== null || !s.regularisation_id) return;
    enCours.value = s.id;

    router.post(
        `/backoffice/ventes/${props.commandeId}/surplus/${s.regularisation_id}/arrivee`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                toast.add({
                    severity: 'success',
                    summary: 'Arrivée confirmée',
                    detail: `${s.produit} : le surplus refusé est revenu à l'agence.`,
                    life: 4000,
                });
            },
            onError: (errors) => {
                toast.add({
                    severity: 'error',
                    summary: 'Arrivée non confirmée',
                    detail: (Object.values(errors).flat() as string[]).join(
                        ' ',
                    ),
                    life: 6000,
                });
            },
            onFinish: () => {
                enCours.value = null;
            },
        },
    );
}
</script>

<template>
    <div
        data-testid="surplus-refuses"
        class="overflow-hidden rounded-xl border bg-card shadow-sm"
    >
        <h3
            class="border-b px-5 py-3.5 text-xs font-semibold tracking-wider text-muted-foreground uppercase"
        >
            Surplus refusés par le client
        </h3>
        <p
            v-if="resteARevenir"
            data-testid="vehicule-bloque"
            class="border-b bg-amber-50 px-5 py-2.5 text-xs text-amber-800 dark:bg-amber-950 dark:text-amber-300"
        >
            Tant que l'arrivée n'est pas confirmée, le véhicule de cette vente
            ne peut pas préparer de nouveau chargement. L'encaissement reste
            possible.
        </p>
        <ul class="divide-y">
            <li
                v-for="s in surplus"
                :key="s.id"
                :data-testid="`surplus-refuse-${s.id}`"
                class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm"
            >
                <div>
                    <p class="font-medium">
                        {{ s.produit }} · surplus de
                        <span class="tabular-nums">{{ s.quantite }}</span> ·
                        {{ s.motif_label }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{
                            s.arrivee_confirmee_at
                                ? `Arrivée à l'agence confirmée le ${s.arrivee_confirmee_at}`
                                : "Arrivée à l'agence à confirmer"
                        }}
                    </p>
                </div>
                <div class="flex items-center gap-3">
                    <StatusDot
                        v-if="s.statut"
                        :status="s.statut"
                        :label="s.statut_label ?? s.statut"
                    />
                    <Button
                        v-if="s.peut_confirmer_arrivee"
                        size="sm"
                        variant="outline"
                        :data-testid="`confirmer-arrivee-surplus-${s.id}`"
                        :disabled="enCours !== null"
                        @click="confirmerArrivee(s)"
                    >
                        <span
                            v-if="enCours === s.id"
                            class="mr-1.5 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                        />
                        <PackageCheck v-else class="mr-1.5 h-4 w-4" />
                        Confirmer l'arrivée
                    </Button>
                </div>
            </li>
        </ul>
    </div>
</template>
