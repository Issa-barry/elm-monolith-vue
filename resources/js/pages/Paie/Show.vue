<script setup lang="ts">
import MontantInput from '@/components/MontantInput.vue';
import PaymentCard from '@/components/payment/PaymentCard.vue';
import { Button } from '@/components/ui/button';
import { usePaiementSalaire } from '@/composables/usePaiementSalaire';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import type { TresorerieFiche } from '@/types/commission';
import { Head, router, useForm } from '@inertiajs/vue3';
import { FilterMatchMode } from '@primevue/core/api';
import {
    BadgeCheck,
    Calculator,
    Loader2,
    Lock,
    Plus,
    Trash2,
    X,
} from 'lucide-vue-next';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import Dialog from 'primevue/dialog';
import Select from 'primevue/select';
import Tag from 'primevue/tag';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from 'primevue/usetoast';
import { ref, watch } from 'vue';

interface Variable {
    id: string;
    type: string;
    libelle: string;
    montant: number;
    note: string | null;
    issue_d_une_depense: boolean;
    // Report du solde d'une période validée, et part qui restera à reporter (ADR 0075).
    est_un_report: boolean;
    reste_a_reporter: number;
}
interface Paiement {
    id: string;
    montant: number;
    date_paiement: string;
    mode_paiement: string;
    note: string | null;
}
interface Ligne {
    id: string;
    employe_id: string;
    employe_nom: string;
    employe_matricule: string;
    salaire_base: number;
    jours_travailles: number;
    jours_periode: number;
    total_primes: number;
    total_autres_gains: number;
    total_avances: number;
    total_retenues: number;
    total_absences: number;
    total_autres_deductions: number;
    brut: number;
    deductions: number;
    net: number;
    deja_paye: number;
    reste_a_payer: number;
    statut: string;
    statut_label: string;
    // Moyens de l'agence et caisse du payeur ; null si l'utilisateur ne peut pas payer ce salarié.
    tresorerie: TresorerieFiche | null;
    variables: Variable[];
    paiements: Paiement[];
}
interface Periode {
    id: string;
    mois: number;
    annee: number;
    label: string;
    statut: string;
    statut_label: string;
    est_verrouille: boolean;
    notes: string | null;
}
interface Can {
    update: boolean;
    validate: boolean;
    pay: boolean;
    // Annuler un paiement : permission dédiée, motif obligatoire (décision D9).
    annuler_paiement: boolean;
    close: boolean;
    delete: boolean;
}

const props = defineProps<{
    periode: Periode;
    lignes: Ligne[];
    transitions: string[];
    can: Can;
}>();

const confirm = useConfirm();
const toast = useToast();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Paie', href: '/backoffice/paie' },
    {
        title: props.periode.label,
        href: `/backoffice/paie/${props.periode.id}`,
    },
];

const globalFilter = ref('');
const filtersMeta = ref({
    global: { value: '', matchMode: FilterMatchMode.CONTAINS },
});
watch(globalFilter, (v) => {
    filtersMeta.value.global.value = v;
});

const expandedRows = ref<Record<string, boolean>>({});

// ── Actions workflow ──────────────────────────────────────────────────────────
function calculer() {
    router.post(
        `/backoffice/paie/${props.periode.id}/calculer`,
        {},
        {
            onSuccess: () =>
                toast.add({
                    severity: 'success',
                    summary: 'Calculé',
                    life: 3000,
                }),
        },
    );
}
function valider() {
    router.post(
        `/backoffice/paie/${props.periode.id}/valider`,
        {},
        {
            onSuccess: () =>
                toast.add({
                    severity: 'success',
                    summary: 'Validé RH',
                    life: 3000,
                }),
        },
    );
}
function marquerPaye() {
    router.post(
        `/backoffice/paie/${props.periode.id}/paye`,
        {},
        {
            onSuccess: () =>
                toast.add({
                    severity: 'success',
                    summary: 'Marqué payé',
                    life: 3000,
                }),
        },
    );
}
function cloturer() {
    confirm.require({
        message: 'Cette action est irréversible. Confirmer la clôture ?',
        header: 'Clôturer la période',
        accept: () =>
            router.post(
                `/backoffice/paie/${props.periode.id}/cloturer`,
                {},
                {
                    onSuccess: () =>
                        toast.add({
                            severity: 'success',
                            summary: 'Clôturé',
                            life: 3000,
                        }),
                },
            ),
    });
}
function supprimerPeriode() {
    confirm.require({
        message: 'Supprimer cette période de paie ?',
        header: 'Confirmation',
        accept: () => router.delete(`/backoffice/paie/${props.periode.id}`),
    });
}

// ── Modal variable ────────────────────────────────────────────────────────────
const showVariableModal = ref(false);
const selectedLigne = ref<Ligne | null>(null);
const editingVariable = ref<Variable | null>(null);

// Retenues seulement : les gains viennent de la transmission RH (ADR 0041).
const typeOptions = [
    { value: 'avance', label: 'Avance sur salaire' },
    { value: 'retenue', label: 'Retenue' },
    { value: 'absence', label: 'Absence' },
    { value: 'autre_deduction', label: 'Autre déduction' },
];

const varForm = useForm({
    type: 'retenue',
    libelle: '',
    montant: null as number | null,
    note: '',
});

function openVariableModal(ligne: Ligne, variable?: Variable) {
    selectedLigne.value = ligne;
    editingVariable.value = variable ?? null;
    if (variable) {
        varForm.type = variable.type;
        varForm.libelle = variable.libelle;
        varForm.montant = variable.montant;
        varForm.note = variable.note ?? '';
    } else {
        varForm.reset();
        varForm.type = 'retenue';
    }
    showVariableModal.value = true;
}

function submitVariable() {
    if (editingVariable.value) {
        varForm.put(`/backoffice/paie-variables/${editingVariable.value.id}`, {
            onSuccess: () => {
                showVariableModal.value = false;
                varForm.reset();
            },
        });
    } else {
        varForm.post(
            `/backoffice/paie-lignes/${selectedLigne.value!.id}/variables`,
            {
                onSuccess: () => {
                    showVariableModal.value = false;
                    varForm.reset();
                },
            },
        );
    }
}

function supprimerVariable(variable: Variable) {
    confirm.require({
        message: `Supprimer la variable "${variable.libelle}" ?`,
        header: 'Confirmation',
        accept: () =>
            router.delete(`/backoffice/paie-variables/${variable.id}`, {
                onSuccess: () =>
                    toast.add({
                        severity: 'success',
                        summary: 'Variable supprimée',
                        life: 3000,
                    }),
            }),
    });
}

// ── Modal paiement (PaymentCard, comme les commissions) ───────────────────────
const paiement = usePaiementSalaire();

function openPaiementModal(ligne: Ligne) {
    if (!ligne.tresorerie) return;
    paiement.open({
        url: `/backoffice/paie-lignes/${ligne.id}/paiements`,
        beneficiaire_nom: ligne.employe_nom,
        periode: props.periode.label,
        montant_du: ligne.net,
        deja_paye: ligne.deja_paye,
        reste: ligne.reste_a_payer,
        tresorerie: ligne.tresorerie,
    });
}

// Annulation d'un paiement : motif obligatoire, inscrit au journal (décision D9, PAIE-011).
const paiementAAnnuler = ref<Paiement | null>(null);
const annulationForm = useForm({ motif: '' });

function supprimerPaiement(paiement: Paiement) {
    annulationForm.reset();
    annulationForm.clearErrors();
    paiementAAnnuler.value = paiement;
}

function confirmerAnnulation() {
    const paiement = paiementAAnnuler.value;
    if (!paiement) return;
    annulationForm.delete(`/backoffice/paie-paiements/${paiement.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            paiementAAnnuler.value = null;
            toast.add({
                severity: 'success',
                summary: 'Paiement annulé',
                life: 3000,
            });
        },
    });
}

// ── Helpers ───────────────────────────────────────────────────────────────────
const modePaiementLabels: Record<string, string> = {
    especes: 'Espèces',
    virement: 'Virement',
    cheque: 'Chèque',
    mobile_money: 'Mobile Money',
};

function statutSeverity(statut: string) {
    const map: Record<string, string> = {
        en_attente: 'secondary',
        calcule: 'info',
        partiellement_paye: 'warning',
        paye: 'success',
        brouillon: 'secondary',
        valide_rh: 'warning',
        cloture: 'contrast',
    };
    return map[statut] ?? 'secondary';
}

function fmt(n: number) {
    return new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 0 }).format(
        n,
    );
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`Paie — ${periode.label}`" />

        <div class="space-y-6 p-6">
            <!-- En-tête -->
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold">{{ periode.label }}</h1>
                    <Tag
                        :value="periode.statut_label"
                        :severity="statutSeverity(periode.statut)"
                        class="mt-1"
                    />
                    <p
                        v-if="periode.notes"
                        class="mt-1 text-sm text-muted-foreground"
                    >
                        {{ periode.notes }}
                    </p>
                </div>

                <!-- Actions workflow -->
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="can.update && transitions.includes('calcule')"
                        size="sm"
                        variant="outline"
                        @click="calculer"
                    >
                        <Calculator class="mr-1 h-4 w-4" /> Calculer
                    </Button>
                    <Button
                        v-if="can.validate && transitions.includes('valide_rh')"
                        size="sm"
                        variant="outline"
                        @click="valider"
                    >
                        <BadgeCheck class="mr-1 h-4 w-4" /> Valider RH
                    </Button>
                    <Button
                        v-if="can.pay && transitions.includes('paye')"
                        size="sm"
                        variant="outline"
                        @click="marquerPaye"
                    >
                        Marquer tout payé
                    </Button>
                    <Button
                        v-if="can.close && transitions.includes('cloture')"
                        size="sm"
                        variant="destructive"
                        @click="cloturer"
                    >
                        <Lock class="mr-1 h-4 w-4" /> Clôturer
                    </Button>
                    <Button
                        v-if="can.delete"
                        size="sm"
                        variant="ghost"
                        class="text-destructive"
                        @click="supprimerPeriode"
                    >
                        <Trash2 class="mr-1 h-4 w-4" /> Supprimer
                    </Button>
                </div>
            </div>

            <!-- Recherche employé -->
            <div class="flex items-center gap-3">
                <input
                    v-model="globalFilter"
                    type="text"
                    placeholder="Rechercher un employé (nom, matricule)…"
                    class="w-80 rounded-md border border-input bg-background px-3 py-1.5 text-sm shadow-sm placeholder:text-muted-foreground focus:ring-1 focus:ring-ring focus:outline-none"
                />
                <span class="text-sm text-muted-foreground"
                    >{{ lignes.length }} employé(s)</span
                >
            </div>

            <!-- Table lignes -->
            <DataTable
                :value="lignes"
                dataKey="id"
                :filters="filtersMeta"
                :global-filter-fields="[
                    'employe_nom',
                    'employe_matricule',
                    'statut_label',
                ]"
                v-model:expanded-rows="expandedRows"
                striped-rows
                class="text-sm"
            >
                <Column expander style="width: 3rem" />
                <Column
                    field="employe_matricule"
                    header="Matricule"
                    sortable
                    style="width: 8rem"
                />
                <Column field="employe_nom" header="Employé" sortable />
                <Column field="net" header="Net à payer" sortable>
                    <template #body="{ data }">
                        <span class="font-semibold">{{ fmt(data.net) }}</span>
                    </template>
                </Column>
                <Column field="deja_paye" header="Déjà payé" sortable>
                    <template #body="{ data }">{{
                        fmt(data.deja_paye)
                    }}</template>
                </Column>
                <Column field="reste_a_payer" header="Reste" sortable>
                    <template #body="{ data }">
                        <span
                            :class="
                                data.reste_a_payer > 0
                                    ? 'font-medium text-amber-600'
                                    : 'text-green-600'
                            "
                        >
                            {{ fmt(data.reste_a_payer) }}
                        </span>
                    </template>
                </Column>
                <Column field="statut_label" header="Statut">
                    <template #body="{ data }">
                        <Tag
                            :value="data.statut_label"
                            :severity="statutSeverity(data.statut)"
                        />
                    </template>
                </Column>
                <Column header="Payer" style="width: 7rem">
                    <template #body="{ data }">
                        <Button
                            v-if="
                                can.pay &&
                                data.tresorerie &&
                                data.reste_a_payer > 0
                            "
                            size="sm"
                            @click="openPaiementModal(data)"
                        >
                            Payer
                        </Button>
                        <span
                            v-else-if="data.reste_a_payer === 0"
                            class="text-xs text-green-600"
                            >✓ Soldé</span
                        >
                    </template>
                </Column>

                <!-- Ligne étendue : variables + historique paiements -->
                <template #expansion="{ data }">
                    <div class="grid grid-cols-1 gap-6 p-4 md:grid-cols-2">
                        <!-- Variables -->
                        <div>
                            <div class="mb-2 flex items-center justify-between">
                                <h3 class="font-semibold">Variables de paie</h3>
                                <Button
                                    v-if="!periode.est_verrouille && can.update"
                                    size="sm"
                                    variant="outline"
                                    @click="openVariableModal(data)"
                                >
                                    <Plus class="mr-1 h-3 w-3" /> Ajouter
                                </Button>
                            </div>
                            <div
                                v-if="data.variables.length === 0"
                                class="text-sm text-muted-foreground"
                            >
                                Aucune variable
                            </div>
                            <table v-else class="w-full text-sm">
                                <thead>
                                    <tr class="text-muted-foreground">
                                        <th class="pb-1 text-left font-normal">
                                            Type
                                        </th>
                                        <th class="pb-1 text-left font-normal">
                                            Libellé
                                        </th>
                                        <th class="pb-1 text-right font-normal">
                                            Montant
                                        </th>
                                        <th />
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="v in data.variables"
                                        :key="v.id"
                                        class="border-t"
                                    >
                                        <td class="py-1 pr-2 capitalize">
                                            {{ v.type }}
                                        </td>
                                        <td class="py-1 pr-2">
                                            {{ v.libelle }}
                                        </td>
                                        <td class="py-1 pr-2 text-right">
                                            {{ fmt(v.montant) }}
                                            <span
                                                v-if="v.reste_a_reporter > 0"
                                                class="block text-xs text-amber-600"
                                                >Reste à reporter :
                                                {{
                                                    fmt(v.reste_a_reporter)
                                                }}</span
                                            >
                                        </td>
                                        <td class="py-1">
                                            <span
                                                v-if="v.issue_d_une_depense"
                                                class="text-xs text-muted-foreground"
                                                title="Retenue issue d'une dépense : elle se corrige depuis la dépense."
                                                >Dépense</span
                                            >
                                            <span
                                                v-else-if="v.est_un_report"
                                                class="text-xs text-muted-foreground"
                                                title="Solde d'une période validée : ce report ne se modifie pas à la main."
                                                >Report</span
                                            >
                                            <div v-else class="flex gap-1">
                                                <Button
                                                    v-if="
                                                        !periode.est_verrouille &&
                                                        can.update
                                                    "
                                                    size="icon"
                                                    variant="ghost"
                                                    class="h-6 w-6"
                                                    @click="
                                                        openVariableModal(
                                                            data,
                                                            v,
                                                        )
                                                    "
                                                >
                                                    <span class="text-xs"
                                                        >✎</span
                                                    >
                                                </Button>
                                                <Button
                                                    v-if="
                                                        !periode.est_verrouille &&
                                                        can.update
                                                    "
                                                    size="icon"
                                                    variant="ghost"
                                                    class="h-6 w-6 text-destructive"
                                                    @click="
                                                        supprimerVariable(v)
                                                    "
                                                >
                                                    <X class="h-3 w-3" />
                                                </Button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>

                            <!-- Récap rapide -->
                            <div
                                class="mt-3 grid grid-cols-3 gap-2 rounded-md bg-muted/40 p-2 text-xs"
                            >
                                <div>
                                    <div class="text-muted-foreground">
                                        Base
                                    </div>
                                    <div class="font-medium">
                                        {{ fmt(data.salaire_base) }}
                                    </div>
                                </div>
                                <div>
                                    <div class="text-muted-foreground">
                                        Brut
                                    </div>
                                    <div class="font-medium">
                                        {{ fmt(data.brut) }}
                                    </div>
                                </div>
                                <div>
                                    <div class="text-muted-foreground">Net</div>
                                    <div class="font-semibold text-primary">
                                        {{ fmt(data.net) }}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Historique paiements -->
                        <div>
                            <div class="mb-2 flex items-center justify-between">
                                <h3 class="font-semibold">
                                    Historique paiements
                                </h3>
                                <Button
                                    v-if="
                                        can.pay &&
                                        data.tresorerie &&
                                        data.reste_a_payer > 0
                                    "
                                    size="sm"
                                    variant="outline"
                                    @click="openPaiementModal(data)"
                                >
                                    Payer
                                </Button>
                            </div>
                            <div
                                v-if="data.paiements.length === 0"
                                class="text-sm text-muted-foreground"
                            >
                                Aucun paiement
                            </div>
                            <table v-else class="w-full text-sm">
                                <thead>
                                    <tr class="text-muted-foreground">
                                        <th class="pb-1 text-left font-normal">
                                            Date
                                        </th>
                                        <th class="pb-1 text-left font-normal">
                                            Mode
                                        </th>
                                        <th class="pb-1 text-right font-normal">
                                            Montant
                                        </th>
                                        <th />
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="p in data.paiements"
                                        :key="p.id"
                                        class="border-t"
                                    >
                                        <td class="py-1 pr-2">
                                            {{ p.date_paiement }}
                                        </td>
                                        <td class="py-1 pr-2">
                                            {{
                                                modePaiementLabels[
                                                    p.mode_paiement
                                                ] ?? p.mode_paiement
                                            }}
                                        </td>
                                        <td
                                            class="py-1 pr-2 text-right font-medium"
                                        >
                                            {{ fmt(p.montant) }}
                                        </td>
                                        <td class="py-1">
                                            <Button
                                                v-if="can.annuler_paiement"
                                                size="icon"
                                                variant="ghost"
                                                class="h-6 w-6 text-destructive"
                                                title="Annuler ce paiement"
                                                @click="supprimerPaiement(p)"
                                            >
                                                <X class="h-3 w-3" />
                                            </Button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
            </DataTable>
        </div>

        <!-- Modal variable -->
        <Dialog
            v-model:visible="showVariableModal"
            modal
            :header="
                editingVariable
                    ? 'Modifier la variable'
                    : 'Ajouter une variable'
            "
            style="width: 30rem"
        >
            <form class="space-y-4" @submit.prevent="submitVariable">
                <div class="space-y-1">
                    <label class="text-sm font-medium">Type</label>
                    <Select
                        v-model="varForm.type"
                        :options="typeOptions"
                        option-label="label"
                        option-value="value"
                        class="w-full"
                    />
                    <p
                        v-if="varForm.errors.type"
                        class="text-xs text-destructive"
                    >
                        {{ varForm.errors.type }}
                    </p>
                </div>
                <div class="space-y-1">
                    <label class="text-sm font-medium">Libellé</label>
                    <input
                        v-model="varForm.libelle"
                        type="text"
                        class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus:ring-1 focus:ring-ring focus:outline-none"
                    />
                    <p
                        v-if="varForm.errors.libelle"
                        class="text-xs text-destructive"
                    >
                        {{ varForm.errors.libelle }}
                    </p>
                </div>
                <div class="space-y-1">
                    <label class="text-sm font-medium">Montant</label>
                    <MontantInput
                        v-model="varForm.montant"
                        :decimales="2"
                        unite="GNF"
                        :invalid="!!varForm.errors.montant"
                    />
                    <p
                        v-if="varForm.errors.montant"
                        class="text-xs text-destructive"
                    >
                        {{ varForm.errors.montant }}
                    </p>
                </div>
                <div class="space-y-1">
                    <label class="text-sm font-medium"
                        >Note
                        <span class="text-muted-foreground"
                            >(optionnel)</span
                        ></label
                    >
                    <textarea
                        v-model="varForm.note"
                        rows="2"
                        class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus:ring-1 focus:ring-ring focus:outline-none"
                    />
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="showVariableModal = false"
                        >Annuler</Button
                    >
                    <Button type="submit" :disabled="varForm.processing"
                        >Enregistrer</Button
                    >
                </div>
            </form>
        </Dialog>

        <!-- Annulation d'un paiement : motif obligatoire (décision D9) -->
        <Dialog
            :visible="paiementAAnnuler !== null"
            modal
            header="Annuler ce paiement"
            style="width: 30rem"
            @update:visible="
                (v: boolean) => {
                    if (!v && !annulationForm.processing)
                        paiementAAnnuler = null;
                }
            "
        >
            <form class="space-y-4" @submit.prevent="confirmerAnnulation">
                <p
                    v-if="paiementAAnnuler"
                    class="text-sm text-muted-foreground"
                >
                    Paiement de {{ fmt(paiementAAnnuler.montant) }} du
                    {{ paiementAAnnuler.date_paiement }}. L’argent revient au
                    support d’où il était sorti et l’annulation est inscrite au
                    journal.
                </p>
                <div class="space-y-1">
                    <label class="text-sm font-medium" for="motif-annulation"
                        >Motif de l’annulation</label
                    >
                    <textarea
                        id="motif-annulation"
                        v-model="annulationForm.motif"
                        rows="3"
                        maxlength="500"
                        data-testid="paiement-annulation-motif"
                        class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus:ring-1 focus:ring-ring focus:outline-none"
                    />
                    <p
                        v-if="annulationForm.errors.motif"
                        class="text-xs text-destructive"
                    >
                        {{ annulationForm.errors.motif }}
                    </p>
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="annulationForm.processing"
                        @click="paiementAAnnuler = null"
                        >Fermer</Button
                    >
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="
                            annulationForm.processing ||
                            annulationForm.motif.trim().length < 5
                        "
                        data-testid="paiement-annulation-confirmer"
                    >
                        <Loader2
                            v-if="annulationForm.processing"
                            class="mr-1.5 h-4 w-4 animate-spin"
                        />
                        Annuler le paiement
                    </Button>
                </div>
            </form>
        </Dialog>

        <!-- Modal paiement — même PaymentCard que les commissions -->
        <PaymentCard
            v-if="paiement.salaire.value"
            v-model:visible="paiement.visible.value"
            title="Payer un salaire"
            :info-rows="paiement.infoRows.value"
            sens="decaissement"
            solde-label="Reste à payer"
            :solde="paiement.salaire.value.reste"
            :moyens="paiement.salaire.value.tresorerie.moyens"
            :especes-disponibles="
                paiement.salaire.value.tresorerie.especes_disponibles
            "
            :solde-especes="paiement.salaire.value.tresorerie.solde_especes"
            :processing="paiement.processing.value"
            :errors="paiement.errors.value"
            @submit="paiement.submit"
        />
    </AppLayout>
</template>
