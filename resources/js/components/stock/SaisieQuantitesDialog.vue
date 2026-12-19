<script setup lang="ts">
/**
 * Fenêtre commune de saisie des quantités (ADR 0074, ADR 0081) : chargement et réception, ventes et
 * transferts. Chaque quantité est saisie (0 compris), le sens de l'écart est calculé, tout écart est
 * réparti entre des motifs de la liste de l'étape et, à la réception d'un transfert, un excédent
 * peut être déclaré à part (ECLOG-010). Chaque étape garde ses références, son plafond, son adresse
 * et son service serveur, seul juge (QualificationEcart) : ces contrôles évitent un aller-retour.
 */
import RepartitionEcart from '@/components/stock/RepartitionEcart.vue';
import SensEcartBadge from '@/components/stock/SensEcartBadge.vue';
import { Button } from '@/components/ui/button';
import {
    type CatalogueMotifsEcart,
    type EtapeEcart,
    type ExcedentSaisi,
    type PartSaisie,
    calculerEcart,
    classeEcart,
    ecartsRepartis,
    erreursSaisie,
    excedentEnvoye,
    formaterEcart,
    motifObligatoire,
    motifsProposes,
    partVide,
    quantiteAQualifier,
} from '@/lib/saisieQuantites';
import { router } from '@inertiajs/vue3';
import { PackageCheck, Plus, X } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import InputNumber from 'primevue/inputnumber';
import InputText from 'primevue/inputtext';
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
    /** Quantité saisissable maximale ; null ou absent sans plafond. */
    plafond?: number | null;
    /** Part demandée − préparée d'une précommande, posée par le serveur (ECLOG-006). */
    nonPrepare?: number;
    /** Précision affichée sous le produit. */
    precision?: string | null;
}

interface LigneEnSaisie {
    /** Vide à l'ouverture : la quantité est toujours saisie (ADR 0074). */
    quantite: number | null;
    parts: PartSaisie[];
    excedent: ExcedentSaisi | null;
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
        /** Excédent déclarable à part (réception d'un transfert seulement, ECLOG-010). */
        excedent?: boolean;
        libelleValider: string;
        libelleEnCours?: string;
        icone?: Component;
        largeur?: string;
        succes: { summary: string; detail: string };
    }>(),
    {
        idQuantite: null,
        donnees: () => ({}),
        excedent: false,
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

watch(
    () => props.visible,
    (open) => {
        if (open) {
            dialogErrors.value = [];
            // Une saisie antérieure (brouillon, réception invalidée) n'est jamais reprise.
            lignesOuvertes.value = props.lignes.map((l) => ({ ...l }));
            saisies.value = props.lignes.map(() => ({
                quantite: null,
                parts: [partVide()],
                excedent: null,
            }));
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

function aQualifier(idx: number): number {
    return quantiteAQualifier(
        ecart(idx),
        lignesOuvertes.value[idx]?.nonPrepare ?? 0,
    );
}

function ouvrirExcedent(idx: number): void {
    saisies.value[idx].excedent = { quantite: null, commentaire: '' };
}

function retirerExcedent(idx: number): void {
    saisies.value[idx].excedent = null;
}

/**
 * Saisie incomplète ou incohérente, avec les règles du contrôle à l'envoi : le bouton de validation
 * reste désactivé dès l'ouverture, et le premier message explique pourquoi (infobulle).
 */
const erreursEnCours = computed(() =>
    erreursSaisie(
        lignesOuvertes.value.map((l, idx) => {
            const s = saisies.value[idx];
            return {
                article: l.article,
                quantite: s.quantite,
                ecart: ecart(idx),
                motif: s.parts[0]?.motif ?? null,
                commentaire: s.parts[0]?.commentaire ?? '',
                nonPrepare: l.nonPrepare ?? 0,
                parts: s.parts,
                excedent: s.excedent,
            };
        }),
    ),
);

function submit(): void {
    if (processing.value) return;

    dialogErrors.value = erreursEnCours.value;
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
                    ecarts: ecartsRepartis(
                        ecart(idx),
                        s.parts,
                        l.nonPrepare ?? 0,
                    ),
                    ...excedentEnvoye(s.excedent),
                };
            }),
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

defineExpose({ submit });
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
        <p class="mb-4 text-sm text-muted-foreground">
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
        <table data-mobile-cards class="w-full text-sm">
            <colgroup>
                <col />
                <!-- Produit : flexible -->
                <col
                    v-for="colonne in colonnes"
                    :key="colonne.cle"
                    style="width: 90px"
                />
                <col style="width: 130px" />
                <!-- Saisie -->
                <col style="width: 70px" />
                <!-- Écart -->
                <col style="width: 120px" />
                <!-- Type -->
                <col style="width: 400px" />
                <!-- Motif -->
            </colgroup>
            <thead>
                <tr class="border-b text-xs text-muted-foreground">
                    <th class="pb-3 text-left font-medium">Produit</th>
                    <th
                        v-for="colonne in colonnes"
                        :key="colonne.cle"
                        class="pb-3 text-center font-medium"
                    >
                        {{ colonne.libelle }}
                    </th>
                    <th class="pb-3 text-center font-medium">
                        {{ libelleQuantite }}
                    </th>
                    <th class="pb-3 text-center font-medium">Écart</th>
                    <th class="px-2 pb-3 text-left font-medium">Type</th>
                    <th class="px-2 pb-3 text-left font-medium">Motif</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                <tr
                    v-for="(l, idx) in lignesOuvertes"
                    :key="l.id"
                    class="align-middle"
                >
                    <td data-label="Produit" class="py-3 pr-4 font-medium">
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
                    <td :data-label="libelleQuantite" class="px-2 py-3">
                        <InputNumber
                            v-model="saisies[idx].quantite"
                            :input-id="
                                idQuantite ? `${idQuantite}-${l.id}` : undefined
                            "
                            :aria-label="`${nomQuantite} : ${l.article}`"
                            :min="0"
                            :max="l.plafond ?? undefined"
                            :use-grouping="false"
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
                    <td data-label="Motif" data-wide class="px-2 py-3">
                        <RepartitionEcart
                            v-model:parts="saisies[idx].parts"
                            :options="
                                motifsProposes(motifsEcart, etape, ecart(idx))
                            "
                            :article="l.article"
                            :obligatoire="
                                motifObligatoire(ecart(idx), l.nonPrepare ?? 0)
                            "
                            :a-qualifier="aQualifier(idx)"
                        />
                        <template v-if="excedent">
                            <button
                                v-if="!saisies[idx].excedent"
                                type="button"
                                class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                                @click="ouvrirExcedent(idx)"
                            >
                                <Plus class="h-3.5 w-3.5" />
                                Déclarer un excédent
                            </button>
                            <div
                                v-else
                                data-testid="excedent"
                                class="mt-2 space-y-2 rounded-md border border-dashed p-2"
                            >
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-xs font-medium"
                                        >Excédent</span
                                    >
                                    <InputNumber
                                        v-model="
                                            saisies[idx].excedent!.quantite
                                        "
                                        :aria-label="`Excédent : ${l.article}`"
                                        :min="1"
                                        :use-grouping="false"
                                        class="w-24 shrink-0"
                                        input-class="w-full text-center"
                                    />
                                    <InputText
                                        v-model="
                                            saisies[idx].excedent!.commentaire
                                        "
                                        :aria-label="`Commentaire de l'excédent : ${l.article}`"
                                        placeholder="Commentaire (facultatif)…"
                                        :maxlength="500"
                                        class="min-w-40 flex-1"
                                    />
                                    <button
                                        type="button"
                                        class="shrink-0 rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                        :aria-label="`Retirer l'excédent : ${l.article}`"
                                        title="Retirer l'excédent"
                                        @click="retirerExcedent(idx)"
                                    >
                                        <X class="h-4 w-4" />
                                    </button>
                                </div>
                                <p class="text-xs text-muted-foreground">
                                    Marchandise en trop dans le véhicule : elle
                                    reste hors stock jusqu'à sa décision dans «
                                    Écarts à régulariser » de la fiche du
                                    transfert.
                                </p>
                            </div>
                        </template>
                    </td>
                </tr>
            </tbody>
        </table>
        <template #footer>
            <Button
                variant="outline"
                :disabled="processing"
                @click="emit('update:visible', false)"
            >
                Annuler
            </Button>
            <Button
                :disabled="processing || erreursEnCours.length > 0"
                :title="erreursEnCours[0]"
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
