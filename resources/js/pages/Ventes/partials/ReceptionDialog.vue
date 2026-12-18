<script setup lang="ts">
import MotifEcartSelect from '@/components/stock/MotifEcartSelect.vue';
import SensEcartBadge from '@/components/stock/SensEcartBadge.vue';
import { Button } from '@/components/ui/button';
import {
    type CatalogueMotifsEcart,
    calculerEcart,
    classeEcart,
    ecartsSaisis,
    erreursSaisie,
    formaterEcart,
    motifObligatoire,
    motifsProposes,
} from '@/lib/saisieQuantites';
import { router } from '@inertiajs/vue3';
import { PackageCheck } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import InputNumber from 'primevue/inputnumber';
import { useToast } from 'primevue/usetoast';
import { ref, watch } from 'vue';

interface LigneProp {
    id: string;
    produit_nom: string | null;
    quantite_chargee: number | null;
    quantite_demandee: number;
    /** Déjà retourné pendant la livraison : déduit du chargé. */
    quantite_retournee?: number;
    quantite_livree: number | null;
    type_ecart_reception: string | null;
    commentaire_ecart_reception: string | null;
}

interface ReceptionLigne {
    id: string;
    produit_nom: string;
    quantite_chargee: number;
    /**
     * Référence de l'écart : chargé net des retours. Pas un plafond : le client peut accepter plus
     * (ADR 0081, D2 révisée le 17/12/2026).
     */
    quantite_attendue: number;
    /** Vide à l'ouverture : la quantité est toujours saisie (ADR 0074). */
    quantite_livree: number | null;
    motif: string | null;
    commentaire: string;
}

const props = defineProps<{
    visible: boolean;
    commandeId: string;
    lignes: LigneProp[];
    motifsEcart: CatalogueMotifsEcart;
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
    confirmed: [];
}>();

const toast = useToast();
const processing = ref(false);
const dialogErrors = ref<string[]>([]);
const receptionLignes = ref<ReceptionLigne[]>([]);

watch(
    () => props.visible,
    (open) => {
        if (open) {
            dialogErrors.value = [];
            receptionLignes.value = props.lignes.map((l) => {
                const chargee = l.quantite_chargee ?? l.quantite_demandee;

                return {
                    id: l.id,
                    produit_nom: l.produit_nom ?? '—',
                    quantite_chargee: chargee,
                    quantite_attendue: Math.max(
                        0,
                        chargee - (l.quantite_retournee ?? 0),
                    ),
                    quantite_livree: null,
                    motif: null,
                    commentaire: '',
                };
            });
        }
    },
    { immediate: true },
);

function ecartReception(idx: number): number | null {
    const l = receptionLignes.value[idx];
    return calculerEcart(l.quantite_livree, l.quantite_attendue);
}

function submit(): void {
    if (processing.value) return;

    dialogErrors.value = erreursSaisie(
        receptionLignes.value.map((l, idx) => ({
            article: l.produit_nom,
            quantite: l.quantite_livree,
            ecart: ecartReception(idx),
            motif: l.motif,
            commentaire: l.commentaire,
        })),
    );
    if (dialogErrors.value.length) return;

    processing.value = true;

    // Le sens n'est jamais envoyé : le serveur le calcule (ADR 0081, ECLOG-001).
    router.post(
        `/backoffice/ventes/${props.commandeId}/statut/avancer`,
        {
            lignes: receptionLignes.value.map((l, idx) => ({
                id: l.id,
                quantite_livree: l.quantite_livree,
                ecarts: ecartsSaisis(
                    ecartReception(idx),
                    l.motif,
                    l.commentaire,
                ),
            })),
        },
        {
            onSuccess: () => {
                emit('update:visible', false);
                emit('confirmed');
                toast.add({
                    severity: 'success',
                    summary: 'Réception validée',
                    detail: 'La commande est maintenant livrée.',
                    life: 4000,
                });
            },
            onError: (errors) => {
                dialogErrors.value = Object.values(errors).flat() as string[];
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog
        :visible="visible"
        modal
        header="Valider la réception"
        :style="{ width: 'min(1180px, 96vw)' }"
        :draggable="true"
        :resizable="false"
        @update:visible="emit('update:visible', $event)"
        @hide="dialogErrors = []"
    >
        <p class="mb-4 text-sm text-muted-foreground">
            Renseignez les quantités effectivement acceptées par le client (0 si
            rien n'a été accepté, la marchandise cassée n'est pas comptée). Une
            quantité supérieure à la quantité chargée est acceptée : le surplus
            sort du stock de l'agence. Le type d'écart est calculé ; choisissez
            le motif de tout écart. La facture est recalculée sur les quantités
            acceptées.
        </p>
        <div
            v-if="dialogErrors.length"
            class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-950"
        >
            <p
                v-for="err in dialogErrors"
                :key="err"
                class="text-sm text-red-700 dark:text-red-400"
            >
                {{ err }}
            </p>
        </div>
        <table class="w-full text-sm">
            <colgroup>
                <col />
                <!-- Produit : flexible -->
                <col style="width: 90px" />
                <!-- Chargée -->
                <col style="width: 130px" />
                <!-- Reçue -->
                <col style="width: 70px" />
                <!-- Écart -->
                <col style="width: 120px" />
                <!-- Type -->
                <col style="width: 400px" />
                <!-- Motif -->
            </colgroup>
            <thead>
                <tr class="border-b text-xs text-muted-foreground">
                    <th class="pb-3 text-left font-medium">Produit</th>
                    <th class="pb-3 text-center font-medium">Chargée</th>
                    <th class="pb-3 text-center font-medium">Reçue</th>
                    <th class="pb-3 text-center font-medium">Écart</th>
                    <th class="px-2 pb-3 text-left font-medium">Type</th>
                    <th class="px-2 pb-3 text-left font-medium">Motif</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                <tr
                    v-for="(l, idx) in receptionLignes"
                    :key="l.id"
                    class="align-middle"
                >
                    <td class="py-3 pr-4 font-medium">
                        {{ l.produit_nom }}
                    </td>
                    <td
                        class="py-3 text-center text-muted-foreground tabular-nums"
                    >
                        {{ l.quantite_chargee }}
                    </td>
                    <td class="px-2 py-3">
                        <InputNumber
                            v-model="receptionLignes[idx].quantite_livree"
                            :aria-label="`Quantité reçue : ${l.produit_nom}`"
                            :min="0"
                            :use-grouping="false"
                            class="w-full"
                            input-class="w-full text-center"
                        />
                    </td>
                    <td
                        class="py-3 text-center font-semibold tabular-nums"
                        :class="classeEcart(ecartReception(idx))"
                    >
                        {{ formaterEcart(ecartReception(idx)) }}
                    </td>
                    <td class="px-2 py-3">
                        <SensEcartBadge :ecart="ecartReception(idx)" />
                    </td>
                    <td class="px-2 py-3">
                        <MotifEcartSelect
                            v-model:motif="receptionLignes[idx].motif"
                            v-model:commentaire="
                                receptionLignes[idx].commentaire
                            "
                            :options="
                                motifsProposes(
                                    motifsEcart,
                                    'reception_vente',
                                    ecartReception(idx),
                                )
                            "
                            :article="l.produit_nom"
                            :obligatoire="motifObligatoire(ecartReception(idx))"
                        />
                    </td>
                </tr>
            </tbody>
        </table>
        <template #footer>
            <Button
                variant="outline"
                :disabled="processing"
                @click="emit('update:visible', false)"
            >
                Annuler
            </Button>
            <Button :disabled="processing" @click="submit">
                <PackageCheck v-if="!processing" class="mr-2 h-4 w-4" />
                <span
                    v-if="processing"
                    class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent"
                />
                {{ processing ? 'Validation…' : 'Valider la réception' }}
            </Button>
        </template>
    </Dialog>
</template>
