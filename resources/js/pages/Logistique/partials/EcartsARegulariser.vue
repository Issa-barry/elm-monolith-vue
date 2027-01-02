<script setup lang="ts">
import StatusDot from '@/components/StatusDot.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { ENTETE_CLE_OPERATION, useCleOperation } from '@/lib/cleOperation';
import { formatGNF } from '@/lib/utils';
import { router } from '@inertiajs/vue3';
import { PackageCheck, Scale, Undo2 } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import InputNumber from 'primevue/inputnumber';
import Textarea from 'primevue/textarea';
import { useToast } from 'primevue/usetoast';
import { computed, ref, watch } from 'vue';

/**
 * Section « Écarts à régulariser » de la fiche d'un transfert (ADR 0081, REGUL-001 à 006) :
 * parts à régulariser des réceptions actives, décisions prises et compensations. Les actions
 * affichées sont celles que le serveur permet (permission de la décision et sites couverts) ; il
 * revérifie tout à l'envoi. Un surplus de réception montre le traitement proposé par le
 * réceptionnaire et, s'il est renvoyé au site source, la confirmation de son arrivée (révision du
 * 20/12/2026).
 */

export interface DecisionPossible {
    value: string;
    label: string;
    commentaire_obligatoire: boolean;
}

/** Effet de la compensation calculé par le serveur, qui le recalcule à l'envoi (ADR 0084, TRL-035). */
export interface ApercuCompensation {
    mouvements: {
        cote: 'source' | 'destination';
        site: string | null;
        sens: 'entree' | 'sortie';
        quantite: number;
    }[];
    /** Null : variante non valorisée, ou aucun mouvement de stock. */
    valorisation: {
        quantite_avant: number;
        quantite_apres: number;
        valeur_avant: number;
        valeur_apres: number;
        cout_moyen_avant: number;
        cout_moyen_apres: number;
    } | null;
    /** Raison pour laquelle le serveur refusera la compensation. */
    refus: string | null;
    rouvre_transfert: boolean;
    vehicule_bloque: string | null;
}

export interface DecisionPrise {
    id: string;
    decision: string;
    decision_label: string;
    quantite: number;
    commentaire: string | null;
    auteur: string | null;
    decide_at: string | null;
    compensee: boolean;
    compensee_at: string | null;
    compensation_motif: string | null;
    compensation_auteur: string | null;
    peut_compenser: boolean;
    apercu_compensation?: ApercuCompensation | null;
    /** Surplus renvoyé au site source : date de la confirmation de son arrivée. */
    arrivee_confirmee_at?: string | null;
    peut_confirmer_arrivee?: boolean;
}

export interface PartARegulariser {
    id: string;
    produit: string;
    motif: string;
    motif_label: string;
    quantite: number;
    quantite_en_attente: number;
    commentaire: string | null;
    statut: string | null;
    statut_label: string | null;
    constate_par: string | null;
    constate_at: string | null;
    vehicule: string | null;
    /** Équipe du constat : identifiant seulement (traçabilité), aucun nom affichable. */
    equipe_livraison_id: string | null;
    /** Surplus de réception (hors stock) et traitement proposé à la réception. */
    est_excedent?: boolean;
    traitement_propose?: string | null;
    traitement_propose_label?: string | null;
    traitement_propose_commentaire?: string | null;
    decisions_possibles: DecisionPossible[];
    decisions: DecisionPrise[];
}

export interface Regularisations {
    parts: PartARegulariser[];
    raison_decision_impossible: string | null;
    raison_invalidation_impossible: string | null;
}

const props = defineProps<{
    transfertId: number | string;
    regularisations: Regularisations;
    siteSourceNom: string | null;
    siteDestinationNom: string | null;
}>();

const toast = useToast();

const enAttente = computed(() =>
    props.regularisations.parts.reduce(
        (total, p) => total + p.quantite_en_attente,
        0,
    ),
);

const source = computed(() => props.siteSourceNom ?? 'le site source');
const destination = computed(
    () => props.siteDestinationNom ?? 'la destination',
);

/** Effet de la décision sur le stock, rappelé avant l'envoi. */
function effet(decision: string, quantite: number): string {
    switch (decision) {
        case 'provenance_source_confirmee':
            return `Sortie de ${quantite} à ${source.value} et entrée de ${quantite} à ${destination.value}.`;
        case 'provenance_inconnue':
            return `Entrée de ${quantite} à ${destination.value}, sans sortie à ${source.value}.`;
        case 'retrouve_site_source':
            return `Entrée de ${quantite} à ${source.value} : la marchandise n'est jamais partie.`;
        case 'classee_sans_suite':
            return 'Aucun mouvement de stock.';
        case 'retour_surplus':
            return `Aucun mouvement de stock : pour le système, le surplus n'a jamais quitté ${source.value}. Son arrivée sera à confirmer.`;
        default:
            return '';
    }
}

// ── Arrivée d'un surplus retourné ────────────────────────────────────────────

const arriveeEnCours = ref<string | null>(null);

function confirmerArrivee(part: PartARegulariser, d: DecisionPrise): void {
    if (arriveeEnCours.value !== null) return;
    arriveeEnCours.value = d.id;

    router.post(
        `/backoffice/logistique/${props.transfertId}/regularisations/${d.id}/arrivee`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                toast.add({
                    severity: 'success',
                    summary: 'Arrivée confirmée',
                    detail: `${part.produit} : le surplus est revenu à ${source.value}.`,
                    life: 4000,
                });
            },
            onError: (errors) => {
                toast.add({
                    severity: 'error',
                    summary: 'Arrivée non confirmée',
                    detail: (Object.values(errors).flat() as string[]).join(
                        ' ',
                    ),
                    life: 6000,
                });
            },
            onFinish: () => {
                arriveeEnCours.value = null;
            },
        },
    );
}

// ── Décision ─────────────────────────────────────────────────────────────────

const partEnCours = ref<PartARegulariser | null>(null);
const decision = ref<string | null>(null);
const quantite = ref<number | null>(null);
const commentaire = ref('');
const processing = ref(false);
const erreurs = ref<string[]>([]);

const optionChoisie = computed(
    () =>
        partEnCours.value?.decisions_possibles.find(
            (d) => d.value === decision.value,
        ) ?? null,
);

const peutDecider = computed(
    () =>
        optionChoisie.value !== null &&
        (quantite.value ?? 0) >= 1 &&
        (quantite.value ?? 0) <=
            (partEnCours.value?.quantite_en_attente ?? 0) &&
        (!optionChoisie.value.commentaire_obligatoire ||
            commentaire.value.trim() !== ''),
);

function ouvrirDecision(part: PartARegulariser): void {
    partEnCours.value = part;
    decision.value =
        part.decisions_possibles.length === 1
            ? part.decisions_possibles[0].value
            : null;
    quantite.value = part.quantite_en_attente;
    commentaire.value = '';
    erreurs.value = [];
}

function fermerDecision(value: boolean): void {
    // Fermeture bloquée pendant l'envoi : la décision est peut-être déjà enregistrée.
    if (!value && !processing.value) partEnCours.value = null;
}

function envoyerDecision(): void {
    const part = partEnCours.value;
    if (!part || processing.value || !peutDecider.value) return;
    processing.value = true;
    erreurs.value = [];
    const libelle = optionChoisie.value?.label ?? 'Décision';

    router.post(
        `/backoffice/logistique/${props.transfertId}/ecarts/${part.id}/regularisations`,
        {
            decision: decision.value,
            quantite: quantite.value,
            commentaire: commentaire.value.trim() || null,
            // Quantité vue : refusée par le serveur si une autre décision ou un retour l'a changée.
            en_attente: part.quantite_en_attente,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                partEnCours.value = null;
                toast.add({
                    severity: 'success',
                    summary: 'Écart régularisé',
                    detail: `${libelle} : ${part.produit}.`,
                    life: 4000,
                });
            },
            onError: (errors) => {
                erreurs.value = Object.values(errors).flat() as string[];
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}

// ── Compensation ─────────────────────────────────────────────────────────────

const decisionACompenser = ref<{
    part: PartARegulariser;
    decision: DecisionPrise;
} | null>(null);
const motifCompensation = ref('');
const cleCompensation = useCleOperation();

const apercu = computed(
    () => decisionACompenser.value?.decision.apercu_compensation ?? null,
);

/** Ce qui empêche la validation, affiché à côté du bouton. */
const compensationBloquee = computed(() => {
    if (apercu.value?.refus) return 'Compensation impossible.';
    return motifCompensation.value.trim() === '' ? 'Indiquez le motif.' : null;
});

// Un refus du serveur disparaît dès que le motif est repris.
watch(motifCompensation, () => {
    erreurs.value = [];
});

function ouvrirCompensation(part: PartARegulariser, d: DecisionPrise): void {
    decisionACompenser.value = { part, decision: d };
    motifCompensation.value = '';
    cleCompensation.reinitialiser();
    erreurs.value = [];
}

function fermerCompensation(value: boolean): void {
    if (!value && !processing.value) decisionACompenser.value = null;
}

function envoyerCompensation(): void {
    const cible = decisionACompenser.value;
    if (!cible || processing.value || compensationBloquee.value !== null)
        return;
    processing.value = true;
    erreurs.value = [];
    const saisie = { motif: motifCompensation.value.trim() };

    router.post(
        `/backoffice/logistique/${props.transfertId}/regularisations/${cible.decision.id}/compensation`,
        saisie,
        {
            preserveScroll: true,
            headers: {
                [ENTETE_CLE_OPERATION]: cleCompensation.pour({
                    ...saisie,
                    decision: cible.decision.id,
                }),
            },
            onSuccess: () => {
                decisionACompenser.value = null;
                toast.add({
                    severity: 'success',
                    summary: 'Régularisation compensée',
                    detail: `${cible.part.produit} : l'écart est de nouveau à régulariser.`,
                    life: 4000,
                });
            },
            onError: (errors) => {
                erreurs.value = Object.values(errors).flat() as string[];
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}

/** Effet de la compensation : l'inverse des mouvements de la décision. */
function effetCompensation(d: DecisionPrise): string {
    switch (d.decision) {
        case 'provenance_source_confirmee':
            return `Entrée de ${d.quantite} à ${source.value} et sortie de ${d.quantite} à ${destination.value}.`;
        case 'provenance_inconnue':
            return `Sortie de ${d.quantite} à ${destination.value}.`;
        case 'retrouve_site_source':
        case 'retour_site_source':
            return `Sortie de ${d.quantite} à ${source.value}.`;
        default:
            return 'Aucun mouvement de stock.';
    }
}
</script>

<template>
    <div
        data-testid="logistique-ecarts-a-regulariser"
        class="overflow-hidden rounded-xl border bg-card shadow-sm"
    >
        <div
            class="flex items-center justify-between gap-2 border-b px-5 py-3.5"
        >
            <h2
                class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
            >
                Écarts à régulariser
            </h2>
            <span class="text-xs text-muted-foreground tabular-nums"
                >{{ enAttente }} en attente</span
            >
        </div>

        <p
            v-if="regularisations.raison_decision_impossible && enAttente > 0"
            data-testid="regularisation-fermee"
            class="border-b bg-sky-50 px-5 py-2.5 text-xs text-sky-800 dark:bg-sky-950 dark:text-sky-300"
        >
            {{ regularisations.raison_decision_impossible }}
        </p>

        <ul class="divide-y">
            <li
                v-for="part in regularisations.parts"
                :key="part.id"
                :data-testid="`part-a-regulariser-${part.id}`"
                class="space-y-2 px-5 py-3 text-sm"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-medium"
                        >{{ part.produit }} ·
                        <template v-if="part.est_excedent">Surplus · </template
                        >{{ part.motif_label }} ·
                        <span class="tabular-nums">{{ part.quantite }}</span>
                    </span>
                    <div class="flex items-center gap-3">
                        <StatusDot
                            v-if="part.statut"
                            :status="part.statut"
                            :label="part.statut_label ?? part.statut"
                        />
                        <Button
                            v-if="
                                part.quantite_en_attente > 0 &&
                                part.decisions_possibles.length
                            "
                            size="sm"
                            variant="outline"
                            :data-testid="`regulariser-${part.id}`"
                            @click="ouvrirDecision(part)"
                        >
                            <Scale class="mr-1.5 h-4 w-4" />
                            Régulariser
                        </Button>
                    </div>
                </div>
                <p class="text-xs text-muted-foreground">
                    <span class="tabular-nums"
                        >{{ part.quantite_en_attente }} en attente</span
                    >
                    <template v-if="part.constate_par">
                        · constaté par {{ part.constate_par }}</template
                    >
                    <template v-if="part.constate_at">
                        le {{ part.constate_at }}</template
                    >
                    <template v-if="part.vehicule">
                        · {{ part.vehicule }}</template
                    >
                </p>
                <p v-if="part.commentaire" class="text-xs italic">
                    « {{ part.commentaire }} »
                </p>
                <p
                    v-if="part.traitement_propose_label"
                    :data-testid="`proposition-${part.id}`"
                    class="text-xs text-muted-foreground"
                >
                    Proposé à la réception :
                    <span class="font-medium text-foreground">{{
                        part.traitement_propose_label
                    }}</span>
                    <template v-if="part.traitement_propose_commentaire">
                        · «
                        {{ part.traitement_propose_commentaire }} »</template
                    >
                </p>

                <ul
                    v-if="part.decisions.length"
                    class="space-y-1.5 border-l-2 pl-3"
                >
                    <li
                        v-for="d in part.decisions"
                        :key="d.id"
                        :data-testid="`decision-${d.id}`"
                        class="text-xs"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <span
                                :class="
                                    d.compensee
                                        ? 'text-muted-foreground line-through'
                                        : 'font-medium'
                                "
                                >{{ d.decision_label }} ·
                                <span class="tabular-nums">{{
                                    d.quantite
                                }}</span></span
                            >
                            <div class="flex items-center gap-1">
                                <Button
                                    v-if="d.peut_confirmer_arrivee"
                                    size="sm"
                                    variant="outline"
                                    :data-testid="`confirmer-arrivee-${d.id}`"
                                    :disabled="arriveeEnCours !== null"
                                    @click="confirmerArrivee(part, d)"
                                >
                                    <span
                                        v-if="arriveeEnCours === d.id"
                                        class="mr-1.5 inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"
                                    />
                                    <PackageCheck
                                        v-else
                                        class="mr-1.5 h-4 w-4"
                                    />
                                    Confirmer l'arrivée
                                </Button>
                                <Button
                                    v-if="d.peut_compenser"
                                    size="sm"
                                    variant="ghost"
                                    :data-testid="`compenser-${d.id}`"
                                    @click="ouvrirCompensation(part, d)"
                                >
                                    <Undo2 class="mr-1.5 h-4 w-4" />
                                    Compenser
                                </Button>
                            </div>
                        </div>
                        <p class="text-muted-foreground">
                            <template v-if="d.auteur">{{ d.auteur }}</template>
                            <template v-if="d.decide_at">
                                · {{ d.decide_at }}</template
                            >
                            <template v-if="d.commentaire">
                                · « {{ d.commentaire }} »</template
                            >
                        </p>
                        <p
                            v-if="
                                d.decision === 'retour_surplus' && !d.compensee
                            "
                            class="text-muted-foreground"
                        >
                            {{
                                d.arrivee_confirmee_at
                                    ? `Arrivée au site source confirmée le ${d.arrivee_confirmee_at}`
                                    : 'Arrivée au site source à confirmer'
                            }}
                        </p>
                        <p
                            v-if="d.compensee"
                            class="text-amber-700 dark:text-amber-400"
                        >
                            Compensée
                            <template v-if="d.compensee_at"
                                >le {{ d.compensee_at }}</template
                            >
                            <template v-if="d.compensation_auteur">
                                par {{ d.compensation_auteur }}</template
                            >
                            <template v-if="d.compensation_motif">
                                : « {{ d.compensation_motif }} »</template
                            >
                        </p>
                    </li>
                </ul>
            </li>
        </ul>

        <!-- Décision de régularisation -->
        <Dialog
            :visible="partEnCours !== null"
            modal
            header="Régulariser un écart"
            :style="{ width: 'min(560px, 94vw)' }"
            :draggable="false"
            :resizable="false"
            :closable="!processing"
            :close-on-escape="!processing"
            @update:visible="fermerDecision"
        >
            <template v-if="partEnCours">
                <p class="mb-4 text-sm text-muted-foreground">
                    {{ partEnCours.produit }} · {{ partEnCours.motif_label }} ·
                    {{ partEnCours.quantite_en_attente }} en attente. Une
                    décision ne se modifie pas : elle se compense.
                </p>

                <div
                    v-if="erreurs.length"
                    class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-950"
                >
                    <p
                        v-for="err in erreurs"
                        :key="err"
                        class="text-sm text-red-700 dark:text-red-400"
                    >
                        {{ err }}
                    </p>
                </div>

                <fieldset class="mb-4 space-y-2">
                    <legend
                        class="mb-1 text-xs font-medium text-muted-foreground"
                    >
                        Décision *
                    </legend>
                    <label
                        v-for="option in partEnCours.decisions_possibles"
                        :key="option.value"
                        class="flex cursor-pointer items-start gap-2 rounded-lg border px-3 py-2 text-sm has-[:checked]:border-primary"
                    >
                        <input
                            v-model="decision"
                            type="radio"
                            name="decision-regularisation"
                            :value="option.value"
                            :disabled="processing"
                            class="mt-1"
                        />
                        <span>
                            <span class="font-medium">{{ option.label }}</span>
                            <span class="block text-xs text-muted-foreground">{{
                                effet(
                                    option.value,
                                    quantite ?? partEnCours.quantite_en_attente,
                                )
                            }}</span>
                        </span>
                    </label>
                </fieldset>

                <div class="grid gap-4 sm:grid-cols-[140px_1fr]">
                    <div>
                        <label
                            class="mb-1 block text-xs font-medium text-muted-foreground"
                            for="regularisation-quantite"
                        >
                            Quantité *
                        </label>
                        <InputNumber
                            v-model="quantite"
                            input-id="regularisation-quantite"
                            :min="1"
                            :max="partEnCours.quantite_en_attente"
                            :use-grouping="false"
                            :disabled="processing"
                            class="w-full"
                            input-class="w-full text-center"
                        />
                    </div>
                    <div>
                        <label
                            class="mb-1 block text-xs font-medium text-muted-foreground"
                            for="regularisation-commentaire"
                        >
                            Commentaire{{
                                optionChoisie?.commentaire_obligatoire
                                    ? ' *'
                                    : ' (optionnel)'
                            }}
                        </label>
                        <Textarea
                            id="regularisation-commentaire"
                            v-model="commentaire"
                            rows="2"
                            maxlength="500"
                            :disabled="processing"
                            class="w-full"
                        />
                    </div>
                </div>
            </template>

            <template #footer>
                <Button
                    variant="outline"
                    :disabled="processing"
                    @click="fermerDecision(false)"
                >
                    Annuler
                </Button>
                <Button
                    data-testid="regularisation-valider"
                    :disabled="processing || !peutDecider"
                    @click="envoyerDecision"
                >
                    <span
                        v-if="processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent"
                    />
                    {{
                        processing
                            ? 'Enregistrement…'
                            : 'Enregistrer la décision'
                    }}
                </Button>
            </template>
        </Dialog>

        <!-- Compensation -->
        <Dialog
            :visible="decisionACompenser !== null"
            modal
            header="Compenser une régularisation"
            :style="{ width: 'min(520px, 94vw)' }"
            :draggable="false"
            :resizable="false"
            :closable="!processing"
            :close-on-escape="!processing"
            @update:visible="fermerCompensation"
        >
            <template v-if="decisionACompenser">
                <p class="mb-2 text-sm">
                    {{ decisionACompenser.decision.decision_label }} ·
                    {{ decisionACompenser.part.produit }} ·
                    {{ decisionACompenser.decision.quantite }}
                </p>
                <p class="mb-4 text-xs text-muted-foreground">
                    {{ effetCompensation(decisionACompenser.decision) }} La
                    décision reste au journal, marquée compensée, et l'écart
                    redevient à régulariser.
                </p>

                <div
                    v-if="apercu"
                    data-testid="compensation-apercu"
                    class="mb-4 space-y-2 text-xs"
                >
                    <table
                        v-if="apercu.valorisation"
                        class="w-full tabular-nums"
                    >
                        <thead class="text-muted-foreground">
                            <tr>
                                <th class="py-1 text-left font-medium">
                                    Stock de l'organisation
                                </th>
                                <th class="py-1 text-right font-medium">
                                    Avant
                                </th>
                                <th class="py-1 text-right font-medium">
                                    Après
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="py-0.5">Quantité</td>
                                <td class="py-0.5 text-right">
                                    {{ apercu.valorisation.quantite_avant }}
                                </td>
                                <td class="py-0.5 text-right">
                                    {{ apercu.valorisation.quantite_apres }}
                                </td>
                            </tr>
                            <tr>
                                <td class="py-0.5">Valeur</td>
                                <td class="py-0.5 text-right">
                                    {{
                                        formatGNF(
                                            apercu.valorisation.valeur_avant,
                                        )
                                    }}
                                </td>
                                <td class="py-0.5 text-right">
                                    {{
                                        formatGNF(
                                            apercu.valorisation.valeur_apres,
                                        )
                                    }}
                                </td>
                            </tr>
                            <tr>
                                <td class="py-0.5">Coût moyen</td>
                                <td class="py-0.5 text-right">
                                    {{
                                        formatGNF(
                                            apercu.valorisation
                                                .cout_moyen_avant,
                                        )
                                    }}
                                </td>
                                <td class="py-0.5 text-right">
                                    {{
                                        formatGNF(
                                            apercu.valorisation
                                                .cout_moyen_apres,
                                        )
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p
                        v-else-if="apercu.mouvements.length"
                        class="text-muted-foreground"
                    >
                        Produit non valorisé : seul le stock change.
                    </p>
                    <p
                        v-if="apercu.rouvre_transfert"
                        data-testid="compensation-rouvre"
                        class="text-amber-700 dark:text-amber-400"
                    >
                        Le transfert, clôturé, reviendra à « Réceptionné »
                        jusqu'à une nouvelle décision.
                    </p>
                    <p
                        v-if="apercu.vehicule_bloque"
                        data-testid="compensation-vehicule-bloque"
                        class="text-amber-700 dark:text-amber-400"
                    >
                        {{ apercu.vehicule_bloque }} ne pourra plus commencer de
                        chargement tant que ce surplus n'est pas de nouveau
                        régularisé.
                    </p>
                    <p
                        v-if="apercu.refus"
                        data-testid="compensation-refus"
                        class="text-red-700 dark:text-red-400"
                    >
                        {{ apercu.refus }}
                    </p>
                </div>

                <div
                    v-if="erreurs.length"
                    class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-950"
                >
                    <p
                        v-for="err in erreurs"
                        :key="err"
                        class="text-sm text-red-700 dark:text-red-400"
                    >
                        {{ err }}
                    </p>
                </div>

                <Label
                    class="mb-1 text-xs font-medium text-muted-foreground"
                    for="compensation-motif"
                    required
                >
                    Motif
                </Label>
                <Textarea
                    id="compensation-motif"
                    v-model="motifCompensation"
                    required
                    rows="2"
                    maxlength="500"
                    :disabled="processing"
                    class="w-full"
                />
            </template>

            <template #footer>
                <span
                    v-if="compensationBloquee && !processing"
                    data-testid="compensation-a-completer"
                    class="mr-auto self-center text-xs text-muted-foreground"
                    >{{ compensationBloquee }}</span
                >
                <Button
                    variant="outline"
                    :disabled="processing"
                    @click="fermerCompensation(false)"
                >
                    Annuler
                </Button>
                <Button
                    data-testid="compensation-valider"
                    :disabled="processing || compensationBloquee !== null"
                    @click="envoyerCompensation"
                >
                    <span
                        v-if="processing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent"
                    />
                    {{ processing ? 'Enregistrement…' : 'Compenser' }}
                </Button>
            </template>
        </Dialog>
    </div>
</template>
