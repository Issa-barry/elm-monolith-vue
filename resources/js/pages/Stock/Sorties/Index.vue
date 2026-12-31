<script setup lang="ts">
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import ListPageActions from '@/components/ListPageActions.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useClickableTableRow } from '@/composables/useClickableTableRow';
import { useFlashToast } from '@/composables/useFlashToast';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatGNF } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import {
    Ban,
    CheckCircle2,
    Eye,
    FileText,
    MoreVertical,
    PackageCheck,
    PackageMinus,
    Pencil,
    Plus,
    Undo2,
} from 'lucide-vue-next';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import Dialog from 'primevue/dialog';
import Paginator, { type PageState } from 'primevue/paginator';
import { ref } from 'vue';

interface Sortie {
    id: string;
    numero: string;
    statut: string;
    statut_label: string;
    etat_retour_label: string | null;
    qte_remise: number | null;
    qte_retournee: number | null;
    date_intervention: string;
    date_remise: string | null;
    site_nom: string;
    destination: string;
    destination_label: string;
    beneficiaire: string;
    motif_label: string;
    montant: number | null;
    demandeur: string | null;
    demandee_le: string | null;
    validateur: string | null;
    validee_le: string | null;
    produits: { libelle: string; quantite: number }[];
    actions: {
        modifier: boolean;
        valider: boolean;
        remettre: boolean;
        annuler: boolean;
        retour: boolean;
    };
}
interface Option {
    value: string;
    label: string;
}

const props = defineProps<{
    sorties: { data: Sortie[]; total: number; par_page: number; page: number };
    circuit_actif: boolean;
    filters: Record<string, unknown>;
    statuts: Option[];
    destinations: Option[];
    sites: { id: string; nom: string }[];
}>();

const { can } = usePermissions();
useFlashToast();

// Lien vers le catalogue seulement pour qui peut le consulter (A3) : la permission de demander
// une sortie suffit pour cette page, sans ouvrir les produits.
const breadcrumbs: BreadcrumbItem[] = [
    ...(can('produits.read')
        ? [{ title: 'Produits', href: '/backoffice/produits' }]
        : []),
    { title: 'Sorties de stock', href: '/backoffice/stock/sorties' },
];

// Ordre A2 : Agence (sélecteur de DataFilters) → Statut → Recherche → Période → Destination.
const fiche = (s: Sortie) => `/backoffice/stock/sorties/${s.id}`;
// Ligne cliquable vers la fiche, comme les autres listes ; le menu ⋮ porte les actions permises.
const { onRowClick, bodyRowPt } = useClickableTableRow<Sortie>(fiche);
// Les actions qui demandent une saisie ou une confirmation s'ouvrent sur la fiche.
const ficheAction = (s: Sortie, action: string) =>
    `${fiche(s)}?action=${action}`;

const filterFields: FilterField[] = [
    {
        key: 'statut',
        label: 'Statut',
        type: 'select',
        options: props.statuts,
        placeholder: 'Tous statuts',
    },
    {
        key: 'recherche',
        label: 'Recherche',
        type: 'text',
        placeholder: 'N° de bon, immatriculation, pièce…',
    },
    { key: 'periode', label: 'Période', type: 'period', defaultValue: 'tout' },
    {
        key: 'destination',
        label: 'Destination',
        type: 'select',
        options: props.destinations,
        placeholder: 'Toutes destinations',
    },
];

function changerPage(event: PageState) {
    router.get(
        '/backoffice/stock/sorties',
        { ...props.filters, page: event.page + 1 },
        { preserveState: true, preserveScroll: true },
    );
}

const activationOuverte = ref(false);
const activationEnCours = ref(false);
function activer() {
    activationEnCours.value = true;
    router.post(
        '/backoffice/stock/sorties/activer',
        {},
        {
            preserveScroll: true,
            onSuccess: () => (activationOuverte.value = false),
            onFinish: () => (activationEnCours.value = false),
        },
    );
}
</script>

<template>
    <Head><title>Sorties de stock</title></Head>
    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <div class="flex flex-col gap-6 p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">
                        Sorties de stock
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ sorties.total }} bon{{
                            sorties.total !== 1 ? 's' : ''
                        }}
                        de sortie
                    </p>
                </div>
                <ListPageActions>
                    <template #filters>
                        <DataFilters
                            trigger-only
                            url="/backoffice/stock/sorties"
                            :values="filters"
                            :fields="filterFields"
                            :sites="sites"
                            :result-count="sorties.total"
                        />
                    </template>
                    <template
                        v-if="circuit_actif && can('sorties-stock.create')"
                        #primary
                    >
                        <Link href="/backoffice/stock/sorties/create">
                            <Button
                                ><Plus class="mr-2 h-4 w-4" />Nouvelle
                                sortie</Button
                            >
                        </Link>
                    </template>
                </ListPageActions>
            </div>

            <div
                v-if="!circuit_actif"
                class="flex flex-col items-center gap-3 rounded-xl border bg-card px-6 py-12 text-center"
                data-testid="circuit-inactif"
            >
                <PackageMinus
                    class="h-10 w-10 text-muted-foreground opacity-40"
                />
                <p class="max-w-xl text-sm text-muted-foreground">
                    Le circuit des sorties de stock n’est pas activé. Une fois
                    activé, les produits dont la catégorie autorise une sortie
                    ne quittent plus le stock que par un bon de sortie validé
                    puis remis ; l’ajustement ne permet plus que les corrections
                    d’inventaire.
                </p>
                <Button
                    v-if="can('sorties-stock.activer')"
                    data-testid="activer-circuit"
                    @click="activationOuverte = true"
                    >Activer le circuit des sorties</Button
                >
            </div>

            <div v-else class="overflow-hidden rounded-xl border bg-card">
                <DataTable
                    :value="sorties.data"
                    data-key="id"
                    striped-rows
                    class="text-sm"
                    table-class="w-full min-w-[1320px]"
                    :pt="{ bodyRow: bodyRowPt }"
                    @row-click="onRowClick"
                >
                    <Column header="Bon" style="min-width: 140px">
                        <template #body="{ data }">
                            <Link
                                :href="`/backoffice/stock/sorties/${data.id}`"
                                class="font-mono font-medium hover:underline"
                                >{{ data.numero }}</Link
                            >
                        </template>
                    </Column>
                    <Column header="Date" style="min-width: 150px">
                        <template #body="{ data }">
                            <span class="tabular-nums">{{
                                data.demandee_le
                            }}</span>
                        </template>
                    </Column>
                    <Column header="Produit" style="min-width: 220px">
                        <template #body="{ data }">
                            <div
                                v-for="(produit, i) in data.produits.slice(
                                    0,
                                    2,
                                )"
                                :key="i"
                                data-testid="sortie-produit"
                            >
                                {{ produit.libelle }}
                                <span class="text-muted-foreground"
                                    >× {{ produit.quantite }}</span
                                >
                            </div>
                            <div
                                v-if="data.produits.length > 2"
                                class="text-xs text-muted-foreground"
                            >
                                + {{ data.produits.length - 2 }}
                                {{
                                    data.produits.length - 2 > 1
                                        ? 'autres produits'
                                        : 'autre produit'
                                }}
                            </div>
                        </template>
                    </Column>
                    <Column field="site_nom" header="Site" />
                    <Column header="Bénéficiaire" style="min-width: 180px">
                        <template #body="{ data }">
                            <div class="font-medium">
                                {{ data.beneficiaire }}
                            </div>
                            <div class="text-xs text-muted-foreground">
                                {{ data.destination_label }}
                            </div>
                        </template>
                    </Column>
                    <Column field="motif_label" header="Motif" />
                    <Column header="Statut" style="width: 130px">
                        <template #body="{ data }">
                            <StatusDot
                                :status="data.statut"
                                :label="data.statut_label"
                            />
                            <div
                                v-if="data.etat_retour_label"
                                class="mt-0.5 text-xs text-muted-foreground"
                                data-testid="sortie-etat-retour"
                            >
                                {{ data.etat_retour_label }} ·
                                {{ data.qte_retournee }} /
                                {{ data.qte_remise }}
                            </div>
                        </template>
                    </Column>
                    <Column header="Valeur" style="width: 130px">
                        <template #body="{ data }">
                            <span class="tabular-nums">{{
                                data.montant === null
                                    ? '—'
                                    : formatGNF(data.montant)
                            }}</span>
                        </template>
                    </Column>
                    <Column field="demandeur" header="Demandé par" />
                    <Column header="Validé par" style="min-width: 150px">
                        <template #body="{ data }">
                            <div>{{ data.validateur ?? '—' }}</div>
                            <div
                                v-if="data.validee_le"
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                {{ data.validee_le }}
                            </div>
                        </template>
                    </Column>

                    <Column header="Actions" style="width: 70px">
                        <template #body="{ data }">
                            <DropdownMenu>
                                <DropdownMenuTrigger as-child>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        class="h-8 w-8"
                                        :aria-label="`Actions du bon ${data.numero}`"
                                        data-testid="actions-sortie"
                                    >
                                        <MoreVertical class="h-4 w-4" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end" class="w-52">
                                    <DropdownMenuItem as-child>
                                        <Link
                                            :href="fiche(data)"
                                            class="flex w-full cursor-pointer items-center gap-2"
                                        >
                                            <Eye class="h-4 w-4" />Voir les
                                            détails
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        v-if="data.actions.modifier"
                                        as-child
                                    >
                                        <Link
                                            :href="`${fiche(data)}/edit`"
                                            class="flex w-full cursor-pointer items-center gap-2"
                                        >
                                            <Pencil class="h-4 w-4" />Modifier
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        v-if="data.actions.valider"
                                        as-child
                                    >
                                        <Link
                                            :href="ficheAction(data, 'valider')"
                                            class="flex w-full cursor-pointer items-center gap-2 text-emerald-600"
                                        >
                                            <CheckCircle2
                                                class="h-4 w-4"
                                            />Valider
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        v-if="data.actions.remettre"
                                        as-child
                                    >
                                        <Link
                                            :href="
                                                ficheAction(data, 'remettre')
                                            "
                                            class="flex w-full cursor-pointer items-center gap-2"
                                        >
                                            <PackageCheck
                                                class="h-4 w-4"
                                            />Remettre les pièces
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        v-if="data.actions.retour"
                                        as-child
                                    >
                                        <Link
                                            :href="ficheAction(data, 'retour')"
                                            class="flex w-full cursor-pointer items-center gap-2"
                                        >
                                            <Undo2 class="h-4 w-4" />Enregistrer
                                            un retour
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem as-child>
                                        <a
                                            :href="`${fiche(data)}/pdf?preview=1`"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="flex w-full cursor-pointer items-center gap-2"
                                        >
                                            <FileText class="h-4 w-4" />Bon PDF
                                        </a>
                                    </DropdownMenuItem>
                                    <template v-if="data.actions.annuler">
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem as-child>
                                            <Link
                                                :href="
                                                    ficheAction(data, 'annuler')
                                                "
                                                class="flex w-full cursor-pointer items-center gap-2 text-destructive"
                                            >
                                                <Ban class="h-4 w-4" />Annuler
                                            </Link>
                                        </DropdownMenuItem>
                                    </template>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </template>
                    </Column>

                    <template #empty>
                        <div
                            class="flex flex-col items-center gap-3 py-12 text-muted-foreground"
                        >
                            <PackageMinus class="h-10 w-10 opacity-30" />
                            <p class="text-sm">Aucune sortie trouvée.</p>
                        </div>
                    </template>
                </DataTable>
                <Paginator
                    v-if="sorties.total > sorties.par_page"
                    :rows="sorties.par_page"
                    :total-records="sorties.total"
                    :first="(sorties.page - 1) * sorties.par_page"
                    @page="changerPage"
                />
            </div>
        </div>

        <Dialog
            v-model:visible="activationOuverte"
            modal
            header="Activer le circuit des sorties"
            :closable="!activationEnCours"
            :style="{ width: '480px', maxWidth: '95vw' }"
        >
            <p class="text-sm text-muted-foreground">
                L’activation est définitive et journalisée. Les sorties de
                pièces vers un véhicule ou un usage interne devront passer par
                un bon de sortie.
            </p>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="activationEnCours"
                    @click="activationOuverte = false"
                    >Fermer</Button
                >
                <Button :disabled="activationEnCours" @click="activer">
                    <span
                        v-if="activationEnCours"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Activer
                </Button>
            </template>
        </Dialog>
    </AppLayout>
</template>
