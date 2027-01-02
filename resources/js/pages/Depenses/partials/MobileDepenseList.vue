<script setup lang="ts">
import StatusDot from '@/components/StatusDot.vue';
import { formatGNF } from '@/lib/utils';
import { estImputationStock, type LigneListeDepenses } from '@/types/depense';
import { Link } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ChevronRight,
    MapPin,
    Package,
    Receipt,
} from 'lucide-vue-next';
import DepenseActions from './DepenseActions.vue';

// `consolidee` : vues « Issues du stock » et « Toutes » (ADR 0083, DEPIMP-030) — origine et net
// imputable sur chaque carte ; une sortie de stock est en lecture seule et ouvre son bon.
withDefaults(
    defineProps<{ depenses: LigneListeDepenses[]; consolidee?: boolean }>(),
    { consolidee: false },
);
const emit = defineEmits<{
    audit: [id: string];
    soumettre: [id: string];
    valider: [id: string];
    rejeter: [id: string];
    supprimer: [id: string];
}>();

function formatMontant(value: number | null): string {
    if (value === null) return '—';
    return `${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 }).format(value)} GNF`;
}

function formatDate(value: string): string {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return value;
    return value.split('-').reverse().join('/');
}
</script>

<template>
    <section class="space-y-2.5 px-4 sm:hidden" aria-label="Liste des dépenses">
        <div
            v-if="!depenses.length"
            class="rounded-2xl border bg-card px-6 py-12 text-center"
        >
            <Receipt class="mx-auto size-10 text-muted-foreground/40" />
            <p class="mt-3 font-medium">
                {{
                    consolidee
                        ? 'Aucune ligne à afficher'
                        : 'Aucune dépense à afficher'
                }}
            </p>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    consolidee
                        ? 'Aucune ligne ne correspond aux critères actuels.'
                        : 'Aucune dépense ne correspond aux critères actuels.'
                }}
            </p>
        </div>
        <template v-for="d in depenses" :key="d.cle ?? d.id">
            <article
                v-if="estImputationStock(d)"
                data-testid="imputation-stock-card"
                class="relative rounded-2xl border border-border/60 bg-card"
            >
                <Link
                    :href="`/backoffice/stock/sorties/${d.sortie_stock_id}`"
                    :aria-label="`Sortie de stock ${d.numero}, ${d.beneficiaire_label ?? 'propriétaire'}. Voir le bon de sortie`"
                    class="block rounded-2xl p-3.5 transition-colors hover:bg-muted/20 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none active:bg-muted/40"
                >
                    <div class="flex items-center gap-3">
                        <span
                            class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-muted/60 text-muted-foreground"
                            ><Package class="size-5" aria-hidden="true"
                        /></span>
                        <div class="min-w-0 flex-1">
                            <p
                                class="text-sm leading-5 font-semibold break-words"
                            >
                                {{ d.origine_label }}
                                <span class="font-mono text-xs font-medium">{{
                                    d.numero
                                }}</span>
                            </p>
                            <p
                                v-if="d.beneficiaire_label"
                                class="mt-0.5 text-xs leading-5 break-words text-muted-foreground"
                            >
                                {{ d.beneficiaire_label
                                }}<template v-if="d.vehicule_immatriculation">
                                    · {{ d.vehicule_immatriculation }}</template
                                >
                            </p>
                            <p
                                v-if="d.materiel"
                                class="mt-0.5 text-xs leading-5 break-words text-muted-foreground"
                            >
                                {{ d.materiel }} ({{
                                    d.nombre_produits
                                }}
                                produit{{ d.nombre_produits !== 1 ? 's' : '' }})
                            </p>
                        </div>
                    </div>
                    <div
                        class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-border/50 pt-3"
                    >
                        <div>
                            <p class="text-xs text-muted-foreground">
                                Net imputable
                            </p>
                            <p
                                class="text-lg font-semibold break-words tabular-nums"
                            >
                                {{ formatGNF(d.net_imputable) }}
                            </p>
                        </div>
                        <StatusDot
                            :status="d.statut"
                            :label="d.statut_label"
                            size="sm"
                        />
                    </div>
                    <dl
                        class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs leading-5 text-muted-foreground"
                    >
                        <div>
                            <dt>Valeur remise</dt>
                            <dd
                                class="font-medium text-foreground tabular-nums"
                            >
                                {{ formatGNF(d.valeur_remise) }}
                            </dd>
                        </div>
                        <div>
                            <dt>Valeur retournée</dt>
                            <dd
                                class="font-medium text-foreground tabular-nums"
                            >
                                {{ formatGNF(d.valeur_retournee) }}
                            </dd>
                        </div>
                    </dl>
                    <p
                        v-if="d.etat_retour"
                        class="mt-1 text-xs leading-5 text-muted-foreground"
                    >
                        {{ d.etat_retour }}
                    </p>
                    <p
                        v-if="d.statut_imputation_label"
                        class="mt-1 text-xs leading-5 break-words text-muted-foreground"
                    >
                        {{ d.statut_imputation_label }}
                    </p>
                    <div
                        class="mt-2 flex items-start justify-between gap-3 text-xs leading-5 text-muted-foreground"
                    >
                        <div class="min-w-0">
                            <p>
                                Remise le {{ formatDate(d.date_depense ?? '') }}
                            </p>
                            <p v-if="d.site" class="flex items-start gap-1">
                                <MapPin
                                    class="mt-0.5 size-3.5 shrink-0"
                                    aria-hidden="true"
                                /><span class="break-words">{{
                                    d.site.nom
                                }}</span>
                            </p>
                        </div>
                        <span class="flex shrink-0 items-center gap-1"
                            >Voir le bon<ChevronRight
                                class="size-3.5"
                                aria-hidden="true"
                        /></span>
                    </div>
                </Link>
            </article>
            <article
                v-else
                data-testid="depense-card"
                class="relative rounded-2xl border border-border/60 bg-card"
            >
                <div class="absolute top-2 right-2 z-[1]">
                    <DepenseActions
                        :d="d"
                        @audit="emit('audit', $event)"
                        @soumettre="emit('soumettre', $event)"
                        @valider="emit('valider', $event)"
                        @rejeter="emit('rejeter', $event)"
                        @supprimer="emit('supprimer', $event)"
                    />
                </div>
                <Link
                    :href="`/backoffice/depenses/${d.id}`"
                    :aria-label="`${d.type?.libelle ?? 'Dépense'}, ${d.beneficiaire_label ?? 'Interne'}. Voir le détail`"
                    class="block rounded-2xl p-3.5 transition-colors hover:bg-muted/20 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none active:bg-muted/40"
                >
                    <div class="flex items-center gap-3 pr-11">
                        <span
                            class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-muted/60 text-muted-foreground"
                            ><Receipt class="size-5" aria-hidden="true"
                        /></span>
                        <div class="min-w-0 flex-1">
                            <p
                                class="line-clamp-2 text-sm leading-5 font-semibold break-words"
                            >
                                {{ d.type?.libelle ?? 'Dépense' }}
                            </p>
                            <p
                                v-if="d.beneficiaire_label"
                                class="mt-0.5 text-xs leading-5 break-words text-muted-foreground"
                            >
                                {{ d.beneficiaire_label }}
                            </p>
                            <p
                                v-if="d.sans_commande"
                                class="mt-0.5 flex items-center gap-1 text-xs font-medium text-amber-700 dark:text-amber-400"
                            >
                                <AlertTriangle class="size-3 shrink-0" />
                                Sans commande
                            </p>
                            <p
                                v-else-if="d.commande_reference"
                                class="mt-0.5 font-mono text-xs text-muted-foreground"
                            >
                                {{ d.commande_reference }}
                            </p>
                        </div>
                    </div>
                    <div
                        class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-border/50 pt-3"
                    >
                        <p
                            class="text-lg font-semibold break-words tabular-nums"
                        >
                            {{ formatMontant(d.montant) }}
                        </p>
                        <StatusDot
                            :status="d.statut"
                            :label="d.statut_label"
                            size="sm"
                        />
                    </div>
                    <p
                        v-if="consolidee"
                        data-testid="depense-card-net"
                        class="mt-2 text-xs leading-5 text-muted-foreground"
                    >
                        Saisie · Net imputable :
                        <span
                            class="font-medium text-foreground tabular-nums"
                            >{{
                                d.net_imputable === null ||
                                d.net_imputable === undefined
                                    ? '—'
                                    : formatGNF(d.net_imputable)
                            }}</span
                        >
                    </p>
                    <div
                        class="mt-2 flex items-start justify-between gap-3 text-xs leading-5 text-muted-foreground"
                    >
                        <div class="min-w-0">
                            <p>{{ formatDate(d.date_depense) }}</p>
                            <p v-if="d.site" class="flex items-start gap-1">
                                <MapPin
                                    class="mt-0.5 size-3.5 shrink-0"
                                    aria-hidden="true"
                                /><span class="break-words">{{
                                    d.site.nom
                                }}</span>
                            </p>
                        </div>
                        <span class="flex shrink-0 items-center gap-1"
                            >Détails<ChevronRight
                                class="size-3.5"
                                aria-hidden="true"
                        /></span>
                    </div>
                </Link>
            </article>
        </template>
    </section>
</template>
