<script setup lang="ts">
import HeadingSmall from '@/components/HeadingSmall.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CalendarClock,
    HandCoins,
    Lock,
    PackageCheck,
    RotateCcw,
    ShieldAlert,
    ShieldCheck,
} from 'lucide-vue-next';
import RadioButton from 'primevue/radiobutton';
import { useToast } from 'primevue/usetoast';
import { computed, ref, watch } from 'vue';

interface RoleQuantite {
    name: string;
    label: string;
    can_update_quantite: boolean;
    can_update_prix_unitaire: boolean;
    locked: boolean;
}

interface DeclencheurOption {
    value: string;
    label: string;
}

interface ModeConfirmationOption {
    value: string;
    label: string;
    description: string;
}

const props = defineProps<{
    roles: RoleQuantite[];
    autoriser_saisie_dessous_qte_max: boolean;
    controle_impayes_actif: boolean;
    seuil_impayes_max: number;
    declencheur_commission_vente: string;
    declencheurs_commission_vente_options: DeclencheurOption[];
    /** PARRAIN-022 : AAAA-MM-JJ, null = garde-fou pas encore activé. */
    repartition_parrain_obligatoire_du: string | null;
    annulation_exceptionnelle_confirmation: string;
    annulation_exceptionnelle_confirmation_options: ModeConfirmationOption[];
    /** `parametres.update` ET `ventes.annuler_exceptionnel` — cf. UpdateVenteParametrageController. */
    peut_modifier_confirmation_annulation: boolean;
    /** Retour de livraison (ADR 0082) : le déclarant peut réceptionner son propre retour. */
    retour_reception_par_declarant: boolean;
    /** `parametres.update` ET `ventes.receptionner_retour` — cf. UpdateVenteParametrageController. */
    peut_modifier_reception_par_declarant: boolean;
    /** Acompte des précommandes (ADR 0019, D6) : règle configurable, taux saisi librement. */
    /** null tant que l'organisation n'a pas choisi : création de précommandes bloquée. */
    precommande_acompte_obligatoire: boolean | null;
    precommande_acompte_min_pct: number;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Parametres', href: '/settings/profile' },
    { title: 'Parametrage ventes', href: '/settings/ventes' },
];

const toast = useToast();
const page = usePage();
const flashSuccess = computed(
    () => (page.props.flash as Record<string, string>)?.success ?? null,
);

const form = useForm({
    quantity_edit_role_names: props.roles
        .filter((role) => role.can_update_quantite && !role.locked)
        .map((role) => role.name),
    price_edit_role_names: props.roles
        .filter((role) => role.can_update_prix_unitaire && !role.locked)
        .map((role) => role.name),
    autoriser_saisie_dessous_qte_max: props.autoriser_saisie_dessous_qte_max,
    controle_impayes_actif: props.controle_impayes_actif,
    seuil_impayes_max: props.seuil_impayes_max,
    declencheur_commission_vente: props.declencheur_commission_vente,
    repartition_parrain_obligatoire_du:
        props.repartition_parrain_obligatoire_du ?? '',
    annulation_exceptionnelle_confirmation:
        props.annulation_exceptionnelle_confirmation,
    retour_reception_par_declarant: props.retour_reception_par_declarant,
    precommande_acompte_obligatoire: props.precommande_acompte_obligatoire,
    precommande_acompte_min_pct: props.precommande_acompte_min_pct,
});

// Acompte obligatoire ⇒ taux strictement positif (refusé aussi côté serveur).
const tauxAcompteInvalide = computed(
    () =>
        form.precommande_acompte_obligatoire &&
        !(form.precommande_acompte_min_pct >= 1),
);

type EditableRoleField = 'quantity_edit_role_names' | 'price_edit_role_names';

function roleEnabled(roleName: string, field: EditableRoleField): boolean {
    return form[field].includes(roleName);
}

/**
 * `role.locked` ne veut plus seulement dire "super_admin, toujours vrai" : un rôle système
 * (manager/commerciale/comptable/admin_entreprise) verrouillé pour cet acteur peut très bien
 * valoir false — afficher son état réel (`can_update_quantite`/`can_update_prix_unitaire`)
 * plutôt que de forcer "activé" comme le faisait l'ancien `role.locked || roleEnabled(...)`.
 */
function isRoleFieldOn(role: RoleQuantite, field: EditableRoleField): boolean {
    if (role.locked) {
        return field === 'quantity_edit_role_names'
            ? role.can_update_quantite
            : role.can_update_prix_unitaire;
    }

    return roleEnabled(role.name, field);
}

function toggleRole(role: RoleQuantite, field: EditableRoleField) {
    if (role.locked) {
        return;
    }

    if (roleEnabled(role.name, field)) {
        form[field] = form[field].filter((name) => name !== role.name);

        return;
    }

    form[field] = [...form[field], role.name];
}

function submit() {
    // Tant que l'acompte n'a pas été choisi, rien n'est envoyé pour les précommandes : enregistrer un
    // autre paramètre ne doit jamais les configurer à la place de l'organisation.
    form.transform((data) =>
        data.precommande_acompte_obligatoire === null
            ? {
                  ...data,
                  precommande_acompte_obligatoire: undefined,
                  precommande_acompte_min_pct: undefined,
              }
            : data,
    ).put('/settings/ventes', {
        preserveScroll: true,
        onSuccess: () => {
            toast.add({
                severity: 'success',
                summary: 'Paramétrage ventes mis à jour',
                life: 3000,
            });
        },
    });
}

// ── Formatage seuil impayés ───────────────────────────────────────────────────
function formatSeuil(val: number): string {
    return val > 0 ? new Intl.NumberFormat('fr-FR').format(val) : '';
}

const seuilDisplay = ref(formatSeuil(props.seuil_impayes_max));

watch(
    () => form.seuil_impayes_max,
    (val) => {
        if (document.activeElement?.id !== 'seuil-impayes-input') {
            seuilDisplay.value = formatSeuil(val);
        }
    },
);

function onSeuilInput(e: Event) {
    const raw = (e.target as HTMLInputElement).value.replace(/\D/g, '');
    form.seuil_impayes_max = raw ? parseInt(raw, 10) : 0;
}

function onSeuilFocus() {
    seuilDisplay.value =
        form.seuil_impayes_max > 0 ? String(form.seuil_impayes_max) : '';
}

function onSeuilBlur() {
    seuilDisplay.value = formatSeuil(form.seuil_impayes_max);
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Parametrage ventes" />

        <SettingsLayout>
            <div class="space-y-6">
                <HeadingSmall
                    title="Parametrage ventes"
                    description="Configurez les regles de creation de commandes et de commission."
                />

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <ShieldCheck class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Profils autorises a modifier la quantite
                        </h3>
                    </div>

                    <div class="divide-y">
                        <div
                            v-for="role in roles"
                            :key="role.name"
                            class="flex items-center justify-between gap-4 px-5 py-4"
                        >
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-foreground">
                                    {{ role.label }}
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    {{ role.name }}
                                </p>
                            </div>

                            <button
                                type="button"
                                role="switch"
                                :aria-checked="
                                    isRoleFieldOn(
                                        role,
                                        'quantity_edit_role_names',
                                    )
                                "
                                :disabled="role.locked || form.processing"
                                class="relative inline-flex h-6 w-11 shrink-0 rounded-full border-2 border-transparent transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                :class="
                                    isRoleFieldOn(
                                        role,
                                        'quantity_edit_role_names',
                                    )
                                        ? 'bg-primary'
                                        : 'bg-input'
                                "
                                @click="
                                    toggleRole(role, 'quantity_edit_role_names')
                                "
                            >
                                <span
                                    class="pointer-events-none block h-5 w-5 rounded-full bg-background shadow-lg ring-0 transition-transform"
                                    :class="
                                        isRoleFieldOn(
                                            role,
                                            'quantity_edit_role_names',
                                        )
                                            ? 'translate-x-5'
                                            : 'translate-x-0'
                                    "
                                />
                            </button>
                        </div>
                    </div>
                </div>

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <Lock class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Profils autorises a modifier le prix unitaire
                        </h3>
                    </div>

                    <div class="divide-y">
                        <div
                            v-for="role in roles"
                            :key="`price-${role.name}`"
                            class="flex items-center justify-between gap-4 px-5 py-4"
                        >
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-foreground">
                                    {{ role.label }}
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    {{ role.name }}
                                </p>
                            </div>

                            <button
                                type="button"
                                role="switch"
                                :aria-checked="
                                    isRoleFieldOn(role, 'price_edit_role_names')
                                "
                                :disabled="role.locked || form.processing"
                                class="relative inline-flex h-6 w-11 shrink-0 rounded-full border-2 border-transparent transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                :class="
                                    isRoleFieldOn(role, 'price_edit_role_names')
                                        ? 'bg-primary'
                                        : 'bg-input'
                                "
                                @click="
                                    toggleRole(role, 'price_edit_role_names')
                                "
                            >
                                <span
                                    class="pointer-events-none block h-5 w-5 rounded-full bg-background shadow-lg ring-0 transition-transform"
                                    :class="
                                        isRoleFieldOn(
                                            role,
                                            'price_edit_role_names',
                                        )
                                            ? 'translate-x-5'
                                            : 'translate-x-0'
                                    "
                                />
                            </button>
                        </div>
                    </div>
                </div>

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <PackageCheck class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Quantite de chargement
                        </h3>
                    </div>

                    <div
                        class="flex items-center justify-between gap-4 px-5 py-4"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-foreground">
                                Autoriser la saisie en dessous de la quantite
                                maximale
                            </p>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Si desactive, chaque commande doit remplir
                                exactement la capacite du vehicule.
                            </p>
                        </div>

                        <button
                            type="button"
                            role="switch"
                            :aria-checked="
                                form.autoriser_saisie_dessous_qte_max
                            "
                            :disabled="form.processing"
                            class="relative inline-flex h-6 w-11 shrink-0 rounded-full border-2 border-transparent transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                            :class="
                                form.autoriser_saisie_dessous_qte_max
                                    ? 'bg-primary'
                                    : 'bg-input'
                            "
                            @click="
                                form.autoriser_saisie_dessous_qte_max =
                                    !form.autoriser_saisie_dessous_qte_max
                            "
                        >
                            <span
                                class="pointer-events-none block h-5 w-5 rounded-full bg-background shadow-lg ring-0 transition-transform"
                                :class="
                                    form.autoriser_saisie_dessous_qte_max
                                        ? 'translate-x-5'
                                        : 'translate-x-0'
                                "
                            />
                        </button>
                    </div>
                </div>

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <HandCoins class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Commissions
                        </h3>
                    </div>

                    <div class="space-y-2 px-5 py-4">
                        <p class="text-sm font-medium text-foreground">
                            Commission de vente — générer la commission
                        </p>
                        <p class="text-xs text-muted-foreground">
                            Ce paramètre détermine à quel moment la commission
                            de vente naît. Elle naît toujours au statut « Créée
                            » et ne devient payable qu'après validation de la
                            période de paiement.
                        </p>
                        <div
                            class="flex flex-col gap-3 pt-1 sm:flex-row sm:gap-6"
                        >
                            <label
                                v-for="option in declencheurs_commission_vente_options"
                                :key="`vente-${option.value}`"
                                class="flex cursor-pointer items-center gap-2"
                            >
                                <RadioButton
                                    :model-value="
                                        form.declencheur_commission_vente
                                    "
                                    :value="option.value"
                                    :disabled="form.processing"
                                    @update:model-value="
                                        form.declencheur_commission_vente =
                                            option.value
                                    "
                                />
                                <span class="text-sm">{{ option.label }}</span>
                            </label>
                        </div>
                    </div>

                    <div class="space-y-2 border-t px-5 py-4">
                        <label
                            for="repartition-parrain-obligatoire-du"
                            class="text-sm font-medium text-foreground"
                        >
                            Part du parrain — répartition obligatoire à partir
                            du
                        </label>
                        <p class="text-xs text-muted-foreground">
                            À partir de cette date, une vente est refusée sur un
                            partage dont la part du parrain n'a pas été répartie
                            (0 GNF jamais confirmé). Avant, l'état « À répartir
                            » s'affiche sans bloquer : le temps de répartir les
                            véhicules déjà parrainés (filtre « Part du parrain »
                            de la liste des véhicules). Laissez vide pour ne pas
                            encore bloquer.
                        </p>
                        <input
                            id="repartition-parrain-obligatoire-du"
                            v-model="form.repartition_parrain_obligatoire_du"
                            type="date"
                            :disabled="form.processing"
                            class="h-9 rounded-md border bg-background px-3 text-sm"
                            data-testid="repartition-parrain-obligatoire-du"
                        />
                        <p
                            v-if="
                                form.errors.repartition_parrain_obligatoire_du
                            "
                            class="text-xs text-destructive"
                        >
                            {{ form.errors.repartition_parrain_obligatoire_du }}
                        </p>
                    </div>
                </div>

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <AlertTriangle class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Controle des impayes
                        </h3>
                    </div>

                    <div
                        class="flex items-center justify-between gap-4 px-5 py-4"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-foreground">
                                Activer le blocage sur seuil d'impayes
                            </p>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Si active, la creation de commande est interdite
                                lorsque la dette depasse le seuil applicable :
                                la dette du vehicule si la vente lui est
                                rattachee, sinon celle du client. Certains
                                vehicules peuvent avoir un seuil specifique
                                (page Vehicules), qui remplace alors le seuil
                                global ci-dessous pour eux.
                            </p>
                        </div>

                        <button
                            type="button"
                            role="switch"
                            :aria-checked="form.controle_impayes_actif"
                            :disabled="form.processing"
                            class="relative inline-flex h-6 w-11 shrink-0 rounded-full border-2 border-transparent transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                            :class="
                                form.controle_impayes_actif
                                    ? 'bg-primary'
                                    : 'bg-input'
                            "
                            @click="
                                form.controle_impayes_actif =
                                    !form.controle_impayes_actif
                            "
                        >
                            <span
                                class="pointer-events-none block h-5 w-5 rounded-full bg-background shadow-lg ring-0 transition-transform"
                                :class="
                                    form.controle_impayes_actif
                                        ? 'translate-x-5'
                                        : 'translate-x-0'
                                "
                            />
                        </button>
                    </div>

                    <div class="border-t px-5 py-4">
                        <div class="flex items-center gap-4">
                            <div class="min-w-0 flex-1">
                                <p
                                    class="text-sm font-medium"
                                    :class="
                                        form.controle_impayes_actif
                                            ? 'text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    Seuil maximum de dette autorise (GNF)
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    La commande est bloquee si la dette depasse
                                    ce montant. 0 = aucune dette toleree.
                                </p>
                            </div>
                            <div class="relative">
                                <input
                                    id="seuil-impayes-input"
                                    type="text"
                                    inputmode="numeric"
                                    :value="seuilDisplay"
                                    placeholder="0"
                                    :disabled="
                                        !form.controle_impayes_actif ||
                                        form.processing
                                    "
                                    class="w-52 rounded-md border bg-background py-2 pr-14 pl-3 text-right text-lg font-bold tabular-nums shadow-sm focus:ring-2 focus:ring-ring focus:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                    @input="onSeuilInput"
                                    @focus="onSeuilFocus"
                                    @blur="onSeuilBlur"
                                />
                                <span
                                    class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm font-medium text-muted-foreground"
                                    >GNF</span
                                >
                            </div>
                        </div>
                    </div>
                </div>

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <ShieldAlert class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Confirmation des annulations exceptionnelles
                        </h3>
                    </div>

                    <div class="space-y-3 px-5 py-4">
                        <p class="text-xs text-muted-foreground">
                            Choisissez le niveau de confirmation requis pour les
                            annulations exceptionnelles.
                        </p>

                        <label
                            v-for="option in annulation_exceptionnelle_confirmation_options"
                            :key="`annulation-${option.value}`"
                            class="flex items-start gap-3"
                            :class="
                                peut_modifier_confirmation_annulation
                                    ? 'cursor-pointer'
                                    : 'cursor-not-allowed opacity-70'
                            "
                        >
                            <RadioButton
                                :model-value="
                                    form.annulation_exceptionnelle_confirmation
                                "
                                :value="option.value"
                                :input-id="`annulation-confirmation-${option.value}`"
                                :disabled="
                                    form.processing ||
                                    !peut_modifier_confirmation_annulation
                                "
                                class="mt-0.5"
                                @update:model-value="
                                    form.annulation_exceptionnelle_confirmation =
                                        option.value
                                "
                            />
                            <span>
                                <span
                                    class="block text-sm font-medium text-foreground"
                                    >{{ option.label }}</span
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ option.description }}</span
                                >
                            </span>
                        </label>

                        <p
                            v-if="
                                form.annulation_exceptionnelle_confirmation ===
                                'email_code'
                            "
                            class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300"
                        >
                            Attention : cette option nécessite un service
                            d'envoi d'e-mails fonctionnel.
                        </p>
                        <p
                            v-else
                            class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300"
                        >
                            La confirmation simple réduit le niveau de contrôle
                            de cette opération sensible.
                        </p>

                        <p
                            v-if="!peut_modifier_confirmation_annulation"
                            class="text-xs text-muted-foreground"
                        >
                            Seul un utilisateur autorisé à effectuer les
                            annulations exceptionnelles peut modifier ce
                            réglage.
                        </p>
                    </div>
                </div>

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <RotateCcw class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Retours de livraison
                        </h3>
                    </div>

                    <div class="space-y-2 px-5 py-4">
                        <label
                            for="retour-reception-par-declarant"
                            class="flex items-start gap-3"
                            :class="
                                peut_modifier_reception_par_declarant
                                    ? 'cursor-pointer'
                                    : 'cursor-not-allowed opacity-70'
                            "
                        >
                            <input
                                id="retour-reception-par-declarant"
                                v-model="form.retour_reception_par_declarant"
                                type="checkbox"
                                :disabled="
                                    form.processing ||
                                    !peut_modifier_reception_par_declarant
                                "
                                class="mt-0.5 h-4 w-4 rounded border-input"
                            />
                            <span>
                                <span
                                    class="block text-sm font-medium text-foreground"
                                    >Autoriser la personne qui a déclaré un
                                    retour à le réceptionner elle-même</span
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >Par défaut, un autre utilisateur habilité
                                    doit compter la marchandise revenue. Chaque
                                    réception faite par le déclarant reste
                                    signalée sur la vente.</span
                                >
                            </span>
                        </label>
                        <p
                            v-if="!peut_modifier_reception_par_declarant"
                            class="text-xs text-muted-foreground"
                        >
                            Seul un utilisateur autorisé à réceptionner les
                            retours peut modifier ce réglage.
                        </p>
                    </div>
                </div>

                <div class="overflow-hidden rounded-xl border bg-card">
                    <div
                        class="flex items-center gap-2 border-b bg-muted/30 px-5 py-3"
                    >
                        <CalendarClock class="h-4 w-4 text-muted-foreground" />
                        <h3 class="text-sm font-semibold text-foreground">
                            Précommandes
                        </h3>
                    </div>

                    <div
                        v-if="form.precommande_acompte_obligatoire === null"
                        role="status"
                        class="border-b border-amber-200 bg-amber-50 px-5 py-3 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300"
                    >
                        Non configuré : la création de précommandes reste
                        bloquée tant que vous n'avez pas choisi si l'acompte est
                        obligatoire.
                    </div>

                    <div
                        class="flex flex-wrap items-center justify-between gap-4 px-5 py-4"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-foreground">
                                Acompte obligatoire
                            </p>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Oui : une précommande n'est enregistrée qu'avec
                                un acompte au moins égal au taux ci-dessous. Non
                                : elle peut être enregistrée sans acompte.
                            </p>
                        </div>

                        <div class="grid grid-cols-2 gap-2">
                            <Button
                                v-for="choix in [
                                    { valeur: true, libelle: 'Oui' },
                                    { valeur: false, libelle: 'Non' },
                                ]"
                                :key="choix.libelle"
                                type="button"
                                size="sm"
                                :variant="
                                    form.precommande_acompte_obligatoire ===
                                    choix.valeur
                                        ? 'default'
                                        : 'outline'
                                "
                                :disabled="form.processing"
                                @click="
                                    form.precommande_acompte_obligatoire =
                                        choix.valeur
                                "
                            >
                                {{ choix.libelle }}
                            </Button>
                        </div>
                    </div>

                    <div class="border-t px-5 py-4">
                        <label
                            for="precommande_acompte_min_pct"
                            class="block text-sm font-medium text-foreground"
                        >
                            Taux d'acompte (%)
                        </label>
                        <p class="mt-0.5 text-xs text-muted-foreground">
                            Pourcentage du total de la précommande, saisi
                            librement (1 à 100 % quand l'acompte est
                            obligatoire).
                        </p>
                        <div class="relative mt-2 w-40">
                            <input
                                id="precommande_acompte_min_pct"
                                v-model.number="
                                    form.precommande_acompte_min_pct
                                "
                                type="number"
                                min="0"
                                max="100"
                                step="1"
                                :disabled="form.processing"
                                class="h-10 w-full rounded-md border border-input bg-background pr-9 pl-3 text-sm tabular-nums"
                                :class="{
                                    'border-destructive':
                                        tauxAcompteInvalide ||
                                        form.errors.precommande_acompte_min_pct,
                                }"
                            />
                            <span
                                class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm font-medium text-muted-foreground"
                                >%</span
                            >
                        </div>
                        <p
                            v-if="form.errors.precommande_acompte_min_pct"
                            class="mt-1 text-xs text-destructive"
                        >
                            {{ form.errors.precommande_acompte_min_pct }}
                        </p>
                        <p
                            v-else-if="tauxAcompteInvalide"
                            class="mt-1 text-xs text-destructive"
                        >
                            Quand l'acompte est obligatoire, son taux doit être
                            supérieur à 0 %.
                        </p>
                    </div>
                </div>

                <div
                    v-if="flashSuccess"
                    class="rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300"
                >
                    {{ flashSuccess }}
                </div>

                <div class="flex justify-end">
                    <Button
                        :disabled="
                            form.processing ||
                            !form.isDirty ||
                            tauxAcompteInvalide
                        "
                        @click="submit"
                    >
                        Enregistrer
                    </Button>
                </div>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
