<script setup lang="ts">
import MontantInput from '@/components/MontantInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useEffacerErreursALaSaisie } from '@/composables/useEffacerErreursALaSaisie';
import { formatGNF } from '@/lib/utils';
import { useForm } from '@inertiajs/vue3';
import { Loader2 } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import { computed } from 'vue';
import './stock-dialog.css';

export interface EtatQuantitesVariante {
    sites: { site_id: string; site_nom: string | null; quantite: number }[];
    quantite_sites: number;
    quantite_transit: number;
    quantite: number;
}

const props = defineProps<{
    visible: boolean;
    produitId: string;
    produitNom: string;
    varianteId: string;
    varianteLibelle: string;
    /** Quantités constatées par le serveur, renvoyées pour être recomptées sous verrou. */
    etat: EtatQuantitesVariante;
}>();

const emit = defineEmits<{
    (e: 'update:visible', val: boolean): void;
}>();

const localVisible = computed({
    get: () => props.visible,
    set: (val) => emit('update:visible', val),
});

const form = useForm({
    cump: null as number | null,
    motif: '',
    justificatif: '',
    quantite_attendue: 0,
});

useEffacerErreursALaSaisie(form);

const cumpSaisi = computed(() => form.cump ?? 0);
const negatif = computed(() => props.etat.quantite < 0);
/** Champs obligatoires encore à renseigner, affichés à côté du bouton désactivé. */
const aCompleter = computed(() => {
    const manquants: string[] = [];
    if (cumpSaisi.value <= 0) manquants.push('coût unitaire');
    if (form.motif.trim() === '') manquants.push('motif');
    return manquants;
});
const formValide = computed(
    () => !negatif.value && aCompleter.value.length === 0,
);
/** Refus du serveur hors champ : quantités changées, variante déjà ouverte. */
const erreurServeur = computed(() => {
    const erreurs = form.errors as Record<string, string | undefined>;
    return erreurs.quantite_attendue ?? erreurs.variante_id ?? null;
});
const valeurApercu = computed(() =>
    formValide.value ? props.etat.quantite * cumpSaisi.value : null,
);

function close() {
    localVisible.value = false;
}

function submit() {
    if (form.processing || !formValide.value) return;

    form.quantite_attendue = props.etat.quantite;
    form.post(
        `/backoffice/produits/${props.produitId}/variantes/${props.varianteId}/ouvrir-valorisation`,
        {
            preserveScroll: true,
            onSuccess: () => close(),
        },
    );
}
</script>

<template>
    <Dialog
        v-model:visible="localVisible"
        modal
        header="Ouvrir la valorisation"
        class="stock-dialog"
        :style="{ '--stock-dialog-width': '34rem' }"
        :pt="{ pcCloseButton: { root: { 'aria-label': 'Fermer' } } }"
        :draggable="false"
        :closable="!form.processing"
        @hide="
            form.reset();
            form.clearErrors();
        "
    >
        <p class="text-sm text-muted-foreground">
            {{ produitNom }}
            <span v-if="varianteLibelle"> — {{ varianteLibelle }}</span>
        </p>
        <p class="mt-2 text-sm">
            Le coût unitaire déclaré valorise la quantité constatée ci-dessous.
            Aucune quantité de stock n'est modifiée. Un écart de comptage se
            corrige d'abord par un ajustement de stock.
        </p>

        <div
            class="mt-4 overflow-hidden rounded-xl border border-border/60"
            data-testid="valorisation-quantites"
        >
            <table class="w-full text-sm">
                <caption class="sr-only">
                    Quantités constatées par emplacement
                </caption>
                <thead class="sr-only">
                    <tr>
                        <th scope="col">Emplacement</th>
                        <th scope="col">Quantité</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border/50">
                    <tr v-for="s in etat.sites" :key="s.site_id">
                        <th scope="row" class="px-4 py-2 text-left font-normal">
                            {{ s.site_nom ?? '—' }}
                        </th>
                        <td class="px-4 py-2 text-right tabular-nums">
                            {{ s.quantite }}
                        </td>
                    </tr>
                    <tr>
                        <th scope="row" class="px-4 py-2 text-left font-normal">
                            En transit
                        </th>
                        <td class="px-4 py-2 text-right tabular-nums">
                            {{ etat.quantite_transit }}
                        </td>
                    </tr>
                    <tr class="bg-muted/30 font-semibold">
                        <th scope="row" class="px-4 py-2 text-left">
                            Quantité valorisée
                        </th>
                        <td
                            class="px-4 py-2 text-right tabular-nums"
                            data-testid="valorisation-quantite-totale"
                        >
                            {{ etat.quantite }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p
            v-if="negatif"
            class="mt-3 text-sm text-destructive"
            data-testid="valorisation-negatif"
        >
            Le stock de l'organisation est négatif : régularisez-le par un
            ajustement de stock avant d'ouvrir la valorisation.
        </p>

        <div class="mt-4 space-y-4">
            <div class="space-y-1.5">
                <Label for="valorisation-cump" required>Coût unitaire</Label>
                <MontantInput
                    id="valorisation-cump"
                    v-model="form.cump"
                    unite="GNF"
                    placeholder="Ex. : 200 000"
                    required
                    :invalid="!!form.errors.cump"
                />
                <p v-if="form.errors.cump" class="text-xs text-destructive">
                    {{ form.errors.cump }}
                </p>
            </div>
            <div class="space-y-1.5">
                <Label for="valorisation-justificatif">Justificatif</Label>
                <InputText
                    id="valorisation-justificatif"
                    v-model="form.justificatif"
                    placeholder="Ex. : facture du fournisseur n° …"
                    maxlength="255"
                    class="w-full"
                    :class="form.errors.justificatif ? 'p-invalid' : ''"
                />
                <p
                    v-if="form.errors.justificatif"
                    class="text-xs text-destructive"
                >
                    {{ form.errors.justificatif }}
                </p>
            </div>
            <div class="space-y-1.5">
                <Label for="valorisation-motif" required>Motif</Label>
                <Textarea
                    id="valorisation-motif"
                    v-model="form.motif"
                    rows="2"
                    maxlength="500"
                    required
                    class="w-full"
                    :class="form.errors.motif ? 'p-invalid' : ''"
                />
                <p v-if="form.errors.motif" class="text-xs text-destructive">
                    {{ form.errors.motif }}
                </p>
            </div>
            <p
                v-if="erreurServeur"
                class="text-sm text-destructive"
                data-testid="valorisation-erreur"
            >
                {{ erreurServeur }}
            </p>
            <div
                v-if="valeurApercu !== null"
                class="flex items-center justify-between rounded-lg border px-4 py-2.5 text-sm"
                data-testid="valorisation-apercu"
            >
                <span>Valeur du stock à l'ouverture</span>
                <span class="font-semibold tabular-nums">{{
                    formatGNF(valeurApercu)
                }}</span>
            </div>
        </div>

        <template #footer>
            <div class="flex w-full flex-wrap justify-end gap-2">
                <p
                    v-if="!negatif && aCompleter.length > 0"
                    class="w-full text-right text-xs text-muted-foreground"
                    data-testid="valorisation-a-completer"
                >
                    À compléter : {{ aCompleter.join(', ') }}.
                </p>
                <Button
                    variant="outline"
                    class="flex-1 sm:flex-none"
                    :disabled="form.processing"
                    @click="close"
                    >Annuler</Button
                >
                <Button
                    data-testid="valorisation-submit"
                    class="flex-[2] sm:flex-none"
                    :disabled="form.processing || !formValide"
                    @click="submit"
                >
                    <Loader2
                        v-if="form.processing"
                        class="mr-1.5 h-4 w-4 animate-spin"
                    />
                    Ouvrir la valorisation
                </Button>
            </div>
        </template>
    </Dialog>
</template>
