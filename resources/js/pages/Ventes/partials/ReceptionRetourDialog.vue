<script setup lang="ts">
/**
 * Réception à l'agence d'un retour de livraison déclaré (ADR 0082, RETREC-005 à 011). Pour chaque
 * produit, l'agent répartit TOUTE la quantité déclarée entre les catégories constatées ; seule la
 * part saine entre en stock. Rien n'est prérempli : la répartition se constate, elle ne se
 * confirme pas. Le serveur revérifie tout (somme exacte, justification, séparation des tâches).
 */
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useEffacerErreursALaSaisie } from '@/composables/useEffacerErreursALaSaisie';
import { useForm } from '@inertiajs/vue3';
import { PackageCheck } from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import Textarea from 'primevue/textarea';
import { useToast } from 'primevue/usetoast';
import { computed, watch } from 'vue';

export interface RetourAReceptionner {
    id: string;
    created_by: string;
    created_at: string;
    livreur: string | null;
    mise_de_cote_permise: boolean;
    lignes: { id: string; produit_nom: string | null; quantite: number }[];
}

type Categorie =
    | 'quantite_recue_saine'
    | 'quantite_cassee'
    | 'quantite_perdue'
    | 'quantite_restee_client'
    | 'quantite_refus_annule'
    | 'quantite_autre';

interface LigneReception extends Record<Categorie, number | null> {
    id: string;
    justification_autre: string;
    quantite_mise_de_cote: number | null;
}

const CATEGORIES: { cle: Categorie; libelle: string; aide: string }[] = [
    {
        cle: 'quantite_recue_saine',
        libelle: 'Saine',
        aide: 'Revenue en bon état : entre en stock.',
    },
    {
        cle: 'quantite_cassee',
        libelle: 'Cassée',
        aide: 'Revenue, mais inutilisable.',
    },
    {
        cle: 'quantite_perdue',
        libelle: 'Perdue',
        aide: 'Jamais revenue, perdue pendant le trajet.',
    },
    {
        cle: 'quantite_restee_client',
        libelle: 'Restée chez le client',
        aide: 'Jamais revenue, le client ne l’a pas rendue.',
    },
    {
        cle: 'quantite_refus_annule',
        libelle: 'Refus annulé',
        aide: 'Le client a finalement gardé la marchandise.',
    },
    { cle: 'quantite_autre', libelle: 'Autre', aide: 'À justifier.' },
];

const props = defineProps<{
    visible: boolean;
    commandeId: string;
    retour: RetourAReceptionner | null;
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
}>();

const toast = useToast();

const form = useForm<{ lignes: LigneReception[]; commentaire: string }>({
    lignes: [],
    commentaire: '',
});
useEffacerErreursALaSaisie(form);

function ligneVide(id: string): LigneReception {
    return {
        id,
        quantite_recue_saine: 0,
        quantite_cassee: 0,
        quantite_perdue: 0,
        quantite_restee_client: 0,
        quantite_refus_annule: 0,
        quantite_autre: 0,
        justification_autre: '',
        quantite_mise_de_cote: 0,
    };
}

watch(
    () => [props.visible, props.retour?.id] as const,
    ([ouvert]) => {
        if (!ouvert || !props.retour) return;
        form.defaults({
            lignes: props.retour.lignes.map((l) => ligneVide(l.id)),
            commentaire: '',
        });
        form.reset();
        form.clearErrors();
    },
    { immediate: true },
);

const declarees = computed(
    () =>
        new Map(
            (props.retour?.lignes ?? []).map((l) => [
                l.id,
                { nom: l.produit_nom ?? 'Produit', quantite: l.quantite },
            ]),
        ),
);

const entierPositif = (v: number | null): boolean =>
    v !== null && Number.isInteger(v) && v >= 0;

function repartie(l: LigneReception): number {
    return CATEGORIES.reduce(
        (somme, c) => somme + (entierPositif(l[c.cle]) ? l[c.cle]! : 0),
        0,
    );
}

function declaree(l: LigneReception): number {
    return declarees.value.get(l.id)?.quantite ?? 0;
}

function nom(l: LigneReception): string {
    return declarees.value.get(l.id)?.nom ?? 'Produit';
}

const resteARepartir = (l: LigneReception): number => declaree(l) - repartie(l);

const justificationRequise = (l: LigneReception): boolean =>
    (l.quantite_autre ?? 0) > 0;

// Ce qui manque pour envoyer (standard A14) : le bouton reste désactivé tant que la liste n'est pas
// vide.
const aCompleter = computed<string[]>(() =>
    form.lignes.flatMap((l) => {
        const manques: string[] = [];
        const valeurs = [
            ...CATEGORIES.map((c) => l[c.cle]),
            ...(props.retour?.mise_de_cote_permise
                ? [l.quantite_mise_de_cote]
                : []),
        ];
        if (!valeurs.every(entierPositif)) {
            manques.push(`« ${nom(l)} » : quantités entières positives`);
        }
        const reste = resteARepartir(l);
        if (reste > 0) manques.push(`« ${nom(l)} » : ${reste} à répartir`);
        if (reste < 0)
            manques.push(
                `« ${nom(l)} » : ${-reste} de trop dans la répartition`,
            );
        if (justificationRequise(l) && l.justification_autre.trim() === '') {
            manques.push(`« ${nom(l)} » : justification de « Autre »`);
        }
        return manques;
    }),
);

const entreeEnStock = computed(() =>
    form.lignes.reduce(
        (s, l) =>
            s +
            (entierPositif(l.quantite_recue_saine)
                ? l.quantite_recue_saine!
                : 0),
        0,
    ),
);

const erreurs = computed(() =>
    Object.values(form.errors).filter((e): e is string => !!e),
);

function onUpdateVisible(value: boolean): void {
    // Fermeture bloquée pendant l'envoi : la réception est peut-être déjà enregistrée.
    if (!value && form.processing) return;
    emit('update:visible', value);
}

function envoyer(): void {
    if (!props.retour || form.processing || aCompleter.value.length > 0) return;

    form.transform((data) => ({
        commentaire: data.commentaire.trim() || null,
        lignes: data.lignes.map((l) => ({
            ...l,
            justification_autre: justificationRequise(l)
                ? l.justification_autre.trim()
                : null,
            quantite_mise_de_cote: props.retour?.mise_de_cote_permise
                ? l.quantite_mise_de_cote
                : 0,
        })),
    })).post(
        `/backoffice/ventes/${props.commandeId}/retours/${props.retour.id}/reception`,
        {
            preserveScroll: true,
            onSuccess: (page) => {
                // Les refus du service reviennent en erreurs (le dialogue reste ouvert).
                if (Object.keys(form.errors).length > 0) return;
                emit('update:visible', false);
                const message = (page.props as { flash?: { success?: string } })
                    .flash?.success;
                toast.add({
                    severity: 'success',
                    summary: 'Retour réceptionné',
                    detail: message,
                    life: 4000,
                });
            },
        },
    );
}
</script>

<template>
    <Dialog
        :visible="visible"
        modal
        header="Réceptionner le retour"
        :style="{ width: 'min(960px, 96vw)' }"
        :draggable="true"
        :resizable="false"
        :closable="!form.processing"
        :close-on-escape="!form.processing"
        @update:visible="onUpdateVisible"
    >
        <template v-if="retour">
            <p class="mb-1 text-sm text-muted-foreground">
                Retour déclaré par {{ retour.created_by }} le
                {{ retour.created_at
                }}<template v-if="retour.livreur">
                    — livreur : {{ retour.livreur }}</template
                >.
            </p>
            <p class="mb-4 text-sm text-muted-foreground">
                Comptez la marchandise revenue et répartissez toute la quantité
                déclarée de chaque produit. Seule la part saine entre en stock ;
                la facture ne change pas. La réception est définitive.
            </p>

            <div
                v-if="erreurs.length"
                class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-950"
                data-testid="reception-retour-erreurs"
            >
                <p
                    v-for="err in erreurs"
                    :key="err"
                    class="text-sm text-red-700 dark:text-red-400"
                >
                    {{ err }}
                </p>
            </div>

            <ol class="space-y-4">
                <li
                    v-for="(l, index) in form.lignes"
                    :key="l.id"
                    class="rounded-lg border px-4 py-3"
                    :data-testid="`reception-ligne-${index}`"
                >
                    <div
                        class="mb-3 flex flex-wrap items-baseline justify-between gap-2"
                    >
                        <strong class="text-sm">{{ nom(l) }}</strong>
                        <span class="text-xs text-muted-foreground">
                            Déclarée :
                            <span class="font-semibold text-foreground">{{
                                declaree(l)
                            }}</span>
                            ·
                            <span
                                :class="
                                    resteARepartir(l) === 0
                                        ? 'text-emerald-700 dark:text-emerald-400'
                                        : 'text-amber-700 dark:text-amber-400'
                                "
                                :data-testid="`reception-reste-${index}`"
                                >{{
                                    resteARepartir(l) >= 0
                                        ? `reste à répartir : ${resteARepartir(l)}`
                                        : `${-resteARepartir(l)} de trop`
                                }}</span
                            >
                        </span>
                    </div>

                    <div
                        class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6"
                    >
                        <div v-for="c in CATEGORIES" :key="c.cle">
                            <label
                                :for="`reception-${index}-${c.cle}`"
                                class="mb-1 block text-xs font-medium text-muted-foreground"
                                :title="c.aide"
                                >{{ c.libelle }}</label
                            >
                            <input
                                :id="`reception-${index}-${c.cle}`"
                                v-model.number="l[c.cle]"
                                type="number"
                                min="0"
                                step="1"
                                inputmode="numeric"
                                :disabled="form.processing"
                                class="h-10 w-full rounded-md border border-input bg-background px-2 text-center text-sm tabular-nums"
                            />
                        </div>
                    </div>

                    <div v-if="justificationRequise(l)" class="mt-3" data-champ>
                        <Label
                            :for="`reception-${index}-justification`"
                            class="mb-1.5 text-xs"
                            required
                            >Justification de « Autre »</Label
                        >
                        <input
                            :id="`reception-${index}-justification`"
                            v-model="l.justification_autre"
                            type="text"
                            required
                            maxlength="500"
                            :disabled="form.processing"
                            class="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                        />
                    </div>

                    <div
                        v-if="retour.mise_de_cote_permise"
                        class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-900 dark:bg-amber-950/40"
                    >
                        <label
                            :for="`reception-${index}-mise-de-cote`"
                            class="mb-1 block text-xs font-medium text-amber-800 dark:text-amber-300"
                            >Revenue en plus, mise de côté</label
                        >
                        <div class="flex flex-wrap items-center gap-3">
                            <input
                                :id="`reception-${index}-mise-de-cote`"
                                v-model.number="l.quantite_mise_de_cote"
                                type="number"
                                min="0"
                                step="1"
                                inputmode="numeric"
                                :disabled="form.processing"
                                class="h-10 w-24 rounded-md border border-input bg-background px-2 text-center text-sm tabular-nums"
                            />
                            <span
                                class="text-xs text-amber-800 dark:text-amber-300"
                                >Au-delà de la déclaration. Mettez cette
                                marchandise à l’écart : elle n’entre pas en
                                stock et un suivi commercial est ouvert.</span
                            >
                        </div>
                    </div>
                </li>
            </ol>

            <div class="mt-4">
                <label
                    for="reception-retour-commentaire"
                    class="mb-1 block text-xs font-medium text-muted-foreground"
                    >Commentaire (facultatif)</label
                >
                <Textarea
                    id="reception-retour-commentaire"
                    v-model="form.commentaire"
                    rows="2"
                    maxlength="500"
                    :disabled="form.processing"
                    class="w-full"
                />
            </div>

            <p class="mt-3 text-sm">
                Entrée en stock :
                <span
                    class="font-semibold tabular-nums"
                    data-testid="reception-entree-stock"
                    >{{ entreeEnStock }}</span
                >
            </p>

            <p
                v-if="aCompleter.length > 0"
                class="mt-3 text-right text-xs text-muted-foreground"
                data-testid="reception-a-completer"
            >
                À compléter : {{ aCompleter.join(', ') }}.
            </p>
        </template>

        <template #footer>
            <Button
                variant="outline"
                :disabled="form.processing"
                @click="onUpdateVisible(false)"
            >
                Annuler
            </Button>
            <Button
                :disabled="form.processing || aCompleter.length > 0"
                data-testid="reception-retour-valider"
                @click="envoyer"
            >
                <PackageCheck v-if="!form.processing" class="mr-2 h-4 w-4" />
                <span
                    v-if="form.processing"
                    class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent"
                />
                {{
                    form.processing ? 'Enregistrement…' : 'Valider la réception'
                }}
            </Button>
        </template>
    </Dialog>
</template>
