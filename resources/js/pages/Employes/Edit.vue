<script setup lang="ts">
import PhoneCountryInput from '@/components/PhoneCountryInput.vue';
import EmployeDossierFields from '@/components/rh/EmployeDossierFields.vue';
import FonctionRhSelect from '@/components/rh/FonctionRhSelect.vue';
import { type NationaliteOption } from '@/components/rh/NationaliteSelect.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { useFlashToast } from '@/composables/useFlashToast';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { lienVersFormulaire } from '@/lib/contactUrgence';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Briefcase,
    Pencil,
    Plus,
    Save,
    Trash2,
} from 'lucide-vue-next';
import Select from 'primevue/select';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from 'primevue/usetoast';
import { ref } from 'vue';

interface Option {
    value: string;
    label: string;
}

interface ContratRow {
    id: string;
    type_contrat: string;
    type_contrat_label: string;
    statut_contrat: string;
    statut_contrat_label: string;
    date_debut: string | null;
    date_fin: string | null;
    salaire_base: string | null;
}

interface AffectationRow {
    id: string;
    site: string | null;
    fonction_libelle: string | null;
    debut_at: string | null;
    fin_at: string | null;
    active: boolean;
    motif: string | null;
}

interface EmployeData {
    id: string;
    matricule: string | null;
    nom: string;
    prenom: string;
    email: string | null;
    telephone: string | null;
    type_employe: string;
    statut: string;
    site_id: string | null;
    site: string | null;
    fonction_rh_id: string | null;
    fonction_libelle: string | null;
    service_rh_id: string | null;
    date_embauche_iso: string | null;
    date_sortie: string | null;
    motif_sortie: string | null;
    date_naissance: string | null;
    lieu_naissance: string | null;
    civilite: string | null;
    nationalite: string | null;
    contact_urgence_nom: string | null;
    contact_urgence_lien: string | null;
    contact_urgence_telephone: string | null;
    // null sans la permission rh-employes.donnees_sensibles (jamais envoyé)
    donnees_sensibles: {
        numero_cnss: string | null;
    } | null;
    contrats: ContratRow[];
    contrat_actif: { type_contrat: string; type_contrat_label: string } | null;
    affectations: AffectationRow[];
}

const props = defineProps<{
    employe: EmployeData;
    type_employe_options: Option[];
    statut_options: Option[];
    sites: Option[];
    fonctions: Option[];
    services: Option[];
    civilite_options: Option[];
    nationalite_options: NationaliteOption[];
    lien_contact_options: Option[];
}>();

const { can } = usePermissions();
const confirm = useConfirm();
const toast = useToast();
useFlashToast();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Employés', href: '/backoffice/employes' },
    { title: `${props.employe.prenom} ${props.employe.nom}`, href: '#' },
];

// Pays du téléphone de l'employé : imposé au téléphone du contact d'urgence.
const paysTelephone = ref<string | null>(null);

const form = useForm({
    nom: props.employe.nom,
    prenom: props.employe.prenom,
    email: props.employe.email ?? '',
    telephone: props.employe.telephone ?? '',
    type_employe: props.employe.type_employe,
    site_id: props.employe.site_id ?? null,
    fonction_rh_id: props.employe.fonction_rh_id ?? null,
    statut: props.employe.statut,
    // Dossier salarié
    service_rh_id: props.employe.service_rh_id ?? null,
    date_embauche: props.employe.date_embauche_iso ?? '',
    date_naissance: props.employe.date_naissance ?? '',
    lieu_naissance: props.employe.lieu_naissance ?? '',
    civilite: props.employe.civilite ?? '',
    nationalite: props.employe.nationalite ?? '',
    contact_urgence_nom: props.employe.contact_urgence_nom ?? '',
    ...lienVersFormulaire(
        props.employe.contact_urgence_lien,
        props.lien_contact_options,
    ),
    contact_urgence_telephone: props.employe.contact_urgence_telephone ?? '',
    numero_cnss: props.employe.donnees_sensibles?.numero_cnss ?? '',
});

function submit() {
    form.put(`/backoffice/employes/${props.employe.id}`);
}

const TYPE_CONTRAT_CLASS: Record<string, string> = {
    cdi: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-400',
    cdd: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
};

function deleteContrat(c: ContratRow) {
    confirm.require({
        message: `Supprimer ce contrat ${c.type_contrat_label} ?`,
        header: 'Confirmer',
        icon: 'pi pi-exclamation-triangle',
        rejectLabel: 'Annuler',
        acceptLabel: 'Supprimer',
        acceptClass: 'p-button-danger',
        accept: () => {
            router.delete(`/backoffice/contrats/${c.id}`, {
                onSuccess: () =>
                    toast.add({
                        severity: 'success',
                        summary: 'Contrat supprimé',
                        life: 3000,
                    }),
                onError: (errors) =>
                    toast.add({
                        severity: 'error',
                        summary: 'Suppression refusée',
                        detail: Object.values(errors)[0],
                        life: 7000,
                    }),
            });
        },
    });
}
</script>

<template>
    <Head
        ><title>{{ employe.prenom }} {{ employe.nom }}</title></Head
    >
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-7xl p-4 sm:p-6">
            <!-- Header -->
            <div class="mb-6 flex items-start justify-between">
                <div class="flex items-center gap-4">
                    <Link href="/backoffice/employes">
                        <Button variant="ghost" size="icon"
                            ><ArrowLeft class="h-4 w-4"
                        /></Button>
                    </Link>
                    <div>
                        <h1 class="text-2xl font-semibold tracking-tight">
                            {{ employe.prenom }} {{ employe.nom }}
                        </h1>
                        <div
                            class="mt-1 flex items-center gap-2 text-sm text-muted-foreground"
                        >
                            <span
                                v-if="employe.matricule"
                                class="rounded bg-muted px-2 py-0.5 font-mono text-[11px]"
                                >{{ employe.matricule }}</span
                            >
                            <span
                                v-if="employe.contrat_actif"
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium"
                                :class="
                                    TYPE_CONTRAT_CLASS[
                                        employe.contrat_actif.type_contrat
                                    ]
                                "
                            >
                                <Briefcase class="mr-1 h-3 w-3" />{{
                                    employe.contrat_actif.type_contrat_label
                                }}
                            </span>
                        </div>
                    </div>
                </div>
                <Link
                    v-if="can('rh-contrats.create') && !employe.contrat_actif"
                    :href="`/backoffice/contrats/create?employe_id=${employe.id}`"
                >
                    <Button variant="outline" size="sm"
                        ><Plus class="mr-1.5 h-4 w-4" />Nouveau contrat</Button
                    >
                </Link>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                <!-- Formulaire -->
                <form class="space-y-5" @submit.prevent="submit">
                    <div
                        class="space-y-4 rounded-xl border bg-card p-6 shadow-sm"
                    >
                        <h3
                            class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Informations
                        </h3>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label class="mb-1.5 block text-sm font-medium"
                                    >Prénom
                                    <span class="text-destructive"
                                        >*</span
                                    ></label
                                >
                                <input
                                    v-model="form.prenom"
                                    type="text"
                                    class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    :class="{
                                        'border-destructive':
                                            form.errors.prenom,
                                    }"
                                />
                                <p
                                    v-if="form.errors.prenom"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ form.errors.prenom }}
                                </p>
                            </div>
                            <div>
                                <label class="mb-1.5 block text-sm font-medium"
                                    >Nom
                                    <span class="text-destructive"
                                        >*</span
                                    ></label
                                >
                                <input
                                    v-model="form.nom"
                                    type="text"
                                    class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    :class="{
                                        'border-destructive': form.errors.nom,
                                    }"
                                />
                                <p
                                    v-if="form.errors.nom"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ form.errors.nom }}
                                </p>
                            </div>
                            <div>
                                <label class="mb-1.5 block text-sm font-medium"
                                    >Email</label
                                >
                                <input
                                    v-model="form.email"
                                    type="email"
                                    class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                />
                            </div>
                            <div>
                                <label class="mb-1.5 block text-sm font-medium"
                                    >Téléphone</label
                                >
                                <PhoneCountryInput
                                    :key="employe.id"
                                    id="telephone"
                                    :model-value="form.telephone"
                                    :remember-choice="false"
                                    :required="false"
                                    @update:model-value="
                                        form.telephone = $event
                                    "
                                    @update:country="paysTelephone = $event"
                                />
                                <p
                                    v-if="form.errors.telephone"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ form.errors.telephone }}
                                </p>
                            </div>
                            <div>
                                <label class="mb-1.5 block text-sm font-medium"
                                    >Type
                                    <span class="text-destructive"
                                        >*</span
                                    ></label
                                >
                                <Select
                                    v-model="form.type_employe"
                                    :options="type_employe_options"
                                    option-label="label"
                                    option-value="value"
                                    class="w-full"
                                />
                            </div>
                            <div>
                                <label class="mb-1.5 block text-sm font-medium"
                                    >Statut
                                    <span class="text-destructive"
                                        >*</span
                                    ></label
                                >
                                <Select
                                    v-model="form.statut"
                                    :options="statut_options"
                                    option-label="label"
                                    option-value="value"
                                    :disabled="employe.statut === 'sorti'"
                                    class="w-full"
                                />
                                <p
                                    v-if="employe.statut === 'sorti'"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    Salarié sorti : « Annuler le départ » sur sa
                                    fiche le rétablit.
                                </p>
                                <p
                                    v-if="form.errors.statut"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ form.errors.statut }}
                                </p>
                            </div>
                            <div>
                                <label class="mb-1.5 block text-sm font-medium"
                                    >Site</label
                                >
                                <Select
                                    v-model="form.site_id"
                                    :options="[
                                        {
                                            value: null,
                                            label: '— Aucun site —',
                                        },
                                        ...sites,
                                    ]"
                                    option-label="label"
                                    option-value="value"
                                    :disabled="employe.statut === 'sorti'"
                                    class="w-full"
                                />
                                <p
                                    v-if="employe.statut === 'sorti'"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    Salarié sorti : il ne change plus d'agence.
                                </p>
                                <p
                                    v-else
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    Changer le site ferme l'affectation actuelle
                                    et en ouvre une nouvelle (historique
                                    conservé).
                                </p>
                                <p
                                    v-if="form.errors.site_id"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ form.errors.site_id }}
                                </p>
                            </div>
                            <div>
                                <label class="mb-1.5 block text-sm font-medium"
                                    >Fonction RH</label
                                >
                                <FonctionRhSelect
                                    v-model="form.fonction_rh_id"
                                    :fonctions="fonctions"
                                />
                            </div>
                        </div>
                    </div>

                    <EmployeDossierFields
                        v-model:form="form"
                        :services="services"
                        :civilite-options="civilite_options"
                        :nationalite-options="nationalite_options"
                        :lien-contact-options="lien_contact_options"
                        :pays-telephone="paysTelephone"
                    />

                    <!-- Historique d'affectation (site + fonction) -->
                    <div
                        v-if="employe.affectations.length > 0"
                        class="space-y-3 rounded-xl border bg-card p-6 shadow-sm"
                    >
                        <h3
                            class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Historique d'affectation
                        </h3>
                        <div class="space-y-2">
                            <div
                                v-for="a in employe.affectations"
                                :key="a.id"
                                class="flex items-center justify-between rounded-lg border p-2.5 text-sm"
                            >
                                <div>
                                    <p class="font-medium">
                                        {{ a.site ?? '—' }}
                                        <span
                                            v-if="a.fonction_libelle"
                                            class="font-normal text-muted-foreground"
                                            >— {{ a.fonction_libelle }}</span
                                        >
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        Du {{ a.debut_at }}
                                        <template v-if="a.fin_at">
                                            au {{ a.fin_at }}</template
                                        >
                                        <template v-else> (en cours)</template>
                                    </p>
                                </div>
                                <span
                                    v-if="a.active"
                                    class="rounded-full bg-emerald-500 px-2 py-0.5 text-[10px] font-medium text-white"
                                    >Actif</span
                                >
                            </div>
                        </div>
                    </div>

                    <div class="flex justify-end">
                        <Button type="submit" :disabled="form.processing">
                            <Save class="mr-2 h-4 w-4" />
                            {{
                                form.processing
                                    ? 'Enregistrement…'
                                    : 'Enregistrer'
                            }}
                        </Button>
                    </div>
                </form>

                <!-- Contrats -->
                <div class="rounded-xl border bg-card p-6 shadow-sm">
                    <div class="mb-4 flex items-center justify-between">
                        <h3
                            class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Contrats
                        </h3>
                        <Link
                            v-if="
                                can('rh-contrats.create') &&
                                !employe.contrat_actif
                            "
                            :href="`/backoffice/contrats/create?employe_id=${employe.id}`"
                        >
                            <Button variant="outline" size="sm"
                                ><Plus
                                    class="mr-1 h-3.5 w-3.5"
                                />Ajouter</Button
                            >
                        </Link>
                    </div>

                    <div
                        v-if="employe.contrats.length === 0"
                        class="py-8 text-center text-sm text-muted-foreground"
                    >
                        Aucun contrat enregistré.
                    </div>

                    <div v-else class="space-y-3">
                        <div
                            v-for="c in employe.contrats"
                            :key="c.id"
                            class="flex items-start justify-between rounded-lg border p-3"
                        >
                            <div class="space-y-1">
                                <div class="flex items-center gap-2">
                                    <span
                                        class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                                        :class="
                                            TYPE_CONTRAT_CLASS[c.type_contrat]
                                        "
                                    >
                                        {{ c.type_contrat_label }}
                                    </span>
                                    <StatusDot
                                        :status="c.statut_contrat"
                                        :label="c.statut_contrat_label"
                                    />
                                </div>
                                <p class="text-xs text-muted-foreground">
                                    Du {{ c.date_debut }}
                                    <template v-if="c.date_fin">
                                        au {{ c.date_fin }}</template
                                    >
                                    <template v-else> (indéterminé)</template>
                                </p>
                                <p
                                    v-if="c.salaire_base"
                                    class="text-xs text-muted-foreground"
                                >
                                    Salaire :
                                    {{
                                        Number(c.salaire_base).toLocaleString(
                                            'fr-FR',
                                        )
                                    }}
                                    GNF
                                </p>
                            </div>
                            <div class="flex gap-1">
                                <Link
                                    v-if="can('rh-contrats.update')"
                                    :href="`/backoffice/contrats/${c.id}/edit`"
                                >
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        class="h-7 w-7"
                                    >
                                        <Pencil class="h-3.5 w-3.5" />
                                    </Button>
                                </Link>
                                <Button
                                    v-if="can('rh-contrats.delete')"
                                    variant="ghost"
                                    size="icon"
                                    class="h-7 w-7 text-destructive hover:text-destructive"
                                    @click="deleteContrat(c)"
                                >
                                    <Trash2 class="h-3.5 w-3.5" />
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
