<script setup lang="ts">
import AppTopbarProfile from '@/components/AppTopbarProfile.vue';
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import EnvironmentBadge from '@/components/EnvironmentBadge.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useAppearance } from '@/composables/useAppearance';
import type { BreadcrumbItemType } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { onClickOutside } from '@vueuse/core';
import {
    AlertTriangle,
    ArrowRightLeft,
    Bell,
    CircleDollarSign,
    Loader2,
    MessageSquare,
    Moon,
    Package,
    PackageX,
    Route,
    Sun,
} from 'lucide-vue-next';
import IconField from 'primevue/iconfield';
import InputIcon from 'primevue/inputicon';
import InputText from 'primevue/inputtext';
import { computed, onMounted, ref, watch } from 'vue';

// Lot 8 (ADR 0060) : un résultat Contacts porte son lien et un badge par fonction (lien vers
// l'écran métier quand il existe).
type SearchBadge = { libelle: string; href: string | null };
type SearchItem = {
    id: string;
    title: string;
    subtitle: string | null;
    href?: string;
    badges?: SearchBadge[];
};
type SearchCategory = { label: string; total: number; items: SearchItem[] };
type SearchResults = Record<string, SearchCategory>;

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItemType[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);

const { updateAppearance } = useAppearance();
const isDark = ref(false);
const page = usePage();

// ── Recherche globale ─────────────────────────────────────────────────────────
const searchQuery = ref('');
const searchResults = ref<SearchResults | null>(null);
const isSearchOpen = ref(false);
const isSearchLoading = ref(false);
const searchWrapper = ref<HTMLElement | null>(null);

let debounceTimer: ReturnType<typeof setTimeout> | null = null;

watch(searchQuery, (val) => {
    if (debounceTimer) clearTimeout(debounceTimer);
    if (val.trim().length < 2) {
        searchResults.value = null;
        isSearchOpen.value = false;
        isSearchLoading.value = false;
        return;
    }
    isSearchOpen.value = true;
    isSearchLoading.value = true;
    debounceTimer = setTimeout(async () => {
        try {
            const params = new URLSearchParams({ q: val.trim(), limit: '5' });
            const res = await fetch(`/backoffice/search/global?${params}`, {
                headers: { Accept: 'application/json' },
            });
            if (!res.ok) return;
            const data = await res.json();
            searchResults.value = data.results as SearchResults;
        } catch {
            // silent
        } finally {
            isSearchLoading.value = false;
        }
    }, 300);
});

onClickOutside(searchWrapper, () => {
    isSearchOpen.value = false;
});

function closeSearch() {
    isSearchOpen.value = false;
    searchQuery.value = '';
    searchResults.value = null;
}

const categoryRoutes: Record<string, (id: string) => string> = {
    clients: (id) => `/backoffice/clients/${id}`,
    commandes: (id) => `/backoffice/ventes/${id}`,
    factures: (_id) => `/backoffice/factures`,
    transferts: (id) => `/backoffice/logistique/${id}`,
    vehicules: (id) => `/backoffice/vehicules/${id}`,
    proprietaires: (id) => `/backoffice/proprietaires/${id}`,
    // Fiche livreur : route self-view (livreurs.show) hors préfixe /backoffice,
    // aussi accessible au staff avec la permission livreurs.read (cf. LivreurPolicy::view()).
    livreurs: (id) => `/livreurs/${id}`,
    // Référentiel Contacts : l'id porte le type de fiche (« personnes/… », « entreprises/… »).
    contacts: (id) => `/backoffice/contacts/${id}`,
};

function navigateTo(category: string, item: SearchItem) {
    const url = item.href ?? categoryRoutes[category]?.(item.id);
    if (url) {
        router.visit(url);
        closeSearch();
    }
}

function visiter(url: string) {
    router.visit(url);
    closeSearch();
}

function hasResults(results: SearchResults | null): boolean {
    if (!results) return false;
    return Object.values(results).some((cat) => cat.items.length > 0);
}

const stockAlertes = computed(
    () =>
        (page.props as any).stock_alertes ?? {
            ruptures: 0,
            faibles: 0,
            total: 0,
        },
);
const _produits = computed(() => (page.props as any).produits_alertes ?? []);
const contactMessagesNonLus = computed(
    () => (page.props as any).contact_messages_non_lus ?? 0,
);
const mouvementsFondsAConfirmer = computed(
    () => (page.props as any).mouvements_fonds_a_confirmer ?? 0,
);
const ecartsReception = computed<{
    total: number;
    recents: { id: string; message: string; created_at: string | null }[];
}>(() => (page.props as any).ecarts_reception ?? { total: 0, recents: [] });
// Changements de destination des transferts (ADR 0077) : ouvrir la notification la marque lue.
const transfertsRediriges = computed<{
    total: number;
    recents: {
        id: string;
        titre: string;
        message: string;
        created_at: string | null;
    }[];
}>(() => (page.props as any).transferts_rediriges ?? { total: 0, recents: [] });
// Contrôle des encaissements (ADR 0036) : alertes non lues ; ouvrir la fiche les marque lues.
const anomaliesEncaissement = computed<{
    total: number;
    recents: {
        id: string;
        message: string;
        gravite: string | null;
        url: string | null;
        created_at: string | null;
    }[];
}>(
    () =>
        (page.props as any).anomalies_encaissement ?? { total: 0, recents: [] },
);
const totalNotifications = computed(
    () =>
        stockAlertes.value.total +
        contactMessagesNonLus.value +
        mouvementsFondsAConfirmer.value +
        ecartsReception.value.total +
        transfertsRediriges.value.total +
        anomaliesEncaissement.value.total,
);

function syncThemeState() {
    if (typeof document === 'undefined') return;
    isDark.value = document.documentElement.classList.contains('dark');
}

function toggleTheme() {
    updateAppearance(isDark.value ? 'light' : 'dark');
    syncThemeState();
}

onMounted(() => {
    syncThemeState();
});
</script>

<template>
    <header
        class="flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border/70 px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4"
    >
        <div class="flex items-center gap-2">
            <SidebarTrigger class="-ml-1" />
            <EnvironmentBadge />
            <template v-if="breadcrumbs && breadcrumbs.length > 0">
                <Breadcrumbs
                    :breadcrumbs="breadcrumbs"
                    class="hidden sm:block"
                />
            </template>
        </div>

        <div class="ml-auto flex items-center gap-1">
            <!-- Recherche globale -->
            <div ref="searchWrapper" class="relative">
                <IconField>
                    <InputIcon class="pointer-events-none">
                        <Loader2
                            v-if="isSearchLoading"
                            class="h-4 w-4 animate-spin text-muted-foreground"
                        />
                        <svg
                            v-else
                            class="h-4 w-4 text-muted-foreground"
                            xmlns="http://www.w3.org/2000/svg"
                            fill="none"
                            viewBox="0 0 24 24"
                            stroke="currentColor"
                        >
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="2"
                                d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"
                            />
                        </svg>
                    </InputIcon>
                    <InputText
                        v-model="searchQuery"
                        placeholder="Recherche"
                        class="w-36 rounded-full text-sm sm:w-64 lg:w-80"
                        data-testid="global-search"
                        @keydown.escape="closeSearch"
                    />
                </IconField>

                <!-- Dropdown résultats : pleine largeur sous la barre sur téléphone (ancré au
                     champ, il déborderait à gauche de l'écran), aligné sous le champ au-delà. -->
                <div
                    v-if="isSearchOpen"
                    class="fixed inset-x-4 top-[4.25rem] z-50 max-h-[70vh] overflow-y-auto rounded-lg border bg-background shadow-lg sm:absolute sm:inset-x-auto sm:top-full sm:right-0 sm:mt-2 sm:w-80"
                >
                    <!-- Chargement -->
                    <div
                        v-if="isSearchLoading"
                        class="py-6 text-center text-sm text-muted-foreground"
                    >
                        Recherche en cours…
                    </div>

                    <!-- Aucun résultat -->
                    <div
                        v-else-if="!hasResults(searchResults)"
                        class="py-6 text-center text-sm text-muted-foreground"
                    >
                        Aucun résultat pour
                        <span class="font-medium">« {{ searchQuery }} »</span>
                    </div>

                    <!-- Résultats groupés par catégorie -->
                    <template v-else>
                        <template
                            v-for="(cat, key) in searchResults"
                            :key="key"
                        >
                            <div v-if="cat.items.length > 0">
                                <div
                                    class="border-b bg-muted/40 px-3 py-1.5 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase"
                                >
                                    {{ cat.label }}
                                </div>
                                <div
                                    v-for="item in cat.items"
                                    :key="item.id"
                                    class="transition-colors hover:bg-muted/50"
                                >
                                    <button
                                        class="flex w-full flex-col px-3 pt-2 text-left"
                                        :class="
                                            item.badges?.length
                                                ? 'pb-1'
                                                : 'pb-2'
                                        "
                                        @click="navigateTo(String(key), item)"
                                    >
                                        <span class="text-sm font-medium">{{
                                            item.title
                                        }}</span>
                                        <span
                                            v-if="item.subtitle"
                                            class="text-xs text-muted-foreground"
                                            >{{ item.subtitle }}</span
                                        >
                                    </button>
                                    <div
                                        v-if="item.badges?.length"
                                        class="flex flex-wrap gap-1 px-3 pb-2"
                                        data-testid="recherche-badges-fonctions"
                                    >
                                        <template
                                            v-for="badge in item.badges"
                                            :key="badge.libelle + badge.href"
                                        >
                                            <button
                                                v-if="badge.href"
                                                type="button"
                                                class="rounded border px-1.5 py-0.5 text-[11px] text-muted-foreground hover:border-primary hover:text-primary"
                                                :title="`Ouvrir l'écran ${badge.libelle}`"
                                                @click="visiter(badge.href)"
                                            >
                                                {{ badge.libelle }}
                                            </button>
                                            <span
                                                v-else
                                                class="rounded border px-1.5 py-0.5 text-[11px] text-muted-foreground"
                                                >{{ badge.libelle }}</span
                                            >
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </template>
                </div>
            </div>

            <Button
                variant="ghost"
                size="icon"
                class="relative h-9 w-9"
                @click="toggleTheme"
            >
                <Sun v-if="isDark" class="h-5 w-5" />
                <Moon v-else class="h-5 w-5" />
                <span class="sr-only">Changer le theme</span>
            </Button>

            <!-- Cloche notifications -->
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="relative h-9 w-9"
                    >
                        <Bell class="h-5 w-5" />
                        <span
                            v-if="totalNotifications > 0"
                            class="absolute top-1 right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-destructive px-0.5 text-[10px] font-bold text-destructive-foreground"
                            >{{ totalNotifications }}</span
                        >
                        <span class="sr-only">Notifications</span>
                    </Button>
                </DropdownMenuTrigger>

                <DropdownMenuContent align="end" class="w-80">
                    <!-- En-tête -->
                    <div
                        class="flex items-center justify-between border-b px-4 py-3"
                    >
                        <span class="text-sm font-semibold">Notifications</span>
                        <span
                            v-if="totalNotifications > 0"
                            class="rounded-full bg-destructive px-2 py-0.5 text-[10px] font-bold text-destructive-foreground"
                        >
                            {{ totalNotifications }}
                        </span>
                    </div>

                    <!-- Aucune notif -->
                    <div
                        v-if="totalNotifications === 0"
                        class="flex flex-col items-center gap-2 py-8 text-center text-sm text-muted-foreground"
                    >
                        <Bell class="h-8 w-8 opacity-20" />
                        <p>Aucune notification</p>
                    </div>

                    <!-- Contrôle des encaissements (ADR 0036) -->
                    <div
                        v-if="anomaliesEncaissement.total > 0"
                        class="border-b"
                        data-testid="cloche-anomalies-encaissement"
                    >
                        <div
                            class="flex items-center gap-2 bg-destructive/5 px-4 py-2"
                        >
                            <CircleDollarSign
                                class="h-3.5 w-3.5 text-destructive"
                            />
                            <span class="text-xs font-semibold text-destructive"
                                >Anomalies d'encaissement ({{
                                    anomaliesEncaissement.total
                                }})</span
                            >
                        </div>
                        <Link
                            v-for="alerte in anomaliesEncaissement.recents"
                            :key="alerte.id"
                            :href="
                                alerte.url ??
                                '/backoffice/comptabilite/tresorerie/controle-encaissements'
                            "
                            class="block w-full px-4 py-2.5 text-left text-xs text-muted-foreground transition-colors hover:bg-muted/50"
                        >
                            <span class="block">{{ alerte.message }}</span>
                            <span class="block text-[11px] opacity-70">{{
                                alerte.created_at
                            }}</span>
                        </Link>
                    </div>

                    <!-- Écarts de réception des transferts (ADR 0032) -->
                    <div v-if="ecartsReception.total > 0" class="border-b">
                        <div
                            class="flex items-center gap-2 bg-amber-50 px-4 py-2 dark:bg-amber-950/20"
                        >
                            <PackageX class="h-3.5 w-3.5 text-amber-500" />
                            <span
                                class="text-xs font-semibold text-amber-700 dark:text-amber-400"
                                >Écarts de réception ({{
                                    ecartsReception.total
                                }})</span
                            >
                        </div>
                        <Link
                            v-for="ecart in ecartsReception.recents"
                            :key="ecart.id"
                            :href="`/backoffice/logistique/ecarts-reception/${ecart.id}/ouvrir`"
                            method="post"
                            as="button"
                            class="block w-full px-4 py-2.5 text-left text-xs text-muted-foreground transition-colors hover:bg-muted/50"
                        >
                            <span class="block">{{ ecart.message }}</span>
                            <span class="block text-[11px] opacity-70">{{
                                ecart.created_at
                            }}</span>
                        </Link>
                    </div>

                    <!-- Transferts redirigés (ADR 0077) -->
                    <div
                        v-if="transfertsRediriges.total > 0"
                        class="border-b"
                        data-testid="cloche-transferts-rediriges"
                    >
                        <div
                            class="flex items-center gap-2 bg-sky-50 px-4 py-2 dark:bg-sky-950/20"
                        >
                            <Route class="h-3.5 w-3.5 text-sky-500" />
                            <span
                                class="text-xs font-semibold text-sky-700 dark:text-sky-400"
                                >Transferts redirigés ({{
                                    transfertsRediriges.total
                                }})</span
                            >
                        </div>
                        <Link
                            v-for="redirection in transfertsRediriges.recents"
                            :key="redirection.id"
                            :href="`/backoffice/logistique/transferts-rediriges/${redirection.id}/ouvrir`"
                            method="post"
                            as="button"
                            class="block w-full px-4 py-2.5 text-left text-xs text-muted-foreground transition-colors hover:bg-muted/50"
                        >
                            <span class="block font-medium text-foreground">{{
                                redirection.titre
                            }}</span>
                            <span class="block">{{ redirection.message }}</span>
                            <span class="block text-[11px] opacity-70">{{
                                redirection.created_at
                            }}</span>
                        </Link>
                    </div>

                    <!-- Ruptures -->
                    <div v-if="stockAlertes.ruptures > 0" class="border-b">
                        <div
                            class="flex items-center gap-2 bg-destructive/5 px-4 py-2"
                        >
                            <AlertTriangle
                                class="h-3.5 w-3.5 text-destructive"
                            />
                            <span class="text-xs font-semibold text-destructive"
                                >Rupture de stock ({{
                                    stockAlertes.ruptures
                                }})</span
                            >
                        </div>
                        <Link
                            href="/backoffice/produits"
                            class="block px-4 py-2.5 text-xs text-muted-foreground transition-colors hover:bg-muted/50"
                        >
                            Voir les produits en rupture →
                        </Link>
                    </div>

                    <!-- Stocks faibles -->
                    <div v-if="stockAlertes.faibles > 0">
                        <div
                            class="flex items-center gap-2 bg-amber-50 px-4 py-2 dark:bg-amber-950/20"
                        >
                            <AlertTriangle class="h-3.5 w-3.5 text-amber-500" />
                            <span
                                class="text-xs font-semibold text-amber-700 dark:text-amber-400"
                                >Stock faible ({{ stockAlertes.faibles }})</span
                            >
                        </div>
                        <Link
                            href="/backoffice/produits"
                            class="block px-4 py-2.5 text-xs text-muted-foreground transition-colors hover:bg-muted/50"
                        >
                            Voir les produits en alerte →
                        </Link>
                    </div>

                    <!-- Messages contact -->
                    <div v-if="contactMessagesNonLus > 0" class="border-b">
                        <div
                            class="flex items-center gap-2 bg-blue-50 px-4 py-2 dark:bg-blue-950/20"
                        >
                            <MessageSquare class="h-3.5 w-3.5 text-blue-500" />
                            <span
                                class="text-xs font-semibold text-blue-700 dark:text-blue-400"
                                >Messages contact ({{
                                    contactMessagesNonLus
                                }})</span
                            >
                        </div>
                        <Link
                            href="/backoffice/contact-messages"
                            class="block px-4 py-2.5 text-xs text-muted-foreground transition-colors hover:bg-muted/50"
                        >
                            Voir les messages →
                        </Link>
                    </div>

                    <!-- Mouvements de fonds à recevoir -->
                    <div v-if="mouvementsFondsAConfirmer > 0" class="border-b">
                        <div
                            class="flex items-center gap-2 bg-blue-50 px-4 py-2 dark:bg-blue-950/20"
                        >
                            <ArrowRightLeft class="h-3.5 w-3.5 text-blue-500" />
                            <span
                                class="text-xs font-semibold text-blue-700 dark:text-blue-400"
                                >Mouvement de fonds à recevoir ({{
                                    mouvementsFondsAConfirmer
                                }})</span
                            >
                        </div>
                        <Link
                            href="/backoffice/comptabilite/tresorerie/mouvements?statut=envoye"
                            class="block px-4 py-2.5 text-xs text-muted-foreground transition-colors hover:bg-muted/50"
                        >
                            Voir les mouvements à confirmer →
                        </Link>
                    </div>

                    <!-- Footer -->
                    <div
                        v-if="totalNotifications > 0"
                        class="border-t px-4 py-2"
                    >
                        <Link
                            href="/backoffice/produits"
                            class="flex items-center gap-1.5 text-xs font-medium text-primary hover:underline"
                        >
                            <Package class="h-3.5 w-3.5" />
                            Gérer les produits
                        </Link>
                    </div>
                </DropdownMenuContent>
            </DropdownMenu>

            <!-- Profil utilisateur -->
            <AppTopbarProfile />
        </div>
    </header>
</template>
