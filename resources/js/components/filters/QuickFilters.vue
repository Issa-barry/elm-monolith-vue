<script setup lang="ts">
/**
 * Barre rapide placée en tête du tableau d'une page de liste (recherche + filtres fréquents).
 * Elle complète le panneau de DataFilters (mode `trigger-only` + `quick-bar`) : mêmes champs
 * `inline`, même URL, même serveur. Chaque saisie repart des filtres déjà appliqués renvoyés par
 * le serveur et ne remplace que son propre critère : les filtres du panneau sont conservés.
 * Champs texte (saisie différée) ou listes `select` / `multi-select` (appliquées au choix).
 */
import type { FilterField } from '@/components/filters/DataFilters.vue';
import FilterMultiSelect from '@/components/filters/FilterMultiSelect.vue';
import { router } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { Search, X } from 'lucide-vue-next';
import { computed, reactive, watch } from 'vue';

const props = withDefaults(
    defineProps<{
        url: string;
        /** Champs texte de la barre (les champs `inline` du panneau). */
        fields: FilterField[];
        /** Filtres effectivement appliqués, tels que renvoyés par le serveur. */
        values: Record<string, unknown>;
        /** Champ affiché en premier, en recherche avec loupe. */
        searchKey?: string;
        baseParams?: Record<string, string | string[]>;
        /** Comme DataFilters : un choix explicite (`all=1`) ne réapplique pas la vue par défaut. */
        savedFilterScope?: string;
        debounce?: number;
    }>(),
    {
        searchKey: undefined,
        baseParams: () => ({}),
        savedFilterScope: undefined,
        debounce: 400,
    },
);

const searchField = computed(() =>
    props.fields.find((f) => f.key === props.searchKey),
);
const otherFields = computed(() =>
    props.fields.filter((f) => f.key !== props.searchKey),
);
const quickKeys = computed(() => props.fields.map((f) => f.key));
// Grille mobile/tablette : une colonne plus large pour un libellé plus long (« N° commande »).
// Une liste compte en plus la place de sa flèche.
const gridColumns = computed(() =>
    otherFields.value
        .map((f) => {
            const largeur =
                f.label.length +
                (f.type === 'select' || f.type === 'multi-select' ? 5 : 0);
            return `minmax(0, ${Math.max(1, largeur / 8)}fr)`;
        })
        .join(' '),
);

type Valeur = string | string[];

function estListe(field: FilterField | undefined): boolean {
    return field?.type === 'select' || field?.type === 'multi-select';
}

const champsParCle = computed(
    () => new Map(props.fields.map((f) => [f.key, f])),
);

function applied(key: string): Valeur {
    const value = props.values[key];
    if (estListe(champsParCle.value.get(key))) {
        if (Array.isArray(value)) return value.map(String).filter(Boolean);
        return typeof value === 'string' || typeof value === 'number'
            ? [String(value)].filter(Boolean)
            : [];
    }
    return typeof value === 'string' || typeof value === 'number'
        ? String(value)
        : '';
}

/** Valeur envoyée au serveur : texte sans espaces autour, liste sans entrée vide. */
function normalise(key: string, value: Valeur | undefined): Valeur {
    const field = champsParCle.value.get(key);
    if (estListe(field)) {
        const liste = (Array.isArray(value) ? value : []).map(String);
        if (field?.type === 'select') return liste.slice(0, 1);
        // Toutes les options cochées = aucun filtre (comme le panneau).
        const total = (field?.options ?? []).length;
        return total > 1 && liste.length >= total ? [] : liste;
    }
    return (typeof value === 'string' ? value : '').trim();
}

function estVide(value: Valeur): boolean {
    return Array.isArray(value) ? value.length === 0 : value === '';
}

const local = reactive<Record<string, Valeur>>({});
// Dernière requête envoyée (remise à zéro à chaque réponse) : une saisie différée qui arrive
// juste après un effacement immédiat ne renvoie pas la même requête une seconde fois.
let lastSent = '';
// Saisies pas encore envoyées : la réponse d'une requête précédente ne doit pas les écraser.
const pending = new Set<string>();

function syncFromServer() {
    for (const key of quickKeys.value) {
        if (!pending.has(key)) local[key] = applied(key);
    }
}
syncFromServer();
watch(
    () => props.values,
    () => {
        lastSent = '';
        syncFromServer();
    },
    { deep: true },
);

const hasActive = computed(() =>
    quickKeys.value.some((key) => !estVide(normalise(key, applied(key)))),
);

function serverParams(): Record<string, string | string[]> {
    const params: Record<string, string | string[]> = { ...props.baseParams };
    for (const [key, value] of Object.entries(props.values)) {
        if (quickKeys.value.includes(key)) continue;
        if (Array.isArray(value)) {
            if (value.length > 0) params[key] = value.map(String);
        } else if (value !== null && value !== undefined && value !== '') {
            params[key] = String(value);
        }
    }
    return params;
}

function submit() {
    pending.clear();
    const params = serverParams();
    let changed = false;
    for (const key of quickKeys.value) {
        const value = normalise(key, local[key]);
        if (!estVide(value)) {
            params[key] =
                champsParCle.value.get(key)?.type === 'select'
                    ? (value as string[])[0]
                    : value;
        }
        if (
            JSON.stringify(value) !==
            JSON.stringify(normalise(key, applied(key)))
        )
            changed = true;
    }
    const signature = JSON.stringify(params);
    if (!changed || signature === lastSent) return;
    lastSent = signature;
    router.get(
        props.url,
        { ...params, ...(props.savedFilterScope ? { all: '1' } : {}) },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

const submitDebounced = useDebounceFn(submit, () => props.debounce);

function onInput(key: string, value: string) {
    local[key] = value;
    pending.add(key);
    void submitDebounced();
}

function onChoix(key: string, value: (string | number)[]) {
    local[key] = value.map(String);
    pending.delete(key);
    submit();
}

function vider(key: string): Valeur {
    return estListe(champsParCle.value.get(key)) ? [] : '';
}

function clearField(key: string) {
    local[key] = vider(key);
    submit();
}

function clearAll() {
    for (const key of quickKeys.value) local[key] = vider(key);
    submit();
}

// La place de la croix d'effacement n'est réservée que lorsqu'elle est affichée.
function inputClass(key: string): string[] {
    return [
        'h-9 w-full rounded-md border border-input bg-background text-sm placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50',
        local[key] ? 'pr-8' : 'pr-2.5 sm:pr-3',
    ];
}
</script>

<template>
    <!-- Filtres rapides à gauche, recherche à droite. Sous 1280 px : les filtres rapides sur une
         ligne (grille), puis la recherche ; sur mobile, les actions du panneau en dessous. -->
    <div
        data-testid="quick-filters"
        role="search"
        aria-label="Filtres rapides"
        class="flex flex-wrap items-center gap-2 border-b bg-card px-4 py-3"
    >
        <div
            v-if="otherFields.length"
            class="grid w-full gap-2 xl:flex xl:w-auto xl:items-center"
            :style="{ gridTemplateColumns: gridColumns }"
        >
            <div
                v-for="field in otherFields"
                :key="field.key"
                class="relative min-w-0 xl:w-40"
            >
                <!-- Liste : même hauteur et même largeur que les champs texte -->
                <div
                    v-if="estListe(field)"
                    :data-testid="`quick-filter-${field.key}`"
                    :aria-label="field.label"
                    role="group"
                >
                    <FilterMultiSelect
                        :model-value="local[field.key] as string[]"
                        :options="field.options ?? []"
                        :placeholder="field.label"
                        :disabled="field.disabled ?? false"
                        :single-select="field.type === 'select'"
                        :filter="field.searchable ?? false"
                        append-to="body"
                        compact
                        @update:model-value="onChoix(field.key, $event)"
                    />
                </div>
                <input
                    v-else
                    :value="local[field.key]"
                    type="text"
                    :data-testid="`quick-filter-${field.key}`"
                    :aria-label="field.label"
                    :placeholder="field.label"
                    :title="field.placeholder"
                    :disabled="field.disabled ?? false"
                    :class="[inputClass(field.key), 'pl-2.5 sm:pl-3']"
                    @input="
                        onInput(
                            field.key,
                            ($event.target as HTMLInputElement).value,
                        )
                    "
                    @keydown.enter.prevent="submit"
                />
                <button
                    v-if="!estListe(field) && local[field.key]"
                    type="button"
                    :data-testid="`quick-filter-clear-${field.key}`"
                    :aria-label="`Effacer ${field.label}`"
                    class="absolute top-1/2 right-2 flex h-5 w-5 -translate-y-1/2 items-center justify-center rounded text-muted-foreground hover:text-foreground"
                    @click="clearField(field.key)"
                >
                    <X class="h-3.5 w-3.5" />
                </button>
            </div>
        </div>

        <div
            v-if="searchField"
            class="relative min-w-0 flex-1 basis-48 xl:ml-auto xl:w-80 xl:flex-none xl:basis-auto"
        >
            <Search
                class="pointer-events-none absolute top-1/2 left-2.5 h-4 w-4 -translate-y-1/2 text-muted-foreground"
            />
            <input
                :value="local[searchField.key]"
                type="search"
                :data-testid="`quick-filter-${searchField.key}`"
                :aria-label="searchField.label"
                :placeholder="searchField.placeholder ?? searchField.label"
                :disabled="searchField.disabled ?? false"
                :class="[
                    inputClass(searchField.key),
                    'pl-8 [&::-webkit-search-cancel-button]:hidden',
                ]"
                @input="
                    onInput(
                        searchField.key,
                        ($event.target as HTMLInputElement).value,
                    )
                "
                @keydown.enter.prevent="submit"
            />
            <button
                v-if="local[searchField.key]"
                type="button"
                :data-testid="`quick-filter-clear-${searchField.key}`"
                :aria-label="`Effacer ${searchField.label}`"
                class="absolute top-1/2 right-2 flex h-5 w-5 -translate-y-1/2 items-center justify-center rounded text-muted-foreground hover:text-foreground"
                @click="clearField(searchField.key)"
            >
                <X class="h-3.5 w-3.5" />
            </button>
        </div>

        <div v-if="hasActive" class="flex shrink-0 items-center">
            <button
                type="button"
                data-testid="quick-filters-reset"
                class="h-9 px-1 text-xs text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                @click="clearAll"
            >
                Effacer
            </button>
        </div>

        <!-- Contrôles additionnels (ex. bouton du panneau sur mobile) -->
        <div v-if="$slots.default" class="flex w-full items-center gap-2">
            <slot />
        </div>
    </div>
</template>
