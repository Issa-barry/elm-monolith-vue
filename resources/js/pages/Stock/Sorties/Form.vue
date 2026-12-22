<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useEffacerErreursALaSaisie } from '@/composables/useEffacerErreursALaSaisie';
import AppLayout from '@/layouts/AppLayout.vue';
import { ENTETE_CLE_OPERATION, useCleOperation } from '@/lib/cleOperation';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Save, Trash2 } from 'lucide-vue-next';
import InputText from 'primevue/inputtext';
// Importé sous ce nom : l'analyse HTML de SonarCloud prend <Select> pour un <select> natif sans id
// (le libellé est relié par input-id).
import ListeDeroulante from 'primevue/select';
import { computed, watch } from 'vue';

interface Option {
    value: string;
    label: string;
}
interface VarianteOption extends Option {
    reference: string | null;
    vehicule: boolean;
    interne: boolean;
}
interface VarianteProposee extends VarianteOption {
    disponible: number;
    indisponible: boolean;
}
interface Ligne {
    variante_id: string | null;
    quantite: number | null;
    numero_serie: string | null;
    repere: string | null;
}
interface Valeurs {
    id: string;
    numero: string;
    site_id: string;
    destination: string;
    vehicule_id: string | null;
    site_beneficiaire_id: string | null;
    motif: string;
    motif_precision: string | null;
    date_intervention: string;
    observations: string | null;
    lignes: Ligne[];
}

const props = defineProps<{
    sortie: Valeurs | null;
    options: {
        sites: Option[];
        sites_beneficiaires: Option[];
        vehicules: Option[];
        variantes: VarianteOption[];
        // Disponible (stock − réservé) par variante puis par site ; le serveur le recontrôle.
        disponibles: Record<string, Record<string, number>>;
        motifs: Option[];
        destinations: Option[];
    };
}>();

const enModification = computed(() => props.sortie !== null);
const titre = computed(() =>
    props.sortie
        ? `Modifier la demande ${props.sortie.numero}`
        : 'Nouvelle sortie de stock',
);
const retourHref = computed(() =>
    props.sortie
        ? `/backoffice/stock/sorties/${props.sortie.id}`
        : '/backoffice/stock/sorties',
);
const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Sorties de stock', href: '/backoffice/stock/sorties' },
    { title: props.sortie ? 'Modifier' : 'Nouvelle sortie', href: '#' },
];

function aujourdhui(): string {
    const d = new Date();
    const mois = String(d.getMonth() + 1).padStart(2, '0');
    const jour = String(d.getDate()).padStart(2, '0');
    return `${d.getFullYear()}-${mois}-${jour}`;
}

const ligneVide = (): Ligne => ({
    variante_id: null,
    quantite: 1,
    numero_serie: null,
    repere: null,
});

const form = useForm({
    site_id:
        props.sortie?.site_id ??
        (props.options.sites.length === 1
            ? props.options.sites[0].value
            : null),
    destination: props.sortie?.destination ?? 'vehicule',
    vehicule_id: props.sortie?.vehicule_id ?? null,
    site_beneficiaire_id: props.sortie?.site_beneficiaire_id ?? null,
    motif: props.sortie?.motif ?? null,
    motif_precision: props.sortie?.motif_precision ?? null,
    date_intervention: props.sortie?.date_intervention ?? aujourdhui(),
    observations: props.sortie?.observations ?? null,
    lignes: props.sortie?.lignes.map((l) => ({ ...l })) ?? [ligneVide()],
});

useEffacerErreursALaSaisie(form);

const versVehicule = computed(() => form.destination === 'vehicule');

function disponible(varianteId: string | null): number | null {
    if (!varianteId || !form.site_id) return null;
    return props.options.disponibles[varianteId]?.[form.site_id] ?? 0;
}

// Produits dont la catégorie autorise la destination, avec leur disponible au site choisi : sans
// stock disponible, un produit reste visible mais grisé (le serveur recontrôle tout).
const variantesProposees = computed<VarianteProposee[]>(() => {
    if (!form.site_id) return [];
    return props.options.variantes
        .filter((v) => (versVehicule.value ? v.vehicule : v.interne))
        .map((v) => {
            const d = disponible(v.value) ?? 0;
            return { ...v, disponible: d, indisponible: d <= 0 };
        })
        .sort((a, b) => Number(a.indisponible) - Number(b.indisponible));
});
const variantesSelectionnables = computed(() =>
    variantesProposees.value.filter((v) => !v.indisponible),
);
const aucunProduitPermis = computed(
    () =>
        !props.options.variantes.some((v) =>
            versVehicule.value ? v.vehicule : v.interne,
        ),
);
const nomSiteSortie = computed(
    () => props.options.sites.find((s) => s.value === form.site_id)?.label,
);

function optionsPour(index: number): VarianteProposee[] {
    const prises = new Set(
        form.lignes
            .filter((_, i) => i !== index)
            .map((l) => l.variante_id)
            .filter(Boolean),
    );
    return variantesProposees.value.filter((v) => !prises.has(v.value));
}

// Un changement de site ou de destination vide les lignes dont le produit n'y est plus proposé.
watch([() => form.site_id, () => form.destination], () => {
    const ids = new Set(variantesSelectionnables.value.map((v) => v.value));
    for (const ligne of form.lignes) {
        if (ligne.variante_id && !ids.has(ligne.variante_id)) {
            ligne.variante_id = null;
        }
    }
});

const pluriel = (n: number, mot: string) => `${n} ${mot}${n > 1 ? 's' : ''}`;

function depasseDisponible(ligne: Ligne): boolean {
    const d = disponible(ligne.variante_id);
    return d !== null && (ligne.quantite ?? 0) > d;
}

const quantiteValide = (q: number | null) =>
    q !== null && Number.isInteger(q) && q >= 1;

// Ce qui manque pour enregistrer (standards A14) : le bouton reste désactivé tant que la liste
// n'est pas vide, et la liste est affichée à côté.
const aCompleter = computed<string[]>(() => {
    const manques: string[] = [];
    if (!form.site_id) manques.push('site de sortie');
    if (!form.date_intervention || form.date_intervention > aujourdhui())
        manques.push("date d'intervention (aujourd'hui au plus tard)");
    if (versVehicule.value && !form.vehicule_id) manques.push('véhicule');
    if (!versVehicule.value && !form.site_beneficiaire_id)
        manques.push('site utilisateur');
    if (!form.motif) manques.push('motif');
    if (form.motif === 'autre' && !form.motif_precision?.trim())
        manques.push('précision du motif');
    if (form.lignes.length === 0 || form.lignes.some((l) => !l.variante_id))
        manques.push('produit de chaque ligne');
    if (form.lignes.some((l) => !quantiteValide(l.quantite)))
        manques.push('quantité de chaque ligne (au moins 1)');
    if (form.lignes.some(depasseDisponible))
        manques.push('quantité au plus égale au disponible');
    return manques;
});
const peutEnregistrer = computed(() => aCompleter.value.length === 0);

// Refus du serveur sans champ du formulaire : circuit non activé, demande validée entre-temps
// (« sortie »), clé d'opération absente ou déjà utilisée (« operation », ADR 0069).
const erreurGenerale = computed(() => {
    const erreurs = form.errors as Record<string, string>;
    return erreurs.circuit ?? erreurs.sortie ?? erreurs.operation;
});

// Clé d'idempotence (ADR 0069) : la même pour un double envoi, une nouvelle dès que la saisie change.
const cleOperation = useCleOperation();

function erreurLigne(index: number, champ: string): string | undefined {
    return (form.errors as Record<string, string>)[`lignes.${index}.${champ}`];
}

function ajouterLigne() {
    form.lignes.push(ligneVide());
}

function retirerLigne(index: number) {
    form.lignes.splice(index, 1);
}

function submit() {
    if (!peutEnregistrer.value) return;
    form.transform((data) => ({
        ...data,
        vehicule_id: data.destination === 'vehicule' ? data.vehicule_id : null,
        site_beneficiaire_id:
            data.destination === 'interne' ? data.site_beneficiaire_id : null,
        motif_precision: data.motif === 'autre' ? data.motif_precision : null,
    }));
    if (props.sortie) {
        form.put(`/backoffice/stock/sorties/${props.sortie.id}`);
    } else {
        form.post('/backoffice/stock/sorties', {
            headers: { [ENTETE_CLE_OPERATION]: cleOperation.pour(form.data()) },
        });
    }
}
</script>

<template>
    <Head
        ><title>{{ titre }}</title></Head
    >

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <div
            class="sticky top-0 z-20 border-b border-border/60 bg-background/95 backdrop-blur-sm sm:hidden"
        >
            <div class="relative flex items-center justify-center px-4 py-3">
                <Link
                    :href="retourHref"
                    class="absolute left-4 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground"
                >
                    <ArrowLeft class="h-4 w-4" />
                </Link>
                <h1 class="text-[17px] leading-tight font-semibold">
                    {{ titre }}
                </h1>
            </div>
        </div>

        <div class="mx-auto max-w-5xl p-4 sm:p-6">
            <div class="mb-6 hidden sm:block">
                <h1 class="text-2xl font-semibold tracking-tight">
                    {{ titre }}
                </h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    La demande doit être validée avant la remise des pièces. Les
                    quantités sont réservées au site à la validation.
                </p>
            </div>

            <form class="space-y-6" @submit.prevent="submit">
                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                    <h2
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Demande
                    </h2>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label
                                for="sortie-site"
                                class="mb-1.5 text-sm"
                                required
                            >
                                Site de sortie
                            </Label>
                            <ListeDeroulante
                                v-model="form.site_id"
                                input-id="sortie-site"
                                :options="options.sites"
                                option-label="label"
                                option-value="value"
                                placeholder="Choisir un site"
                                class="w-full"
                                :invalid="!!form.errors.site_id"
                                :pt="{ label: { 'aria-required': 'true' } }"
                            />
                            <p
                                v-if="form.errors.site_id"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.site_id }}
                            </p>
                        </div>
                        <div>
                            <Label
                                for="sortie-date"
                                class="mb-1.5 text-sm"
                                required
                            >
                                Date d’intervention
                            </Label>
                            <input
                                id="sortie-date"
                                required
                                v-model="form.date_intervention"
                                type="date"
                                :max="aujourdhui()"
                                class="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                            />
                            <p
                                v-if="form.errors.date_intervention"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.date_intervention }}
                            </p>
                        </div>
                        <div>
                            <Label
                                for="sortie-destination"
                                class="mb-1.5 text-sm"
                                required
                            >
                                Destination
                            </Label>
                            <ListeDeroulante
                                v-model="form.destination"
                                input-id="sortie-destination"
                                :options="options.destinations"
                                option-label="label"
                                option-value="value"
                                class="w-full"
                                :invalid="!!form.errors.destination"
                                :pt="{ label: { 'aria-required': 'true' } }"
                            />
                            <p
                                v-if="form.errors.destination"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.destination }}
                            </p>
                        </div>
                        <div v-if="versVehicule">
                            <Label
                                for="sortie-vehicule"
                                class="mb-1.5 text-sm"
                                required
                            >
                                Véhicule
                            </Label>
                            <ListeDeroulante
                                v-model="form.vehicule_id"
                                input-id="sortie-vehicule"
                                :options="options.vehicules"
                                option-label="label"
                                option-value="value"
                                placeholder="Choisir un véhicule"
                                filter
                                filter-placeholder="Nom ou immatriculation…"
                                class="w-full"
                                :invalid="!!form.errors.vehicule_id"
                                :pt="{ label: { 'aria-required': 'true' } }"
                            />
                            <p
                                v-if="form.errors.vehicule_id"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.vehicule_id }}
                            </p>
                            <p
                                v-else
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                La sortie sera retenue sur le propriétaire du
                                véhicule.
                            </p>
                        </div>
                        <div v-else>
                            <Label
                                for="sortie-site-beneficiaire"
                                class="mb-1.5 text-sm"
                                required
                            >
                                Site utilisateur
                            </Label>
                            <ListeDeroulante
                                v-model="form.site_beneficiaire_id"
                                input-id="sortie-site-beneficiaire"
                                :options="options.sites_beneficiaires"
                                option-label="label"
                                option-value="value"
                                placeholder="Choisir un site"
                                class="w-full"
                                :invalid="!!form.errors.site_beneficiaire_id"
                                :pt="{ label: { 'aria-required': 'true' } }"
                            />
                            <p
                                v-if="form.errors.site_beneficiaire_id"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.site_beneficiaire_id }}
                            </p>
                            <p
                                v-else
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                Le site où la pièce sera utilisée. Pour déplacer
                                du stock entre sites, utilisez Transferts de
                                stock.
                            </p>
                        </div>
                        <div>
                            <Label
                                for="sortie-motif"
                                class="mb-1.5 text-sm"
                                required
                            >
                                Motif
                            </Label>
                            <ListeDeroulante
                                v-model="form.motif"
                                input-id="sortie-motif"
                                :options="options.motifs"
                                option-label="label"
                                option-value="value"
                                placeholder="Choisir un motif"
                                class="w-full"
                                :invalid="!!form.errors.motif"
                                :pt="{ label: { 'aria-required': 'true' } }"
                            />
                            <p
                                v-if="form.errors.motif"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.motif }}
                            </p>
                        </div>
                        <div v-if="form.motif === 'autre'">
                            <Label
                                for="sortie-motif-precision"
                                class="mb-1.5 text-sm"
                                required
                            >
                                Précision du motif
                            </Label>
                            <InputText
                                id="sortie-motif-precision"
                                required
                                v-model="form.motif_precision"
                                class="w-full"
                                :invalid="!!form.errors.motif_precision"
                            />
                            <p
                                v-if="form.errors.motif_precision"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.motif_precision }}
                            </p>
                        </div>
                        <div class="sm:col-span-2">
                            <Label
                                for="sortie-observations"
                                class="mb-1.5 block text-sm"
                                >Observations</Label
                            >
                            <InputText
                                id="sortie-observations"
                                v-model="form.observations"
                                placeholder="Intervention, mécanicien, commentaire…"
                                class="w-full"
                            />
                        </div>
                    </div>
                </div>

                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                    <h2
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Pièces à sortir
                    </h2>
                    <p
                        v-if="form.errors.lignes"
                        class="mb-3 text-xs text-destructive"
                    >
                        {{ form.errors.lignes }}
                    </p>

                    <!-- Sur ordinateur, les libellés de la première ligne servent d'en-têtes de colonnes. -->
                    <div class="space-y-3">
                        <div
                            v-for="(ligne, index) in form.lignes"
                            :key="index"
                            class="grid grid-cols-2 gap-3 rounded-lg border bg-muted/10 p-3 sm:grid-cols-[1fr_100px_150px_150px_40px] sm:items-start sm:border-0 sm:bg-transparent sm:p-0"
                        >
                            <div class="col-span-2 sm:col-span-1">
                                <Label
                                    :for="`ligne-variante-${index}`"
                                    class="mb-1 text-xs text-muted-foreground"
                                    :class="{ 'sm:sr-only': index > 0 }"
                                    required
                                    >Produit</Label
                                >
                                <ListeDeroulante
                                    v-model="ligne.variante_id"
                                    :input-id="`ligne-variante-${index}`"
                                    :options="optionsPour(index)"
                                    option-label="label"
                                    option-value="value"
                                    option-disabled="indisponible"
                                    :placeholder="
                                        form.site_id
                                            ? 'Choisir un produit…'
                                            : 'Choisir d’abord le site'
                                    "
                                    :disabled="!form.site_id"
                                    filter
                                    class="w-full"
                                    :invalid="
                                        !!erreurLigne(index, 'variante_id')
                                    "
                                    :pt="{ label: { 'aria-required': 'true' } }"
                                >
                                    <template #option="{ option }">
                                        <div
                                            class="flex w-full items-center justify-between gap-3"
                                        >
                                            <span>{{ option.label }}</span>
                                            <span
                                                class="shrink-0 text-xs text-muted-foreground"
                                            >
                                                {{
                                                    option.indisponible
                                                        ? 'Stock indisponible'
                                                        : pluriel(
                                                              option.disponible,
                                                              'disponible',
                                                          )
                                                }}
                                            </span>
                                        </div>
                                    </template>
                                </ListeDeroulante>
                                <p
                                    v-if="erreurLigne(index, 'variante_id')"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ erreurLigne(index, 'variante_id') }}
                                </p>
                                <p
                                    v-else-if="
                                        disponible(ligne.variante_id) !== null
                                    "
                                    class="mt-1 text-xs text-muted-foreground"
                                    data-testid="disponible-ligne"
                                >
                                    Disponible au site :
                                    {{ disponible(ligne.variante_id) }}
                                </p>
                            </div>
                            <div>
                                <Label
                                    :for="`ligne-qte-${index}`"
                                    class="mb-1 text-xs text-muted-foreground"
                                    :class="{ 'sm:sr-only': index > 0 }"
                                    required
                                    >Quantité</Label
                                >
                                <input
                                    :id="`ligne-qte-${index}`"
                                    required
                                    v-model.number="ligne.quantite"
                                    type="number"
                                    min="1"
                                    step="1"
                                    class="h-10 w-full rounded-md border border-input bg-background px-3 text-center text-sm"
                                />
                                <p
                                    v-if="erreurLigne(index, 'quantite')"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ erreurLigne(index, 'quantite') }}
                                </p>
                                <p
                                    v-else-if="depasseDisponible(ligne)"
                                    class="mt-1 text-xs text-destructive"
                                    data-testid="quantite-depasse"
                                >
                                    Au plus
                                    {{
                                        pluriel(
                                            disponible(ligne.variante_id) ?? 0,
                                            'disponible',
                                        )
                                    }}.
                                </p>
                            </div>
                            <div>
                                <Label
                                    :for="`ligne-serie-${index}`"
                                    class="mb-1 text-xs text-muted-foreground"
                                    :class="{ 'sm:sr-only': index > 0 }"
                                    >N° de série</Label
                                >
                                <InputText
                                    :id="`ligne-serie-${index}`"
                                    v-model="ligne.numero_serie"
                                    placeholder="N° de série"
                                    class="w-full"
                                />
                            </div>
                            <div>
                                <Label
                                    :for="`ligne-repere-${index}`"
                                    class="mb-1 text-xs text-muted-foreground"
                                    :class="{ 'sm:sr-only': index > 0 }"
                                    >Repère</Label
                                >
                                <InputText
                                    :id="`ligne-repere-${index}`"
                                    v-model="ligne.repere"
                                    placeholder="Repère (ex. AV gauche)"
                                    class="w-full"
                                />
                            </div>
                            <div
                                class="flex items-center justify-end sm:h-10"
                                :class="{ 'sm:mt-5': index === 0 }"
                            >
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8 text-destructive hover:text-destructive"
                                    :disabled="form.lignes.length <= 1"
                                    :aria-label="`Retirer la ligne ${index + 1}`"
                                    @click="retirerLigne(index)"
                                >
                                    <Trash2 class="h-4 w-4" />
                                </Button>
                            </div>
                        </div>
                    </div>

                    <p
                        v-if="aucunProduitPermis"
                        class="mt-3 text-sm text-muted-foreground"
                    >
                        Aucun produit ne peut sortir vers cette destination :
                        réglez les sorties autorisées sur les catégories de
                        produits.
                    </p>
                    <p
                        v-else-if="
                            form.site_id &&
                            variantesSelectionnables.length === 0
                        "
                        class="mt-3 text-sm text-muted-foreground"
                        data-testid="aucun-stock-au-site"
                    >
                        Aucun produit n’a de stock disponible à
                        {{ nomSiteSortie }} pour cette destination.
                    </p>

                    <div class="mt-4">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="
                                form.lignes.length >=
                                variantesSelectionnables.length
                            "
                            @click="ajouterLigne"
                        >
                            <Plus class="mr-2 h-4 w-4" />
                            Ajouter une ligne
                        </Button>
                    </div>
                </div>

                <p
                    v-if="erreurGenerale"
                    class="text-right text-sm text-destructive"
                    data-testid="sortie-erreur-generale"
                >
                    {{ erreurGenerale }}
                </p>
                <p
                    v-if="!peutEnregistrer"
                    class="text-right text-xs text-muted-foreground"
                    data-testid="sortie-a-completer"
                >
                    À compléter pour enregistrer : {{ aCompleter.join(', ') }}.
                </p>
                <div class="flex justify-end gap-3">
                    <Link :href="retourHref">
                        <Button type="button" variant="outline">Annuler</Button>
                    </Link>
                    <Button
                        type="submit"
                        :disabled="form.processing || !peutEnregistrer"
                        data-testid="sortie-enregistrer"
                    >
                        <span
                            v-if="form.processing"
                            class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                        />
                        <Save v-else class="mr-2 h-4 w-4" />
                        {{
                            enModification
                                ? 'Enregistrer les modifications'
                                : 'Enregistrer la demande'
                        }}
                    </Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
