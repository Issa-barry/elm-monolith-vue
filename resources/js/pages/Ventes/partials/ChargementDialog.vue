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
    quantite_demandee: number;
    /** Précommande seulement : plafond du chargement (R15, ADR 0019). */
    quantite_preparee?: number | null;
    quantite_chargee: number | null;
    type_ecart: string | null;
    commentaire_ecart: string | null;
}

interface ChargementLigne {
    id: string;
    produit_nom: string;
    quantite_demandee: number;
    quantite_preparee: number | null;
    /** Part demandée − préparée, posée par le serveur (ADR 0081, ECLOG-006). */
    non_prepare: number;
    /** Vide à l'ouverture : la quantité est toujours saisie (ADR 0074). */
    quantite_chargee: number | null;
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
const chargementLignes = ref<ChargementLigne[]>([]);

watch(
    () => props.visible,
    (open) => {
        if (open) {
            dialogErrors.value = [];
            chargementLignes.value = props.lignes.map((l) => {
                const preparee = l.quantite_preparee ?? null;

                return {
                    id: l.id,
                    produit_nom: l.produit_nom ?? '—',
                    quantite_demandee: l.quantite_demandee,
                    quantite_preparee: preparee,
                    non_prepare:
                        preparee === null
                            ? 0
                            : Math.max(0, l.quantite_demandee - preparee),
                    quantite_chargee: null,
                    motif: null,
                    commentaire: '',
                };
            });
        }
    },
    { immediate: true },
);

function ecartChargement(idx: number): number | null {
    const l = chargementLignes.value[idx];
    return calculerEcart(l.quantite_chargee, l.quantite_demandee);
}

function submit(): void {
    if (processing.value) return;

    dialogErrors.value = erreursSaisie(
        chargementLignes.value.map((l, idx) => ({
            article: l.produit_nom,
            quantite: l.quantite_chargee,
            ecart: ecartChargement(idx),
            motif: l.motif,
            commentaire: l.commentaire,
            nonPrepare: l.non_prepare,
        })),
    );
    if (dialogErrors.value.length) return;

    processing.value = true;

    // Le sens n'est jamais envoyé : le serveur le calcule (ADR 0081, ECLOG-001).
    router.post(
        `/backoffice/ventes/${props.commandeId}/statut/avancer`,
        {
            lignes: chargementLignes.value.map((l, idx) => ({
                id: l.id,
                quantite_chargee: l.quantite_chargee,
                ecarts: ecartsSaisis(
                    ecartChargement(idx),
                    l.motif,
                    l.commentaire,
                    l.non_prepare,
                ),
            })),
        },
        {
            onSuccess: () => {
                emit('update:visible', false);
                emit('confirmed');
                toast.add({
                    severity: 'success',
                    summary: 'Chargement validé',
                    detail: 'La commande est maintenant en livraison.',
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
        header="Valider le chargement"
        :style="{ width: 'min(1180px, 96vw)' }"
        :draggable="true"
        :resizable="false"
        @update:visible="emit('update:visible', $event)"
        @hide="dialogErrors = []"
    >
        <p class="mb-4 text-sm text-muted-foreground">
            Renseignez les quantités effectivement chargées (0 si rien n'a été
            chargé). Le type d'écart est calculé ; choisissez le motif de tout
            écart.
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
                <!-- Demandée -->
                <col style="width: 130px" />
                <!-- Chargée -->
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
                    <th class="pb-3 text-center font-medium">Demandée</th>
                    <th class="pb-3 text-center font-medium">Chargée</th>
                    <th class="pb-3 text-center font-medium">Écart</th>
                    <th class="px-2 pb-3 text-left font-medium">Type</th>
                    <th class="px-2 pb-3 text-left font-medium">Motif</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                <tr
                    v-for="(l, idx) in chargementLignes"
                    :key="l.id"
                    class="align-middle"
                >
                    <td class="py-3 pr-4 font-medium">
                        {{ l.produit_nom }}
                        <p
                            v-if="l.non_prepare > 0"
                            class="text-xs font-normal text-muted-foreground"
                        >
                            Préparée : {{ l.quantite_preparee }} ;
                            {{ l.non_prepare }} non préparés, motif posé
                            automatiquement.
                        </p>
                    </td>
                    <td
                        class="py-3 text-center text-muted-foreground tabular-nums"
                    >
                        {{ l.quantite_demandee }}
                    </td>
                    <td class="px-2 py-3">
                        <InputNumber
                            v-model="chargementLignes[idx].quantite_chargee"
                            :aria-label="`Quantité chargée : ${l.produit_nom}`"
                            :min="0"
                            :max="l.quantite_preparee ?? undefined"
                            :use-grouping="false"
                            class="w-full"
                            input-class="w-full text-center"
                        />
                    </td>
                    <td
                        class="py-3 text-center font-semibold tabular-nums"
                        :class="classeEcart(ecartChargement(idx))"
                    >
                        {{ formaterEcart(ecartChargement(idx)) }}
                    </td>
                    <td class="px-2 py-3">
                        <SensEcartBadge :ecart="ecartChargement(idx)" />
                    </td>
                    <td class="px-2 py-3">
                        <MotifEcartSelect
                            v-model:motif="chargementLignes[idx].motif"
                            v-model:commentaire="
                                chargementLignes[idx].commentaire
                            "
                            :options="
                                motifsProposes(
                                    motifsEcart,
                                    'chargement_vente',
                                    ecartChargement(idx),
                                )
                            "
                            :article="l.produit_nom"
                            :obligatoire="
                                motifObligatoire(
                                    ecartChargement(idx),
                                    l.non_prepare,
                                )
                            "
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
                {{ processing ? 'Validation…' : 'Valider le chargement' }}
            </Button>
        </template>
    </Dialog>
</template>
