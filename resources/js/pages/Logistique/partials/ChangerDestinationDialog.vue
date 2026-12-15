<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/vue3';
import { AlertTriangle, ArrowRight, Route } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Select from 'primevue/select';
import Textarea from 'primevue/textarea';
import { useToast } from 'primevue/usetoast';
import { computed, ref, watch } from 'vue';
import '../../../../css/logistique-mobile.css';

/** Site proposé : statut affiché seulement s'il n'est pas actif (choix valide quand même). */
export interface DestinationPossible {
    id: string;
    nom: string;
    statut_label: string | null;
}

/** Motif proposé par le serveur (MotifChangementDestination). */
export interface MotifChangementDestination {
    value: string;
    label: string;
}

const COMMENTAIRE_MAX = 1000;
const MOTIF_AUTRE = 'autre';

const props = defineProps<{
    visible: boolean;
    transfertId: string | number;
    reference: string;
    siteSourceNom: string | null;
    /** Destination affichée : envoyée telle quelle, le serveur refuse si elle a changé entre-temps. */
    destinationActuelleId: string | number;
    destinationActuelleNom: string | null;
    dateArriveePrevue: string | null;
    /** Date du jour selon le serveur (AAAA-MM-JJ), borne basse de la date d'arrivée prévue. */
    dateDuJour: string;
    destinations: DestinationPossible[];
    motifs: MotifChangementDestination[];
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
}>();

const toast = useToast();
const processing = ref(false);
const etape = ref<'saisie' | 'confirmation'>('saisie');
const nouvelleDestinationId = ref<string | null>(null);
const motif = ref<string | null>(null);
const commentaire = ref('');
const dateArrivee = ref('');
const erreurs = ref<Record<string, string>>({});
const erreursGenerales = ref<string[]>([]);

// Réinitialisé à chaque ouverture : jamais de motif présélectionné (CHG-DEST-002).
watch(
    () => props.visible,
    (open) => {
        if (!open) return;
        etape.value = 'saisie';
        nouvelleDestinationId.value = null;
        motif.value = null;
        commentaire.value = '';
        dateArrivee.value = '';
        erreurs.value = {};
        erreursGenerales.value = [];
    },
    { immediate: true },
);

const options = computed(() =>
    props.destinations.map((d) => ({
        value: d.id,
        label: d.statut_label ? `${d.nom} (${d.statut_label})` : d.nom,
    })),
);

const nouvelleDestinationNom = computed(
    () =>
        props.destinations.find((d) => d.id === nouvelleDestinationId.value)
            ?.nom ?? null,
);

const motifLabel = computed(
    () => props.motifs.find((m) => m.value === motif.value)?.label ?? null,
);

const commentaireRequis = computed(() => motif.value === MOTIF_AUTRE);

const commentaireNettoye = computed(() => commentaire.value.trim());

// Passer de « Autre » à un autre motif rend le commentaire facultatif : l'erreur ne vaut plus.
watch(motif, () => {
    if (!commentaireRequis.value && erreurs.value.commentaire) {
        const reste = { ...erreurs.value };
        delete reste.commentaire;
        erreurs.value = reste;
    }
});

function dateAffichee(iso: string): string {
    const [annee, mois, jour] = iso.split('-');
    return `${jour}/${mois}/${annee}`;
}

/** Mêmes règles que le serveur, qui reste seul juge (CHG-DEST-001 à 003). */
function controler(): Record<string, string> {
    const e: Record<string, string> = {};
    if (!nouvelleDestinationId.value) {
        e.nouvelle_destination_id = 'Choisissez la nouvelle destination.';
    }
    if (!motif.value) {
        e.motif = 'Choisissez le motif du changement.';
    }
    if (commentaireRequis.value && commentaireNettoye.value === '') {
        e.commentaire = 'Précisez la raison du changement de destination.';
    } else if (commentaireNettoye.value.length > COMMENTAIRE_MAX) {
        e.commentaire = 'Le commentaire ne peut pas dépasser 1 000 caractères.';
    }
    if (dateArrivee.value !== '' && dateArrivee.value < props.dateDuJour) {
        e.date_arrivee_prevue =
            "La date d'arrivée prévue ne peut pas être antérieure à aujourd'hui.";
    }
    return e;
}

function verifier(): void {
    erreursGenerales.value = [];
    erreurs.value = controler();
    if (Object.keys(erreurs.value).length === 0) {
        etape.value = 'confirmation';
    }
}

function onUpdateVisible(value: boolean): void {
    // Fermeture bloquée pendant l'envoi : le changement est peut-être déjà enregistré.
    if (!value && processing.value) return;
    emit('update:visible', value);
}

const CHAMPS = [
    'nouvelle_destination_id',
    'motif',
    'commentaire',
    'date_arrivee_prevue',
];

function confirmer(): void {
    if (processing.value) return;
    processing.value = true;
    erreursGenerales.value = [];

    router.post(
        `/backoffice/logistique/${props.transfertId}/destination`,
        {
            destination_attendue_id: props.destinationActuelleId,
            nouvelle_destination_id: nouvelleDestinationId.value,
            motif: motif.value,
            commentaire: commentaireNettoye.value || null,
            date_arrivee_prevue: dateArrivee.value || null,
        },
        {
            preserveScroll: true,
            // Saisie conservée en cas de refus : la fenêtre reste ouverte avec les erreurs.
            preserveState: 'errors',
            onSuccess: () => {
                emit('update:visible', false);
                toast.add({
                    severity: 'success',
                    summary: 'Destination changée',
                    detail: 'Le transfert sera réceptionné par la nouvelle destination.',
                    life: 4000,
                });
            },
            onError: (errors) => {
                const parChamp: Record<string, string> = {};
                const generales: string[] = [];
                Object.entries(errors).forEach(([cle, message]) => {
                    if (CHAMPS.includes(cle)) parChamp[cle] = String(message);
                    else generales.push(String(message));
                });
                erreurs.value = parChamp;
                erreursGenerales.value = generales;
                etape.value = 'saisie';
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog
        class="logistique-dialog"
        :visible="visible"
        modal
        :header="
            etape === 'saisie'
                ? 'Changer la destination'
                : 'Confirmer le changement de destination'
        "
        :style="{ width: 'min(640px, 94vw)' }"
        :draggable="false"
        :resizable="false"
        :closable="!processing"
        :close-on-escape="!processing"
        data-testid="changer-destination-dialog"
        @update:visible="onUpdateVisible"
    >
        <div
            v-if="erreursGenerales.length"
            class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-950"
            role="alert"
        >
            <p
                v-for="err in erreursGenerales"
                :key="err"
                class="text-sm text-red-700 dark:text-red-400"
            >
                {{ err }}
            </p>
        </div>

        <dl
            class="mb-4 grid gap-3 rounded-lg border bg-muted/30 p-3 text-sm sm:grid-cols-3"
        >
            <div>
                <dt class="text-xs text-muted-foreground">Transfert</dt>
                <dd class="font-medium">{{ reference }}</dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">Site d'origine</dt>
                <dd class="font-medium">{{ siteSourceNom ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">
                    Destination actuelle
                </dt>
                <dd class="font-medium">
                    {{ destinationActuelleNom ?? '—' }}
                </dd>
            </div>
        </dl>

        <template v-if="etape === 'saisie'">
            <div class="space-y-4">
                <div>
                    <label
                        class="mb-1 block text-xs font-medium text-muted-foreground"
                        for="changer-destination-site"
                        >Nouvelle destination *</label
                    >
                    <Select
                        v-model="nouvelleDestinationId"
                        input-id="changer-destination-site"
                        :options="options"
                        option-label="label"
                        option-value="value"
                        placeholder="Choisir un site"
                        filter
                        append-to="self"
                        :disabled="processing"
                        :invalid="!!erreurs.nouvelle_destination_id"
                        class="w-full"
                    />
                    <p
                        v-if="erreurs.nouvelle_destination_id"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ erreurs.nouvelle_destination_id }}
                    </p>
                    <p
                        v-else-if="destinations.length === 0"
                        class="mt-1 text-xs text-muted-foreground"
                    >
                        Aucun autre site de l'organisation ne peut recevoir ce
                        transfert.
                    </p>
                </div>

                <div>
                    <label
                        class="mb-1 block text-xs font-medium text-muted-foreground"
                        for="changer-destination-motif"
                        >Motif du changement *</label
                    >
                    <Select
                        v-model="motif"
                        input-id="changer-destination-motif"
                        :options="motifs"
                        option-label="label"
                        option-value="value"
                        placeholder="Choisir un motif"
                        append-to="self"
                        :disabled="processing"
                        :invalid="!!erreurs.motif"
                        class="w-full"
                        data-testid="changer-destination-motif"
                    />
                    <p
                        v-if="erreurs.motif"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ erreurs.motif }}
                    </p>
                </div>

                <div>
                    <label
                        class="mb-1 block text-xs font-medium text-muted-foreground"
                        for="changer-destination-commentaire"
                        data-testid="changer-destination-commentaire-label"
                        >Commentaire{{
                            commentaireRequis ? ' *' : ' (facultatif)'
                        }}</label
                    >
                    <Textarea
                        id="changer-destination-commentaire"
                        v-model="commentaire"
                        rows="3"
                        :maxlength="COMMENTAIRE_MAX"
                        :placeholder="
                            commentaireRequis
                                ? 'Expliquez précisément la raison du changement'
                                : ''
                        "
                        :disabled="processing"
                        :invalid="!!erreurs.commentaire"
                        class="w-full"
                    />
                    <div class="mt-1 flex justify-between gap-2 text-xs">
                        <span
                            v-if="erreurs.commentaire"
                            class="text-destructive"
                            >{{ erreurs.commentaire }}</span
                        >
                        <span v-else />
                        <span class="text-muted-foreground tabular-nums"
                            >{{ commentaireNettoye.length }} /
                            {{ COMMENTAIRE_MAX }}</span
                        >
                    </div>
                </div>

                <div>
                    <label
                        class="mb-1 block text-xs font-medium text-muted-foreground"
                        for="changer-destination-date"
                        >Date d'arrivée prévue (facultative)</label
                    >
                    <InputText
                        id="changer-destination-date"
                        v-model="dateArrivee"
                        type="date"
                        :min="dateDuJour"
                        :disabled="processing"
                        :invalid="!!erreurs.date_arrivee_prevue"
                        class="w-full sm:w-56"
                    />
                    <p
                        v-if="erreurs.date_arrivee_prevue"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ erreurs.date_arrivee_prevue }}
                    </p>
                    <p v-else class="mt-1 text-xs text-muted-foreground">
                        Laissée vide, la date actuelle est conservée{{
                            dateArriveePrevue ? ` (${dateArriveePrevue})` : ''
                        }}.
                    </p>
                </div>
            </div>
        </template>

        <template v-else>
            <p class="mb-3 flex flex-wrap items-center gap-2 text-sm">
                <span class="font-medium">{{ destinationActuelleNom }}</span>
                <ArrowRight class="size-4 text-muted-foreground" />
                <span class="font-semibold">{{ nouvelleDestinationNom }}</span>
            </p>
            <dl class="mb-4 space-y-2 text-sm">
                <div>
                    <dt class="text-xs text-muted-foreground">Motif</dt>
                    <dd>{{ motifLabel }}</dd>
                </div>
                <div v-if="commentaireNettoye">
                    <dt class="text-xs text-muted-foreground">Commentaire</dt>
                    <dd class="[overflow-wrap:anywhere] whitespace-pre-line">
                        {{ commentaireNettoye }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-muted-foreground">
                        Date d'arrivée prévue
                    </dt>
                    <dd>
                        {{
                            dateArrivee
                                ? dateAffichee(dateArrivee)
                                : `Inchangée${dateArriveePrevue ? ` (${dateArriveePrevue})` : ''}`
                        }}
                    </dd>
                </div>
            </dl>
        </template>

        <!-- Avertissement à l'étape de confirmation seulement, juste avant l'envoi. -->
        <div
            v-if="etape === 'confirmation'"
            class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-300"
            data-testid="changer-destination-avertissement"
        >
            <p class="mb-1 flex items-center gap-2 font-semibold">
                <AlertTriangle class="size-4" /> Avant de confirmer
            </p>
            <ul class="list-disc space-y-0.5 pl-5">
                <li>
                    La nouvelle destination devient responsable de la réception.
                </li>
                <li>
                    L'ancienne destination perd son droit de réceptionner ce
                    transfert.
                </li>
                <li>
                    Chaque changement est enregistré définitivement dans
                    l'historique du transfert.
                </li>
            </ul>
        </div>

        <template #footer>
            <template v-if="etape === 'saisie'">
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="processing"
                    @click="emit('update:visible', false)"
                    >Annuler</Button
                >
                <Button
                    size="sm"
                    :disabled="processing || destinations.length === 0"
                    @click="verifier"
                    ><Route class="mr-1.5 size-3.5" /> Continuer</Button
                >
            </template>
            <template v-else>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="processing"
                    @click="etape = 'saisie'"
                    >Modifier</Button
                >
                <Button
                    size="sm"
                    :disabled="processing"
                    data-testid="changer-destination-confirmer"
                    @click="confirmer"
                >
                    <span
                        v-if="processing"
                        class="mr-2 inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-white border-t-transparent"
                    />
                    {{
                        processing
                            ? 'Enregistrement…'
                            : 'Confirmer le changement'
                    }}
                </Button>
            </template>
        </template>
    </Dialog>
</template>
