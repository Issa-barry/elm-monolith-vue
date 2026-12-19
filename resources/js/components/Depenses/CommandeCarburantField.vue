<script setup lang="ts">
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { onClickOutside } from '@vueuse/core';
import { Check, Info, Loader2, Search } from 'lucide-vue-next';
import IconField from 'primevue/iconfield';
import InputIcon from 'primevue/inputicon';
import InputText from 'primevue/inputtext';
import Message from 'primevue/message';
import { computed, nextTick, ref, watch } from 'vue';

/**
 * Commande de référence d'une dépense de carburant (ADR 0031) : champ de recherche (comme la
 * recherche globale) sur les commandes rattachables du véhicule, du jour et de l'agence de la
 * dépense — par référence, code abrégé `JJ-NNN` ou client. La commande est obligatoire, sans
 * exception (décision du 17/10/2026) ; le serveur revérifie le rattachement à l'enregistrement.
 * Une commande déjà rattachée à une autre dépense est affichée mais non sélectionnable (unicité,
 * DEPCARB-004), de même qu'une commande trop proche d'un autre plein du véhicule (fréquence,
 * DEPCARB-009) : le motif envoyé par le serveur est affiché sous la commande. Quand aucune
 * commande n'est sélectionnable à cause de la fréquence, un bloc « Plein bloqué » remplace le champ.
 */
export interface CommandeCandidate {
    type: 'vente' | 'transfert';
    id: string;
    reference: string;
    nature_label: string;
    code_abrege?: string | null;
    date?: string;
    statut?: string | null;
    statut_label?: string | null;
    detail?: string;
    /** Autres dépenses détenant déjà la commande (hors dépense en cours de modification). */
    depenses_liees?: number;
    /** Motif du refus si la commande est trop proche d'un autre plein du véhicule. */
    blocage_frequence?: string | null;
}

/** Résumé du refus de fréquence quand aucune commande listée n'est sélectionnable. */
export interface BlocageFrequence {
    cas: 'precedent' | 'suivant';
    message: string;
    plein: { date: string; reference: string };
    commandes: number;
    seuil: number;
    restantes: number;
}

const props = defineProps<{
    vehiculeId: string;
    dateDepense: string;
    /** Agence de la dépense ; vide = toutes les agences. */
    siteId: string;
    /** Dépense en cours de modification : sa propre commande reste sélectionnable. */
    depenseId?: string;
    error?: string;
}>();

const selection = defineModel<CommandeCandidate | null>('selection', {
    required: true,
});

const candidats = ref<CommandeCandidate[]>([]);
const message = ref<string | null>(null);
const blocageFrequence = ref<BlocageFrequence | null>(null);
const chargement = ref(false);
const recherche = ref('');
const ouvert = ref(false);
const actif = ref(0);
const conteneur = ref<HTMLElement | null>(null);
let requete = 0;

const cle = (c: CommandeCandidate) => `${c.type}:${c.id}`;

const normaliser = (texte: string) =>
    texte.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

const resultats = computed(() => {
    const termes = normaliser(recherche.value).split(/\s+/).filter(Boolean);
    if (termes.length === 0) return candidats.value;

    return candidats.value.filter((c) => {
        const texte = normaliser(
            [c.reference, c.code_abrege, c.detail, c.nature_label]
                .filter(Boolean)
                .join(' '),
        );
        return termes.every((t) => texte.includes(t));
    });
});

watch(resultats, () => {
    actif.value = 0;
});

onClickOutside(conteneur, () => {
    ouvert.value = false;
});

async function charger(conserverSelection: boolean) {
    candidats.value = [];
    message.value = null;
    blocageFrequence.value = null;
    if (!props.vehiculeId || !props.dateDepense) return;

    const params = new URLSearchParams({
        vehicule_id: props.vehiculeId,
        date_depense: props.dateDepense,
    });
    if (props.siteId) params.set('site_id', props.siteId);
    if (props.depenseId) params.set('depense_id', props.depenseId);

    const numero = ++requete;
    chargement.value = true;
    try {
        const res = await fetch(
            `/backoffice/depenses/commandes-carburant?${params.toString()}`,
            {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            },
        );
        if (numero !== requete) return;
        if (!res.ok) {
            message.value = 'Le chargement des commandes a échoué.';
            return;
        }
        const data = (await res.json()) as {
            candidats: CommandeCandidate[];
            message: string | null;
            blocage_frequence?: BlocageFrequence | null;
        };
        candidats.value = data.candidats;
        blocageFrequence.value = data.blocage_frequence ?? null;
        message.value =
            data.candidats.length === 0
                ? 'Aucune commande ne correspond à cette sélection. Vérifiez le véhicule, la date et l’agence.'
                : data.message;
        // Véhicule, date ou agence modifiés : une commande qui n'est plus rattachable est retirée.
        if (
            !conserverSelection &&
            selection.value &&
            !data.candidats.some((c) => cle(c) === cle(selection.value!))
        ) {
            selection.value = null;
        }
    } catch {
        if (numero === requete) {
            message.value = 'Le chargement des commandes a échoué.';
        }
    } finally {
        if (numero === requete) chargement.value = false;
    }
}

watch(
    () => [props.vehiculeId, props.dateDepense, props.siteId] as const,
    (_nouveau, ancien) => charger(ancien === undefined),
    { immediate: true },
);

const estDisponible = (c: CommandeCandidate) =>
    !c.depenses_liees && !c.blocage_frequence;

function choisir(c: CommandeCandidate) {
    if (!estDisponible(c)) return;
    selection.value = c;
    recherche.value = '';
    ouvert.value = false;
}

async function changer() {
    selection.value = null;
    ouvert.value = true;
    await nextTick();
    document.getElementById('dep-commande')?.focus();
}

function deplacer(pas: number) {
    ouvert.value = true;
    const n = resultats.value.length;
    if (n > 0) actif.value = (actif.value + pas + n) % n;
}

function valider() {
    const c = resultats.value[actif.value];
    if (ouvert.value && c) choisir(c);
}

function formatDate(iso?: string) {
    if (!iso) return '';
    const [y, m, d] = iso.split('-');
    return `${d}/${m}/${y}`;
}
</script>

<template>
    <div class="min-w-0 space-y-3" data-testid="commande-carburant-field">
        <div>
            <Label for="dep-commande" class="block text-sm font-medium">
                Commande liée
                <span class="text-destructive">*</span>
            </Label>
            <p
                id="dep-commande-aide"
                class="mt-1 text-xs text-muted-foreground"
            >
                Ventes et transferts du véhicule à la date choisie<template
                    v-if="siteId"
                    >, dans cette agence</template
                >.
            </p>
        </div>

        <p v-if="!vehiculeId" class="text-xs text-muted-foreground">
            Sélectionnez d'abord le véhicule.
        </p>

        <template v-else>
            <div
                v-if="selection"
                class="flex items-start justify-between gap-3 rounded-lg border p-3"
                data-testid="commande-carburant-selection"
            >
                <div class="min-w-0">
                    <p class="flex items-center gap-1.5 text-sm font-semibold">
                        <Check class="h-4 w-4 shrink-0 text-primary" />
                        <span class="font-mono break-all">{{
                            selection.reference
                        }}</span>
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        {{ selection.nature_label }}
                        <template v-if="selection.date">
                            · {{ formatDate(selection.date) }}</template
                        >
                        <template v-if="selection.detail">
                            · {{ selection.detail }}</template
                        >
                    </p>
                </div>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="min-h-11 shrink-0 sm:min-h-0"
                    @click="changer"
                >
                    Changer
                </Button>
            </div>

            <div
                v-else-if="blocageFrequence && !chargement"
                class="rounded-xl border border-red-300 bg-red-100 p-3 dark:border-red-700 dark:bg-red-950/50"
                role="alert"
                data-testid="commande-carburant-blocage"
            >
                <p
                    class="text-xs font-bold tracking-wide text-red-800 uppercase dark:text-red-300"
                >
                    Plein bloqué —
                    {{
                        blocageFrequence.cas === 'precedent'
                            ? 'fréquence des pleins'
                            : 'un plein suit déjà ces commandes'
                    }}
                </p>
                <div
                    v-if="blocageFrequence.cas === 'precedent'"
                    class="mt-3 grid grid-cols-3 gap-2 text-center"
                >
                    <div>
                        <p class="text-xs text-red-700 dark:text-red-400">
                            Dernier plein
                        </p>
                        <p
                            class="text-sm font-bold text-red-900 dark:text-red-200"
                        >
                            {{ blocageFrequence.plein.date }}
                        </p>
                        <p
                            class="font-mono text-[11px] break-all text-red-700 dark:text-red-400"
                        >
                            {{ blocageFrequence.plein.reference }}
                        </p>
                    </div>
                    <div>
                        <p class="text-xs text-red-700 dark:text-red-400">
                            Commandes depuis
                        </p>
                        <p
                            class="text-sm font-bold text-red-900 dark:text-red-200"
                        >
                            {{ blocageFrequence.commandes }} /
                            {{ blocageFrequence.seuil }}
                        </p>
                    </div>
                    <div>
                        <p class="text-xs text-red-700 dark:text-red-400">
                            Encore à faire
                        </p>
                        <p
                            class="text-sm font-bold text-red-900 dark:text-red-200"
                        >
                            {{ blocageFrequence.restantes }}
                        </p>
                    </div>
                </div>
                <p v-else class="mt-2 text-xs text-red-800 dark:text-red-300">
                    {{ blocageFrequence.message }}
                </p>
            </div>

            <div v-else ref="conteneur" class="relative">
                <IconField class="w-full">
                    <InputIcon class="pointer-events-none">
                        <Loader2
                            v-if="chargement"
                            class="h-4 w-4 animate-spin text-muted-foreground"
                        />
                        <Search v-else class="h-4 w-4 text-muted-foreground" />
                    </InputIcon>
                    <InputText
                        id="dep-commande"
                        v-model="recherche"
                        placeholder="Code, référence ou client…"
                        autocomplete="off"
                        class="w-full min-w-0 max-sm:min-h-11 max-sm:text-base"
                        :invalid="!!error"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-describedby="dep-commande-aide"
                        aria-controls="dep-commande-resultats"
                        :aria-expanded="ouvert"
                        @focus="ouvert = true"
                        @input="ouvert = true"
                        @keydown.down.prevent="deplacer(1)"
                        @keydown.up.prevent="deplacer(-1)"
                        @keydown.enter.prevent="valider"
                        @keydown.escape="ouvert = false"
                    />
                </IconField>

                <div
                    v-if="ouvert"
                    id="dep-commande-resultats"
                    class="absolute top-full right-0 left-0 z-50 mt-1 max-h-[min(20rem,50dvh)] overflow-y-auto rounded-lg border bg-background shadow-lg"
                    role="listbox"
                    data-testid="commande-carburant-resultats"
                >
                    <div
                        v-if="chargement"
                        class="py-6 text-center text-sm text-muted-foreground"
                    >
                        Chargement des commandes…
                    </div>
                    <div
                        v-else-if="candidats.length === 0"
                        class="px-3 py-6 text-center text-sm text-muted-foreground"
                    >
                        {{ message ?? 'Aucune commande.' }}
                    </div>
                    <div
                        v-else-if="resultats.length === 0"
                        class="py-6 text-center text-sm text-muted-foreground"
                    >
                        Aucun résultat pour
                        <span class="font-medium">« {{ recherche }} »</span>
                    </div>
                    <template v-else>
                        <button
                            v-for="(c, i) in resultats"
                            :key="cle(c)"
                            type="button"
                            role="option"
                            :aria-selected="i === actif"
                            :aria-disabled="!estDisponible(c)"
                            :disabled="!estDisponible(c)"
                            :data-cle="cle(c)"
                            class="flex min-h-11 w-full flex-col gap-0.5 px-3 py-2 text-left transition-colors hover:bg-muted/50 disabled:cursor-not-allowed disabled:opacity-60 disabled:hover:bg-transparent"
                            :class="{ 'bg-muted/50': i === actif }"
                            @mouseenter="actif = i"
                            @click="choisir(c)"
                        >
                            <span
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <span class="font-mono text-sm font-semibold">{{
                                    c.reference
                                }}</span>
                                <StatusDot
                                    v-if="c.statut_label"
                                    :status="c.statut"
                                    :label="c.statut_label"
                                />
                            </span>
                            <span class="text-xs text-muted-foreground">
                                {{ c.nature_label }} · {{ formatDate(c.date) }}
                                <template v-if="c.detail">
                                    · {{ c.detail }}</template
                                >
                            </span>
                            <span
                                v-if="c.depenses_liees"
                                class="text-xs text-muted-foreground"
                            >
                                Déjà rattachée à une autre dépense de carburant.
                            </span>
                            <span
                                v-else-if="c.blocage_frequence"
                                class="text-xs text-muted-foreground"
                                data-testid="commande-carburant-blocage-frequence"
                            >
                                {{ c.blocage_frequence }}
                            </span>
                        </button>
                    </template>
                </div>
            </div>

            <Message
                v-if="message && !chargement && !ouvert"
                severity="secondary"
                variant="simple"
                size="small"
                data-testid="commande-carburant-message"
            >
                <template #icon><Info class="size-4 shrink-0" /></template>
                {{ message }}
            </Message>
        </template>

        <p v-if="error" class="text-xs text-destructive">{{ error }}</p>
    </div>
</template>
