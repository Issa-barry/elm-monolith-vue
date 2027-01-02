<script setup lang="ts">
/**
 * Moyen de transport d'un transfert (ADR 0084, TRL-007 à TRL-009) : véhicule de la flotte, ou autre
 * moyen avec le nom du transporteur. Partagé par la demande et par la fenêtre « Transport ».
 */
import AlerteSurplusVehicule from '@/components/stock/AlerteSurplusVehicule.vue';
import { Label } from '@/components/ui/label';
import {
    type ModeTransport,
    type OptionModeTransport,
    type TransportSaisi,
    type VehiculeTransfert,
} from '@/lib/transportTransfert';
import AutoComplete from 'primevue/autocomplete';
import InputText from 'primevue/inputtext';
import RadioButton from 'primevue/radiobutton';
import { computed, ref, watch } from 'vue';

const props = withDefaults(
    defineProps<{
        modelValue: TransportSaisi;
        modes: OptionModeTransport[];
        vehicules: VehiculeTransfert[];
        errors?: Partial<Record<string, string>>;
        /** Faux à la demande : le transport peut se choisir plus tard. */
        obligatoire?: boolean;
        disabled?: boolean;
    }>(),
    { errors: () => ({}), obligatoire: false, disabled: false },
);

const emit = defineEmits<{
    'update:modelValue': [TransportSaisi];
    'vehicule-choisi': [VehiculeTransfert];
}>();

const choix = computed<{ value: ModeTransport | null; label: string }[]>(() => [
    ...props.modes,
    ...(props.obligatoire
        ? []
        : [{ value: null, label: 'À définir plus tard' }]),
]);

const vehicule = computed(
    () =>
        props.vehicules.find((v) => v.id === props.modelValue.vehicule_id) ??
        null,
);

// Texte en cours de frappe : le véhicule n'est retenu qu'une fois choisi dans la liste.
const saisieVehicule = ref<VehiculeTransfert | string | null>(vehicule.value);
watch(vehicule, (v) => (saisieVehicule.value = v));

const suggestions = ref<VehiculeTransfert[]>([]);

function modifier(patch: Partial<TransportSaisi>) {
    emit('update:modelValue', { ...props.modelValue, ...patch });
}

function chercher(event: { query: string }) {
    const q = event.query.toLowerCase().trim();
    suggestions.value = props.vehicules.filter(
        (v) =>
            q === '' ||
            v.nom_vehicule.toLowerCase().includes(q) ||
            v.immatriculation.toLowerCase().includes(q),
    );
}

function choisirVehicule(v: VehiculeTransfert) {
    modifier({ vehicule_id: v.id });
    emit('vehicule-choisi', v);
}

const libelleVehicule = (v: VehiculeTransfert | string): string =>
    typeof v === 'string' ? v : `${v.nom_vehicule} — ${v.immatriculation}`;

function details(v: VehiculeTransfert): string {
    return [
        v.immatriculation,
        v.capacites
            .map((c) => `${c.categorie_nom} ${c.capacite_max}`)
            .join(', '),
        v.equipe_nom ?? '',
    ]
        .filter((t) => t !== '')
        .join(' · ');
}
</script>

<template>
    <div class="space-y-4">
        <fieldset
            role="radiogroup"
            aria-labelledby="mode-transport-libelle"
            :aria-required="obligatoire || undefined"
            data-testid="mode-transport"
        >
            <legend
                id="mode-transport-libelle"
                class="mb-1.5 text-sm font-medium"
            >
                <Label as="span" :required="obligatoire"
                    >Moyen de transport</Label
                >
            </legend>
            <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:gap-5">
                <label
                    v-for="c in choix"
                    :key="c.value ?? 'plus-tard'"
                    class="flex cursor-pointer items-center gap-2 text-sm"
                >
                    <RadioButton
                        name="mode_transport"
                        :model-value="modelValue.mode_transport"
                        :value="c.value"
                        :disabled="disabled"
                        :data-testid="`mode-${c.value ?? 'plus-tard'}`"
                        @update:model-value="
                            modifier({ mode_transport: c.value })
                        "
                    />
                    {{ c.label }}
                </label>
            </div>
            <p
                v-if="errors.mode_transport"
                class="mt-1 text-xs text-destructive"
            >
                {{ errors.mode_transport }}
            </p>
            <p
                v-if="modelValue.mode_transport === null && !obligatoire"
                class="mt-1 text-xs text-muted-foreground"
            >
                Le transport devra être choisi avant de démarrer le chargement.
            </p>
        </fieldset>

        <div v-if="modelValue.mode_transport === 'flotte'">
            <div data-testid="vehicule-field">
                <Label for="transport-vehicule" class="mb-1.5" required
                    >Véhicule</Label
                >
                <AutoComplete
                    v-model="saisieVehicule"
                    input-id="transport-vehicule"
                    :suggestions="suggestions"
                    :option-label="libelleVehicule"
                    placeholder="Nom, immatriculation…"
                    class="w-full"
                    input-class="w-full"
                    dropdown
                    force-selection
                    append-to="self"
                    :disabled="disabled"
                    :invalid="!!errors.vehicule_id"
                    :pt="{ pcInputText: { root: { 'aria-required': 'true' } } }"
                    @complete="chercher"
                    @item-select="(e) => choisirVehicule(e.value)"
                    @clear="modifier({ vehicule_id: null })"
                >
                    <template #option="{ option }">
                        <div class="py-0.5">
                            <div class="leading-tight font-medium">
                                {{ option.nom_vehicule }}
                            </div>
                            <div class="mt-0.5 text-xs text-muted-foreground">
                                {{ details(option) }}
                            </div>
                        </div>
                    </template>
                    <template #empty>
                        <span class="text-sm text-muted-foreground"
                            >Aucun véhicule trouvé.</span
                        >
                    </template>
                </AutoComplete>
            </div>
            <p v-if="errors.vehicule_id" class="mt-1 text-xs text-destructive">
                {{ errors.vehicule_id }}
            </p>
            <AlerteSurplusVehicule :message="vehicule?.blocage_surplus" />
        </div>

        <div
            v-else-if="modelValue.mode_transport === 'autre'"
            class="grid gap-4 sm:grid-cols-3"
            data-testid="transporteur-fields"
        >
            <div>
                <Label for="transporteur-nom" class="mb-1.5" required
                    >Transporteur ou porteur</Label
                >
                <InputText
                    id="transporteur-nom"
                    :model-value="modelValue.transporteur_nom"
                    required
                    maxlength="150"
                    class="w-full"
                    :disabled="disabled"
                    :invalid="!!errors.transporteur_nom"
                    @update:model-value="
                        modifier({ transporteur_nom: $event ?? '' })
                    "
                />
                <p
                    v-if="errors.transporteur_nom"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ errors.transporteur_nom }}
                </p>
            </div>
            <div>
                <Label for="transporteur-telephone" class="mb-1.5"
                    >Téléphone</Label
                >
                <InputText
                    id="transporteur-telephone"
                    :model-value="modelValue.transporteur_telephone"
                    type="tel"
                    maxlength="30"
                    class="w-full"
                    :disabled="disabled"
                    :invalid="!!errors.transporteur_telephone"
                    @update:model-value="
                        modifier({ transporteur_telephone: $event ?? '' })
                    "
                />
                <p
                    v-if="errors.transporteur_telephone"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ errors.transporteur_telephone }}
                </p>
            </div>
            <div>
                <Label for="transport-reference" class="mb-1.5"
                    >Référence</Label
                >
                <InputText
                    id="transport-reference"
                    :model-value="modelValue.transport_reference"
                    maxlength="100"
                    class="w-full"
                    :disabled="disabled"
                    :invalid="!!errors.transport_reference"
                    @update:model-value="
                        modifier({ transport_reference: $event ?? '' })
                    "
                />
                <p
                    v-if="errors.transport_reference"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ errors.transport_reference }}
                </p>
            </div>
            <p class="text-xs text-muted-foreground sm:col-span-3">
                Aucune commission n'est versée pour un transport hors flotte.
            </p>
        </div>
    </div>
</template>
