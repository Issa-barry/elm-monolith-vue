<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Layers,
    TrendingDown,
    TrendingUp,
} from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import InputNumber from 'primevue/inputnumber';
import InputText from 'primevue/inputtext';
import { computed, watch } from 'vue';

interface Variante {
    id: string;
    libelle: string;
    sku: string | null;
    code_barres: string | null;
    prix_usine: number | null;
    prix_usine_tricycle: number | null;
    prix_vente: number | null;
    prix_achat: number | null;
    cout: number | null;
    poids_kg?: number | null;
    volume_m3?: number | null;
    is_active: boolean;
    media_id?: string | null;
    image_url?: string | null;
}

interface MediaOption {
    id: string;
    thumb_url: string | null;
    url: string;
}

const props = withDefaults(
    defineProps<{
        visible: boolean;
        produitId: string;
        variante: Variante | null;
        /** Le type du produit exige-t-il un prix usine ? (cf. ProduitType.prix_usine_requis) */
        prixUsineRequis: boolean;
        /** Applicabilité (visibilité, pas obligation) de prix_achat/prix_vente pour ce type —
         * cf. ProduitType.achetable/vendable, même règle que ProduitForm.vue. */
        prixAchatApplicable?: boolean;
        prixVenteApplicable?: boolean;
        /** Galerie du produit — absente si l'appelant ne gère pas encore les médias. */
        medias?: MediaOption[];
    }>(),
    { medias: () => [], prixAchatApplicable: true, prixVenteApplicable: true },
);

const emit = defineEmits<{
    'update:visible': [boolean];
}>();

const localVisible = computed({
    get: () => props.visible,
    set: (val: boolean) => emit('update:visible', val),
});

const form = useForm({
    code_barres: null as string | null,
    prix_usine: null as number | null,
    prix_usine_tricycle: null as number | null,
    prix_vente: null as number | null,
    prix_achat: null as number | null,
    cout: null as number | null,
    poids_kg: null as number | null,
    volume_m3: null as number | null,
    is_active: true,
    media_id: null as string | null,
});

// La modale reste montée (v-if géré par le parent au moment de l'ouverture) : resynchroniser
// le form à chaque changement de variante ciblée plutôt qu'une seule fois au montage.
watch(
    () => props.variante,
    (v) => {
        if (!v) return;
        form.code_barres = v.code_barres;
        form.prix_usine = v.prix_usine;
        form.prix_usine_tricycle = v.prix_usine_tricycle;
        form.prix_vente = v.prix_vente;
        form.prix_achat = v.prix_achat;
        form.cout = v.cout;
        form.poids_kg = v.poids_kg ?? null;
        form.volume_m3 = v.volume_m3 ?? null;
        form.is_active = v.is_active;
        form.media_id = v.media_id ?? null;
    },
    { immediate: true },
);

// ── Résumé de rentabilité + blocage bouton (même règle que ProduitForm.vue) ─────────────────
const SEUIL_MARGE_FAIBLE_PCT = 10;

function formatMontant(val: number): string {
    return new Intl.NumberFormat('fr-FR').format(Math.round(val));
}

const beneficeEstime = computed(() => {
    if (form.prix_vente === null || form.cout === null) return null;
    return form.prix_vente - form.cout;
});
const margeEstimeePct = computed(() => {
    if (beneficeEstime.value === null || !form.prix_vente) return null;
    return (beneficeEstime.value / form.prix_vente) * 100;
});
type EtatRentabilite = 'perte' | 'faible' | 'saine';
const etatRentabilite = computed<EtatRentabilite | null>(() => {
    if (margeEstimeePct.value === null) return null;
    if (margeEstimeePct.value <= 0) return 'perte';
    if (margeEstimeePct.value < SEUIL_MARGE_FAIBLE_PCT) return 'faible';
    return 'saine';
});

const margeCommissionAutresVehicules = computed(() => {
    if (
        !props.prixUsineRequis ||
        form.prix_vente === null ||
        form.prix_usine === null
    )
        return null;
    return form.prix_vente - form.prix_usine;
});
const margeCommissionTricycle = computed(() => {
    if (
        !props.prixUsineRequis ||
        form.prix_vente === null ||
        form.prix_usine_tricycle === null
    )
        return null;
    return form.prix_vente - form.prix_usine_tricycle;
});

const margeUsineBloquante = computed(() => {
    if (!props.prixUsineRequis || form.prix_vente === null) return false;
    const depasseAutresVehicules =
        form.prix_usine !== null && form.prix_vente <= form.prix_usine;
    const depasseTricycle =
        form.prix_usine_tricycle !== null &&
        form.prix_vente <= form.prix_usine_tricycle;

    return depasseAutresVehicules || depasseTricycle;
});

const champsObligatoiresManquants = computed(() => {
    if (!props.prixUsineRequis) return false;

    return form.prix_usine === null || form.prix_usine_tricycle === null;
});

const canSubmit = computed(
    () => !champsObligatoiresManquants.value && !margeUsineBloquante.value,
);

function close() {
    localVisible.value = false;
    form.clearErrors();
}

function submit() {
    if (!props.variante) return;
    form.put(
        `/backoffice/produits/${props.produitId}/variantes/${props.variante.id}`,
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
        header="Modifier la variante"
        :style="{ width: '32rem' }"
        :draggable="false"
        @hide="form.clearErrors()"
    >
        <div
            v-if="variante"
            class="mb-5 flex items-center gap-3 rounded-lg bg-muted/50 px-4 py-3"
        >
            <Layers class="h-5 w-5 shrink-0 text-muted-foreground" />
            <div class="min-w-0">
                <p class="truncate text-sm font-semibold">
                    {{ variante.libelle || 'Variante par défaut' }}
                </p>
                <p
                    v-if="variante.sku"
                    class="font-mono text-xs text-muted-foreground"
                >
                    {{ variante.sku }}
                </p>
            </div>
        </div>

        <div class="space-y-4">
            <div v-if="medias.length > 0" class="space-y-1.5">
                <Label class="block">Image de la variante</Label>
                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        title="Utiliser l'image principale du produit"
                        class="flex h-14 w-14 items-center justify-center rounded-md border-2 text-[10px] text-muted-foreground"
                        :class="
                            form.media_id === null
                                ? 'border-primary bg-primary/5'
                                : 'border-dashed'
                        "
                        @click="form.media_id = null"
                    >
                        Défaut
                    </button>
                    <button
                        v-for="m in medias"
                        :key="m.id"
                        type="button"
                        class="h-14 w-14 overflow-hidden rounded-md border-2"
                        :class="
                            form.media_id === m.id
                                ? 'border-primary'
                                : 'border-transparent'
                        "
                        @click="form.media_id = m.id"
                    >
                        <img
                            :src="m.thumb_url ?? m.url"
                            class="h-full w-full object-cover"
                            alt=""
                        />
                    </button>
                </div>
            </div>

            <!--
                Grille fluide auto-fit (cf. ProduitForm.vue, même règle) : le nombre de
                colonnes n'est jamais codé en dur, le navigateur répartit les champs selon la
                largeur réellement disponible dans la modale. Coût de revient reste en dernier
                simplement parce qu'il est le dernier du DOM.
            -->
            <div
                class="grid grid-cols-[repeat(auto-fit,minmax(11rem,1fr))] gap-4"
            >
                <div v-if="prixUsineRequis" class="space-y-1.5">
                    <Label class="block"
                        >Prix usine — Tous véhicules
                        <span class="text-destructive">*</span></Label
                    >
                    <InputNumber
                        v-model="form.prix_usine"
                        :min="0"
                        :use-grouping="true"
                        locale="fr-GN"
                        class="w-full"
                        input-class="w-full"
                        :class="form.errors.prix_usine ? 'p-invalid' : ''"
                    />
                    <p
                        v-if="form.errors.prix_usine"
                        class="text-xs text-destructive"
                    >
                        {{ form.errors.prix_usine }}
                    </p>
                </div>

                <div v-if="prixUsineRequis" class="space-y-1.5">
                    <Label class="block"
                        >Prix usine — Tricycle
                        <span class="text-destructive">*</span></Label
                    >
                    <InputNumber
                        v-model="form.prix_usine_tricycle"
                        :min="0"
                        :use-grouping="true"
                        locale="fr-GN"
                        class="w-full"
                        input-class="w-full"
                        :class="
                            form.errors.prix_usine_tricycle ? 'p-invalid' : ''
                        "
                    />
                    <p
                        v-if="form.errors.prix_usine_tricycle"
                        class="text-xs text-destructive"
                    >
                        {{ form.errors.prix_usine_tricycle }}
                    </p>
                </div>

                <div v-if="prixVenteApplicable" class="space-y-1.5">
                    <Label class="block">Prix vente</Label>
                    <InputNumber
                        v-model="form.prix_vente"
                        :min="0"
                        :use-grouping="true"
                        locale="fr-GN"
                        class="w-full"
                        input-class="w-full"
                        :class="form.errors.prix_vente ? 'p-invalid' : ''"
                    />
                    <p
                        v-if="form.errors.prix_vente"
                        class="text-xs text-destructive"
                    >
                        {{ form.errors.prix_vente }}
                    </p>
                </div>

                <div v-if="prixAchatApplicable" class="space-y-1.5">
                    <Label class="block">Prix achat</Label>
                    <InputNumber
                        v-model="form.prix_achat"
                        :min="0"
                        :use-grouping="true"
                        locale="fr-GN"
                        class="w-full"
                        input-class="w-full"
                        :class="form.errors.prix_achat ? 'p-invalid' : ''"
                    />
                    <p
                        v-if="form.errors.prix_achat"
                        class="text-xs text-destructive"
                    >
                        {{ form.errors.prix_achat }}
                    </p>
                </div>

                <div class="space-y-1.5">
                    <Label class="block">Coût de revient</Label>
                    <InputNumber
                        v-model="form.cout"
                        :min="0"
                        :use-grouping="true"
                        locale="fr-GN"
                        class="w-full"
                        input-class="w-full"
                    />
                </div>

                <!-- Mesures par unité de stock, emballage compris (ADR 0084, TRL-013) -->
                <div>
                    <Label for="variante-poids" class="mb-1.5"
                        >Poids unitaire, emballage compris (kg)</Label
                    >
                    <InputNumber
                        input-id="variante-poids"
                        v-model="form.poids_kg"
                        :min="0"
                        :max="999999"
                        :max-fraction-digits="3"
                        locale="fr-FR"
                        class="w-full"
                        input-class="w-full"
                        :invalid="!!form.errors.poids_kg"
                    />
                    <p
                        v-if="form.errors.poids_kg"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ form.errors.poids_kg }}
                    </p>
                </div>
                <div>
                    <Label for="variante-volume" class="mb-1.5"
                        >Volume unitaire, emballage compris (m³)</Label
                    >
                    <InputNumber
                        input-id="variante-volume"
                        v-model="form.volume_m3"
                        :min="0"
                        :max="9999"
                        :max-fraction-digits="5"
                        locale="fr-FR"
                        class="w-full"
                        input-class="w-full"
                        :invalid="!!form.errors.volume_m3"
                    />
                    <p
                        v-if="form.errors.volume_m3"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ form.errors.volume_m3 }}
                    </p>
                </div>
            </div>

            <!-- Résumé de rentabilité — même règle/même bloc que ProduitForm.vue -->
            <div
                v-if="
                    etatRentabilite !== null ||
                    margeCommissionAutresVehicules !== null ||
                    margeCommissionTricycle !== null
                "
                class="space-y-1.5 border-t pt-3 text-xs"
            >
                <div
                    v-if="etatRentabilite !== null"
                    class="flex items-center gap-1.5 font-medium"
                    :class="{
                        'text-destructive': etatRentabilite === 'perte',
                        'text-amber-600': etatRentabilite === 'faible',
                        'text-emerald-600': etatRentabilite === 'saine',
                    }"
                >
                    <TrendingDown
                        v-if="etatRentabilite === 'perte'"
                        class="h-3.5 w-3.5 shrink-0"
                    />
                    <AlertTriangle
                        v-else-if="etatRentabilite === 'faible'"
                        class="h-3.5 w-3.5 shrink-0"
                    />
                    <TrendingUp v-else class="h-3.5 w-3.5 shrink-0" />

                    <span v-if="etatRentabilite === 'perte'">
                        Perte estimée :
                        {{ formatMontant(Math.abs(beneficeEstime!)) }} GNF /
                        unité
                    </span>
                    <span v-else-if="etatRentabilite === 'faible'">
                        Marge faible : {{ formatMontant(beneficeEstime!) }} GNF
                        ({{ Math.round(margeEstimeePct!) }} %)
                    </span>
                    <span v-else>
                        Bénéfice estimé : +{{
                            formatMontant(beneficeEstime!)
                        }}
                        GNF / unité — Marge {{ Math.round(margeEstimeePct!) }}
                        %
                    </span>
                </div>

                <div
                    v-if="
                        margeCommissionAutresVehicules !== null ||
                        margeCommissionTricycle !== null
                    "
                    class="flex flex-wrap gap-x-3 gap-y-1 text-muted-foreground"
                >
                    <span>Marge commission —</span>
                    <span v-if="margeCommissionAutresVehicules !== null">
                        Autres véhicules :
                        {{ formatMontant(margeCommissionAutresVehicules) }}
                        GNF
                    </span>
                    <span v-if="margeCommissionTricycle !== null">
                        Tricycle :
                        {{ formatMontant(margeCommissionTricycle) }} GNF
                    </span>
                </div>
            </div>

            <div class="space-y-1.5">
                <Label class="block">Code-barres</Label>
                <InputText
                    v-model="form.code_barres"
                    class="w-full font-mono"
                    :class="form.errors.code_barres ? 'p-invalid' : ''"
                />
            </div>

            <div class="flex items-center gap-3">
                <Checkbox id="variante-active" v-model="form.is_active" />
                <div>
                    <Label
                        for="variante-active"
                        class="cursor-pointer font-medium"
                        >Variante active</Label
                    >
                    <p class="text-xs text-muted-foreground">
                        Une variante inactive n'est plus proposée à la vente
                    </p>
                </div>
            </div>
        </div>

        <template #footer>
            <div class="flex justify-end gap-2">
                <Button variant="outline" @click="close">Annuler</Button>
                <Button
                    :disabled="form.processing || !canSubmit"
                    @click="submit"
                >
                    Enregistrer
                </Button>
            </div>
        </template>
    </Dialog>
</template>
