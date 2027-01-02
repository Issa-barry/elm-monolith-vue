<script setup lang="ts">
/**
 * Organiser ou changer le transport d'un transfert jusqu'à l'expédition (ADR 0084, TRL-007). Blocage,
 * équipe et capacité du véhicule sont contrôlés par le serveur, dont le refus s'affiche ici.
 */
import { Button } from '@/components/ui/button';
import { useEffacerErreursALaSaisie } from '@/composables/useEffacerErreursALaSaisie';
import {
    manquesTransport,
    type OptionModeTransport,
    type TransportSaisi,
    type VehiculeTransfert,
} from '@/lib/transportTransfert';
import ChoixTransport from '@/pages/Logistique/partials/ChoixTransport.vue';
import { useForm } from '@inertiajs/vue3';
import Dialog from 'primevue/dialog';
import { useToast } from 'primevue/usetoast';
import { computed, watch } from 'vue';
import '../../../../css/logistique-mobile.css';

const props = defineProps<{
    visible: boolean;
    transfertId: string | number;
    transport: TransportSaisi;
    modes: OptionModeTransport[];
    vehicules: VehiculeTransfert[];
}>();

const emit = defineEmits<{ 'update:visible': [value: boolean] }>();

const toast = useToast();
const form = useForm<TransportSaisi>({ ...props.transport });
useEffacerErreursALaSaisie(form);

watch(
    () => props.visible,
    (ouvert) => {
        if (!ouvert) return;
        Object.assign(form, props.transport);
        form.clearErrors();
    },
);

const saisie = computed<TransportSaisi>({
    get: () => ({
        mode_transport: form.mode_transport,
        vehicule_id: form.vehicule_id,
        transporteur_nom: form.transporteur_nom,
        transporteur_telephone: form.transporteur_telephone,
        transport_reference: form.transport_reference,
    }),
    set: (valeur) => Object.assign(form, valeur),
});

const blocage = computed(
    () =>
        form.mode_transport === 'flotte' &&
        form.vehicule_id !== props.transport.vehicule_id &&
        !!props.vehicules.find((v) => v.id === form.vehicule_id)
            ?.blocage_surplus,
);
const manques = computed(() => manquesTransport(saisie.value, true));
const peutEnregistrer = computed(
    () => manques.value.length === 0 && !blocage.value && !form.processing,
);

/** Refus sans champ dans cette fenêtre (capacité, statut changé entre-temps). */
const erreursGenerales = computed(() => {
    const erreurs = form.errors as Record<string, string>;
    return ['lignes', 'statut'].map((c) => erreurs[c]).filter(Boolean);
});

function fermer(valeur: boolean) {
    if (!valeur && form.processing) return;
    emit('update:visible', valeur);
}

function enregistrer() {
    if (!peutEnregistrer.value) return;
    form.put(`/backoffice/logistique/${props.transfertId}/transport`, {
        preserveScroll: true,
        onSuccess: () => {
            emit('update:visible', false);
            toast.add({
                severity: 'success',
                summary: 'Transport mis à jour',
                life: 3000,
            });
        },
    });
}
</script>

<template>
    <Dialog
        class="logistique-dialog"
        :visible="visible"
        modal
        header="Transport du transfert"
        :style="{ width: 'min(640px, 94vw)' }"
        :draggable="false"
        :closable="!form.processing"
        :close-on-escape="!form.processing"
        data-testid="transport-dialog"
        @update:visible="fermer"
    >
        <p
            v-for="message in erreursGenerales"
            :key="message"
            class="mb-4 text-sm text-destructive"
            role="alert"
        >
            {{ message }}
        </p>

        <ChoixTransport
            v-model="saisie"
            :modes="modes"
            :vehicules="vehicules"
            :errors="form.errors"
            :disabled="form.processing"
            obligatoire
        />

        <template #footer>
            <span
                v-if="manques.length"
                class="mr-auto text-xs text-muted-foreground"
                data-testid="transport-manques"
                >À compléter : {{ manques.join(', ') }}</span
            >
            <Button
                variant="outline"
                size="sm"
                :disabled="form.processing"
                @click="fermer(false)"
                >Annuler</Button
            >
            <Button
                size="sm"
                :disabled="!peutEnregistrer"
                data-testid="transport-enregistrer"
                @click="enregistrer"
            >
                <span
                    v-if="form.processing"
                    class="mr-2 inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-white border-t-transparent"
                />
                {{ form.processing ? 'Enregistrement…' : 'Enregistrer' }}
            </Button>
        </template>
    </Dialog>
</template>
