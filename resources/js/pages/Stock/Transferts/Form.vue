<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Save, Trash2 } from 'lucide-vue-next';
import InputText from 'primevue/inputtext';
// Importé sous ce nom : l'analyse HTML de SonarCloud prend <Select> pour un <select> natif sans id
// (le libellé est relié par input-id).
import ListeDeroulante from 'primevue/select';
import { computed } from 'vue';

interface Option {
    value: string;
    label: string;
}
interface VarianteOption extends Option {
    reference: string | null;
}
interface Ligne {
    variante_id: string | null;
    quantite: number | null;
}
interface Valeurs {
    id: string;
    numero: string;
    site_source_id: string;
    site_destination_id: string;
    observations: string | null;
    lignes: Ligne[];
}

const props = defineProps<{
    transfert: Valeurs | null;
    options: {
        sites_source: Option[];
        sites_destination: Option[];
        variantes: VarianteOption[];
        // Disponible (stock − réservé) par variante puis par site, à titre indicatif.
        disponibles: Record<string, Record<string, number>>;
    };
}>();

const enModification = computed(() => props.transfert !== null);
const titre = computed(() =>
    props.transfert
        ? `Modifier la demande ${props.transfert.numero}`
        : 'Nouveau transfert de stock',
);
const retourHref = computed(() =>
    props.transfert
        ? `/backoffice/stock/transferts/${props.transfert.id}`
        : '/backoffice/stock/transferts',
);
const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Transferts de stock', href: '/backoffice/stock/transferts' },
    { title: props.transfert ? 'Modifier' : 'Nouveau transfert', href: '#' },
];

const ligneVide = (): Ligne => ({ variante_id: null, quantite: 1 });

const form = useForm({
    site_source_id:
        props.transfert?.site_source_id ??
        (props.options.sites_source.length === 1
            ? props.options.sites_source[0].value
            : null),
    site_destination_id: props.transfert?.site_destination_id ?? null,
    observations: props.transfert?.observations ?? null,
    lignes: props.transfert?.lignes.map((l) => ({ ...l })) ?? [ligneVide()],
});

// Le site de départ n'est jamais proposé comme destination (le serveur revérifie).
const destinations = computed(() =>
    props.options.sites_destination.filter(
        (s) => s.value !== form.site_source_id,
    ),
);

function optionsPour(index: number): VarianteOption[] {
    const prises = new Set(
        form.lignes
            .filter((_, i) => i !== index)
            .map((l) => l.variante_id)
            .filter(Boolean),
    );
    return props.options.variantes.filter((v) => !prises.has(v.value));
}

function disponible(varianteId: string | null): number | null {
    if (!varianteId || !form.site_source_id) return null;
    return props.options.disponibles[varianteId]?.[form.site_source_id] ?? 0;
}

function erreurLigne(index: number, champ: string): string | undefined {
    return (form.errors as Record<string, string>)[`lignes.${index}.${champ}`];
}

const erreurPermission = computed(
    () => (form.errors as Record<string, string>).permission,
);

function ajouterLigne() {
    form.lignes.push(ligneVide());
}

function retirerLigne(index: number) {
    form.lignes.splice(index, 1);
}

function submit() {
    if (props.transfert) {
        form.put(`/backoffice/stock/transferts/${props.transfert.id}`);
    } else {
        form.post('/backoffice/stock/transferts');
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

        <div class="mx-auto max-w-4xl p-4 sm:p-6">
            <div class="mb-6 hidden sm:block">
                <h1 class="text-2xl font-semibold tracking-tight">
                    {{ titre }}
                </h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    La demande doit être validée avant l’expédition. Les
                    quantités sont réservées au site de départ à la validation.
                </p>
            </div>

            <form class="space-y-6" @submit.prevent="submit">
                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                    <h2
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Demande
                    </h2>
                    <p
                        v-if="erreurPermission"
                        class="mb-3 text-sm text-destructive"
                    >
                        {{ erreurPermission }}
                    </p>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label
                                for="transfert-source"
                                class="mb-1.5 block text-sm"
                                required
                            >
                                Site de départ
                            </Label>
                            <ListeDeroulante
                                v-model="form.site_source_id"
                                input-id="transfert-source"
                                :options="options.sites_source"
                                option-label="label"
                                option-value="value"
                                placeholder="Choisir un site"
                                class="w-full"
                                :invalid="!!form.errors.site_source_id"
                                :pt="{ label: { 'aria-required': 'true' } }"
                            />
                            <p
                                v-if="form.errors.site_source_id"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.site_source_id }}
                            </p>
                            <p
                                v-else-if="options.sites_source.length === 0"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                Vous n’êtes rattaché à aucun site actif.
                            </p>
                        </div>
                        <div>
                            <Label
                                for="transfert-destination"
                                class="mb-1.5 block text-sm"
                                required
                            >
                                Site destinataire
                            </Label>
                            <ListeDeroulante
                                v-model="form.site_destination_id"
                                input-id="transfert-destination"
                                :options="destinations"
                                option-label="label"
                                option-value="value"
                                placeholder="Choisir un site"
                                class="w-full"
                                :invalid="!!form.errors.site_destination_id"
                                :pt="{ label: { 'aria-required': 'true' } }"
                            />
                            <p
                                v-if="form.errors.site_destination_id"
                                class="mt-1 text-xs text-destructive"
                            >
                                {{ form.errors.site_destination_id }}
                            </p>
                        </div>
                        <div class="sm:col-span-2">
                            <Label
                                for="transfert-observations"
                                class="mb-1.5 block text-sm"
                                >Observations</Label
                            >
                            <InputText
                                id="transfert-observations"
                                v-model="form.observations"
                                placeholder="Besoin, urgence, commentaire…"
                                class="w-full"
                            />
                        </div>
                    </div>
                </div>

                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                    <h2
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Produits à transférer
                    </h2>
                    <p
                        v-if="form.errors.lignes"
                        class="mb-3 text-xs text-destructive"
                    >
                        {{ form.errors.lignes }}
                    </p>

                    <div class="space-y-3">
                        <div
                            v-for="(ligne, index) in form.lignes"
                            :key="index"
                            class="grid grid-cols-[1fr_100px_40px] items-start gap-3"
                        >
                            <div>
                                <Label
                                    :for="`ligne-variante-${index}`"
                                    class="sr-only"
                                    >Produit</Label
                                >
                                <ListeDeroulante
                                    v-model="ligne.variante_id"
                                    :input-id="`ligne-variante-${index}`"
                                    :options="optionsPour(index)"
                                    option-label="label"
                                    option-value="value"
                                    placeholder="Choisir un produit…"
                                    filter
                                    class="w-full"
                                    :invalid="
                                        !!erreurLigne(index, 'variante_id')
                                    "
                                />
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
                                    Disponible au site de départ :
                                    {{ disponible(ligne.variante_id) }}
                                </p>
                            </div>
                            <div>
                                <Label
                                    :for="`ligne-qte-${index}`"
                                    class="sr-only"
                                    >Quantité</Label
                                >
                                <input
                                    :id="`ligne-qte-${index}`"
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
                            </div>
                            <div class="flex h-10 items-center justify-end">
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
                        v-if="options.variantes.length === 0"
                        class="mt-3 text-sm text-muted-foreground"
                    >
                        Aucun produit transférable : seuls les produits gérés en
                        stock et non fabriqués se transfèrent ici (les produits
                        fabriqués passent par la logistique).
                    </p>

                    <div class="mt-4">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="
                                form.lignes.length >= options.variantes.length
                            "
                            @click="ajouterLigne"
                        >
                            <Plus class="mr-2 h-4 w-4" />
                            Ajouter une ligne
                        </Button>
                    </div>
                </div>

                <div class="flex justify-end gap-3">
                    <Link :href="retourHref">
                        <Button type="button" variant="outline">Annuler</Button>
                    </Link>
                    <Button type="submit" :disabled="form.processing">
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
