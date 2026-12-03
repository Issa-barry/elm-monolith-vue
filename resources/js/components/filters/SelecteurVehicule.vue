<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import Select from 'primevue/select';
import { computed, ref, watch } from 'vue';

/**
 * Filtre véhicule d'un tableau de bord (Stat-Carburant & Pneus) : un seul véhicule, ou « Tous les
 * véhicules ». Les choix viennent du serveur, qui refuse tout autre véhicule ; le choix recharge la
 * page avec `vehicule_id`, en conservant les autres filtres (période, agence, onglet).
 */
const props = defineProps<{
    /** Adresse de la page, rechargée avec le véhicule choisi. */
    url: string;
    vehicules: { value: string; label: string }[];
    /** Véhicule affiché ; null = tous les véhicules. */
    vehicule: string | null;
    /** Autres filtres de la page à conserver. */
    parametres?: Record<string, string>;
}>();

// Valeur de « Tous les véhicules », jamais envoyée au serveur (pas de `vehicule_id`).
const TOUS = 'tous';

const options = computed(() => [
    { value: TOUS, label: 'Tous les véhicules' },
    ...props.vehicules,
]);

const choix = ref(props.vehicule ?? TOUS);
const chargement = ref(false);
const erreur = ref<string | null>(null);

function onChoix(valeur: string | null): void {
    const vehicule = valeur ?? TOUS;
    if (vehicule === (props.vehicule ?? TOUS)) return;
    choix.value = vehicule;

    router.get(
        props.url,
        {
            ...props.parametres,
            ...(vehicule !== TOUS ? { vehicule_id: vehicule } : {}),
        },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => {
                chargement.value = true;
                erreur.value = null;
            },
            onFinish: () => (chargement.value = false),
            onError: (erreurs) => {
                erreur.value = erreurs.vehicule_id ?? 'Véhicule invalide.';
                choix.value = props.vehicule ?? TOUS;
            },
        },
    );
}

// Le véhicule actif est celui renvoyé par le serveur.
watch(
    () => props.vehicule,
    (vehicule) => (choix.value = vehicule ?? TOUS),
);
</script>

<template>
    <div
        class="flex max-w-full flex-col items-stretch gap-1.5 sm:items-end"
        data-testid="selecteur-vehicule"
    >
        <Select
            :model-value="choix"
            :options="options"
            option-label="label"
            option-value="value"
            filter
            filter-placeholder="Nom ou immatriculation"
            aria-label="Véhicule"
            :disabled="chargement"
            :loading="chargement"
            class="min-w-56 text-sm"
            data-testid="vehicule-choix"
            @update:model-value="onChoix"
        />
        <p
            v-if="erreur"
            role="alert"
            class="text-xs text-destructive"
            data-testid="vehicule-erreur"
        >
            {{ erreur }}
        </p>
    </div>
</template>
