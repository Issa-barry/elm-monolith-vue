<script setup lang="ts">
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useEffacerErreursALaSaisie } from '@/composables/useEffacerErreursALaSaisie';
import { useFlashToast } from '@/composables/useFlashToast';
import AppLayout from '@/layouts/AppLayout.vue';
import { ENTETE_CLE_OPERATION, useCleOperation } from '@/lib/cleOperation';
import { formatGNF } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Ban,
    CheckCircle2,
    FileText,
    Minus,
    PackageCheck,
    Pencil,
    Plus,
    Undo2,
} from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
// Importé sous ce nom : l'analyse HTML de SonarCloud prend <Select> pour un <select> natif sans id
// (le libellé est relié par input-id).
import ListeDeroulante from 'primevue/select';
import Textarea from 'primevue/textarea';
import { useToast } from 'primevue/usetoast';
import { computed, onMounted, ref, watch } from 'vue';

interface Ligne {
    id: string;
    libelle: string;
    reference: string | null;
    quantite: number;
    qte_retournee: number;
    retournable: number;
    numero_serie: string | null;
    repere: string | null;
    categorie_nom: string | null;
    valeur_unitaire: number | null;
    montant: number | null;
    disponible: number | null;
}
interface Retour {
    id: string;
    date: string;
    quantite: number;
    libelle: string | null;
    motif: string;
    montant: number | null;
    par: string | null;
}
interface Sortie {
    id: string;
    numero: string;
    statut: string;
    statut_label: string;
    etat_retour_label: string | null;
    date_intervention: string;
    date_remise: string | null;
    date_validation: string | null;
    site_nom: string;
    destination: string;
    destination_label: string;
    beneficiaire: string;
    proprietaire_nom: string | null;
    motif_label: string;
    observations: string | null;
    imputation_label: string | null;
    retenue_label: string | null;
    montant: number | null;
    montant_estime: number | null;
    montant_estime_partiel: boolean;
    montant_retourne: number | null;
    regle_validation: {
        role_label?: string;
        plafond?: number | null;
        plafond_illimite?: boolean;
    } | null;
    journal: {
        etape: string;
        par: string | null;
        le: string;
        motif?: string;
    }[];
    historique: {
        id: string;
        le: string;
        par: string | null;
        action: string;
        statut_avant: string | null;
        statut_apres: string | null;
        detail: string;
    }[];
    lignes: Ligne[];
    retours: Retour[];
    actions: {
        modifier: boolean;
        valider: boolean;
        motif_non_validable: string | null;
        remettre: boolean;
        annuler: boolean;
        retour: boolean;
    };
}

const props = defineProps<{ sortie: Sortie }>();

useFlashToast();
const toast = useToast();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Sorties de stock', href: '/backoffice/stock/sorties' },
    { title: props.sortie.numero, href: '#' },
];

const estRemise = computed(() => props.sortie.statut === 'remise');
const url = computed(() => `/backoffice/stock/sorties/${props.sortie.id}`);

function aujourdhui(): string {
    const d = new Date();
    const mois = String(d.getMonth() + 1).padStart(2, '0');
    const jour = String(d.getDate()).padStart(2, '0');
    return `${d.getFullYear()}-${mois}-${jour}`;
}

function refus(errors: Record<string, string>) {
    toast.add({
        severity: 'error',
        summary: 'Action refusée',
        detail: Object.values(errors)[0],
        group: 'top',
        life: 7000,
    });
}

// Ce qui manque pour envoyer une fenêtre (standards A14) : son bouton reste désactivé tant que la
// liste n'est pas vide, et la liste est affichée. Mêmes bornes que le serveur, qui recontrôle tout.
const MOTIF_MAX = 500;
function manquesMotif(motif: string, libelle: string): string[] {
    const saisi = motif.trim();
    if (!saisi) return [libelle];
    return [...saisi].length > MOTIF_MAX
        ? [`${libelle} (${MOTIF_MAX} caractères au plus)`]
        : [];
}
function manquesDate(date: string, libelle: string): string[] {
    return !date || date > aujourdhui()
        ? [`${libelle} (aujourd'hui au plus tard)`]
        : [];
}

// Clés d'idempotence (ADR 0069) : une par ouverture de fenêtre, la même pour un double clic ou un
// rejeu ; le serveur rend alors le résultat d'origine au lieu d'un refus.
const cleValider = useCleOperation();
const cleRemettre = useCleOperation();
const cleAnnuler = useCleOperation();

// ── Valider ─────────────────────────────────────────────────────────────────
const validerOuvert = ref(false);
watch(validerOuvert, (ouvert) => ouvert && cleValider.reinitialiser());
const validationEnCours = ref(false);
function valider() {
    validationEnCours.value = true;
    router.patch(
        `${url.value}/valider`,
        {},
        {
            headers: {
                [ENTETE_CLE_OPERATION]: cleValider.pour({ valider: url.value }),
            },
            preserveScroll: true,
            onSuccess: () => (validerOuvert.value = false),
            onError: (errors) => {
                validerOuvert.value = false;
                refus(errors);
            },
            onFinish: () => (validationEnCours.value = false),
        },
    );
}

// ── Remettre ────────────────────────────────────────────────────────────────
const remettreOuvert = ref(false);
watch(remettreOuvert, (ouvert) => ouvert && cleRemettre.reinitialiser());
const remettreForm = useForm({ date_remise: aujourdhui() });
useEffacerErreursALaSaisie(remettreForm);
// La remise n'est jamais datée d'avant le jour de la validation (le serveur le refuse aussi).
function enClair(date: string): string {
    return date.split('-').reverse().join('/');
}
const remettreACompleter = computed(() => {
    const { date_remise } = remettreForm;
    const validee = props.sortie.date_validation;
    if (date_remise && validee && date_remise < validee) {
        return [
            `date de remise (pas avant la validation du ${enClair(validee)})`,
        ];
    }

    return manquesDate(date_remise, 'date de remise');
});
function remettre() {
    remettreForm.patch(`${url.value}/remettre`, {
        headers: {
            [ENTETE_CLE_OPERATION]: cleRemettre.pour(remettreForm.data()),
        },
        preserveScroll: true,
        onSuccess: () => (remettreOuvert.value = false),
        onError: (errors) => {
            if (!errors.date_remise) {
                remettreOuvert.value = false;
                refus(errors);
            }
        },
    });
}

// ── Annuler ─────────────────────────────────────────────────────────────────
const annulerOuvert = ref(false);
watch(annulerOuvert, (ouvert) => ouvert && cleAnnuler.reinitialiser());
const annulerForm = useForm({ motif: '' });
useEffacerErreursALaSaisie(annulerForm);
const annulerACompleter = computed(() =>
    manquesMotif(annulerForm.motif, 'motif d’annulation'),
);
function annuler() {
    annulerForm.patch(`${url.value}/annuler`, {
        headers: {
            [ENTETE_CLE_OPERATION]: cleAnnuler.pour(annulerForm.data()),
        },
        preserveScroll: true,
        onSuccess: () => {
            annulerOuvert.value = false;
            annulerForm.reset();
        },
        onError: (errors) => {
            if (!errors.motif) {
                annulerOuvert.value = false;
                refus(errors);
            }
        },
    });
}

// ── Retour ──────────────────────────────────────────────────────────────────
const lignesRetournables = computed(() =>
    props.sortie.lignes
        .filter((l) => l.retournable > 0)
        .map((l) => ({
            value: l.id,
            label: `${l.libelle} (${l.retournable} retournable${l.retournable > 1 ? 's' : ''})`,
        })),
);
const retourOuvert = ref(false);
const retourForm = useForm({
    ligne_id: null as string | null,
    quantite: 1,
    date: aujourdhui(),
    motif: '',
});
useEffacerErreursALaSaisie(retourForm);
// Une seule pièce retournable : elle est affichée telle quelle, sans liste à ouvrir.
const uneSeulePieceRetournable = computed(
    () => lignesRetournables.value.length === 1,
);
const ligneRetour = computed(
    () => props.sortie.lignes.find((l) => l.id === retourForm.ligne_id) ?? null,
);
const quantiteRetournable = computed(
    () => ligneRetour.value?.retournable ?? null,
);
const quantiteRetourDepasse = computed(
    () =>
        quantiteRetournable.value !== null &&
        Number(retourForm.quantite) > quantiteRetournable.value,
);
function pieces(nombre: number): string {
    return `${nombre} pièce${nombre > 1 ? 's' : ''}`;
}
// Boutons − et + : jamais en dessous de 1 ni au-delà de l'encore retournable (le serveur recontrôle).
function changerQuantiteRetour(pas: number) {
    const actuelle = Number.isInteger(retourForm.quantite)
        ? retourForm.quantite
        : 1;
    const maximum = quantiteRetournable.value ?? actuelle;
    retourForm.quantite = Math.min(Math.max(actuelle + pas, 1), maximum);
}
const retourACompleter = computed<string[]>(() => {
    const manques: string[] = [];
    const { ligne_id, quantite, date, motif } = retourForm;
    if (!ligne_id) manques.push('pièce');
    if (!Number.isInteger(quantite) || quantite < 1)
        manques.push('quantité (au moins 1)');
    else if (
        quantiteRetournable.value !== null &&
        quantite > quantiteRetournable.value
    )
        manques.push(`quantité (${quantiteRetournable.value} au plus)`);

    return [
        ...manques,
        ...manquesDate(date, 'date'),
        ...manquesMotif(motif, 'motif'),
    ];
});
// Clé d'idempotence du retour (ADR 0069) : un double clic renvoie la même, le serveur n'enregistre
// qu'un retour ; une nouvelle fenêtre ou une saisie changée donne une nouvelle clé.
const cleRetour = useCleOperation();
function ouvrirRetour() {
    cleRetour.reinitialiser();
    retourForm.reset();
    retourForm.clearErrors();
    if (lignesRetournables.value.length === 1) {
        retourForm.ligne_id = lignesRetournables.value[0].value;
    }
    retourOuvert.value = true;
}
function enregistrerRetour() {
    retourForm.post(`${url.value}/retours`, {
        headers: { [ENTETE_CLE_OPERATION]: cleRetour.pour(retourForm.data()) },
        preserveScroll: true,
        onSuccess: () => (retourOuvert.value = false),
        onError: (errors) => {
            const champs = ['ligne_id', 'quantite', 'date', 'motif'];
            if (!Object.keys(errors).some((cle) => champs.includes(cle))) {
                retourOuvert.value = false;
                refus(errors);
            }
        },
    });
}

// « Demandée → Validée », ou le seul statut quand l'étape ne le change pas.
function statutEvenement(e: Sortie['historique'][number]): string {
    return e.statut_avant && e.statut_avant !== e.statut_apres
        ? `${e.statut_avant} → ${e.statut_apres}`
        : (e.statut_apres ?? '');
}

// Action choisie dans le menu de la liste (« ?action=valider »…) : ouverte si elle est permise.
onMounted(() => {
    const action = new URLSearchParams(window.location.search).get('action');
    const actions = props.sortie.actions;
    if (action === 'valider' && actions.valider) validerOuvert.value = true;
    if (action === 'remettre' && actions.remettre) remettreOuvert.value = true;
    if (action === 'annuler' && actions.annuler) annulerOuvert.value = true;
    if (action === 'retour' && actions.retour) ouvrirRetour();
});

function montant(valeur: number | null): string {
    return valeur === null ? '—' : formatGNF(valeur);
}
</script>

<template>
    <Head
        ><title>Sortie {{ sortie.numero }}</title></Head
    >

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <div class="mx-auto flex max-w-6xl flex-col gap-6 p-4 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex items-start gap-3">
                    <Link
                        href="/backoffice/stock/sorties"
                        class="mt-1 inline-flex h-8 w-8 items-center justify-center rounded-full bg-muted text-muted-foreground"
                        aria-label="Retour à la liste"
                    >
                        <ArrowLeft class="h-4 w-4" />
                    </Link>
                    <div>
                        <h1
                            class="flex flex-wrap items-center gap-3 text-2xl font-semibold tracking-tight"
                        >
                            {{ sortie.numero }}
                            <StatusDot
                                :status="sortie.statut"
                                :label="sortie.statut_label"
                            />
                            <span
                                v-if="sortie.etat_retour_label"
                                class="text-sm font-normal text-muted-foreground"
                                data-testid="sortie-etat-retour"
                                >{{ sortie.etat_retour_label }}</span
                            >
                        </h1>
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{ sortie.destination_label }} ·
                            {{ sortie.beneficiaire }} · intervention du
                            {{ sortie.date_intervention }}
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a
                        :href="`${url}/pdf?preview=1`"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <Button variant="outline"
                            ><FileText class="mr-2 h-4 w-4" />Bon PDF</Button
                        >
                    </a>
                    <Link v-if="sortie.actions.modifier" :href="`${url}/edit`">
                        <Button variant="outline"
                            ><Pencil class="mr-2 h-4 w-4" />Modifier</Button
                        >
                    </Link>
                    <Button
                        v-if="sortie.actions.annuler"
                        variant="outline"
                        class="text-destructive hover:text-destructive"
                        data-testid="action-annuler"
                        @click="annulerOuvert = true"
                        ><Ban class="mr-2 h-4 w-4" />Annuler</Button
                    >
                    <Button
                        v-if="sortie.actions.retour"
                        variant="outline"
                        data-testid="action-retour"
                        @click="ouvrirRetour"
                        ><Undo2 class="mr-2 h-4 w-4" />Enregistrer un
                        retour</Button
                    >
                    <Button
                        v-if="sortie.actions.valider"
                        data-testid="action-valider"
                        @click="validerOuvert = true"
                        ><CheckCircle2 class="mr-2 h-4 w-4" />Valider</Button
                    >
                    <Button
                        v-if="sortie.actions.remettre"
                        data-testid="action-remettre"
                        @click="remettreOuvert = true"
                        ><PackageCheck class="mr-2 h-4 w-4" />Remettre</Button
                    >
                </div>
            </div>

            <p
                v-if="
                    sortie.statut === 'demandee' &&
                    sortie.actions.motif_non_validable
                "
                class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-300"
                data-testid="motif-non-validable"
            >
                {{ sortie.actions.motif_non_validable }}
            </p>

            <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                <dl class="grid gap-x-6 gap-y-4 text-sm sm:grid-cols-3">
                    <div>
                        <dt class="text-muted-foreground">Site de sortie</dt>
                        <dd class="font-medium">{{ sortie.site_nom }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Bénéficiaire</dt>
                        <dd class="font-medium">{{ sortie.beneficiaire }}</dd>
                        <dd
                            v-if="sortie.proprietaire_nom"
                            class="text-muted-foreground"
                        >
                            Propriétaire : {{ sortie.proprietaire_nom }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Motif</dt>
                        <dd class="font-medium">{{ sortie.motif_label }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            {{ estRemise ? 'Valeur remise' : 'Valeur estimée' }}
                        </dt>
                        <dd class="font-medium tabular-nums">
                            <template v-if="estRemise">{{
                                montant(sortie.montant)
                            }}</template>
                            <template v-else
                                >{{ montant(sortie.montant_estime) }}
                                <span
                                    v-if="sortie.montant_estime_partiel"
                                    class="text-xs font-normal text-muted-foreground"
                                    >(partielle : produit sans valeur
                                    connue)</span
                                ></template
                            >
                        </dd>
                        <dd
                            v-if="estRemise && sortie.montant_retourne !== null"
                            class="text-muted-foreground tabular-nums"
                            data-testid="sortie-valeur-retours"
                        >
                            Retournée : {{ montant(sortie.montant_retourne) }} ·
                            net après retours :
                            {{
                                montant(
                                    (sortie.montant ?? 0) -
                                        sortie.montant_retourne,
                                )
                            }}
                        </dd>
                    </div>
                    <div v-if="sortie.imputation_label">
                        <dt class="text-muted-foreground">Imputation</dt>
                        <dd class="font-medium">
                            {{ sortie.imputation_label }}
                        </dd>
                    </div>
                    <div v-if="sortie.retenue_label">
                        <dt class="text-muted-foreground">Retenue</dt>
                        <dd class="font-medium" data-testid="sortie-retenue">
                            {{ sortie.retenue_label }}
                        </dd>
                    </div>
                    <div v-if="sortie.date_remise">
                        <dt class="text-muted-foreground">Date de remise</dt>
                        <dd class="font-medium">{{ sortie.date_remise }}</dd>
                    </div>
                    <div v-if="sortie.observations" class="sm:col-span-3">
                        <dt class="text-muted-foreground">Observations</dt>
                        <dd>{{ sortie.observations }}</dd>
                    </div>
                </dl>
                <ul
                    class="mt-5 flex flex-wrap gap-x-6 gap-y-1 border-t pt-4 text-xs text-muted-foreground"
                    data-testid="journal-sortie"
                >
                    <li v-for="etape in sortie.journal" :key="etape.etape">
                        <span class="font-medium text-foreground">{{
                            etape.etape
                        }}</span>
                        le {{ etape.le }}
                        <template v-if="etape.par"
                            >par {{ etape.par }}</template
                        >
                        <template v-if="etape.motif">
                            — {{ etape.motif }}</template
                        >
                        <template
                            v-if="
                                etape.etape === 'Validée' &&
                                sortie.regle_validation
                            "
                        >
                            ({{ sortie.regle_validation.role_label }},
                            {{
                                sortie.regle_validation.plafond_illimite
                                    ? 'sans limite'
                                    : `plafond ${formatGNF(sortie.regle_validation.plafond ?? 0)}`
                            }})</template
                        >
                    </li>
                </ul>
            </div>

            <div class="overflow-x-auto rounded-xl border bg-card shadow-sm">
                <table class="w-full min-w-[720px] text-sm">
                    <thead
                        class="border-b bg-muted/40 text-left text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-2 font-medium">Pièce</th>
                            <th class="px-4 py-2 text-right font-medium">
                                Quantité
                            </th>
                            <th
                                v-if="!estRemise && sortie.statut !== 'annulee'"
                                class="px-4 py-2 text-right font-medium"
                            >
                                Disponible au site
                            </th>
                            <th
                                v-if="estRemise"
                                class="px-4 py-2 text-right font-medium"
                            >
                                Retournée
                            </th>
                            <th
                                v-if="estRemise"
                                class="px-4 py-2 text-right font-medium"
                            >
                                Valeur unitaire
                            </th>
                            <th
                                v-if="estRemise"
                                class="px-4 py-2 text-right font-medium"
                            >
                                Montant
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="ligne in sortie.lignes" :key="ligne.id">
                            <td class="px-4 py-2">
                                <div class="font-medium">
                                    {{ ligne.libelle }}
                                </div>
                                <div class="text-xs text-muted-foreground">
                                    <template v-if="ligne.reference"
                                        >Réf. {{ ligne.reference }}</template
                                    >
                                    <template v-if="ligne.numero_serie">
                                        · N° de série
                                        {{ ligne.numero_serie }}</template
                                    >
                                    <template v-if="ligne.repere">
                                        · Repère {{ ligne.repere }}</template
                                    >
                                    <template v-if="ligne.categorie_nom">
                                        · {{ ligne.categorie_nom }}</template
                                    >
                                </div>
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ ligne.quantite }}
                            </td>
                            <td
                                v-if="!estRemise && sortie.statut !== 'annulee'"
                                class="px-4 py-2 text-right tabular-nums"
                                :class="{
                                    'text-amber-600 dark:text-amber-400':
                                        sortie.statut === 'demandee' &&
                                        (ligne.disponible ?? 0) <
                                            ligne.quantite,
                                }"
                            >
                                {{ ligne.disponible }}
                            </td>
                            <td
                                v-if="estRemise"
                                class="px-4 py-2 text-right tabular-nums"
                            >
                                {{ ligne.qte_retournee }}
                            </td>
                            <td
                                v-if="estRemise"
                                class="px-4 py-2 text-right tabular-nums"
                            >
                                {{ montant(ligne.valeur_unitaire) }}
                            </td>
                            <td
                                v-if="estRemise"
                                class="px-4 py-2 text-right tabular-nums"
                            >
                                {{ montant(ligne.montant) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                v-if="sortie.retours.length > 0"
                class="overflow-x-auto rounded-xl border bg-card shadow-sm"
            >
                <h2 class="border-b px-4 py-3 text-sm font-semibold">
                    Retours
                </h2>
                <table class="w-full min-w-[640px] text-sm">
                    <caption class="sr-only">
                        Retours enregistrés sur cette sortie
                    </caption>
                    <thead class="sr-only">
                        <tr>
                            <th scope="col">Date</th>
                            <th scope="col">Pièce</th>
                            <th scope="col">Quantité</th>
                            <th scope="col">Motif</th>
                            <th scope="col">Valeur</th>
                            <th scope="col">Enregistré par</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="retour in sortie.retours" :key="retour.id">
                            <td class="px-4 py-2">{{ retour.date }}</td>
                            <td class="px-4 py-2">{{ retour.libelle }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ retour.quantite }}
                            </td>
                            <td class="px-4 py-2 text-muted-foreground">
                                {{ retour.motif }}
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ montant(retour.montant) }}
                            </td>
                            <td class="px-4 py-2 text-xs text-muted-foreground">
                                {{ retour.par }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <section
                class="overflow-x-auto rounded-xl border bg-card shadow-sm"
                data-testid="historique-sortie"
            >
                <h2 class="border-b px-4 py-3 text-sm font-semibold">
                    Historique
                </h2>
                <table class="w-full min-w-[720px] text-sm">
                    <thead
                        class="border-b bg-muted/40 text-left text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-2 font-medium">Date et heure</th>
                            <th class="px-4 py-2 font-medium">Utilisateur</th>
                            <th class="px-4 py-2 font-medium">Action</th>
                            <th class="px-4 py-2 font-medium">Statut</th>
                            <th class="px-4 py-2 font-medium">Détail</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="evenement in sortie.historique"
                            :key="evenement.id"
                            class="align-top"
                        >
                            <td
                                class="px-4 py-2 whitespace-nowrap tabular-nums"
                            >
                                {{ evenement.le }}
                            </td>
                            <td class="px-4 py-2">
                                {{ evenement.par ?? '—' }}
                            </td>
                            <td class="px-4 py-2 font-medium">
                                {{ evenement.action }}
                            </td>
                            <td
                                class="px-4 py-2 text-xs whitespace-nowrap text-muted-foreground"
                            >
                                {{ statutEvenement(evenement) }}
                            </td>
                            <td class="px-4 py-2 text-muted-foreground">
                                {{ evenement.detail }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>

        <Dialog
            v-model:visible="validerOuvert"
            modal
            header="Valider la sortie"
            :closable="!validationEnCours"
            :style="{ width: '460px', maxWidth: '95vw' }"
        >
            <p class="text-sm text-muted-foreground">
                Les quantités seront réservées au site
                {{ sortie.site_nom }} jusqu’à la remise ou l’annulation.
            </p>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="validationEnCours"
                    @click="validerOuvert = false"
                    >Fermer</Button
                >
                <Button :disabled="validationEnCours" @click="valider">
                    <span
                        v-if="validationEnCours"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Valider
                </Button>
            </template>
        </Dialog>

        <Dialog
            v-model:visible="remettreOuvert"
            modal
            header="Remettre les pièces"
            :closable="!remettreForm.processing"
            :style="{ width: '460px', maxWidth: '95vw' }"
        >
            <p class="mb-4 text-sm text-muted-foreground">
                Le stock du site sera diminué des quantités de la sortie, au
                coût moyen du moment.
            </p>
            <Label for="date-remise" class="mb-1.5 text-sm" required
                >Date de remise</Label
            >
            <input
                id="date-remise"
                required
                v-model="remettreForm.date_remise"
                type="date"
                :min="sortie.date_validation ?? undefined"
                :max="aujourdhui()"
                class="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
            />
            <p
                v-if="remettreForm.errors.date_remise"
                class="mt-1 text-xs text-destructive"
            >
                {{ remettreForm.errors.date_remise }}
            </p>
            <p
                v-if="remettreACompleter.length > 0"
                class="mt-4 text-right text-xs text-muted-foreground"
                data-testid="remettre-a-completer"
            >
                À compléter : {{ remettreACompleter.join(', ') }}.
            </p>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="remettreForm.processing"
                    @click="remettreOuvert = false"
                    >Fermer</Button
                >
                <Button
                    :disabled="
                        remettreForm.processing || remettreACompleter.length > 0
                    "
                    @click="remettre"
                >
                    <span
                        v-if="remettreForm.processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Remettre
                </Button>
            </template>
        </Dialog>

        <Dialog
            v-model:visible="annulerOuvert"
            modal
            header="Annuler la sortie"
            :closable="!annulerForm.processing"
            :style="{ width: '480px', maxWidth: '95vw' }"
        >
            <Label for="motif-annulation" class="mb-1.5 text-sm" required
                >Motif d’annulation</Label
            >
            <Textarea
                id="motif-annulation"
                required
                v-model="annulerForm.motif"
                rows="3"
                class="w-full"
                :invalid="!!annulerForm.errors.motif"
            />
            <p
                v-if="annulerForm.errors.motif"
                class="mt-1 text-xs text-destructive"
            >
                {{ annulerForm.errors.motif }}
            </p>
            <p
                v-if="annulerACompleter.length > 0"
                class="mt-4 text-right text-xs text-muted-foreground"
                data-testid="annuler-a-completer"
            >
                À compléter : {{ annulerACompleter.join(', ') }}.
            </p>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="annulerForm.processing"
                    @click="annulerOuvert = false"
                    >Fermer</Button
                >
                <Button
                    variant="destructive"
                    :disabled="
                        annulerForm.processing || annulerACompleter.length > 0
                    "
                    @click="annuler"
                >
                    <span
                        v-if="annulerForm.processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Annuler la sortie
                </Button>
            </template>
        </Dialog>

        <Dialog
            v-model:visible="retourOuvert"
            modal
            header="Enregistrer un retour"
            :closable="!retourForm.processing"
            :style="{ width: '520px', maxWidth: '95vw' }"
        >
            <p class="mb-4 text-sm text-muted-foreground">
                La pièce revient dans le stock de
                <span class="font-medium text-foreground">{{
                    sortie.site_nom
                }}</span
                >, à la valeur de sa sortie.
            </p>
            <div class="space-y-4">
                <div v-if="uneSeulePieceRetournable && ligneRetour">
                    <p class="mb-1.5 text-sm font-medium">Pièce</p>
                    <p class="text-sm" data-testid="retour-piece">
                        {{ ligneRetour.libelle }}
                    </p>
                </div>
                <div v-else>
                    <Label for="retour-ligne" class="mb-1.5 text-sm" required
                        >Pièce</Label
                    >
                    <ListeDeroulante
                        v-model="retourForm.ligne_id"
                        input-id="retour-ligne"
                        :options="lignesRetournables"
                        option-label="label"
                        option-value="value"
                        placeholder="Choisir la pièce"
                        class="w-full"
                        :invalid="!!retourForm.errors.ligne_id"
                        :pt="{ label: { 'aria-required': 'true' } }"
                    />
                    <p
                        v-if="retourForm.errors.ligne_id"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ retourForm.errors.ligne_id }}
                    </p>
                </div>
                <dl
                    v-if="ligneRetour"
                    class="grid grid-cols-3 gap-3 rounded-md border bg-muted/40 p-3 text-sm"
                    data-testid="retour-recapitulatif"
                >
                    <div>
                        <dt class="text-xs text-muted-foreground">Remise</dt>
                        <dd class="font-medium">
                            {{ pieces(ligneRetour.quantite) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">
                            Déjà retournée
                        </dt>
                        <dd class="font-medium">
                            {{ pieces(ligneRetour.qte_retournee) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">
                            Encore retournable
                        </dt>
                        <dd class="text-base font-semibold">
                            {{ pieces(ligneRetour.retournable) }}
                        </dd>
                    </div>
                </dl>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <Label
                            for="retour-quantite"
                            class="mb-1.5 text-sm"
                            required
                            >Quantité retournée</Label
                        >
                        <div class="flex items-center gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                aria-label="Une pièce de moins"
                                data-testid="retour-moins"
                                :disabled="
                                    !Number.isInteger(retourForm.quantite) ||
                                    retourForm.quantite <= 1
                                "
                                @click="changerQuantiteRetour(-1)"
                                ><Minus class="h-4 w-4"
                            /></Button>
                            <input
                                id="retour-quantite"
                                required
                                v-model.number="retourForm.quantite"
                                type="number"
                                min="1"
                                :max="quantiteRetournable ?? undefined"
                                step="1"
                                class="h-10 w-16 rounded-md border border-input bg-background px-2 text-center text-sm"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                aria-label="Une pièce de plus"
                                data-testid="retour-plus"
                                :disabled="
                                    quantiteRetournable === null ||
                                    Number(retourForm.quantite) >=
                                        quantiteRetournable
                                "
                                @click="changerQuantiteRetour(1)"
                                ><Plus class="h-4 w-4"
                            /></Button>
                        </div>
                        <p
                            v-if="quantiteRetournable !== null"
                            class="mt-1 text-xs"
                            :class="
                                quantiteRetourDepasse
                                    ? 'text-destructive'
                                    : 'text-muted-foreground'
                            "
                            data-testid="retour-maximum"
                        >
                            Maximum autorisé :
                            {{ pieces(quantiteRetournable) }}.
                        </p>
                        <p
                            v-if="retourForm.errors.quantite"
                            class="mt-1 text-xs text-destructive"
                        >
                            {{ retourForm.errors.quantite }}
                        </p>
                    </div>
                    <div>
                        <Label for="retour-date" class="mb-1.5 text-sm" required
                            >Date du retour</Label
                        >
                        <input
                            id="retour-date"
                            required
                            v-model="retourForm.date"
                            type="date"
                            :max="aujourdhui()"
                            class="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                        />
                        <p
                            v-if="retourForm.errors.date"
                            class="mt-1 text-xs text-destructive"
                        >
                            {{ retourForm.errors.date }}
                        </p>
                    </div>
                </div>
                <div>
                    <Label for="retour-motif" class="mb-1.5 text-sm" required
                        >Motif du retour</Label
                    >
                    <Textarea
                        id="retour-motif"
                        required
                        v-model="retourForm.motif"
                        placeholder="Expliquez pourquoi cette pièce est retournée…"
                        rows="2"
                        class="w-full"
                        :invalid="!!retourForm.errors.motif"
                    />
                    <p
                        v-if="retourForm.errors.motif"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ retourForm.errors.motif }}
                    </p>
                </div>
            </div>
            <p
                v-if="retourACompleter.length > 0"
                class="mt-4 text-right text-xs text-muted-foreground"
                data-testid="retour-a-completer"
            >
                À compléter : {{ retourACompleter.join(', ') }}.
            </p>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="retourForm.processing"
                    @click="retourOuvert = false"
                    >Fermer</Button
                >
                <Button
                    :disabled="
                        retourForm.processing || retourACompleter.length > 0
                    "
                    @click="enregistrerRetour"
                >
                    <span
                        v-if="retourForm.processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Enregistrer le retour
                </Button>
            </template>
        </Dialog>
    </AppLayout>
</template>
