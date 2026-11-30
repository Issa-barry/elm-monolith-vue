<script setup lang="ts">
import HeadingSmall from '@/components/HeadingSmall.vue';
import { Button } from '@/components/ui/button';
import { useFlashToast } from '@/composables/useFlashToast';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { CalendarClock, History, Loader2 } from 'lucide-vue-next';
import RadioButton from 'primevue/radiobutton';
import { computed } from 'vue';

/** Rythme de paie de l'organisation (ADR 0073) : mensuel, ou deux quinzaines fixes par mois. */
interface OptionRythme {
    value: string;
    label: string;
    description: string;
}

interface EntreeHistorique {
    rythme: string;
    rythme_label: string;
    applicable_du: string;
    defini_par: string | null;
    defini_le: string | null;
}

const props = defineProps<{
    rythme_actuel: string;
    rythme_applicable: string;
    applicable_du: string;
    applicable_du_libelle: string;
    options: OptionRythme[];
    historique: EntreeHistorique[];
    quinzaines_disponibles: boolean;
}>();

useFlashToast();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Paramètres', href: '/settings/profile' },
    { title: 'Rythme de paie', href: '/settings/paie' },
];

const form = useForm({ rythme: props.rythme_applicable });

const libelleActuel = computed(
    () =>
        props.options.find((o) => o.value === props.rythme_actuel)?.label ??
        props.rythme_actuel,
);

/** « Deux fois par mois » reste indisponible tant que la Comptabilité ne paie pas par quinzaine. */
function indisponible(option: OptionRythme): boolean {
    return (
        option.value === 'quinzaine' &&
        !props.quinzaines_disponibles &&
        props.rythme_applicable !== 'quinzaine'
    );
}

const inchange = computed(() => form.rythme === props.rythme_applicable);

function formatDate(iso: string): string {
    const [annee, mois, jour] = iso.split('-');
    return `${jour}/${mois}/${annee}`;
}

function enregistrer() {
    form.put('/settings/paie', { preserveScroll: true });
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head><title>Rythme de paie</title></Head>

        <SettingsLayout>
            <div class="space-y-6">
                <HeadingSmall
                    title="Rythme de paie"
                    description="Choisissez si les salaires sont préparés, transmis et payés une fois par mois ou deux fois par mois. Le rythme vaut pour tous les salariés de l'organisation."
                />

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <CalendarClock class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Rythme de paie
                        </h3>
                    </div>

                    <form
                        class="space-y-3 px-5 py-4"
                        @submit.prevent="enregistrer"
                    >
                        <p class="text-sm text-muted-foreground">
                            Rythme du mois en cours :
                            <span
                                class="font-medium text-foreground"
                                data-testid="rythme-actuel"
                                >{{ libelleActuel }}</span
                            >
                        </p>

                        <label
                            v-for="option in options"
                            :key="option.value"
                            class="flex items-start gap-3 rounded-lg border p-3 transition-colors"
                            :class="[
                                form.rythme === option.value
                                    ? 'border-primary bg-primary/5'
                                    : 'border-transparent hover:bg-muted/30',
                                indisponible(option)
                                    ? 'cursor-not-allowed opacity-60'
                                    : 'cursor-pointer',
                            ]"
                            :data-testid="`rythme-${option.value}`"
                        >
                            <RadioButton
                                :model-value="form.rythme"
                                :value="option.value"
                                :disabled="
                                    form.processing || indisponible(option)
                                "
                                class="mt-0.5"
                                @update:model-value="form.rythme = option.value"
                            />
                            <div>
                                <p class="text-sm font-medium text-foreground">
                                    {{ option.label }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ option.description }}
                                </p>
                                <p
                                    v-if="indisponible(option)"
                                    class="mt-1 text-xs text-amber-700 dark:text-amber-300"
                                >
                                    Pas encore disponible : la Comptabilité ne
                                    peut pas encore reprendre ni payer une paie
                                    par quinzaine.
                                </p>
                            </div>
                        </label>

                        <p class="text-xs text-muted-foreground">
                            Un changement s'applique à partir de
                            <span class="font-medium text-foreground">{{
                                applicable_du_libelle
                            }}</span>
                            (premier mois dont la paie n'est pas figée). Les
                            mois précédents gardent leur rythme et ne sont
                            jamais recalculés.
                        </p>

                        <p
                            v-if="form.errors.rythme"
                            class="text-xs text-destructive"
                        >
                            {{ form.errors.rythme }}
                        </p>

                        <div class="flex justify-end">
                            <Button
                                type="submit"
                                size="sm"
                                :disabled="form.processing || inchange"
                                data-testid="rythme-enregistrer"
                            >
                                <Loader2
                                    v-if="form.processing"
                                    class="mr-1.5 h-3.5 w-3.5 animate-spin"
                                />
                                Enregistrer
                            </Button>
                        </div>
                    </form>
                </div>

                <div
                    v-if="historique.length > 0"
                    class="overflow-hidden rounded-xl border bg-card"
                >
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <History class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Historique
                        </h3>
                    </div>
                    <ul class="divide-y">
                        <li
                            v-for="entree in historique"
                            :key="entree.applicable_du"
                            class="flex flex-wrap items-baseline justify-between gap-2 px-5 py-3"
                        >
                            <span class="text-sm text-foreground">
                                {{ entree.rythme_label }} à partir du
                                {{ formatDate(entree.applicable_du) }}
                            </span>
                            <span class="text-xs text-muted-foreground">
                                <template v-if="entree.defini_par"
                                    >{{ entree.defini_par }},
                                </template>
                                {{ entree.defini_le }}
                            </span>
                        </li>
                    </ul>
                </div>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
