<script setup lang="ts">
import IndicateurObligatoire from '@/components/IndicateurObligatoire.vue';
import { Button } from '@/components/ui/button';
import { useEffacerErreursALaSaisie } from '@/composables/useEffacerErreursALaSaisie';
import {
    MOTIFS_AUGMENTATION,
    MOTIFS_DIMINUTION,
    MOTIFS_DIMINUTION_INVENTAIRE,
} from '@/shared/motifs-ajustement-stock';
import { useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowDown,
    ArrowUp,
    Lock,
    Package,
} from 'lucide-vue-next';
import Calendar from 'primevue/calendar';
import Dialog from 'primevue/dialog';
import Dropdown from 'primevue/dropdown';
import InputText from 'primevue/inputtext';
import { computed, reactive, watch } from 'vue';
import './stock-dialog.css';

interface SiteStock {
    site_id: string;
    site_code: string | null;
    site_nom: string | null;
    qte_stock: number;
}

interface VarianteMin {
    id: string;
    libelle: string;
    sku: string | null;
    is_default: boolean;
    is_active: boolean;
}

interface ProduitMin {
    id: string;
    nom: string;
    sku: string | null;
    qte_stock: number | null;
    stocks_par_site: SiteStock[];
    /** Absent depuis la liste Produits (non chargé pour chaque ligne, coûteux) — dans ce cas
     * le sélecteur de variante ne s'affiche jamais (cf. Produits/Index.vue qui redirige les
     * produits à variantes vers la fiche produit plutôt que d'ouvrir ce modal). */
    variantes?: VarianteMin[];
    /** Circuit des sorties activé et catégorie qui autorise une sortie (ADR 0079, STK-003) : diminution
     * pour motif d'inventaire seulement. Le serveur refuse les autres motifs dans tous les cas. */
    diminution_inventaire_seulement?: boolean;
}

interface Site {
    id: string;
    nom: string;
    code: string;
}

interface VarianteStockEntry {
    variante_id: string;
    site_id: string;
    qte_stock: number;
}

/** Marchandise mise de côté à la réception d'un retour, encore à suivre (ADR 0082, RETREC-024). */
export interface MiseDeCoteRetour {
    produit_id: string;
    site_id: string;
    quantite: number;
    vente_reference: string | null;
    retour_date: string;
}

const props = withDefaults(
    defineProps<{
        visible: boolean;
        produit: ProduitMin;
        /** Sites sur lesquels l'utilisateur est autorisé à ajuster le stock. */
        sitesAutorises: Site[];
        canAugmenter: boolean;
        canDiminuer: boolean;
        /** Stock réel par variante × site — cf. ShowProduitController. */
        varianteStocks?: VarianteStockEntry[];
        /** Mises de côté à suivre (MisesDeCoteRetours côté serveur) : avertissement seulement. */
        misesDeCoteRetours?: MiseDeCoteRetour[];
    }>(),
    { varianteStocks: () => [], misesDeCoteRetours: () => [] },
);

const emit = defineEmits<{
    (e: 'update:visible', val: boolean): void;
    (e: 'after-hide'): void;
}>();

const localVisible = computed({
    get: () => props.visible,
    set: (val) => emit('update:visible', val),
});

// Conversion date string (Y-m-d, format envoyé au serveur) ↔ Date object pour Calendar —
// même convention que Packings/PackingForm.vue.
function toDate(val: string | null): Date | null {
    if (!val) return null;
    const d = new Date(val);
    return isNaN(d.getTime()) ? null : d;
}

function fromDate(val: Date | null): string {
    if (!val) return '';
    const y = val.getFullYear();
    const m = String(val.getMonth() + 1).padStart(2, '0');
    const d = String(val.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

const today = new Date();

const form = useForm({
    site_id: null as string | null,
    variante_id: null as string | null,
    date: fromDate(today) as string,
    augmenter: null as number | null,
    diminuer: null as number | null,
    motif_type: null as string | null,
    motif_detail: '',
});

// Un message du serveur décrit la saisie envoyée : il tombe dès que le champ change (standards A14).
useEffacerErreursALaSaisie(form);

const dateValue = computed<Date | null>({
    get: () => toDate(form.date),
    set: (val) => {
        form.date = fromDate(val);
    },
});

// Produit à vraies déclinaisons commerciales (> 1 variante) : on demande explicitement
// laquelle ajuster. Un produit simple ne montre jamais ce champ — la variante par défaut
// (interne, invisible) reste implicite, cf. AjusterStockProduitController.
const aPlusieursVariantes = computed(
    () => (props.produit.variantes?.length ?? 0) > 1,
);

const varianteOptions = computed(() =>
    (props.produit.variantes ?? []).map((v) => ({
        label: v.libelle || 'Variante par défaut',
        value: v.id,
    })),
);

// Si un seul site autorisé, le présélectionner automatiquement. Idem variante si le produit
// n'en a qu'une seule (produit simple — variante par défaut implicite côté serveur).
// immediate:true car le composant monte avec visible=true (v-if + showModal
// sont assignés dans le même tick par le parent).
watch(
    () => props.visible,
    (val) => {
        if (!val) return;
        // Toujours la date du jour à l'ouverture — jamais celle figée à l'instanciation du
        // composant, qui resterait périmée si le composant reste monté au-delà de minuit.
        form.date = fromDate(new Date());
        if (props.sitesAutorises.length === 1) {
            form.site_id = props.sitesAutorises[0].id;
        }
        if (
            !aPlusieursVariantes.value &&
            props.produit.variantes?.length === 1
        ) {
            form.variante_id = props.produit.variantes[0].id;
        }
    },
    { immediate: true },
);

// Saisie tapée mais refusée (« -1 », « 1,5 ») : le champ l'affiche alors que le formulaire n'a
// aucune quantité ; on le signale sous le champ et le bouton reste désactivé (règle du serveur :
// entier d'au moins 1).
const saisieInvalide = reactive({ augmenter: false, diminuer: false });

function lireQuantite(event: Event, champ: 'augmenter' | 'diminuer') {
    const input = event.target as HTMLInputElement;
    const num = input.valueAsNumber;
    const valide = Number.isInteger(num) && num >= 1;
    saisieInvalide[champ] = input.value !== '' && !valide;
    form[champ] = valide ? num : null;
}

const onAugmenterInput = (event: Event) => lireQuantite(event, 'augmenter');
const onDiminuerInput = (event: Event) => lireQuantite(event, 'diminuer');

watch(
    () => form.augmenter,
    (val) => {
        if (val !== null && val > 0 && form.diminuer !== null) {
            form.diminuer = null;
            resetMotifIfInvalid();
        }
    },
);

watch(
    () => form.diminuer,
    (val) => {
        if (val !== null && val > 0 && form.augmenter !== null) {
            form.augmenter = null;
            resetMotifIfInvalid();
        }
    },
);

const direction = computed<'augmenter' | 'diminuer' | ''>(() => {
    if (form.augmenter) return 'augmenter';
    if (form.diminuer) return 'diminuer';
    return '';
});

const motifOptions = computed(() => {
    if (direction.value === 'augmenter') return MOTIFS_AUGMENTATION;
    if (direction.value === 'diminuer')
        return props.produit.diminution_inventaire_seulement
            ? MOTIFS_DIMINUTION.filter((o) =>
                  MOTIFS_DIMINUTION_INVENTAIRE.includes(o.value),
              )
            : MOTIFS_DIMINUTION;
    return [];
});

const isAutre = computed(() => form.motif_type === 'autre');

// Motif obligatoire : le type doit être renseigné, et si "autre" est sélectionné,
// le détail ne peut pas être vide ou composé uniquement d'espaces (miroir de la
// validation backend, cf. AjusterStockProduitController).
const motifValide = computed(() => {
    if (!form.motif_type) return false;
    if (form.motif_type === 'autre') return form.motif_detail.trim().length > 0;
    return true;
});

// Diminution au-delà du stock physique affiché pour ce site : refusée par le serveur, qui
// compare aussi aux quantités réservées ; l'écran bloque ce qu'il connaît (standards A14).
const depasseLeStock = computed(
    () => stockPreview.value !== null && stockPreview.value < 0,
);

// Ce qui manque pour valider (standards A14) : le bouton reste désactivé tant que la liste
// n'est pas vide, et la liste est affichée à côté. Centralisée ici pour ne jamais oublier une
// condition en ajoutant un champ.
const aCompleter = computed<string[]>(() => {
    const manques: string[] = [];
    if (!form.site_id) manques.push('site');
    if (!form.date) manques.push('date');
    if (aPlusieursVariantes.value && !form.variante_id)
        manques.push('variante');
    if (saisieInvalide.augmenter || saisieInvalide.diminuer)
        manques.push('quantité en nombre entier, au moins 1');
    else if (!form.augmenter && !form.diminuer) manques.push('quantité');
    if (depasseLeStock.value)
        manques.push(
            `quantité à diminuer au plus égale au stock du site (${formatNum(stockActuel.value)})`,
        );
    if (!form.motif_type) manques.push('motif');
    else if (!motifValide.value) manques.push('précision du motif');
    return manques;
});

const formValide = computed(() => aCompleter.value.length === 0);

const stockActuel = computed(() => {
    if (!form.site_id) return props.produit.qte_stock ?? 0;

    // Produit à variantes : le stock affiché doit être celui de LA variante sélectionnée sur
    // ce site précis, jamais l'agrégat toutes variantes confondues (stocks_par_site), qui
    // mélangerait par exemple le stock "Blanc" et "Noir" d'un même site.
    if (form.variante_id) {
        const entree = props.varianteStocks.find(
            (s) =>
                s.variante_id === form.variante_id &&
                s.site_id === form.site_id,
        );
        return entree?.qte_stock ?? 0;
    }

    const siteStock = props.produit.stocks_par_site.find(
        (s) => s.site_id === form.site_id,
    );
    return siteStock?.qte_stock ?? 0;
});

const stockPreview = computed(() => {
    if (form.augmenter && form.augmenter > 0)
        return stockActuel.value + form.augmenter;
    if (form.diminuer && form.diminuer > 0)
        return stockActuel.value - form.diminuer;
    return null;
});

const siteOptions = computed(() =>
    props.sitesAutorises.map((s) => ({
        label: s.nom + (s.code ? ` (${s.code})` : ''),
        value: s.id,
    })),
);

// RETREC-024 : la marchandise mise de côté après un retour n'est pas en stock et ne doit pas y
// entrer par un ajustement manuel. Le message informe seulement : l'ajustement reste possible.
const misesDeCoteDuSite = computed(() =>
    form.site_id
        ? props.misesDeCoteRetours.filter(
              (m) =>
                  m.produit_id === props.produit.id &&
                  m.site_id === form.site_id,
          )
        : [],
);

const referencesMisesDeCote = computed(() =>
    misesDeCoteDuSite.value
        .map(
            (m) =>
                `${m.vente_reference ? `vente ${m.vente_reference}, ` : ''}retour du ${m.retour_date}, ${formatNum(m.quantite)} mis de côté`,
        )
        .join(' ; '),
);

/** Vrai si le site est verrouillé (un seul choix possible) */
const siteVerrouille = computed(() => props.sitesAutorises.length === 1);

const siteLabel = computed(() => {
    if (!form.site_id) return '—';
    const site = props.sitesAutorises.find((s) => s.id === form.site_id);
    return site ? site.nom + (site.code ? ` (${site.code})` : '') : '—';
});

function resetMotifIfInvalid() {
    if (!form.motif_type) return;
    const valid = motifOptions.value.some((o) => o.value === form.motif_type);
    if (!valid) {
        form.motif_type = null;
        form.motif_detail = '';
    }
}

function onMotifTypeChange() {
    if (form.motif_type !== 'autre') form.motif_detail = '';
}

function reinitialiser() {
    form.reset();
    form.clearErrors();
    saisieInvalide.augmenter = false;
    saisieInvalide.diminuer = false;
}

function close() {
    localVisible.value = false;
    reinitialiser();
}

function formatNum(val: number): string {
    return new Intl.NumberFormat('fr-FR').format(val);
}

function submit() {
    if (form.processing || !formValide.value) return;

    form.motif_detail = form.motif_detail.trim();

    form.post(`/backoffice/produits/${props.produit.id}/ajuster-stock`, {
        preserveScroll: true,
        onSuccess: () => close(),
    });
}
</script>

<template>
    <Dialog
        v-model:visible="localVisible"
        modal
        :header="'Ajuster le stock'"
        class="stock-dialog"
        :style="{ '--stock-dialog-width': '32rem' }"
        :pt="{ pcCloseButton: { root: { 'aria-label': 'Fermer' } } }"
        :draggable="false"
        @after-hide="emit('after-hide')"
        @hide="reinitialiser"
    >
        <!-- Produit info -->
        <div
            class="mb-5 grid grid-cols-[1.25rem_1fr] items-start gap-3 rounded-xl bg-muted/50 px-4 py-3 sm:flex sm:items-center"
        >
            <Package class="h-5 w-5 shrink-0 text-muted-foreground" />
            <div class="min-w-0 flex-1">
                <p
                    class="text-sm leading-5 font-semibold break-words sm:truncate"
                >
                    {{ produit.nom }}
                </p>
                <p
                    v-if="produit.sku"
                    class="font-mono text-xs text-muted-foreground"
                >
                    {{ produit.sku }}
                </p>
            </div>
            <div
                class="col-span-2 flex items-center justify-between gap-3 border-t pt-3 sm:ml-auto sm:block sm:shrink-0 sm:border-0 sm:pt-0 sm:text-right"
            >
                <p class="text-xs text-muted-foreground">
                    {{
                        form.site_id && form.variante_id
                            ? 'Stock physique de cette variante'
                            : form.site_id
                              ? 'Stock physique sur ce site'
                              : 'Stock physique total'
                    }}
                </p>
                <p class="text-2xl font-bold tabular-nums">
                    {{ formatNum(stockActuel) }}
                </p>
            </div>
        </div>

        <div class="space-y-4">
            <!-- Site -->
            <div class="space-y-1.5" data-champ>
                <label for="ajuster-site" class="text-sm font-medium">
                    Site<IndicateurObligatoire
                        v-if="!siteVerrouille"
                        class="ml-0.5"
                    />
                </label>

                <!-- Dropdown si plusieurs sites autorisés -->
                <Dropdown
                    v-if="!siteVerrouille"
                    v-model="form.site_id"
                    input-id="ajuster-site"
                    :options="siteOptions"
                    option-label="label"
                    option-value="value"
                    placeholder="Sélectionner un site…"
                    class="w-full"
                    :class="form.errors.site_id ? 'p-invalid' : ''"
                    :pt="{
                        root: { 'data-testid': 'stock-site-select' },
                        label: { 'aria-required': 'true' },
                    }"
                />

                <!-- Site verrouillé (un seul site autorisé) -->
                <div
                    v-else
                    class="flex min-h-11 flex-wrap items-center gap-2 rounded-md border border-input bg-muted/50 px-3 py-2 text-sm"
                >
                    <Lock class="h-3.5 w-3.5 shrink-0 text-muted-foreground" />
                    <span class="min-w-0 flex-1 font-medium break-words">{{
                        siteLabel
                    }}</span>
                    <span class="ml-auto text-xs text-muted-foreground"
                        >Votre agence</span
                    >
                </div>

                <p v-if="form.errors.site_id" class="text-xs text-destructive">
                    {{ form.errors.site_id }}
                </p>
            </div>

            <p
                v-if="misesDeCoteDuSite.length > 0"
                role="note"
                data-testid="ajuster-avertissement-mise-de-cote"
                class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
                <span
                    >Marchandise mise de côté à la suite d’un retour ({{
                        referencesMisesDeCote
                    }}) : elle ne doit pas être réintégrée par un ajustement
                    manuel.</span
                >
            </p>

            <!-- Date -->
            <div class="space-y-1.5" data-champ>
                <label for="ajuster-date" class="text-sm font-medium">
                    Date<IndicateurObligatoire class="ml-0.5" />
                </label>
                <Calendar
                    v-model="dateValue"
                    input-id="ajuster-date"
                    required
                    date-format="dd/mm/yy"
                    :show-icon="true"
                    :max-date="today"
                    class="w-full"
                    input-class="w-full"
                    :class="form.errors.date ? 'p-invalid' : ''"
                    :pt="{ root: { 'data-testid': 'stock-date-input' } }"
                />
                <p v-if="form.errors.date" class="text-xs text-destructive">
                    {{ form.errors.date }}
                </p>
            </div>

            <!-- Variante (uniquement si le produit a de vraies déclinaisons) -->
            <div v-if="aPlusieursVariantes" class="space-y-1.5" data-champ>
                <label for="ajuster-variante" class="text-sm font-medium">
                    Variante<IndicateurObligatoire class="ml-0.5" />
                </label>
                <Dropdown
                    v-model="form.variante_id"
                    input-id="ajuster-variante"
                    :options="varianteOptions"
                    option-label="label"
                    option-value="value"
                    filter
                    placeholder="Sélectionner une variante…"
                    class="w-full"
                    :class="form.errors.variante_id ? 'p-invalid' : ''"
                    :pt="{
                        root: { 'data-testid': 'stock-variante-select' },
                        label: { 'aria-required': 'true' },
                    }"
                />
                <p
                    v-if="form.errors.variante_id"
                    class="text-xs text-destructive"
                >
                    {{ form.errors.variante_id }}
                </p>
            </div>

            <!-- Augmenter + Diminuer (affichés selon les droits) -->
            <p
                v-if="canAugmenter && canDiminuer"
                class="text-xs leading-5 text-muted-foreground"
            >
                Renseignez une seule quantité : une entrée ou une sortie de
                stock.
            </p>
            <div
                class="gap-3"
                :class="
                    canAugmenter && canDiminuer
                        ? 'grid grid-cols-2'
                        : 'flex flex-col'
                "
            >
                <div
                    v-if="canAugmenter"
                    class="space-y-1.5"
                    data-testid="stock-augmenter-input"
                >
                    <label
                        for="ajuster-augmenter"
                        class="flex items-center gap-1.5 text-sm font-medium"
                    >
                        <ArrowUp class="h-4 w-4 text-emerald-600" />
                        Augmenter
                    </label>
                    <input
                        id="ajuster-augmenter"
                        type="number"
                        inputmode="numeric"
                        min="1"
                        step="1"
                        :value="form.augmenter ?? ''"
                        :disabled="!form.site_id"
                        class="p-inputtext p-component w-full"
                        :class="[
                            form.errors.augmenter || saisieInvalide.augmenter
                                ? 'p-invalid'
                                : '',
                            form.diminuer ? 'opacity-40' : '',
                        ]"
                        @input="onAugmenterInput"
                    />
                    <p
                        v-if="form.errors.augmenter"
                        class="text-xs text-destructive"
                    >
                        {{ form.errors.augmenter }}
                    </p>
                    <p
                        v-else-if="saisieInvalide.augmenter"
                        class="text-xs text-destructive"
                        data-testid="ajuster-augmenter-invalide"
                    >
                        Saisissez un nombre entier, au moins 1.
                    </p>
                </div>

                <div
                    v-if="canDiminuer"
                    class="space-y-1.5"
                    data-testid="stock-diminuer-input"
                >
                    <label
                        for="ajuster-diminuer"
                        class="flex items-center gap-1.5 text-sm font-medium"
                    >
                        <ArrowDown class="h-4 w-4 text-destructive" />
                        Diminuer
                    </label>
                    <input
                        id="ajuster-diminuer"
                        type="number"
                        inputmode="numeric"
                        min="1"
                        step="1"
                        :value="form.diminuer ?? ''"
                        :disabled="!form.site_id"
                        class="p-inputtext p-component w-full"
                        :class="[
                            form.errors.diminuer ||
                            saisieInvalide.diminuer ||
                            depasseLeStock
                                ? 'p-invalid'
                                : '',
                            form.augmenter ? 'opacity-40' : '',
                        ]"
                        @input="onDiminuerInput"
                    />
                    <p
                        v-if="form.errors.diminuer"
                        class="text-xs text-destructive"
                    >
                        {{ form.errors.diminuer }}
                    </p>
                    <p
                        v-else-if="saisieInvalide.diminuer"
                        class="text-xs text-destructive"
                        data-testid="ajuster-diminuer-invalide"
                    >
                        Saisissez un nombre entier, au moins 1.
                    </p>
                    <p
                        v-else-if="depasseLeStock"
                        class="text-xs text-destructive"
                        data-testid="ajuster-diminuer-depasse"
                    >
                        Au plus {{ formatNum(stockActuel) }} : le stock physique
                        de ce site.
                    </p>
                </div>
            </div>

            <!-- Motif -->
            <div class="space-y-1.5" data-champ>
                <label for="ajuster-motif" class="text-sm font-medium">
                    Motif<IndicateurObligatoire class="ml-0.5" />
                </label>
                <Dropdown
                    v-model="form.motif_type"
                    input-id="ajuster-motif"
                    :options="motifOptions"
                    option-label="label"
                    option-value="value"
                    :placeholder="
                        direction
                            ? 'Sélectionner un motif'
                            : 'Saisissez d\'abord une quantité…'
                    "
                    :disabled="!direction"
                    class="w-full"
                    :class="form.errors.motif_type ? 'p-invalid' : ''"
                    :pt="{
                        root: { 'data-testid': 'stock-motif-select' },
                        label: { 'aria-required': 'true' },
                    }"
                    @change="onMotifTypeChange"
                />
                <p
                    v-if="form.errors.motif_type"
                    class="text-xs text-destructive"
                >
                    {{ form.errors.motif_type }}
                </p>
                <p
                    v-else-if="
                        direction === 'diminuer' &&
                        produit.diminution_inventaire_seulement
                    "
                    class="text-xs text-muted-foreground"
                    data-testid="stock-motif-inventaire"
                >
                    Ce produit sort du stock par un bon de sortie : une
                    diminution par ajustement n’est possible que pour perte,
                    casse ou correction de stock.
                </p>
            </div>

            <!-- Détail motif -->
            <div v-if="isAutre" class="space-y-1.5" data-champ>
                <label for="ajuster-motif-detail" class="text-sm font-medium">
                    Préciser<IndicateurObligatoire class="ml-0.5" />
                </label>
                <InputText
                    id="ajuster-motif-detail"
                    v-model="form.motif_detail"
                    required
                    placeholder="Décrire le motif…"
                    class="w-full"
                    :class="form.errors.motif_detail ? 'p-invalid' : ''"
                    maxlength="500"
                />
                <p
                    v-if="form.errors.motif_detail"
                    class="text-xs text-destructive"
                >
                    {{ form.errors.motif_detail }}
                </p>
            </div>

            <!-- Aperçu stock après -->
            <div
                v-if="stockPreview !== null"
                data-testid="stock-preview"
                class="flex items-center justify-between rounded-lg border px-4 py-2.5 text-sm"
                :class="
                    stockPreview < 0
                        ? 'border-destructive/30 bg-destructive/5 text-destructive'
                        : 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/30 dark:bg-emerald-950/20 dark:text-emerald-400'
                "
            >
                <span>Stock après ajustement</span>
                <span class="text-lg font-bold tabular-nums">{{
                    formatNum(stockPreview)
                }}</span>
            </div>
        </div>

        <template #footer>
            <div class="flex w-full flex-col gap-2">
                <p
                    v-if="!formValide"
                    class="text-right text-xs text-muted-foreground"
                    data-testid="ajuster-a-completer"
                >
                    À compléter pour valider : {{ aCompleter.join(', ') }}.
                </p>
                <div class="flex w-full justify-end gap-2">
                    <Button
                        variant="outline"
                        class="flex-1 sm:flex-none"
                        @click="close"
                        >Annuler</Button
                    >
                    <Button
                        data-testid="stock-submit-button"
                        class="flex-[2] sm:flex-none"
                        :disabled="form.processing || !formValide"
                        @click="submit"
                    >
                        Valider l’ajustement
                    </Button>
                </div>
            </div>
        </template>
    </Dialog>
</template>
