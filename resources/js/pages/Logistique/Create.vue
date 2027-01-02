<script setup lang="ts">
import IndicateurObligatoire from '@/components/IndicateurObligatoire.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useEffacerErreursALaSaisie } from '@/composables/useEffacerErreursALaSaisie';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    chargeDepassee,
    controlerCharge,
    manquesTransport,
    type ModeTransport,
    type OptionModeTransport,
    type TransportSaisi,
    type VehiculeTransfert,
} from '@/lib/transportTransfert';
import ChoixTransport from '@/pages/Logistique/partials/ChoixTransport.vue';
import ControleCharge from '@/pages/Logistique/partials/ControleCharge.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Lock, Plus, Save, Trash2 } from 'lucide-vue-next';
import Dropdown from 'primevue/dropdown';
import InputNumber from 'primevue/inputnumber';
import { computed, watch } from 'vue';

/** Obligation annoncée aux lecteurs d'écran sur l'élément focalisable (standard A13). */
const ARIA_REQUIS = { label: { 'aria-required': 'true' } };

// ── Types ─────────────────────────────────────────────────────────────────────

interface SiteOption {
    id: number;
    nom: string;
}

/** Une variante transférable (ADR 0084, TRL-002) ; absente d'un site = 0 disponible. */
interface ProduitOption {
    id: string | number;
    produit_id: string | number;
    nom: string;
    sku?: string | null;
    categorie_id: string | null;
    fabricable: boolean;
    poids_kg: number | null;
    volume_m3: number | null;
    stocks_par_site: Record<string, number>;
}

interface TransfertData {
    id: number;
    site_source_id: number | null;
    site_destination_id: number | null;
    mode_transport: ModeTransport | null;
    vehicule_id: string | number | null;
    transporteur_nom: string | null;
    transporteur_telephone: string | null;
    transport_reference: string | null;
    date_depart_prevue: string | null;
    date_arrivee_prevue: string | null;
    notes: string | null;
    lignes: Array<{
        produit_id: string | number;
        variante_id: string | number;
        produit_nom: string;
        quantite_demandee: number;
        notes: string | null;
    }>;
}

interface LigneForm {
    produit_id: string | number | null;
    variante_id: string | number | null;
    quantite_demandee: number;
    notes: string;
}

// ── Props ─────────────────────────────────────────────────────────────────────

const props = withDefaults(
    defineProps<{
        site_source: SiteOption | null;
        is_admin?: boolean;
        sites: SiteOption[];
        vehicules: VehiculeTransfert[];
        modes_transport: OptionModeTransport[];
        produits: ProduitOption[];
        transfert?: TransfertData;
    }>(),
    { is_admin: false },
);

const isEditing = computed(() => !!props.transfert);

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Logistique', href: '/backoffice/logistique' },
    {
        title: isEditing.value ? 'Modifier le transfert' : 'Nouveau transfert',
        href: isEditing.value
            ? `/backoffice/logistique/${props.transfert?.id}/editer`
            : '/backoffice/logistique/creer',
    },
];

const defaultProduit =
    props.produits.find((p) => p.nom.toLowerCase().includes('pack de 6')) ??
    props.produits.find((p) => p.fabricable) ??
    null;

// ── Form ──────────────────────────────────────────────────────────────────────

const pad = (n: number) => String(n).padStart(2, '0');
const today = new Date();
// ISO 8601 (YYYY-MM-DD) — format attendu par la validation Laravel `date`
const todayStr = `${today.getFullYear()}-${pad(today.getMonth() + 1)}-${pad(today.getDate())}`;

const form = useForm({
    site_source_id: props.site_source?.id ?? (null as number | null),
    site_destination_id:
        props.transfert?.site_destination_id ?? (null as number | null),
    mode_transport: (props.transfert
        ? props.transfert.mode_transport
        : 'flotte') as ModeTransport | null,
    vehicule_id:
        props.transfert?.vehicule_id ?? (null as string | number | null),
    transporteur_nom: props.transfert?.transporteur_nom ?? '',
    transporteur_telephone: props.transfert?.transporteur_telephone ?? '',
    transport_reference: props.transfert?.transport_reference ?? '',
    date_depart_prevue: props.transfert?.date_depart_prevue ?? todayStr,
    date_arrivee_prevue: props.transfert?.date_arrivee_prevue ?? todayStr,
    notes: props.transfert?.notes ?? '',
    lignes: (props.transfert?.lignes.map((l) => ({
        produit_id: l.produit_id,
        variante_id: l.variante_id,
        quantite_demandee: l.quantite_demandee,
        notes: l.notes ?? '',
    })) ?? [
        {
            produit_id: defaultProduit?.produit_id ?? null,
            variante_id: defaultProduit?.id ?? null,
            quantite_demandee: 1,
            notes: '',
        },
    ]) as LigneForm[],
});
useEffacerErreursALaSaisie(form);

// ── Transport ─────────────────────────────────────────────────────────────────

const transport = computed<TransportSaisi>({
    get: () => ({
        mode_transport: form.mode_transport,
        vehicule_id: form.vehicule_id,
        transporteur_nom: form.transporteur_nom,
        transporteur_telephone: form.transporteur_telephone,
        transport_reference: form.transport_reference,
    }),
    set: (valeur) => Object.assign(form, valeur),
});

// Pré-remplit l'unique ligne quand le véhicule n'a qu'un plafond et qu'il porte sur la catégorie de
// son produit.
function onVehiculeChoisi(v: VehiculeTransfert) {
    const plafond = v.capacites[0];
    if (
        v.capacites.length === 1 &&
        form.lignes.length === 1 &&
        produitDeLaLigne(0)?.categorie_id === plafond.categorie_id
    ) {
        form.lignes[0].quantite_demandee = plafond.capacite_max;
    }
}

// ── Produit (par ligne) ───────────────────────────────────────────────────────

// Site dont le stock gouverne la disponibilité des produits : source libre (admin, réactif au
// choix du formulaire) ou site verrouillé de l'utilisateur/du transfert existant (non-admin ou
// édition, jamais modifiable après création — cf. update() : "le site source est immuable").
const siteSourceIdActuel = computed(() =>
    props.is_admin ? form.site_source_id : (props.site_source?.id ?? null),
);
const siteSourceNomActuel = computed(() =>
    props.is_admin
        ? (props.sites.find((s) => s.id === form.site_source_id)?.nom ?? null)
        : (props.site_source?.nom ?? null),
);

/** Disponible de la variante au site source ; null tant que le site ou le produit n'est pas choisi. */
function disponibleAuSiteSource(p: ProduitOption | null): number | null {
    if (!p || siteSourceIdActuel.value === null) return null;
    return p.stocks_par_site[String(siteSourceIdActuel.value)] ?? 0;
}

function enRupture(p: ProduitOption): boolean {
    const dispo = disponibleAuSiteSource(p);
    return dispo !== null && dispo <= 0;
}

function produitDeLaLigne(index: number): ProduitOption | null {
    const id = form.lignes[index]?.variante_id;
    return props.produits.find((p) => p.id === id) ?? null;
}

/** Refus du serveur propre à une ligne : produit, variante ou quantité. */
function erreurLigne(index: number): string | undefined {
    const erreurs = form.errors as Record<string, string>;
    return ['variante_id', 'produit_id', 'quantite_demandee']
        .map((champ) => erreurs[`lignes.${index}.${champ}`])
        .find(Boolean);
}

// Une variante figure une seule fois par transfert (TRL-001) : déjà prise, elle n'est plus proposée.
function choixDeLaLigne(index: number): ProduitOption[] {
    const prises = form.lignes
        .filter((_, i) => i !== index)
        .map((l) => l.variante_id);
    return props.produits.filter((p) => !prises.includes(p.id));
}

function onProduitChange(index: number, varianteId: string | number | null) {
    const ligne = form.lignes[index];
    ligne.variante_id = varianteId;
    const p = produitDeLaLigne(index);
    ligne.produit_id = p?.produit_id ?? null;
    // Jamais une quantité au-delà du disponible laissée en silence après un changement de produit.
    const dispo = disponibleAuSiteSource(p);
    if (dispo !== null && ligne.quantite_demandee > dispo) {
        ligne.quantite_demandee = Math.max(dispo, 0);
    }
}

// Admin uniquement (site source modifiable) : un changement de site source change la
// disponibilité de tous les produits déjà sélectionnés — jamais laisser une ligne dépasser
// silencieusement le nouveau site.
watch(siteSourceIdActuel, () => {
    form.lignes.forEach((ligne, index) => {
        const dispo = disponibleAuSiteSource(produitDeLaLigne(index));
        if (dispo !== null && ligne.quantite_demandee > dispo) {
            ligne.quantite_demandee = Math.max(dispo, 0);
        }
    });
});

// ── Gestion des lignes ────────────────────────────────────────────────────────

function ajouterLigne() {
    form.lignes.push({
        produit_id: null,
        variante_id: null,
        quantite_demandee: 1,
        notes: '',
    });
}

function supprimerLigne(index: number) {
    if (form.lignes.length === 1) return;
    form.lignes.splice(index, 1);
}

// ── Capacité véhicule ─────────────────────────────────────────────────────────

const vehiculeSelectionne = computed(() =>
    form.mode_transport === 'flotte'
        ? (props.vehicules.find((v) => v.id === form.vehicule_id) ?? null)
        : null,
);

/** « pack(s) » pour des produits fabriqués seulement, « unité(s) » sinon (ADR 0084, section 9). */
const unite = computed(() =>
    form.lignes.every((_, i) => produitDeLaLigne(i)?.fabricable !== false)
        ? 'pack(s)'
        : 'unité(s)',
);

// Charge totale du véhicule : informative, le serveur refait le contrôle (TRL-014 à TRL-017).
const controleCharge = computed(() =>
    vehiculeSelectionne.value === null
        ? null
        : controlerCharge(
              vehiculeSelectionne.value,
              form.lignes.flatMap((l, i) => {
                  const p = produitDeLaLigne(i);
                  return p === null
                      ? []
                      : [{ ...p, quantite: l.quantite_demandee ?? 0 }];
              }),
          ),
);

const quantiteTotale = computed(() =>
    form.lignes.reduce((sum, l) => sum + (l.quantite_demandee ?? 0), 0),
);

// Plafonds par catégorie de produit du véhicule sélectionné — vide si aucune capacité n'est
// configurée pour ce véhicule (non plafonné), exactement comme VehiculeCapaciteService côté
// serveur (plus aucun héritage depuis le type).
const capacitesSelectionnees = computed(
    () => vehiculeSelectionne.value?.capacites ?? [],
);

// Quantité demandée regroupée par catégorie de produit, uniquement pour les catégories
// présentes dans la commande et ayant un plafond configuré sur le véhicule sélectionné.
const quantitesParCategorie = computed(() => {
    const capacites = capacitesSelectionnees.value;
    if (capacites.length === 0) return [];

    const totaux = new Map<string, number>();
    for (const [index, ligne] of form.lignes.entries()) {
        const categorieId = produitDeLaLigne(index)?.categorie_id;
        if (!categorieId) continue;
        totaux.set(
            categorieId,
            (totaux.get(categorieId) ?? 0) + (ligne.quantite_demandee ?? 0),
        );
    }

    return capacites
        .filter((c) => totaux.has(c.categorie_id))
        .map((c) => ({ ...c, qte: totaux.get(c.categorie_id) ?? 0 }));
});

function capaciteLigneClass(qte: number, max: number): string {
    return qte > max
        ? 'text-amber-600 dark:text-amber-400'
        : 'text-emerald-600 dark:text-emerald-400';
}

// Un transfert peut charger moins que la capacité (pas d'exigence de "chargement complet" côté
// logistique, contrairement à la vente) — il ne peut simplement jamais la dépasser. Véhicule
// sans aucune capacité configurée = non plafonné, toujours conforme.
const capaciteVehiculeConforme = computed(() => {
    if (capacitesSelectionnees.value.length === 0) return true;
    return quantitesParCategorie.value.every((c) => c.qte <= c.capacite_max);
});

// ── Validation locale ─────────────────────────────────────────────────────────

// Plafond côté UI, informatif : le backend (verifierDisponibiliteLignes(), toujours strict pour
// un transfert, jamais de dérogation par isVentesAutoriseesSansStock) reste la seule protection
// réelle — cf. CreationTransfertService.
const lignesDansLaLimiteDuStock = computed(() =>
    form.lignes.every((l, index) => {
        const dispo = disponibleAuSiteSource(produitDeLaLigne(index));
        return dispo === null || l.quantite_demandee <= dispo;
    }),
);

/** Ce qui reste à compléter ou à corriger, affiché à côté du bouton désactivé (standard A14). */
const manques = computed(() => {
    const liste: string[] = [];
    if (siteSourceIdActuel.value === null) liste.push('le site source');
    if (form.site_destination_id === null) liste.push('le site destination');
    else if (form.site_destination_id === siteSourceIdActuel.value)
        liste.push('un site destination différent du site source');
    liste.push(...manquesTransport(transport.value, false));
    if (form.lignes.some((l) => l.variante_id === null))
        liste.push('le produit de chaque ligne');
    if (
        form.lignes.some((l) => !l.quantite_demandee || l.quantite_demandee < 1)
    )
        liste.push('la quantité de chaque ligne');
    if (!lignesDansLaLimiteDuStock.value)
        liste.push('une quantité dans la limite du stock');
    if (!capaciteVehiculeConforme.value || chargeDepassee(controleCharge.value))
        liste.push('une charge dans la limite du véhicule');
    if (vehiculeSelectionne.value?.blocage_surplus)
        liste.push('un véhicule non bloqué');
    return liste;
});

const canSubmit = computed(
    () => manques.value.length === 0 && !form.processing,
);

// ── Soumission ────────────────────────────────────────────────────────────────

// Erreurs des données reprises sans champ à l'écran (dates prévues, équipe, notes) : affichées dans
// le bandeau, sinon un refus du serveur resterait invisible.
const erreursSansChamp = computed(() =>
    (['date_depart_prevue', 'date_arrivee_prevue', 'notes'] as const)
        .map((champ) => form.errors[champ])
        .filter((message): message is string => !!message),
);

function submit() {
    if (isEditing.value) {
        form.put(`/backoffice/logistique/${props.transfert!.id}`);
    } else {
        form.post('/backoffice/logistique');
    }
}
</script>

<template>
    <Head :title="isEditing ? 'Modifier le transfert' : 'Nouveau transfert'" />

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <!-- Mobile sticky header -->
        <div
            class="sticky top-0 z-20 border-b border-border/60 bg-background/95 backdrop-blur-sm sm:hidden"
        >
            <div class="relative flex items-center justify-center px-4 py-3">
                <Link
                    href="/backoffice/logistique"
                    class="absolute left-4 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground transition-transform active:scale-95"
                >
                    <ArrowLeft class="h-4 w-4" />
                </Link>
                <h1 class="text-[17px] leading-tight font-semibold">
                    {{
                        isEditing
                            ? 'Modifier le transfert'
                            : 'Nouveau transfert'
                    }}
                </h1>
            </div>
        </div>

        <div class="flex w-full flex-1 flex-col items-center">
            <div class="w-full max-w-4xl p-4 sm:p-6">
                <!-- En-tête desktop -->
                <div class="mb-6 hidden sm:block">
                    <h1 class="text-2xl font-semibold tracking-tight">
                        {{
                            isEditing
                                ? 'Modifier le transfert'
                                : 'Nouveau transfert logistique'
                        }}
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{
                            isEditing
                                ? 'Modifiez les informations du transfert inter-sites.'
                                : 'Planifiez un transfert de produits entre deux sites.'
                        }}
                    </p>
                </div>

                <!-- Bandeau erreur global (ex: permission refusée) -->
                <div
                    v-if="Object.keys(form.errors).length && !form.processing"
                    class="mb-4 rounded-lg border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive"
                >
                    Veuillez corriger les erreurs ci-dessous avant de soumettre.
                    <p
                        v-for="message in erreursSansChamp"
                        :key="message"
                        class="mt-1"
                        data-testid="erreur-sans-champ"
                    >
                        {{ message }}
                    </p>
                </div>

                <form
                    id="logistique-form"
                    class="space-y-6"
                    @submit.prevent="submit"
                >
                    <!-- ── Section : Informations ── -->
                    <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                        <h2
                            class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Informations du transfert
                        </h2>

                        <!-- Sites source / destination -->
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div data-testid="site-source-field">
                                <Label
                                    class="mb-1.5"
                                    for="site-source"
                                    :required="is_admin"
                                    >Site source</Label
                                >

                                <!-- Admin : sélecteur libre -->
                                <Dropdown
                                    v-if="is_admin"
                                    v-model="form.site_source_id"
                                    input-id="site-source"
                                    :pt="ARIA_REQUIS"
                                    :options="
                                        sites.filter(
                                            (s) =>
                                                s.id !==
                                                form.site_destination_id,
                                        )
                                    "
                                    option-label="nom"
                                    option-value="id"
                                    placeholder="Sélectionner un site"
                                    class="w-full"
                                    :class="{
                                        'p-invalid': form.errors.site_source_id,
                                    }"
                                    filter
                                />

                                <!-- Non-admin : affichage verrouillé -->
                                <div
                                    v-else
                                    class="flex h-10 w-full items-center justify-between rounded-md border border-input bg-muted/40 px-3 text-sm"
                                    :class="
                                        site_source
                                            ? 'text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    <span>{{
                                        site_source?.nom ?? 'Aucun site affecté'
                                    }}</span>
                                    <Lock
                                        class="h-3.5 w-3.5 shrink-0 text-muted-foreground/60"
                                    />
                                </div>

                                <p
                                    v-if="!is_admin && !site_source"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    Vous n'êtes affecté à aucun site. Contactez
                                    un administrateur.
                                </p>
                                <p
                                    v-if="form.errors.site_source_id"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ form.errors.site_source_id }}
                                </p>
                            </div>
                            <div data-testid="site-destination-field">
                                <Label
                                    class="mb-1.5"
                                    for="site-destination"
                                    required
                                    >Site destination</Label
                                >
                                <Dropdown
                                    v-model="form.site_destination_id"
                                    input-id="site-destination"
                                    :pt="ARIA_REQUIS"
                                    :options="
                                        sites.filter(
                                            (s) =>
                                                s.id !==
                                                (is_admin
                                                    ? form.site_source_id
                                                    : site_source?.id),
                                        )
                                    "
                                    option-label="nom"
                                    option-value="id"
                                    placeholder="Sélectionner un site"
                                    class="w-full"
                                    :class="{
                                        'p-invalid':
                                            form.errors.site_destination_id,
                                    }"
                                    filter
                                />
                                <p
                                    v-if="form.errors.site_destination_id"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ form.errors.site_destination_id }}
                                </p>
                            </div>
                        </div>

                        <!-- Transport (l'équipe est celle du véhicule) -->
                        <ChoixTransport
                            v-model="transport"
                            class="mt-4"
                            :modes="modes_transport"
                            :vehicules="vehicules"
                            :errors="form.errors"
                            @vehicule-choisi="onVehiculeChoisi"
                        />

                        <!-- Dates — masquées temporairement (valeur = date du jour par défaut) -->
                    </div>

                    <!-- ── Section : Lignes produits ── -->
                    <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                        <h2
                            class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Lignes produits
                        </h2>

                        <p
                            v-if="form.errors.lignes"
                            class="mb-3 text-xs text-destructive"
                        >
                            {{ form.errors.lignes }}
                        </p>

                        <div
                            v-if="vehiculeSelectionne"
                            class="mb-3 space-y-1 text-xs"
                        >
                            <p
                                v-if="capacitesSelectionnees.length === 0"
                                class="text-muted-foreground"
                            >
                                Aucun plafond par catégorie · Quantité saisie :
                                {{ quantiteTotale }} {{ unite }}
                            </p>
                            <p
                                v-for="c in quantitesParCategorie"
                                :key="c.categorie_id"
                                :class="
                                    capaciteLigneClass(c.qte, c.capacite_max)
                                "
                            >
                                {{ c.categorie_nom }}: {{ c.qte }} /
                                {{ c.capacite_max }}
                                <span v-if="c.qte > c.capacite_max">
                                    —
                                    {{ c.qte - c.capacite_max }} {{ unite }} en
                                    trop</span
                                >
                            </p>
                            <ControleCharge
                                v-if="controleCharge"
                                :controle="controleCharge"
                            />
                        </div>

                        <!-- Table desktop -->
                        <div
                            class="hidden overflow-hidden rounded-lg border sm:block"
                        >
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b bg-muted/40">
                                        <th
                                            class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                        >
                                            Produit<IndicateurObligatoire
                                                class="ml-0.5"
                                            />
                                        </th>
                                        <th
                                            class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                            style="width: 120px"
                                        >
                                            Quantité<IndicateurObligatoire
                                                class="ml-0.5"
                                            />
                                        </th>
                                        <th
                                            class="px-4 py-2.5"
                                            style="width: 48px"
                                        ></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr
                                        v-for="(ligne, index) in form.lignes"
                                        :key="index"
                                        class="hover:bg-muted/10"
                                    >
                                        <td class="px-4 py-3">
                                            <Dropdown
                                                :model-value="ligne.variante_id"
                                                :options="choixDeLaLigne(index)"
                                                option-value="id"
                                                :pt="ARIA_REQUIS"
                                                option-label="nom"
                                                :option-disabled="enRupture"
                                                placeholder="Rechercher un produit…"
                                                class="w-full"
                                                :class="{
                                                    'p-invalid':
                                                        erreurLigne(index),
                                                }"
                                                filter
                                                @change="
                                                    (e) =>
                                                        onProduitChange(
                                                            index,
                                                            e.value,
                                                        )
                                                "
                                            >
                                                <template #option="{ option }">
                                                    <div
                                                        class="flex w-full items-center justify-between gap-3 py-0.5"
                                                    >
                                                        <span>{{
                                                            option.nom
                                                        }}</span>
                                                        <span
                                                            class="shrink-0 text-xs"
                                                            :class="
                                                                enRupture(
                                                                    option,
                                                                )
                                                                    ? 'text-destructive'
                                                                    : 'text-muted-foreground'
                                                            "
                                                        >
                                                            {{
                                                                enRupture(
                                                                    option,
                                                                )
                                                                    ? 'Rupture de stock'
                                                                    : `Disponible : ${disponibleAuSiteSource(option)}`
                                                            }}
                                                        </span>
                                                    </div>
                                                </template>
                                                <template #empty>
                                                    <span
                                                        class="text-sm text-muted-foreground"
                                                        >Aucun produit
                                                        trouvé.</span
                                                    >
                                                </template>
                                            </Dropdown>
                                            <p
                                                v-if="erreurLigne(index)"
                                                class="mt-1 text-xs text-destructive"
                                            >
                                                {{ erreurLigne(index) }}
                                            </p>
                                            <p
                                                v-else-if="
                                                    disponibleAuSiteSource(
                                                        produitDeLaLigne(index),
                                                    ) !== null
                                                "
                                                class="mt-1 text-xs"
                                                :class="
                                                    ligne.quantite_demandee >
                                                    (disponibleAuSiteSource(
                                                        produitDeLaLigne(index),
                                                    ) ?? 0)
                                                        ? 'text-destructive'
                                                        : 'text-muted-foreground'
                                                "
                                            >
                                                Stock disponible{{
                                                    siteSourceNomActuel
                                                        ? ` à ${siteSourceNomActuel}`
                                                        : ''
                                                }}
                                                :
                                                {{
                                                    disponibleAuSiteSource(
                                                        produitDeLaLigne(index),
                                                    )
                                                }}
                                            </p>
                                        </td>
                                        <td class="px-4 py-3">
                                            <InputNumber
                                                required
                                                v-model="
                                                    ligne.quantite_demandee
                                                "
                                                :min="1"
                                                :max="
                                                    disponibleAuSiteSource(
                                                        produitDeLaLigne(index),
                                                    ) ?? undefined
                                                "
                                                :use-grouping="false"
                                                class="w-full"
                                                input-class="w-full text-center"
                                            />
                                        </td>
                                        <td class="px-4 py-3 text-center">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                class="h-7 w-7 text-destructive hover:text-destructive"
                                                :disabled="
                                                    form.lignes.length <= 1
                                                "
                                                @click="supprimerLigne(index)"
                                            >
                                                <Trash2 class="h-4 w-4" />
                                            </Button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Cards mobile -->
                        <div class="space-y-3 sm:hidden">
                            <div
                                v-for="(ligne, index) in form.lignes"
                                :key="index"
                                class="rounded-xl border bg-muted/20 p-3"
                            >
                                <div data-champ="produit">
                                    <p
                                        class="mb-1 text-[11px] font-medium text-muted-foreground"
                                    >
                                        Produit<IndicateurObligatoire
                                            class="ml-0.5"
                                        />
                                    </p>
                                    <Dropdown
                                        :model-value="ligne.variante_id"
                                        :options="choixDeLaLigne(index)"
                                        option-value="id"
                                        :pt="ARIA_REQUIS"
                                        option-label="nom"
                                        :option-disabled="enRupture"
                                        placeholder="Rechercher un produit…"
                                        class="w-full"
                                        filter
                                        @change="
                                            (e) =>
                                                onProduitChange(index, e.value)
                                        "
                                    >
                                        <template #option="{ option }">
                                            <div
                                                class="flex w-full items-center justify-between gap-3 py-0.5"
                                            >
                                                <span>{{ option.nom }}</span>
                                                <span
                                                    class="shrink-0 text-xs"
                                                    :class="
                                                        enRupture(option)
                                                            ? 'text-destructive'
                                                            : 'text-muted-foreground'
                                                    "
                                                >
                                                    {{
                                                        enRupture(option)
                                                            ? 'Rupture de stock'
                                                            : `Disponible : ${disponibleAuSiteSource(option)}`
                                                    }}
                                                </span>
                                            </div>
                                        </template>
                                        <template #empty>
                                            <span
                                                class="text-sm text-muted-foreground"
                                                >Aucun produit trouvé.</span
                                            >
                                        </template>
                                    </Dropdown>
                                </div>
                                <p
                                    v-if="
                                        disponibleAuSiteSource(
                                            produitDeLaLigne(index),
                                        ) !== null
                                    "
                                    class="mt-1 text-xs"
                                    :class="
                                        ligne.quantite_demandee >
                                        (disponibleAuSiteSource(
                                            produitDeLaLigne(index),
                                        ) ?? 0)
                                            ? 'text-destructive'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    Stock disponible{{
                                        siteSourceNomActuel
                                            ? ` à ${siteSourceNomActuel}`
                                            : ''
                                    }}:
                                    {{
                                        disponibleAuSiteSource(
                                            produitDeLaLigne(index),
                                        )
                                    }}
                                </p>
                                <p
                                    v-if="erreurLigne(index)"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ erreurLigne(index) }}
                                </p>
                                <div class="mt-2.5 grid grid-cols-2 gap-2.5">
                                    <div data-champ="quantite">
                                        <p
                                            class="mb-1 text-[11px] font-medium text-muted-foreground"
                                        >
                                            Quantité<IndicateurObligatoire
                                                class="ml-0.5"
                                            />
                                        </p>
                                        <InputNumber
                                            required
                                            v-model="ligne.quantite_demandee"
                                            :min="1"
                                            :max="
                                                disponibleAuSiteSource(
                                                    produitDeLaLigne(index),
                                                ) ?? undefined
                                            "
                                            :use-grouping="false"
                                            class="w-full"
                                            input-class="w-full text-center"
                                        />
                                    </div>
                                </div>
                                <div class="mt-2.5 flex justify-end">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        class="h-8 w-8 text-destructive hover:text-destructive"
                                        :disabled="form.lignes.length <= 1"
                                        @click="supprimerLigne(index)"
                                    >
                                        <Trash2 class="h-4 w-4" />
                                    </Button>
                                </div>
                            </div>
                        </div>

                        <!-- Ajouter une ligne -->
                        <div class="mt-4">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                @click="ajouterLigne"
                            >
                                <Plus class="mr-2 h-4 w-4" />
                                Ajouter une ligne
                            </Button>
                        </div>
                    </div>

                    <!-- Spacer mobile pour sticky footer -->
                    <div class="h-20 sm:hidden" />

                    <!-- Footer desktop -->
                    <div class="hidden items-center justify-between sm:flex">
                        <Link href="/backoffice/logistique">
                            <Button type="button" variant="outline"
                                >Retour</Button
                            >
                        </Link>
                        <div class="flex items-center gap-3">
                            <p
                                v-if="manques.length"
                                class="text-xs text-muted-foreground"
                                data-testid="transfert-manques"
                            >
                                À compléter : {{ manques.join(', ') }}
                            </p>
                            <Button type="submit" :disabled="!canSubmit">
                                <Save class="mr-2 h-4 w-4" />
                                {{
                                    form.processing
                                        ? 'Enregistrement…'
                                        : isEditing
                                          ? 'Mettre à jour'
                                          : 'Créer le transfert'
                                }}
                            </Button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Mobile sticky footer -->
        <div
            class="fixed right-0 bottom-0 left-0 z-20 border-t border-border/60 bg-background/95 px-4 py-3 backdrop-blur-sm sm:hidden"
        >
            <p v-if="manques.length" class="mb-2 text-xs text-muted-foreground">
                À compléter : {{ manques.join(', ') }}
            </p>
            <Button class="w-full" :disabled="!canSubmit" @click="submit">
                <Save class="mr-2 h-4 w-4" />
                {{
                    form.processing
                        ? 'Enregistrement…'
                        : isEditing
                          ? 'Mettre à jour'
                          : 'Créer le transfert'
                }}
            </Button>
        </div>
    </AppLayout>
</template>
