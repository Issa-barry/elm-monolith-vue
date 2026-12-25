<script setup lang="ts">
import HeadingSmall from '@/components/HeadingSmall.vue';
import MontantInput from '@/components/MontantInput.vue';
import { Button } from '@/components/ui/button';
import { useEffacerErreursALaSaisie } from '@/composables/useEffacerErreursALaSaisie';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { formatGNF } from '@/lib/utils';
import { Head, useForm } from '@inertiajs/vue3';
import { Lock, Save } from 'lucide-vue-next';
import { useToast } from 'primevue/usetoast';
import { computed } from 'vue';

type Perimetre = 'toutes_agences' | 'son_agence' | 'agences_selectionnees';

interface RegleSortie {
    role_name: string;
    role_label: string;
    a_permission: boolean;
    /** Rôle protégé (super administrateur) : règle fixe, jamais modifiable (refus serveur). */
    verrouille: boolean;
    valide: boolean;
    perimetre: Perimetre;
    sites: string[];
    sans_limite: boolean;
    plafond: number | null;
}

const props = defineProps<{
    regles: RegleSortie[];
    sites: { id: string; nom: string }[];
}>();

const toast = useToast();

const form = useForm({
    regles: props.regles.map((r) => ({ ...r, sites: [...r.sites] })),
});

useEffacerErreursALaSaisie(form);

// Standards A14 : ce qui manque pour enregistrer, affiché près du bouton désactivé.
const aCompleter = computed(() =>
    form.regles.flatMap((r) => {
        if (!r.valide || r.verrouille) return [];
        const manques: string[] = [];
        if (r.perimetre === 'agences_selectionnees' && r.sites.length === 0)
            manques.push(`agences de « ${r.role_label} »`);
        if (!r.sans_limite && r.plafond === null)
            manques.push(`plafond de « ${r.role_label} » (ou Sans limite)`);
        if (!r.sans_limite && r.plafond !== null && r.plafond < 0)
            manques.push(`plafond positif pour « ${r.role_label} »`);
        return manques;
    }),
);

const PERIMETRES: { value: Perimetre; label: string }[] = [
    { value: 'son_agence', label: 'Ses agences (rattachement)' },
    { value: 'agences_selectionnees', label: 'Agences choisies' },
    { value: 'toutes_agences', label: 'Toutes les agences' },
];

// Ce que le rôle peut réellement faire, en une phrase (permission comprise).
function effet(r: RegleSortie): string {
    if (r.verrouille)
        return 'Règle fixe : valide toutes les sorties, dans toutes les agences, sans limite de montant, y compris ses propres demandes.';
    if (!r.valide) return 'Ne valide aucune sortie.';
    if (!r.a_permission)
        return 'Sans la permission « Valider les sorties » (écran Rôles), ce réglage n’a pas d’effet.';
    if (!r.sans_limite && r.plafond === null)
        return 'Aucun plafond : ne valide rien.';
    const montant = r.sans_limite
        ? 'sans limite de montant'
        : `jusqu’à ${formatGNF(r.plafond ?? 0)}`;
    const effet = `Valide ${montant}, ${portee(r)}, y compris ses propres demandes.`;
    // Hors de ses agences de rattachement, la sortie n'est visible qu'avec la vision 360° (ADR 0025).
    return r.perimetre === 'son_agence'
        ? effet
        : `${effet} Hors de ses agences de rattachement, il ne voit les sorties qu’avec le droit « consulter les données de toutes les agences ».`;
}

function portee(r: RegleSortie): string {
    if (r.perimetre === 'toutes_agences') return 'dans toutes les agences';
    if (r.perimetre === 'son_agence')
        return 'dans les agences de rattachement de chaque utilisateur';
    const n = r.sites.length;
    return `dans ${n} agence${n > 1 ? 's' : ''} choisie${n > 1 ? 's' : ''}`;
}

function erreur(index: number, champ: string): string | undefined {
    return (form.errors as Record<string, string>)[`regles.${index}.${champ}`];
}

function enregistrer() {
    form.put('/settings/sorties-stock/validation', {
        preserveScroll: true,
        onSuccess: () =>
            toast.add({
                severity: 'success',
                summary: 'Règles de validation enregistrées',
                life: 3000,
            }),
    });
}
</script>

<template>
    <Head title="Sorties de stock — validation" />

    <AppLayout>
        <SettingsLayout :wide="true">
            <div class="space-y-6">
                <HeadingSmall
                    title="Sorties de stock — qui valide"
                    description="Pour chaque rôle : s’il valide les demandes de sortie, pour quelles agences et jusqu’à quel montant. La permission « Valider les sorties » se donne dans l’écran Rôles et reste obligatoire. Le demandeur peut valider sa propre demande s’il remplit ces conditions."
                />

                <div class="overflow-x-auto rounded-xl border bg-card">
                    <table class="w-full min-w-[760px] text-sm">
                        <thead
                            class="border-b bg-muted/40 text-left text-xs text-muted-foreground"
                        >
                            <tr>
                                <th class="px-4 py-2 font-medium">Rôle</th>
                                <th class="px-4 py-2 font-medium">
                                    Agences couvertes
                                </th>
                                <th class="px-4 py-2 font-medium">
                                    Plafond par sortie
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="(r, index) in form.regles"
                                :key="r.role_name"
                                class="align-top"
                                :data-testid="`regle-${r.role_name}`"
                            >
                                <td class="w-72 px-4 py-3">
                                    <p
                                        v-if="r.verrouille"
                                        class="flex items-center gap-2 font-medium"
                                        data-testid="regle-verrouillee"
                                    >
                                        <Lock
                                            class="h-4 w-4 text-muted-foreground"
                                            aria-hidden="true"
                                        />
                                        {{ r.role_label }}
                                    </p>
                                    <label
                                        v-else
                                        class="flex items-center gap-2 font-medium"
                                    >
                                        <input
                                            v-model="r.valide"
                                            type="checkbox"
                                            class="h-4 w-4"
                                            :aria-label="`${r.role_label} valide les sorties`"
                                        />
                                        {{ r.role_label }}
                                    </label>
                                    <p
                                        class="mt-1 pl-6 text-xs"
                                        :class="
                                            r.valide &&
                                            !r.verrouille &&
                                            !r.a_permission
                                                ? 'text-amber-600 dark:text-amber-400'
                                                : 'text-muted-foreground'
                                        "
                                        data-testid="effet-regle"
                                    >
                                        {{ effet(r) }}
                                    </p>
                                </td>
                                <td class="px-4 py-3">
                                    <span v-if="r.verrouille"
                                        >Toutes les agences</span
                                    >
                                    <template v-else-if="r.valide">
                                        <select
                                            v-model="r.perimetre"
                                            class="h-9 w-full max-w-xs rounded-md border bg-background px-2 text-sm"
                                            :aria-label="`Agences couvertes — ${r.role_label}`"
                                        >
                                            <option
                                                v-for="p in PERIMETRES"
                                                :key="p.value"
                                                :value="p.value"
                                            >
                                                {{ p.label }}
                                            </option>
                                        </select>
                                        <fieldset
                                            v-if="
                                                r.perimetre ===
                                                'agences_selectionnees'
                                            "
                                            class="mt-2 flex flex-wrap gap-x-4 gap-y-1"
                                        >
                                            <legend class="sr-only">
                                                Agences de {{ r.role_label }}
                                            </legend>
                                            <label
                                                v-for="site in sites"
                                                :key="site.id"
                                                class="flex items-center gap-1.5 text-xs"
                                            >
                                                <input
                                                    v-model="r.sites"
                                                    type="checkbox"
                                                    :value="site.id"
                                                    class="h-3.5 w-3.5"
                                                />
                                                {{ site.nom }}
                                            </label>
                                        </fieldset>
                                        <p
                                            v-if="erreur(index, 'sites')"
                                            class="mt-1 text-xs text-destructive"
                                        >
                                            {{ erreur(index, 'sites') }}
                                        </p>
                                    </template>
                                    <span v-else class="text-muted-foreground"
                                        >—</span
                                    >
                                </td>
                                <td class="w-64 px-4 py-3">
                                    <span v-if="r.verrouille">Sans limite</span>
                                    <template v-else-if="r.valide">
                                        <label
                                            class="flex items-center gap-2 text-xs"
                                        >
                                            <input
                                                v-model="r.sans_limite"
                                                type="checkbox"
                                                class="h-3.5 w-3.5"
                                            />
                                            Sans limite
                                        </label>
                                        <div
                                            v-if="!r.sans_limite"
                                            class="mt-2 w-48"
                                        >
                                            <MontantInput
                                                v-model="r.plafond"
                                                unite="GNF"
                                                class="h-9 text-right"
                                                :aria-label="`Plafond — ${r.role_label}`"
                                                data-testid="plafond-regle"
                                            />
                                        </div>
                                        <p
                                            v-if="erreur(index, 'plafond')"
                                            class="mt-1 text-xs text-destructive"
                                        >
                                            {{ erreur(index, 'plafond') }}
                                        </p>
                                    </template>
                                    <span v-else class="text-muted-foreground"
                                        >—</span
                                    >
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="flex items-center justify-end gap-3">
                    <p
                        v-if="aCompleter.length > 0"
                        class="text-xs text-muted-foreground"
                        data-testid="regles-a-completer"
                    >
                        À compléter pour enregistrer :
                        {{ aCompleter.join(', ') }}.
                    </p>
                    <Button
                        :disabled="form.processing || aCompleter.length > 0"
                        data-testid="enregistrer-regles"
                        @click="enregistrer"
                    >
                        <span
                            v-if="form.processing"
                            class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                        />
                        <Save v-else class="mr-2 h-4 w-4" />
                        Enregistrer
                    </Button>
                </div>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
