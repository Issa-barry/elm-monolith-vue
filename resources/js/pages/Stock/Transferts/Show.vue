<script setup lang="ts">
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useFlashToast } from '@/composables/useFlashToast';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Ban,
    CheckCircle2,
    FileText,
    PackageCheck,
    PackageX,
    Pencil,
    Truck,
} from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import { useToast } from 'primevue/usetoast';
import { computed, ref } from 'vue';

interface Ligne {
    id: string;
    libelle: string;
    reference: string | null;
    qte_demandee: number;
    qte_validee: number | null;
    qte_expediee: number | null;
    qte_recue: number | null;
    motif_ecart: string | null;
    disponible: number | null;
}
interface Transfert {
    id: string;
    numero: string;
    statut: string;
    statut_label: string;
    cree_le: string;
    date_expedition: string | null;
    date_reception: string | null;
    jours_en_transit: number | null;
    site_source_nom: string | null;
    site_destination_nom: string | null;
    observations: string | null;
    motif_reliquat: string | null;
    journal: {
        etape: string;
        par: string | null;
        le: string;
        motif: string | null;
    }[];
    lignes: Ligne[];
    actions: {
        modifier: boolean;
        valider: boolean;
        expedier: boolean;
        receptionner: boolean;
        cloturer: boolean;
        annuler: boolean;
    };
}

const props = defineProps<{ transfert: Transfert }>();

useFlashToast();
const toast = useToast();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Transferts de stock', href: '/backoffice/stock/transferts' },
    { title: props.transfert.numero, href: '#' },
];

const url = computed(
    () => `/backoffice/stock/transferts/${props.transfert.id}`,
);
const enCours = computed(() =>
    ['demande', 'valide'].includes(props.transfert.statut),
);
const lignesExpediees = computed(() =>
    props.transfert.lignes.filter((l) => (l.qte_expediee ?? 0) > 0),
);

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

/** Erreur d'un champ de la fenêtre, sinon refus général affiché en notification. */
function gererErreurs(
    errors: Record<string, string>,
    champs: (cle: string) => boolean,
    fermer: () => void,
) {
    if (!Object.keys(errors).some(champs)) {
        fermer();
        refus(errors);
    }
}

// ── Valider ─────────────────────────────────────────────────────────────────
const validerOuvert = ref(false);
const validationEnCours = ref(false);
function valider() {
    validationEnCours.value = true;
    router.patch(
        `${url.value}/valider`,
        {},
        {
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

// ── Expédier ────────────────────────────────────────────────────────────────
const expedierOuvert = ref(false);
const expedierForm = useForm({
    date_expedition: aujourdhui(),
    quantites: {} as Record<string, number | null>,
    motif_reliquat: '',
});
const reliquat = computed(() =>
    props.transfert.lignes.some(
        (l) => (expedierForm.quantites[l.id] ?? 0) < (l.qte_validee ?? 0),
    ),
);
function ouvrirExpedition() {
    expedierForm.clearErrors();
    expedierForm.date_expedition = aujourdhui();
    expedierForm.motif_reliquat = '';
    expedierForm.quantites = Object.fromEntries(
        props.transfert.lignes.map((l) => [l.id, l.qte_validee ?? 0]),
    );
    expedierOuvert.value = true;
}
function expedier() {
    expedierForm.patch(`${url.value}/expedier`, {
        preserveScroll: true,
        onSuccess: () => (expedierOuvert.value = false),
        onError: (errors) =>
            gererErreurs(
                errors,
                (cle) =>
                    cle.startsWith('quantites') ||
                    ['date_expedition', 'motif_reliquat'].includes(cle),
                () => (expedierOuvert.value = false),
            ),
    });
}

// ── Réceptionner ────────────────────────────────────────────────────────────
const receptionOuverte = ref(false);
const receptionForm = useForm({
    date_reception: aujourdhui(),
    quantites: {} as Record<string, number | null>,
    motifs: {} as Record<string, string>,
});
function ecart(ligne: Ligne): boolean {
    return (receptionForm.quantites[ligne.id] ?? 0) < (ligne.qte_expediee ?? 0);
}
function ouvrirReception() {
    receptionForm.clearErrors();
    receptionForm.date_reception = aujourdhui();
    receptionForm.quantites = Object.fromEntries(
        lignesExpediees.value.map((l) => [l.id, l.qte_expediee ?? 0]),
    );
    receptionForm.motifs = Object.fromEntries(
        lignesExpediees.value.map((l) => [l.id, '']),
    );
    receptionOuverte.value = true;
}
function receptionner() {
    receptionForm.patch(`${url.value}/receptionner`, {
        preserveScroll: true,
        onSuccess: () => (receptionOuverte.value = false),
        onError: (errors) =>
            gererErreurs(
                errors,
                (cle) =>
                    cle.startsWith('quantites') ||
                    cle.startsWith('motifs') ||
                    cle === 'date_reception',
                () => (receptionOuverte.value = false),
            ),
    });
}
function erreur(
    form: { errors: Record<string, string | undefined> },
    cle: string,
): string | undefined {
    return form.errors[cle];
}

// ── Clore non reçu ──────────────────────────────────────────────────────────
const cloturerOuvert = ref(false);
const cloturerForm = useForm({ motif: '' });
function cloturer() {
    cloturerForm.patch(`${url.value}/cloturer`, {
        preserveScroll: true,
        onSuccess: () => {
            cloturerOuvert.value = false;
            cloturerForm.reset();
        },
        onError: (errors) =>
            gererErreurs(
                errors,
                (cle) => cle === 'motif',
                () => (cloturerOuvert.value = false),
            ),
    });
}

// ── Annuler ─────────────────────────────────────────────────────────────────
const annulerOuvert = ref(false);
const annulerForm = useForm({ motif: '' });
function annuler() {
    annulerForm.patch(`${url.value}/annuler`, {
        preserveScroll: true,
        onSuccess: () => {
            annulerOuvert.value = false;
            annulerForm.reset();
        },
        onError: (errors) =>
            gererErreurs(
                errors,
                (cle) => cle === 'motif',
                () => (annulerOuvert.value = false),
            ),
    });
}

function quantite(valeur: number | null): string {
    return valeur === null ? '—' : String(valeur);
}
</script>

<template>
    <Head
        ><title>Transfert {{ transfert.numero }}</title></Head
    >

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <div class="mx-auto flex max-w-6xl flex-col gap-6 p-4 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex items-start gap-3">
                    <Link
                        href="/backoffice/stock/transferts"
                        class="mt-1 inline-flex h-8 w-8 items-center justify-center rounded-full bg-muted text-muted-foreground"
                        aria-label="Retour à la liste"
                    >
                        <ArrowLeft class="h-4 w-4" />
                    </Link>
                    <div>
                        <h1
                            class="flex flex-wrap items-center gap-3 text-2xl font-semibold tracking-tight"
                        >
                            {{ transfert.numero }}
                            <StatusDot
                                :status="transfert.statut"
                                :label="transfert.statut_label"
                            />
                        </h1>
                        <p class="mt-1 text-sm text-muted-foreground">
                            De {{ transfert.site_source_nom }} vers
                            {{ transfert.site_destination_nom }} · demandé le
                            {{ transfert.cree_le }}
                            <template
                                v-if="transfert.jours_en_transit !== null"
                            >
                                · en transit depuis
                                {{ transfert.jours_en_transit }} jour{{
                                    transfert.jours_en_transit > 1 ? 's' : ''
                                }}</template
                            >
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
                    <Link
                        v-if="transfert.actions.modifier"
                        :href="`${url}/edit`"
                    >
                        <Button variant="outline"
                            ><Pencil class="mr-2 h-4 w-4" />Modifier</Button
                        >
                    </Link>
                    <Button
                        v-if="transfert.actions.annuler"
                        variant="outline"
                        class="text-destructive hover:text-destructive"
                        data-testid="action-annuler"
                        @click="annulerOuvert = true"
                        ><Ban class="mr-2 h-4 w-4" />Annuler</Button
                    >
                    <Button
                        v-if="transfert.actions.cloturer"
                        variant="outline"
                        data-testid="action-cloturer"
                        @click="cloturerOuvert = true"
                        ><PackageX class="mr-2 h-4 w-4" />Clore non reçu</Button
                    >
                    <Button
                        v-if="transfert.actions.valider"
                        data-testid="action-valider"
                        @click="validerOuvert = true"
                        ><CheckCircle2 class="mr-2 h-4 w-4" />Valider</Button
                    >
                    <Button
                        v-if="transfert.actions.expedier"
                        data-testid="action-expedier"
                        @click="ouvrirExpedition"
                        ><Truck class="mr-2 h-4 w-4" />Expédier</Button
                    >
                    <Button
                        v-if="transfert.actions.receptionner"
                        data-testid="action-receptionner"
                        @click="ouvrirReception"
                        ><PackageCheck
                            class="mr-2 h-4 w-4"
                        />Réceptionner</Button
                    >
                </div>
            </div>

            <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-6">
                <dl class="grid gap-x-6 gap-y-4 text-sm sm:grid-cols-4">
                    <div>
                        <dt class="text-muted-foreground">Site de départ</dt>
                        <dd class="font-medium">
                            {{ transfert.site_source_nom }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Site destinataire</dt>
                        <dd class="font-medium">
                            {{ transfert.site_destination_nom }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Expédition</dt>
                        <dd class="font-medium">
                            {{ transfert.date_expedition ?? '—' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Réception</dt>
                        <dd class="font-medium">
                            {{ transfert.date_reception ?? '—' }}
                        </dd>
                    </div>
                    <div v-if="transfert.observations" class="sm:col-span-4">
                        <dt class="text-muted-foreground">Observations</dt>
                        <dd>{{ transfert.observations }}</dd>
                    </div>
                </dl>
                <ul
                    class="mt-5 flex flex-wrap gap-x-6 gap-y-1 border-t pt-4 text-xs text-muted-foreground"
                    data-testid="journal-transfert"
                >
                    <li v-for="etape in transfert.journal" :key="etape.etape">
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
                    </li>
                </ul>
            </div>

            <div class="overflow-x-auto rounded-xl border bg-card shadow-sm">
                <table class="w-full min-w-[720px] text-sm">
                    <thead
                        class="border-b bg-muted/40 text-left text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-2 font-medium">Produit</th>
                            <th class="px-4 py-2 text-right font-medium">
                                Demandée
                            </th>
                            <th
                                v-if="enCours"
                                class="px-4 py-2 text-right font-medium"
                            >
                                Disponible au départ
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                Expédiée
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                Reçue
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="ligne in transfert.lignes" :key="ligne.id">
                            <td class="px-4 py-2">
                                <div class="font-medium">
                                    {{ ligne.libelle }}
                                </div>
                                <div
                                    v-if="ligne.reference || ligne.motif_ecart"
                                    class="text-xs text-muted-foreground"
                                >
                                    <template v-if="ligne.reference"
                                        >Réf. {{ ligne.reference }}</template
                                    >
                                    <span
                                        v-if="ligne.motif_ecart"
                                        class="text-amber-700 dark:text-amber-400"
                                    >
                                        · Écart : {{ ligne.motif_ecart }}</span
                                    >
                                </div>
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ ligne.qte_demandee }}
                            </td>
                            <td
                                v-if="enCours"
                                class="px-4 py-2 text-right tabular-nums"
                                :class="{
                                    'text-amber-600 dark:text-amber-400':
                                        transfert.statut === 'demande' &&
                                        (ligne.disponible ?? 0) <
                                            ligne.qte_demandee,
                                }"
                            >
                                {{ ligne.disponible }}
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ quantite(ligne.qte_expediee) }}
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ quantite(ligne.qte_recue) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Dialog
            v-model:visible="validerOuvert"
            modal
            header="Valider le transfert"
            :closable="!validationEnCours"
            :style="{ width: '460px', maxWidth: '95vw' }"
        >
            <p class="text-sm text-muted-foreground">
                Les quantités demandées seront réservées au site
                {{ transfert.site_source_nom }} jusqu’à l’expédition ou
                l’annulation.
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
            v-model:visible="expedierOuvert"
            modal
            header="Expédier le transfert"
            :closable="!expedierForm.processing"
            :style="{ width: '600px', maxWidth: '95vw' }"
        >
            <p class="mb-4 text-sm text-muted-foreground">
                Une seule expédition par transfert : une quantité inférieure à
                la quantité validée clôt le reliquat, qui redevient disponible
                au site de départ.
            </p>
            <div class="space-y-3">
                <div
                    v-for="ligne in transfert.lignes"
                    :key="ligne.id"
                    class="grid grid-cols-[1fr_110px] items-start gap-3"
                >
                    <Label
                        :for="`expedie-${ligne.id}`"
                        class="pt-2.5 text-sm font-normal"
                        >{{ ligne.libelle }}
                        <span class="text-xs text-muted-foreground"
                            >(validée : {{ ligne.qte_validee }})</span
                        ></Label
                    >
                    <div>
                        <input
                            :id="`expedie-${ligne.id}`"
                            v-model.number="expedierForm.quantites[ligne.id]"
                            type="number"
                            min="0"
                            :max="ligne.qte_validee ?? 0"
                            step="1"
                            class="h-10 w-full rounded-md border border-input bg-background px-3 text-center text-sm"
                        />
                        <p
                            v-if="erreur(expedierForm, `quantites.${ligne.id}`)"
                            class="mt-1 text-xs text-destructive"
                        >
                            {{ erreur(expedierForm, `quantites.${ligne.id}`) }}
                        </p>
                    </div>
                </div>
            </div>
            <p
                v-if="expedierForm.errors.quantites"
                class="mt-2 text-xs text-destructive"
            >
                {{ expedierForm.errors.quantites }}
            </p>
            <div v-if="reliquat" class="mt-4">
                <Label
                    for="motif-reliquat"
                    class="mb-1.5 block text-sm"
                    required
                    >Motif du reliquat</Label
                >
                <InputText
                    id="motif-reliquat"
                    required
                    v-model="expedierForm.motif_reliquat"
                    class="w-full"
                    :invalid="!!expedierForm.errors.motif_reliquat"
                />
                <p
                    v-if="expedierForm.errors.motif_reliquat"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ expedierForm.errors.motif_reliquat }}
                </p>
            </div>
            <div class="mt-4">
                <Label for="date-expedition" class="mb-1.5 block text-sm"
                    >Date d’expédition</Label
                >
                <input
                    id="date-expedition"
                    v-model="expedierForm.date_expedition"
                    type="date"
                    :max="aujourdhui()"
                    class="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                />
                <p
                    v-if="expedierForm.errors.date_expedition"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ expedierForm.errors.date_expedition }}
                </p>
            </div>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="expedierForm.processing"
                    @click="expedierOuvert = false"
                    >Fermer</Button
                >
                <Button
                    :disabled="expedierForm.processing"
                    data-testid="confirmer-expedition"
                    @click="expedier"
                >
                    <span
                        v-if="expedierForm.processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Expédier
                </Button>
            </template>
        </Dialog>

        <Dialog
            v-model:visible="receptionOuverte"
            modal
            header="Réceptionner le transfert"
            :closable="!receptionForm.processing"
            :style="{ width: '640px', maxWidth: '95vw' }"
        >
            <p class="mb-4 text-sm text-muted-foreground">
                Une seule réception, qui clôt le transfert. Une quantité non
                reçue est constatée en perte et exige un motif.
            </p>
            <div class="space-y-4">
                <div v-for="ligne in lignesExpediees" :key="ligne.id">
                    <div class="grid grid-cols-[1fr_110px] items-start gap-3">
                        <Label
                            :for="`recu-${ligne.id}`"
                            class="pt-2.5 text-sm font-normal"
                            >{{ ligne.libelle }}
                            <span class="text-xs text-muted-foreground"
                                >(expédiée : {{ ligne.qte_expediee }})</span
                            ></Label
                        >
                        <div>
                            <input
                                :id="`recu-${ligne.id}`"
                                v-model.number="
                                    receptionForm.quantites[ligne.id]
                                "
                                type="number"
                                min="0"
                                :max="ligne.qte_expediee ?? 0"
                                step="1"
                                class="h-10 w-full rounded-md border border-input bg-background px-3 text-center text-sm"
                            />
                            <p
                                v-if="
                                    erreur(
                                        receptionForm,
                                        `quantites.${ligne.id}`,
                                    )
                                "
                                class="mt-1 text-xs text-destructive"
                            >
                                {{
                                    erreur(
                                        receptionForm,
                                        `quantites.${ligne.id}`,
                                    )
                                }}
                            </p>
                        </div>
                    </div>
                    <div v-if="ecart(ligne)" class="mt-2">
                        <Label
                            :for="`motif-ecart-${ligne.id}`"
                            class="mb-1 block text-xs text-muted-foreground"
                            required
                            >Motif de l’écart</Label
                        >
                        <InputText
                            :id="`motif-ecart-${ligne.id}`"
                            required
                            v-model="receptionForm.motifs[ligne.id]"
                            class="w-full"
                            :invalid="
                                !!erreur(receptionForm, `motifs.${ligne.id}`)
                            "
                        />
                        <p
                            v-if="erreur(receptionForm, `motifs.${ligne.id}`)"
                            class="mt-1 text-xs text-destructive"
                        >
                            {{ erreur(receptionForm, `motifs.${ligne.id}`) }}
                        </p>
                    </div>
                </div>
            </div>
            <div class="mt-4">
                <Label for="date-reception" class="mb-1.5 block text-sm"
                    >Date de réception</Label
                >
                <input
                    id="date-reception"
                    v-model="receptionForm.date_reception"
                    type="date"
                    :max="aujourdhui()"
                    class="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                />
                <p
                    v-if="receptionForm.errors.date_reception"
                    class="mt-1 text-xs text-destructive"
                >
                    {{ receptionForm.errors.date_reception }}
                </p>
            </div>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="receptionForm.processing"
                    @click="receptionOuverte = false"
                    >Fermer</Button
                >
                <Button
                    :disabled="receptionForm.processing"
                    data-testid="confirmer-reception"
                    @click="receptionner"
                >
                    <span
                        v-if="receptionForm.processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Réceptionner
                </Button>
            </template>
        </Dialog>

        <Dialog
            v-model:visible="cloturerOuvert"
            modal
            header="Clore comme non reçu"
            :closable="!cloturerForm.processing"
            :style="{ width: '480px', maxWidth: '95vw' }"
        >
            <p class="mb-4 text-sm text-muted-foreground">
                Toute la quantité en transit sera constatée en perte. Cette
                action est définitive.
            </p>
            <Label for="motif-cloture" class="mb-1.5 block text-sm" required
                >Motif</Label
            >
            <Textarea
                id="motif-cloture"
                required
                v-model="cloturerForm.motif"
                rows="3"
                class="w-full"
                :invalid="!!cloturerForm.errors.motif"
            />
            <p
                v-if="cloturerForm.errors.motif"
                class="mt-1 text-xs text-destructive"
            >
                {{ cloturerForm.errors.motif }}
            </p>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="cloturerForm.processing"
                    @click="cloturerOuvert = false"
                    >Fermer</Button
                >
                <Button
                    variant="destructive"
                    :disabled="cloturerForm.processing"
                    @click="cloturer"
                >
                    <span
                        v-if="cloturerForm.processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Clore non reçu
                </Button>
            </template>
        </Dialog>

        <Dialog
            v-model:visible="annulerOuvert"
            modal
            header="Annuler le transfert"
            :closable="!annulerForm.processing"
            :style="{ width: '480px', maxWidth: '95vw' }"
        >
            <Label for="motif-annulation" class="mb-1.5 block text-sm" required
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
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="annulerForm.processing"
                    @click="annulerOuvert = false"
                    >Fermer</Button
                >
                <Button
                    variant="destructive"
                    :disabled="annulerForm.processing"
                    @click="annuler"
                >
                    <span
                        v-if="annulerForm.processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                    />
                    Annuler le transfert
                </Button>
            </template>
        </Dialog>
    </AppLayout>
</template>
