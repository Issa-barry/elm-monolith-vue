<script setup lang="ts">
import { Spinner } from '@/components/ui/spinner';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Save } from 'lucide-vue-next';
import { ref } from 'vue';
import ProduitForm from './partials/ProduitForm.vue';

interface Option {
    value: string;
    label: string;
}

// `required_prices`/`gere_stock` (cf. App\Support\Produits\ProduitFormOptions::types()) pilotent l'affichage
// du "*" sur les prix obligatoires et de la section Stock, dans ProduitForm.vue.
// `achetable`/`vendable` pilotent la visibilité (applicabilité) de prix_achat/prix_vente.
interface ProduitTypeOption extends Option {
    gere_stock: boolean;
    required_prices: string[];
    achetable: boolean;
    vendable: boolean;
    code: string;
}

interface Categorie {
    id: string;
    nom: string;
    parent_id: string | null;
}

interface FournisseurOption {
    id: string;
    nom_complet: string;
    phone: string | null;
}

interface OptionCatalogueValeur {
    id: string;
    valeur: string;
}

interface OptionCatalogue {
    id: string;
    nom: string;
    valeurs: OptionCatalogueValeur[];
}

interface Limites {
    max_photos_produit: number;
    max_options_produit: number;
    max_valeurs_option: number;
    max_variantes_produit: number;
}

const props = defineProps<{
    types: ProduitTypeOption[];
    statuts: Option[];
    categories: Categorie[];
    fournisseurs: FournisseurOption[];
    optionsCatalogue: OptionCatalogue[];
    limites: Limites;
    seuilOrganisationDefaut: number;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Produits', href: '/backoffice/produits' },
    { title: 'Nouveau produit', href: '/backoffice/produits/create' },
];

// Expose canSubmit (champs obligatoires + marge usine bloquante) pour désactiver le bouton
// sticky mobile, physiquement hors du <form> (relié via l'attribut HTML form="produit-form").
const produitFormRef = ref<InstanceType<typeof ProduitForm> | null>(null);

const form = useForm({
    nom: '',
    categorie_id: null as string | null,
    fournisseur_id: null as string | null,
    code_barres: null as string | null,
    produit_type_id: props.types[0]?.value ?? null,
    statut: 'actif',
    prix_usine: null as number | null,
    prix_usine_tricycle: null as number | null,
    prix_externe: null as number | null,
    prix_revendeur: null as number | null,
    prix_distributeur: null as number | null,
    prix_vente: null as number | null,
    prix_achat: null as number | null,
    cout: null as number | null,
    poids_kg: null as number | null,
    volume_m3: null as number | null,
    disponibilite_mode: 'tous' as 'tous' | 'selection',
    sites_disponibles: [] as string[],
    seuils_site: [] as {
        site_id: string;
        actif: boolean;
        seuil: number | null;
    }[],
    description: null as string | null,
    images: [] as File[],
    options: [] as {
        nom: string;
        valeurs: string[];
        option_catalogue_id: string | null;
    }[],
});

function submit() {
    form.post('/backoffice/produits', { forceFormData: true });
}
</script>

<template>
    <Head title="Nouveau produit" />

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <!-- ─── Header mobile ─── -->
        <div
            class="sticky top-0 z-20 border-b border-border/60 bg-background/95 backdrop-blur-sm sm:hidden"
        >
            <div class="relative flex items-center justify-center px-4 py-3">
                <Link
                    href="/backoffice/produits"
                    class="absolute left-4 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground transition-transform active:scale-95"
                >
                    <ArrowLeft class="h-4 w-4" />
                </Link>
                <div class="text-center">
                    <h1 class="text-[17px] leading-tight font-semibold">
                        Nouveau produit
                    </h1>
                </div>
            </div>
        </div>

        <!-- ─── Header desktop ─── -->
        <div class="mx-auto hidden max-w-4xl px-6 pt-6 pb-0 sm:block">
            <h1 class="text-2xl font-semibold tracking-tight">
                Nouveau produit
            </h1>
            <p class="mt-1 text-sm text-muted-foreground">
                Ajoutez un produit au catalogue de votre organisation.
            </p>
        </div>

        <!-- ─── Formulaire ─── -->
        <div class="mx-auto max-w-4xl p-4 sm:p-6">
            <ProduitForm
                ref="produitFormRef"
                :form="form"
                :errors="form.errors"
                :types="types"
                :statuts="statuts"
                :categories="categories"
                :fournisseurs="fournisseurs"
                :options-catalogue="optionsCatalogue"
                :limites="limites"
                :seuil-organisation-defaut="seuilOrganisationDefaut"
                :processing="form.processing"
                :allow-declinaisons="true"
                @update:form="Object.assign(form, $event)"
                @submit="submit"
            />
        </div>

        <!-- ─── Footer sticky mobile ─── -->
        <div
            class="fixed right-0 bottom-0 left-0 z-30 border-t border-border/60 bg-background/95 px-4 py-3 backdrop-blur-sm sm:hidden"
        >
            <button
                type="submit"
                form="produit-form"
                :disabled="
                    form.processing || !(produitFormRef?.canSubmit ?? true)
                "
                class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary py-3 text-sm font-semibold text-primary-foreground shadow-sm transition-transform active:scale-[0.98] disabled:opacity-60"
            >
                <Spinner v-if="form.processing" class="h-4 w-4" />
                <Save v-else class="h-4 w-4" />
                {{ form.processing ? 'Enregistrement…' : 'Créer le produit' }}
            </button>
        </div>
    </AppLayout>
</template>
