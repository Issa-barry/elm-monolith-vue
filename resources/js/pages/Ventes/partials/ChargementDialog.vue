<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
    calculerEcart,
    classeEcart,
    erreursSaisie,
    formaterEcart,
    motifObligatoire,
    qualifierEcart,
} from '@/lib/saisieQuantites';
import { router } from '@inertiajs/vue3';
import { PackageCheck } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import Dropdown from 'primevue/dropdown';
import InputNumber from 'primevue/inputnumber';
import InputText from 'primevue/inputtext';
import { useToast } from 'primevue/usetoast';
import { ref, watch } from 'vue';

interface LigneProp {
    id: string;
    produit_nom: string | null;
    quantite_demandee: number;
    quantite_chargee: number | null;
    type_ecart: string | null;
    commentaire_ecart: string | null;
}

interface TypeEcartOption {
    value: string;
    label: string;
}

interface ChargementLigne {
    id: string;
    produit_nom: string;
    quantite_demandee: number;
    /** Vide à l'ouverture : la quantité est toujours saisie (ADR 0074). */
    quantite_chargee: number | null;
    type_ecart: string | null;
    commentaire_ecart: string;
}

const props = defineProps<{
    visible: boolean;
    commandeId: string;
    lignes: LigneProp[];
    typesEcart: TypeEcartOption[];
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
            chargementLignes.value = props.lignes.map((l) => ({
                id: l.id,
                produit_nom: l.produit_nom ?? '—',
                quantite_demandee: l.quantite_demandee,
                quantite_chargee: null,
                type_ecart: null,
                commentaire_ecart: '',
            }));
        }
    },
    { immediate: true },
);

function ecartChargement(idx: number): number | null {
    const l = chargementLignes.value[idx];
    return calculerEcart(l.quantite_chargee, l.quantite_demandee);
}

function onQuantiteChanged(idx: number): void {
    chargementLignes.value[idx].type_ecart = qualifierEcart(
        ecartChargement(idx),
    );
}

function submit(): void {
    if (processing.value) return;

    dialogErrors.value = erreursSaisie(
        chargementLignes.value.map((l, idx) => ({
            article: l.produit_nom,
            quantite: l.quantite_chargee,
            ecart: ecartChargement(idx),
            motif: l.commentaire_ecart,
        })),
    );
    if (dialogErrors.value.length) return;

    processing.value = true;

    router.post(
        `/backoffice/ventes/${props.commandeId}/statut/avancer`,
        {
            lignes: chargementLignes.value.map((l) => ({
                id: l.id,
                quantite_chargee: l.quantite_chargee,
                type_ecart: l.type_ecart,
                commentaire_ecart: l.commentaire_ecart.trim() || null,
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
        :style="{ width: 'min(1050px, 94vw)' }"
        :draggable="true"
        :resizable="false"
        @update:visible="emit('update:visible', $event)"
        @hide="dialogErrors = []"
    >
        <p class="mb-4 text-sm text-muted-foreground">
            Renseignez les quantités effectivement chargées (0 si rien n'a été
            chargé). Tout écart doit avoir un motif.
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
                <col style="width: 180px" />
                <!-- Type -->
                <col style="width: 220px" />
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
                            :use-grouping="false"
                            class="w-full"
                            input-class="w-full text-center"
                            @update:model-value="onQuantiteChanged(idx)"
                        />
                    </td>
                    <td
                        class="py-3 text-center font-semibold tabular-nums"
                        :class="classeEcart(ecartChargement(idx))"
                    >
                        {{ formaterEcart(ecartChargement(idx)) }}
                    </td>
                    <td class="px-2 py-3">
                        <Dropdown
                            v-model="chargementLignes[idx].type_ecart"
                            :options="typesEcart"
                            option-label="label"
                            option-value="value"
                            placeholder="—"
                            class="w-full"
                        />
                    </td>
                    <td class="px-2 py-3">
                        <InputText
                            v-model="chargementLignes[idx].commentaire_ecart"
                            :aria-label="`Motif : ${l.produit_nom}`"
                            :placeholder="
                                motifObligatoire(ecartChargement(idx))
                                    ? 'Motif (obligatoire)…'
                                    : 'Motif (optionnel)…'
                            "
                            :maxlength="500"
                            class="w-full"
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
