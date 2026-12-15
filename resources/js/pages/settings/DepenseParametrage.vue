<script setup lang="ts">
import HeadingSmall from '@/components/HeadingSmall.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { Head, router } from '@inertiajs/vue3';
import {
    Check,
    CheckCheck,
    ChevronDown,
    ChevronUp,
    Fuel,
    Loader2,
    Lock,
    Minus,
    Save,
    Shield,
} from 'lucide-vue-next';
import { useToast } from 'primevue/usetoast';
import { ref } from 'vue';

interface SiteItem {
    id: string;
    nom: string;
    code: string;
}

interface RoleConfig {
    role_name: string;
    is_actif: boolean;
    peut_valider: boolean;
    perimetre: 'toutes_agences' | 'son_agence' | 'agences_selectionnees';
    sites: string[];
    plafond_validation: number | null;
}

interface FrequenceCarburant {
    actif: boolean;
    commandes_entre_pleins: number;
    max: number;
}

const props = defineProps<{
    config: RoleConfig[];
    sites: SiteItem[];
    frequence_carburant: FrequenceCarburant;
}>();

const toast = useToast();

// ── Droits de validation ──────────────────────────────────────────────────────

// Seul Super Admin reste sans configuration : accès illimité, jamais de ligne
// DroitCreationDepense à saisir. Admin Entreprise n'a plus aucun accès automatique depuis le
// 2026-09-06 (avant cette date, son "peut valider" était forcé à vrai côté serveur quoi que
// l'admin coche ici, et son périmètre d'agences restait figé sur "Toutes les agences" sans
// jamais pouvoir être restreint) — c'est désormais un rôle configurable comme les autres.
const UNLIMITED_ROLES = ['super_admin'];

const droitsForm = ref<RoleConfig[]>(
    props.config.map((c) => ({ ...c, sites: [...c.sites] })),
);

const { roleLabel } = usePermissions();

function isUnlimitedRole(roleName: string): boolean {
    return UNLIMITED_ROLES.includes(roleName);
}

const nonAdminRows = () =>
    droitsForm.value.filter((r) => !isUnlimitedRole(r.role_name));

type ColState = 'all' | 'partial' | 'none';

// Périmètre (perimetre/sites) partagé entre création et validation (cf.
// DroitCreationDepenseService::peutCreerSurSite()/peutValiderSurSite(), une seule notion de
// périmètre d'agences par rôle) — jamais réinitialisé tant que l'un des deux droits reste actif.
function clearPerimetreIfBothDisabled(entry: RoleConfig) {
    if (!entry.is_actif && !entry.peut_valider) {
        entry.sites = [];
    }
}

function columnState(): ColState {
    const rows = nonAdminRows();
    const checked = rows.filter((r) => r.peut_valider).length;
    if (checked === 0) return 'none';
    if (checked === rows.length) return 'all';
    return 'partial';
}

function toggleColumn() {
    const state = columnState();
    nonAdminRows().forEach((entry) => {
        const real = droitsForm.value.find(
            (r) => r.role_name === entry.role_name,
        )!;
        real.peut_valider = state !== 'all';
        if (state === 'all') {
            real.plafond_validation = null;
            plafondDisplay.value[real.role_name] = '';
        }
        clearPerimetreIfBothDisabled(real);
    });
}

function toggle(entry: RoleConfig) {
    entry.peut_valider = !entry.peut_valider;
    if (!entry.peut_valider) {
        entry.plafond_validation = null;
        plafondDisplay.value[entry.role_name] = '';
    }
    clearPerimetreIfBothDisabled(entry);
}

function columnStateCreation(): ColState {
    const rows = nonAdminRows();
    const checked = rows.filter((r) => r.is_actif).length;
    if (checked === 0) return 'none';
    if (checked === rows.length) return 'all';
    return 'partial';
}

function toggleColumnCreation() {
    const state = columnStateCreation();
    nonAdminRows().forEach((entry) => {
        const real = droitsForm.value.find(
            (r) => r.role_name === entry.role_name,
        )!;
        real.is_actif = state !== 'all';
        clearPerimetreIfBothDisabled(real);
    });
}

function toggleCreation(entry: RoleConfig) {
    entry.is_actif = !entry.is_actif;
    clearPerimetreIfBothDisabled(entry);
}

// ── Plafond de validation ─────────────────────────────────────────────────────
// Même pattern de saisie que #seuil-impayes-input (settings/Ventes.vue) : input
// texte avec formatage milliers manuel plutôt que PrimeVue InputNumber, dont le
// groupement de milliers n'est jamais activé ailleurs dans le projet.

function formatMontant(val: number | null): string {
    return val !== null && val > 0
        ? new Intl.NumberFormat('fr-FR').format(val)
        : '';
}

const plafondDisplay = ref<Record<string, string>>(
    Object.fromEntries(
        droitsForm.value.map((r) => [
            r.role_name,
            formatMontant(r.plafond_validation),
        ]),
    ),
);

function onPlafondInput(entry: RoleConfig, e: Event) {
    const raw = (e.target as HTMLInputElement).value.replace(/\D/g, '');
    entry.plafond_validation = raw ? parseInt(raw, 10) : null;
}

function onPlafondFocus(entry: RoleConfig) {
    plafondDisplay.value[entry.role_name] = entry.plafond_validation
        ? String(entry.plafond_validation)
        : '';
}

function onPlafondBlur(entry: RoleConfig) {
    plafondDisplay.value[entry.role_name] = formatMontant(
        entry.plafond_validation,
    );
}

const expandedPortee = ref<Set<string>>(new Set());

function togglePortee(roleName: string) {
    if (expandedPortee.value.has(roleName))
        expandedPortee.value.delete(roleName);
    else expandedPortee.value.add(roleName);
}

function isPorteeExpanded(roleName: string) {
    return expandedPortee.value.has(roleName);
}

function setPerimetre(
    entry: RoleConfig,
    p: 'toutes_agences' | 'son_agence' | 'agences_selectionnees',
) {
    entry.perimetre = p;
    if (p !== 'agences_selectionnees') entry.sites = [];
}

function perimetreLabel(entry: RoleConfig): string {
    if (entry.perimetre === 'toutes_agences') return 'Toutes les agences';
    if (entry.perimetre === 'son_agence') return 'Son agence uniquement';
    const n = entry.sites.length;
    if (n === 0) return 'Agences sélectionnées';
    return n === 1 ? '1 agence sélectionnée' : `${n} agences sélectionnées`;
}

function toggleSite(entry: RoleConfig, siteId: string) {
    const idx = entry.sites.indexOf(siteId);
    if (idx === -1) entry.sites.push(siteId);
    else entry.sites.splice(idx, 1);
}

function hasSite(entry: RoleConfig, siteId: string) {
    return entry.sites.includes(siteId);
}

const savingDroits = ref(false);
const flashDroits = ref(false);

function saveDroits() {
    savingDroits.value = true;
    router.put(
        '/settings/depenses/droits',
        { config: droitsForm.value },
        {
            onSuccess: () => {
                flashDroits.value = true;
                setTimeout(() => (flashDroits.value = false), 3000);
                toast.add({
                    severity: 'success',
                    summary: 'Droits de validation mis à jour',
                    life: 3000,
                });
            },
            onError: (errors) => {
                toast.add({
                    severity: 'error',
                    summary: 'Enregistrement impossible',
                    detail:
                        Object.values(errors)[0] ??
                        'Les droits de validation n’ont pas pu être enregistrés.',
                    life: 7000,
                });
            },
            onFinish: () => (savingDroits.value = false),
        },
    );
}

// ── Fréquence des pleins des véhicules (DEPCARB-009) ──────────────────────────

const frequenceForm = ref({
    actif: props.frequence_carburant.actif,
    commandes_entre_pleins: props.frequence_carburant.commandes_entre_pleins,
});
const savingFrequence = ref(false);
const erreurFrequence = ref<string | null>(null);

function onCommandesInput(e: Event) {
    const raw = (e.target as HTMLInputElement).value.replace(/\D/g, '');
    frequenceForm.value.commandes_entre_pleins = raw ? parseInt(raw, 10) : 0;
}

function pluriel(n: number, mot: string): string {
    return `${n} ${mot}${n > 1 ? 's' : ''}`;
}

function saveFrequence() {
    savingFrequence.value = true;
    erreurFrequence.value = null;
    router.put('/settings/depenses/frequence-carburant', frequenceForm.value, {
        preserveScroll: true,
        onSuccess: () => {
            toast.add({
                severity: 'success',
                summary: 'Fréquence des pleins mise à jour',
                life: 3000,
            });
        },
        onError: (errors) => {
            erreurFrequence.value =
                errors.commandes_entre_pleins ??
                Object.values(errors)[0] ??
                'Le réglage n’a pas pu être enregistré.';
        },
        onFinish: () => (savingFrequence.value = false),
    });
}
</script>

<template>
    <Head title="Dépenses" />

    <AppLayout>
        <SettingsLayout :wide="true">
            <div class="space-y-6">
                <HeadingSmall
                    title="Dépenses"
                    description="Qui peut créer et valider les dépenses, sur quel périmètre d'agences, et à quelle fréquence un véhicule peut prendre du carburant."
                />

                <div
                    class="overflow-hidden rounded-xl border bg-card shadow-sm"
                >
                    <!-- En-tête -->
                    <div
                        class="flex items-center justify-between border-b bg-muted/30 px-6 py-3"
                    >
                        <p class="text-sm font-medium">
                            Droits de validation des dépenses
                        </p>
                        <div class="flex items-center gap-3">
                            <transition name="fade">
                                <span
                                    v-if="flashDroits"
                                    class="flex items-center gap-1.5 text-sm text-emerald-600 dark:text-emerald-400"
                                >
                                    <CheckCheck class="h-4 w-4" />
                                    Sauvegardé
                                </span>
                            </transition>
                            <Button
                                size="sm"
                                :disabled="savingDroits"
                                @click="saveDroits"
                            >
                                <Save class="mr-2 h-4 w-4" />
                                {{
                                    savingDroits
                                        ? 'Enregistrement…'
                                        : 'Enregistrer'
                                }}
                            </Button>
                        </div>
                    </div>

                    <!-- Table -->
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead>
                                <tr class="border-b bg-muted/20">
                                    <th
                                        class="px-6 py-4 text-left"
                                        style="min-width: 200px"
                                    >
                                        <span
                                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                            >Rôle</span
                                        >
                                    </th>
                                    <th
                                        class="px-8 py-4 text-center"
                                        style="width: 160px"
                                    >
                                        <div
                                            class="flex flex-col items-center gap-2"
                                        >
                                            <span
                                                class="text-xs font-semibold tracking-wider text-emerald-600 uppercase dark:text-emerald-400"
                                                >Peut créer</span
                                            >
                                            <button
                                                type="button"
                                                class="flex h-7 w-7 items-center justify-center rounded-md border-2 transition-all"
                                                :class="
                                                    columnStateCreation() ===
                                                    'none'
                                                        ? 'border-border bg-background hover:border-primary/60'
                                                        : columnStateCreation() ===
                                                            'all'
                                                          ? 'border-primary bg-primary text-primary-foreground'
                                                          : 'border-primary/60 bg-primary/10'
                                                "
                                                :title="`Tout ${columnStateCreation() === 'all' ? 'désactiver' : 'activer'}`"
                                                @click="toggleColumnCreation()"
                                            >
                                                <Check
                                                    v-if="
                                                        columnStateCreation() ===
                                                        'all'
                                                    "
                                                    class="h-4 w-4"
                                                />
                                                <Minus
                                                    v-else-if="
                                                        columnStateCreation() ===
                                                        'partial'
                                                    "
                                                    class="h-4 w-4 text-primary"
                                                />
                                            </button>
                                        </div>
                                    </th>
                                    <th
                                        class="px-8 py-4 text-center"
                                        style="width: 160px"
                                    >
                                        <div
                                            class="flex flex-col items-center gap-2"
                                        >
                                            <span
                                                class="text-xs font-semibold tracking-wider text-blue-600 uppercase dark:text-blue-400"
                                                >Peut valider</span
                                            >
                                            <button
                                                type="button"
                                                class="flex h-7 w-7 items-center justify-center rounded-md border-2 transition-all"
                                                :class="
                                                    columnState() === 'none'
                                                        ? 'border-border bg-background hover:border-primary/60'
                                                        : columnState() ===
                                                            'all'
                                                          ? 'border-primary bg-primary text-primary-foreground'
                                                          : 'border-primary/60 bg-primary/10'
                                                "
                                                :title="`Tout ${columnState() === 'all' ? 'désactiver' : 'activer'}`"
                                                @click="toggleColumn()"
                                            >
                                                <Check
                                                    v-if="
                                                        columnState() === 'all'
                                                    "
                                                    class="h-4 w-4"
                                                />
                                                <Minus
                                                    v-else-if="
                                                        columnState() ===
                                                        'partial'
                                                    "
                                                    class="h-4 w-4 text-primary"
                                                />
                                            </button>
                                        </div>
                                    </th>
                                    <th
                                        class="px-6 py-4 text-left"
                                        style="min-width: 200px"
                                    >
                                        <span
                                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                            >Plafond de validation</span
                                        >
                                    </th>
                                    <th
                                        class="px-6 py-4 text-left"
                                        style="min-width: 220px"
                                    >
                                        <span
                                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                            >De quelles agences ?</span
                                        >
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <template
                                    v-for="entry in droitsForm"
                                    :key="entry.role_name"
                                >
                                    <tr
                                        class="border-b transition-colors"
                                        :class="
                                            isUnlimitedRole(entry.role_name)
                                                ? 'bg-muted/10'
                                                : 'hover:bg-muted/20'
                                        "
                                    >
                                        <!-- Rôle -->
                                        <td class="px-6 py-4">
                                            <div
                                                class="flex items-center gap-3"
                                            >
                                                <div
                                                    class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg"
                                                    :class="
                                                        isUnlimitedRole(
                                                            entry.role_name,
                                                        )
                                                            ? 'bg-blue-50 dark:bg-blue-950/40'
                                                            : 'bg-muted/40'
                                                    "
                                                >
                                                    <Shield
                                                        v-if="
                                                            isUnlimitedRole(
                                                                entry.role_name,
                                                            )
                                                        "
                                                        class="h-4 w-4 text-blue-500"
                                                    />
                                                    <Lock
                                                        v-else
                                                        class="h-4 w-4 text-muted-foreground"
                                                    />
                                                </div>
                                                <div>
                                                    <span
                                                        class="text-sm font-medium"
                                                        >{{
                                                            roleLabel(
                                                                entry.role_name,
                                                            )
                                                        }}</span
                                                    >
                                                    <p
                                                        v-if="
                                                            isUnlimitedRole(
                                                                entry.role_name,
                                                            )
                                                        "
                                                        class="text-xs text-muted-foreground"
                                                    >
                                                        Accès complet
                                                        automatique
                                                    </p>
                                                </div>
                                            </div>
                                        </td>
                                        <!-- Peut créer -->
                                        <td class="px-8 py-4 text-center">
                                            <div class="flex justify-center">
                                                <div
                                                    v-if="
                                                        isUnlimitedRole(
                                                            entry.role_name,
                                                        )
                                                    "
                                                    class="flex h-5 w-5 items-center justify-center rounded border-2 border-primary bg-primary text-primary-foreground opacity-60"
                                                >
                                                    <Check class="h-3 w-3" />
                                                </div>
                                                <button
                                                    v-else
                                                    type="button"
                                                    class="flex h-5 w-5 items-center justify-center rounded border-2 transition-all"
                                                    :class="
                                                        entry.is_actif
                                                            ? 'border-primary bg-primary text-primary-foreground'
                                                            : 'border-border bg-background hover:border-primary/60'
                                                    "
                                                    @click="
                                                        toggleCreation(entry)
                                                    "
                                                >
                                                    <Check
                                                        v-if="entry.is_actif"
                                                        class="h-3 w-3"
                                                    />
                                                </button>
                                            </div>
                                        </td>
                                        <!-- Peut valider -->
                                        <td class="px-8 py-4 text-center">
                                            <div class="flex justify-center">
                                                <div
                                                    v-if="
                                                        isUnlimitedRole(
                                                            entry.role_name,
                                                        )
                                                    "
                                                    class="flex h-5 w-5 items-center justify-center rounded border-2 border-primary bg-primary text-primary-foreground opacity-60"
                                                >
                                                    <Check class="h-3 w-3" />
                                                </div>
                                                <button
                                                    v-else
                                                    type="button"
                                                    class="flex h-5 w-5 items-center justify-center rounded border-2 transition-all"
                                                    :class="
                                                        entry.peut_valider
                                                            ? 'border-primary bg-primary text-primary-foreground'
                                                            : 'border-border bg-background hover:border-primary/60'
                                                    "
                                                    @click="toggle(entry)"
                                                >
                                                    <Check
                                                        v-if="
                                                            entry.peut_valider
                                                        "
                                                        class="h-3 w-3"
                                                    />
                                                </button>
                                            </div>
                                        </td>
                                        <!-- Plafond de validation -->
                                        <td class="px-6 py-4">
                                            <div
                                                v-if="
                                                    isUnlimitedRole(
                                                        entry.role_name,
                                                    )
                                                "
                                                class="text-xs text-muted-foreground italic"
                                            >
                                                Sans limite
                                            </div>
                                            <div
                                                v-else-if="entry.peut_valider"
                                                class="relative w-40"
                                            >
                                                <input
                                                    type="text"
                                                    inputmode="numeric"
                                                    :aria-label="`Plafond de validation — ${roleLabel(entry.role_name)}`"
                                                    :value="
                                                        plafondDisplay[
                                                            entry.role_name
                                                        ]
                                                    "
                                                    placeholder="0"
                                                    class="w-full rounded-md border bg-background py-1.5 pr-11 pl-2 text-right text-sm font-medium tabular-nums shadow-sm focus:ring-2 focus:ring-ring focus:outline-none"
                                                    @input="
                                                        onPlafondInput(
                                                            entry,
                                                            $event,
                                                        )
                                                    "
                                                    @focus="
                                                        onPlafondFocus(entry)
                                                    "
                                                    @blur="onPlafondBlur(entry)"
                                                />
                                                <span
                                                    class="pointer-events-none absolute inset-y-0 right-2 flex items-center text-xs font-medium text-muted-foreground"
                                                    >GNF</span
                                                >
                                            </div>
                                            <span
                                                v-else
                                                class="text-xs text-muted-foreground/40"
                                                >—</span
                                            >
                                        </td>
                                        <!-- Portée -->
                                        <td class="px-6 py-4">
                                            <div
                                                v-if="
                                                    isUnlimitedRole(
                                                        entry.role_name,
                                                    )
                                                "
                                                class="text-xs text-muted-foreground italic"
                                            >
                                                Toutes les agences
                                            </div>
                                            <button
                                                v-else-if="
                                                    entry.peut_valider ||
                                                    entry.is_actif
                                                "
                                                type="button"
                                                class="flex items-center gap-1.5 text-xs text-muted-foreground transition-colors hover:text-foreground"
                                                @click="
                                                    togglePortee(
                                                        entry.role_name,
                                                    )
                                                "
                                            >
                                                <span class="font-medium">{{
                                                    perimetreLabel(entry)
                                                }}</span>
                                                <ChevronDown
                                                    v-if="
                                                        !isPorteeExpanded(
                                                            entry.role_name,
                                                        )
                                                    "
                                                    class="h-3.5 w-3.5"
                                                />
                                                <ChevronUp
                                                    v-else
                                                    class="h-3.5 w-3.5"
                                                />
                                            </button>
                                            <span
                                                v-else
                                                class="text-xs text-muted-foreground/40"
                                                >—</span
                                            >
                                        </td>
                                    </tr>

                                    <!-- Sous-ligne portée -->
                                    <tr
                                        v-if="
                                            !isUnlimitedRole(entry.role_name) &&
                                            (entry.peut_valider ||
                                                entry.is_actif) &&
                                            isPorteeExpanded(entry.role_name)
                                        "
                                        :key="entry.role_name + '-portee'"
                                        class="border-b bg-muted/5"
                                    >
                                        <td colspan="4" class="px-8 py-4">
                                            <div class="space-y-3">
                                                <div
                                                    class="flex flex-wrap gap-2"
                                                >
                                                    <button
                                                        v-for="opt in [
                                                            [
                                                                'toutes_agences',
                                                                'Toutes les agences',
                                                            ],
                                                            [
                                                                'son_agence',
                                                                'Son agence uniquement',
                                                            ],
                                                            [
                                                                'agences_selectionnees',
                                                                'Agences sélectionnées',
                                                            ],
                                                        ] as const"
                                                        :key="opt[0]"
                                                        type="button"
                                                        class="rounded-full border px-3 py-1 text-xs font-medium transition-colors"
                                                        :class="
                                                            entry.perimetre ===
                                                            opt[0]
                                                                ? 'border-primary bg-primary text-primary-foreground'
                                                                : 'border-border text-muted-foreground hover:border-primary/40 hover:text-foreground'
                                                        "
                                                        @click="
                                                            setPerimetre(
                                                                entry,
                                                                opt[0],
                                                            )
                                                        "
                                                    >
                                                        {{ opt[1] }}
                                                    </button>
                                                </div>
                                                <div
                                                    v-if="
                                                        entry.perimetre ===
                                                        'agences_selectionnees'
                                                    "
                                                    class="rounded-lg border border-dashed bg-muted/20 px-4 py-3"
                                                >
                                                    <div
                                                        v-if="
                                                            sites.length === 0
                                                        "
                                                        class="text-xs text-muted-foreground italic"
                                                    >
                                                        Aucune agence
                                                        configurée.
                                                    </div>
                                                    <div
                                                        v-else
                                                        class="grid grid-cols-2 gap-1 sm:grid-cols-3 lg:grid-cols-4"
                                                    >
                                                        <button
                                                            v-for="site in sites"
                                                            :key="site.id"
                                                            type="button"
                                                            class="flex items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors hover:bg-muted/50"
                                                            :class="
                                                                hasSite(
                                                                    entry,
                                                                    site.id,
                                                                )
                                                                    ? 'text-primary'
                                                                    : 'text-muted-foreground'
                                                            "
                                                            @click="
                                                                toggleSite(
                                                                    entry,
                                                                    site.id,
                                                                )
                                                            "
                                                        >
                                                            <div
                                                                class="flex h-4 w-4 shrink-0 items-center justify-center rounded border-2 transition-all"
                                                                :class="
                                                                    hasSite(
                                                                        entry,
                                                                        site.id,
                                                                    )
                                                                        ? 'border-primary bg-primary text-primary-foreground'
                                                                        : 'border-border'
                                                                "
                                                            >
                                                                <Check
                                                                    v-if="
                                                                        hasSite(
                                                                            entry,
                                                                            site.id,
                                                                        )
                                                                    "
                                                                    class="h-2.5 w-2.5"
                                                                />
                                                            </div>
                                                            <span
                                                                class="truncate text-xs"
                                                                >{{
                                                                    site.nom
                                                                }}</span
                                                            >
                                                            <span
                                                                v-if="site.code"
                                                                class="ml-auto shrink-0 font-mono text-xs opacity-50"
                                                                >{{
                                                                    site.code
                                                                }}</span
                                                            >
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    <!-- Légende -->
                    <div
                        class="flex items-center gap-4 border-t bg-muted/20 px-6 py-3 text-xs text-muted-foreground"
                    >
                        <span class="flex items-center gap-1.5"
                            ><span
                                class="inline-block h-2 w-2 rounded-sm bg-primary"
                            />
                            Accordé</span
                        >
                        <span class="flex items-center gap-1.5"
                            ><span
                                class="inline-block h-2 w-2 rounded-sm border border-border bg-background"
                            />
                            Non accordé</span
                        >
                        <span class="flex items-center gap-1.5"
                            ><Shield class="h-3 w-3 text-blue-500" /> Admin —
                            accès automatique</span
                        >
                    </div>
                </div>

                <div
                    class="overflow-hidden rounded-xl border bg-card shadow-sm"
                    data-testid="frequence-carburant"
                >
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-6 py-3"
                    >
                        <Fuel class="h-4 w-4 text-muted-foreground" />
                        <p class="text-sm font-medium">
                            Fréquence des pleins des véhicules
                        </p>
                    </div>

                    <div class="space-y-4 px-6 py-4">
                        <div class="flex items-start gap-3">
                            <Checkbox
                                id="frequence-actif"
                                :model-value="frequenceForm.actif"
                                :disabled="savingFrequence"
                                @update:model-value="
                                    frequenceForm.actif = $event === true
                                "
                            />
                            <div>
                                <Label
                                    for="frequence-actif"
                                    class="cursor-pointer text-sm font-medium"
                                    >Contrôler le nombre de commandes entre deux
                                    pleins</Label
                                >
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    Le premier plein d'un véhicule est permis
                                    dès sa première commande. Ensuite, une
                                    nouvelle dépense de carburant n'est permise
                                    qu'après le nombre de commandes ci-dessous
                                    (ventes, distributions et transferts du
                                    véhicule, toutes agences, hors brouillons et
                                    annulés).
                                </p>
                            </div>
                        </div>

                        <div
                            class="flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4"
                        >
                            <div class="min-w-0 flex-1">
                                <Label
                                    for="frequence-commandes"
                                    class="text-sm font-medium"
                                    :class="
                                        frequenceForm.actif
                                            ? 'text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                    >Nombre de commandes entre deux
                                    pleins</Label
                                >
                                <p
                                    v-if="
                                        frequenceForm.commandes_entre_pleins > 0
                                    "
                                    class="mt-0.5 text-xs text-muted-foreground"
                                    data-testid="frequence-exemple"
                                >
                                    Exemple : plein sur la commande 1, prochain
                                    plein permis sur la commande
                                    {{
                                        1 +
                                        frequenceForm.commandes_entre_pleins
                                    }}, soit
                                    {{
                                        pluriel(
                                            frequenceForm.commandes_entre_pleins,
                                            'nouvelle commande',
                                        )
                                    }}
                                    après le dernier plein.
                                </p>
                            </div>
                            <input
                                id="frequence-commandes"
                                type="text"
                                inputmode="numeric"
                                :value="
                                    frequenceForm.commandes_entre_pleins || ''
                                "
                                :disabled="
                                    !frequenceForm.actif || savingFrequence
                                "
                                :aria-invalid="!!erreurFrequence"
                                class="w-24 rounded-md border bg-background px-3 py-2 text-right text-lg font-bold tabular-nums shadow-sm focus:ring-2 focus:ring-ring focus:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                @input="onCommandesInput"
                            />
                        </div>

                        <p
                            v-if="erreurFrequence"
                            class="text-xs text-destructive"
                            data-testid="frequence-erreur"
                        >
                            {{ erreurFrequence }}
                        </p>

                        <div class="flex justify-end">
                            <Button
                                type="button"
                                size="sm"
                                :disabled="savingFrequence"
                                data-testid="frequence-enregistrer"
                                @click="saveFrequence"
                            >
                                <Loader2
                                    v-if="savingFrequence"
                                    class="h-4 w-4 animate-spin"
                                />
                                <Save v-else class="h-4 w-4" />
                                Enregistrer
                            </Button>
                        </div>
                    </div>
                </div>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
    transition: opacity 0.3s ease;
}
.fade-enter-from,
.fade-leave-to {
    opacity: 0;
}
</style>
