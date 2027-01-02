<script setup lang="ts">
/**
 * Fenêtre commune de saisie des quantités (ADR 0074, ADR 0081) : chargement et réception, ventes et
 * transferts. Chaque quantité est saisie (0 compris), le sens de l'écart est calculé, tout écart a
 * un seul motif choisi dans la liste de l'étape (D8 révisée le 20/12/2026), sans commentaire par
 * ligne (ECLOG-005 révisée). Un commentaire général facultatif, en bas de la fenêtre, est enregistré
 * dans la trace d'activité de l'étape. Chaque étape garde ses références, son plafond, son adresse
 * et son service serveur, seul juge (QualificationEcart) : ces contrôles évitent un aller-retour.
 *
 * À la réception (`surplus`), une quantité au-delà du chargé net est un surplus : calculé, qualifié
 * par son motif sur la ligne, puis traité à une seconde étape qui n'apparaît que s'il y a un surplus
 * (révision du 20/12/2026). Transfert : conserver, retourner ou classer sans suite, simple
 * proposition exécutée à l'accord de la réception. Vente : accepté ou refusé par le client
 * (`consigne-surplus` pour le texte de l'étape).
 *
 * Champs obligatoires (standard A13) : la quantité de chaque ligne (astérisque dans l'en-tête de sa
 * colonne, et dans le libellé de la carte sur téléphone), le motif d'un écart, le traitement d'un
 * surplus et la justification d'un classement sans suite (astérisque sur la ligne ou le bloc, car
 * ils dépendent de la saisie).
 */
import IndicateurObligatoire from '@/components/IndicateurObligatoire.vue';
import MotifEcartSelect from '@/components/stock/MotifEcartSelect.vue';
import SensEcartBadge from '@/components/stock/SensEcartBadge.vue';
import { Button } from '@/components/ui/button';
import {
    type CatalogueMotifsEcart,
    type EtapeEcart,
    type LigneSaisie,
    type TraitementSurplus,
    type TraitementSurplusOption,
    calculerEcart,
    classeEcart,
    commentaireEnvoye,
    ecartsSaisis,
    erreurPlafond,
    erreursSaisie,
    erreursTraitements,
    formaterEcart,
    motifObligatoire,
    motifsProposes,
    surplusDeLigne,
    traitementEnvoye,
} from '@/lib/saisieQuantites';
import { router } from '@inertiajs/vue3';
import { ArrowLeft, ArrowRight, PackageCheck } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import InputNumber from 'primevue/inputnumber';
import Textarea from 'primevue/textarea';
import { useToast } from 'primevue/usetoast';
import { type Component, computed, ref, watch } from 'vue';
import '../../../css/logistique-mobile.css';

/** Quantité affichée pour information (demandée, préparée, chargée, retournée…). */
export interface ColonneReference {
    cle: string;
    libelle: string;
}

export interface LigneAQualifier {
    id: string | number;
    article: string;
    /** Valeurs des colonnes de référence, par clé. */
    valeurs: Record<string, number | null>;
    /** Base de l'écart ; null : aucun écart ne peut être calculé (transfert sans quantité demandée). */
    reference: number | null;
    /**
     * Quantité saisissable maximale ; null ou absent sans plafond. Une saisie au-delà est refusée
     * avec un message (ECLOG-003), jamais ramenée en silence au plafond.
     */
    plafond?: number | null;
    /** Origine du plafond, citée dans le message (« chargé 5, retourné 2 »). */
    detailPlafond?: string | null;
    /** Part demandée − préparée d'une précommande, posée par le serveur (ECLOG-006). */
    nonPrepare?: number;
    /** Précision affichée sous le produit. */
    precision?: string | null;
}

interface LigneEnSaisie {
    /** Vide à l'ouverture : la quantité est toujours saisie (ADR 0074). */
    quantite: number | null;
    /** Seul motif de l'écart (D8 révisée) ; null tant qu'aucun n'est choisi. */
    motif: string | null;
    /** Traitement proposé pour un surplus de réception de transfert. */
    traitement: TraitementSurplus | null;
    /** Justification d'un classement sans suite. */
    justification: string;
}

const props = withDefaults(
    defineProps<{
        visible: boolean;
        titre: string;
        etape: EtapeEcart;
        motifsEcart: CatalogueMotifsEcart;
        colonnes: ColonneReference[];
        /** En-tête de la colonne saisie (« Chargée », « Reçu »…). */
        libelleQuantite: string;
        /** Nom accessible du champ, suivi du produit (« Quantité chargée »). */
        nomQuantite: string;
        /** Préfixe de l'identifiant du champ, suivi de l'identifiant de la ligne. */
        idQuantite?: string | null;
        /** Champ de quantité envoyé pour chaque ligne. */
        champQuantite: string;
        lignes: LigneAQualifier[];
        url: string;
        /** Champs envoyés en plus des lignes (destination vue, ADR 0077). */
        donnees?: Record<string, unknown>;
        /**
         * Réception d'un transfert : au-delà du plafond, la quantité est un surplus traité à une
         * seconde étape (révision du 20/12/2026).
         */
        surplus?: boolean;
        /** Traitements proposables pour un surplus, envoyés par le serveur (TraitementSurplus). */
        traitementsSurplus?: TraitementSurplusOption[];
        /**
         * Raison du refus quand toutes les quantités sont à 0 (chargement d'un transfert, ECLOG-015) ;
         * null ou absent : tout à 0 est accepté.
         */
        messageToutAZero?: string | null;
        libelleValider: string;
        libelleEnCours?: string;
        icone?: Component;
        largeur?: string;
        succes: { summary: string; detail: string };
    }>(),
    {
        idQuantite: null,
        donnees: () => ({}),
        surplus: false,
        traitementsSurplus: () => [],
        messageToutAZero: null,
        libelleEnCours: 'Validation…',
        icone: () => PackageCheck,
        largeur: 'min(1180px, 96vw)',
    },
);

const emit = defineEmits<{
    'update:visible': [value: boolean];
    confirmed: [];
}>();

const toast = useToast();
const processing = ref(false);
const dialogErrors = ref<string[]>([]);
/** Lignes figées à l'ouverture : un rechargement des données ne décale pas la saisie. */
const lignesOuvertes = ref<LigneAQualifier[]>([]);
const saisies = ref<LigneEnSaisie[]>([]);
/** Commentaire général de l'opération (facultatif), distinct de la qualification des écarts. */
const commentaire = ref('');
/** 1 : quantités et motifs ; 2 : traitement des surplus (seulement s'il y en a). */
const etapeSaisie = ref<1 | 2>(1);

watch(
    () => props.visible,
    (open) => {
        if (open) {
            dialogErrors.value = [];
            // Une saisie antérieure (brouillon, réception invalidée) n'est jamais reprise.
            lignesOuvertes.value = props.lignes.map((l) => ({ ...l }));
            saisies.value = props.lignes.map(() => ({
                quantite: null,
                motif: null,
                traitement: null,
                justification: '',
            }));
            commentaire.value = '';
            etapeSaisie.value = 1;
        }
    },
    { immediate: true },
);

function ecart(idx: number): number | null {
    const reference = lignesOuvertes.value[idx]?.reference ?? null;
    return reference === null
        ? null
        : calculerEcart(saisies.value[idx]?.quantite, reference);
}

/** Raison du blocage quand rien n'est saisi au-dessus de 0, si l'étape l'interdit (ECLOG-015). */
const blocageToutAZero = computed(() =>
    props.messageToutAZero &&
    saisies.value.length > 0 &&
    saisies.value.every((s) => s.quantite === 0)
        ? props.messageToutAZero
        : null,
);

/**
 * Saisie incomplète ou incohérente, avec les règles du contrôle à l'envoi : le bouton de validation
 * reste désactivé dès l'ouverture, et le premier message explique pourquoi (infobulle).
 */
const erreursEnCours = computed(() =>
    blocageToutAZero.value
        ? [blocageToutAZero.value]
        : erreursSaisie(lignesOuvertes.value.map((_, idx) => ligneSaisie(idx))),
);

/** Lignes en surplus, dans l'ordre du tableau : ce sont elles que traite la seconde étape. */
const lignesEnSurplus = computed(() =>
    lignesOuvertes.value
        .map((_, idx) => idx)
        .filter((idx) => surplusDeLigne(ligneSaisie(idx)) > 0),
);

const aDeuxEtapes = computed(
    () => props.surplus && lignesEnSurplus.value.length > 0,
);

const erreursTraitementsEnCours = computed(() =>
    erreursTraitements(lignesOuvertes.value.map((_, idx) => ligneSaisie(idx))),
);

/** Motifs du bouton désactivé à l'étape en cours. */
const erreursEtape = computed(() =>
    etapeSaisie.value === 1
        ? erreursEnCours.value
        : [...erreursEnCours.value, ...erreursTraitementsEnCours.value],
);

// Plus aucun surplus (quantité corrigée) : la seconde étape n'a plus lieu d'être.
watch(aDeuxEtapes, (deux) => {
    if (!deux) etapeSaisie.value = 1;
});

function suivant(): void {
    dialogErrors.value = erreursEnCours.value;
    if (dialogErrors.value.length) return;
    etapeSaisie.value = 2;
}

function libelleMotif(idx: number): string {
    const motif = saisies.value[idx]?.motif;
    return (
        motifsProposes(props.motifsEcart, props.etape, ecart(idx)).find(
            (m) => m.value === motif,
        )?.label ?? '—'
    );
}

function quantiteSurplus(idx: number): number {
    return surplusDeLigne(ligneSaisie(idx));
}

function ligneSaisie(idx: number): LigneSaisie {
    const l = lignesOuvertes.value[idx];
    const s = saisies.value[idx];
    return {
        article: l.article,
        quantite: s.quantite,
        ecart: ecart(idx),
        motif: s.motif,
        nonPrepare: l.nonPrepare ?? 0,
        plafond: l.plafond ?? null,
        detailPlafond: l.detailPlafond ?? null,
        surplusATraiter: props.surplus,
        traitement: s.traitement,
        justification: s.justification,
    };
}

/** Message affiché sur la ligne quand la quantité dépasse le plafond de l'étape. */
function depassementPlafond(idx: number): string | null {
    return erreurPlafond(ligneSaisie(idx));
}

function submit(): void {
    if (processing.value) return;

    dialogErrors.value = [
        ...erreursEnCours.value,
        ...erreursTraitementsEnCours.value,
    ];
    if (dialogErrors.value.length) return;

    processing.value = true;

    // Le sens n'est jamais envoyé : le serveur le calcule (ADR 0081, ECLOG-001).
    router.post(
        props.url,
        {
            ...props.donnees,
            lignes: lignesOuvertes.value.map((l, idx) => {
                const s = saisies.value[idx];
                return {
                    id: l.id,
                    [props.champQuantite]: s.quantite,
                    ecarts: ecartsSaisis(
                        ecart(idx),
                        s.motif,
                        l.nonPrepare ?? 0,
                    ),
                    ...traitementEnvoye(ligneSaisie(idx)),
                };
            }),
            ...commentaireEnvoye(commentaire.value),
        },
        {
            onSuccess: () => {
                emit('update:visible', false);
                emit('confirmed');
                toast.add({
                    severity: 'success',
                    summary: props.succes.summary,
                    detail: props.succes.detail,
                    life: 4000,
                });
            },
            onError: (errors) => {
                dialogErrors.value = Object.values(errors).flat() as string[];
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}

defineExpose({ submit, suivant });
</script>

<template>
    <Dialog
        class="logistique-dialog"
        :visible="visible"
        modal
        :header="titre"
        :style="{ width: largeur }"
        :draggable="false"
        :resizable="false"
        @update:visible="emit('update:visible', $event)"
        @hide="dialogErrors = []"
    >
        <p
            v-if="aDeuxEtapes"
            data-testid="etape-saisie"
            class="mb-2 text-xs font-medium text-primary"
        >
            Étape {{ etapeSaisie }} sur 2 —
            {{
                etapeSaisie === 1 ? 'Quantités reçues' : 'Traitement du surplus'
            }}
        </p>
        <p
            v-show="etapeSaisie === 1"
            class="mb-4 text-sm text-muted-foreground"
        >
            <slot name="consigne" />
        </p>
        <div
            v-if="dialogErrors.length"
            class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-950"
        >
            <p
                v-for="err in dialogErrors"
                :key="err"
                class="text-sm text-red-700 dark:text-red-400"
            >
                {{ err }}
            </p>
        </div>
        <!-- Bureau et tablette : en-tête fixe, la liste défile seule ; les boutons restent visibles. -->
        <div
            v-show="etapeSaisie === 1"
            data-testid="lignes-saisie"
            class="sm:max-h-[min(55vh,max(12rem,calc(100dvh-27rem)))] sm:overflow-y-auto sm:rounded-md sm:border"
        >
            <table data-mobile-cards class="w-full text-sm">
                <colgroup>
                    <col />
                    <!-- Produit : flexible -->
                    <col
                        v-for="colonne in colonnes"
                        :key="colonne.cle"
                        style="width: 90px"
                    />
                    <col style="width: 120px" />
                    <!-- Saisie -->
                    <col style="width: 70px" />
                    <!-- Écart -->
                    <col style="width: 120px" />
                    <!-- Type -->
                    <col style="width: 300px" />
                    <!-- Motif -->
                </colgroup>
                <thead class="sticky top-0 z-10 bg-background">
                    <tr class="border-b text-xs text-muted-foreground">
                        <th class="px-3 py-2 text-left font-medium">Produit</th>
                        <th
                            v-for="colonne in colonnes"
                            :key="colonne.cle"
                            class="py-2 text-center font-medium"
                        >
                            {{ colonne.libelle }}
                        </th>
                        <th class="px-2 py-2 text-center font-medium">
                            {{ libelleQuantite
                            }}<IndicateurObligatoire class="ml-0.5" />
                        </th>
                        <th class="py-2 text-center font-medium">Écart</th>
                        <th class="px-2 py-2 text-left font-medium">Type</th>
                        <th class="px-2 py-2 text-left font-medium">Motif</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="(l, idx) in lignesOuvertes"
                        :key="l.id"
                        class="align-middle"
                    >
                        <td
                            data-label="Produit"
                            class="py-3 pr-4 pl-3 font-medium"
                        >
                            {{ l.article }}
                            <p
                                v-if="l.precision"
                                class="text-xs font-normal text-muted-foreground"
                            >
                                {{ l.precision }}
                            </p>
                        </td>
                        <td
                            v-for="colonne in colonnes"
                            :key="colonne.cle"
                            :data-label="colonne.libelle"
                            class="py-3 text-center text-muted-foreground tabular-nums"
                        >
                            {{ l.valeurs[colonne.cle] ?? '—' }}
                        </td>
                        <td
                            :data-label="libelleQuantite"
                            data-libelle-visible
                            class="px-2 py-3"
                        >
                            <!-- Sur téléphone, l'en-tête est masqué : la carte reprend le libellé et son astérisque. -->
                            <span
                                class="mb-1 block text-xs text-muted-foreground sm:hidden"
                                aria-hidden="true"
                                >{{ libelleQuantite
                                }}<IndicateurObligatoire class="ml-0.5"
                            /></span>
                            <InputNumber
                                v-model="saisies[idx].quantite"
                                :input-id="
                                    idQuantite
                                        ? `${idQuantite}-${l.id}`
                                        : undefined
                                "
                                :aria-label="`${nomQuantite} : ${l.article}`"
                                :min="0"
                                :use-grouping="false"
                                required
                                class="w-full"
                                input-class="w-full text-center"
                            />
                        </td>
                        <td
                            data-label="Écart"
                            class="py-3 text-center font-semibold tabular-nums"
                            :class="classeEcart(ecart(idx))"
                        >
                            {{ formaterEcart(ecart(idx)) }}
                        </td>
                        <td data-label="Type" class="px-2 py-3">
                            <SensEcartBadge :ecart="ecart(idx)" />
                        </td>
                        <td data-label="Motif" data-wide class="py-3 pr-3 pl-2">
                            <p
                                v-if="depassementPlafond(idx)"
                                data-testid="plafond-depasse"
                                class="mb-2 text-xs font-medium text-red-600"
                            >
                                {{ depassementPlafond(idx) }}
                            </p>
                            <MotifEcartSelect
                                v-else
                                v-model:motif="saisies[idx].motif"
                                :options="
                                    motifsProposes(
                                        motifsEcart,
                                        etape,
                                        ecart(idx),
                                    )
                                "
                                :article="l.article"
                                :obligatoire="
                                    motifObligatoire(
                                        ecart(idx),
                                        l.nonPrepare ?? 0,
                                    )
                                "
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div
            v-if="etapeSaisie === 2"
            data-testid="traitements-surplus"
            class="space-y-3 sm:max-h-[min(55vh,max(12rem,calc(100dvh-27rem)))] sm:overflow-y-auto"
        >
            <p class="text-sm text-muted-foreground">
                <slot name="consigne-surplus">
                    Indiquez ce qu'il faut faire de chaque surplus. C'est une
                    proposition : elle n'est exécutée qu'à l'approbation de la
                    réception, par un responsable habilité. D'ici là, le surplus
                    reste hors stock.
                </slot>
            </p>
            <fieldset
                v-for="idx in lignesEnSurplus"
                :key="lignesOuvertes[idx].id"
                :data-testid="`traitement-surplus-${lignesOuvertes[idx].id}`"
                data-champ
                class="rounded-md border p-3"
            >
                <legend class="px-1 text-sm font-medium">
                    {{ lignesOuvertes[idx].article }} — surplus de
                    {{ quantiteSurplus(idx)
                    }}<IndicateurObligatoire class="ml-0.5" />
                </legend>
                <p class="text-xs text-muted-foreground">
                    {{ libelleQuantite }} : {{ saisies[idx].quantite }} ·
                    Attendu : {{ lignesOuvertes[idx].plafond }} · Motif :
                    {{ libelleMotif(idx) }}
                </p>
                <div
                    role="radiogroup"
                    :aria-label="`Traitement du surplus : ${lignesOuvertes[idx].article}`"
                    class="mt-2 flex flex-wrap gap-x-5 gap-y-2"
                >
                    <label
                        v-for="option in traitementsSurplus"
                        :key="option.value"
                        class="inline-flex items-center gap-2 text-sm"
                    >
                        <input
                            v-model="saisies[idx].traitement"
                            type="radio"
                            :name="`traitement-${lignesOuvertes[idx].id}`"
                            :value="option.value"
                            required
                        />
                        {{ option.label }}
                    </label>
                </div>
                <div
                    v-if="saisies[idx].traitement === 'classer'"
                    data-champ
                    class="mt-3"
                >
                    <label
                        :for="`justification-${lignesOuvertes[idx].id}`"
                        class="mb-1 block text-xs font-medium"
                        >Justification du classement<IndicateurObligatoire
                            class="ml-0.5"
                    /></label>
                    <Textarea
                        :id="`justification-${lignesOuvertes[idx].id}`"
                        v-model="saisies[idx].justification"
                        rows="2"
                        :maxlength="500"
                        required
                        class="w-full"
                    />
                </div>
            </fieldset>
        </div>
        <div class="mt-4 border-t pt-4">
            <label
                for="commentaire-general"
                class="mb-1 block text-sm font-medium"
            >
                Commentaire général
                <span class="font-normal text-muted-foreground"
                    >(facultatif)</span
                >
            </label>
            <Textarea
                id="commentaire-general"
                v-model="commentaire"
                data-testid="commentaire-general"
                rows="2"
                :maxlength="500"
                placeholder="Remarque sur l'ensemble de l'opération…"
                class="w-full"
            />
        </div>
        <p
            v-if="blocageToutAZero"
            role="alert"
            data-testid="tout-a-zero"
            class="mt-4 text-sm font-medium text-red-600 dark:text-red-400"
        >
            {{ blocageToutAZero }}
        </p>
        <template #footer>
            <Button
                v-if="etapeSaisie === 2"
                variant="outline"
                :disabled="processing"
                @click="etapeSaisie = 1"
            >
                <ArrowLeft class="mr-2 h-4 w-4" />
                Retour aux quantités
            </Button>
            <Button
                v-else
                variant="outline"
                :disabled="processing"
                @click="emit('update:visible', false)"
            >
                Annuler
            </Button>
            <Button
                v-if="aDeuxEtapes && etapeSaisie === 1"
                data-testid="etape-suivante"
                :disabled="erreursEnCours.length > 0"
                :title="erreursEnCours[0]"
                @click="suivant"
            >
                Suivant : traitement du surplus
                <ArrowRight class="ml-2 h-4 w-4" />
            </Button>
            <Button
                v-else
                :disabled="processing || erreursEtape.length > 0"
                :title="erreursEtape[0]"
                @click="submit"
            >
                <component
                    :is="icone"
                    v-if="!processing"
                    class="mr-2 h-4 w-4"
                />
                <span
                    v-if="processing"
                    class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent"
                />
                {{ processing ? libelleEnCours : libelleValider }}
            </Button>
        </template>
    </Dialog>
</template>
