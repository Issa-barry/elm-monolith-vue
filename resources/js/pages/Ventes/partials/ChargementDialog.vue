<script setup lang="ts">
/**
 * Chargement d'une vente ou d'une distribution (ADR 0074, ADR 0081) : référence = demandée ;
 * précommande préparée : plafond = préparée et la part demandée − préparée est posée par le serveur
 * (ECLOG-006). Saisie dans la fenêtre commune SaisieQuantitesDialog.
 */
import SaisieQuantitesDialog, {
    type LigneAQualifier,
} from '@/components/stock/SaisieQuantitesDialog.vue';
import { type CatalogueMotifsEcart } from '@/lib/saisieQuantites';
import { computed } from 'vue';

interface LigneProp {
    id: string;
    produit_nom: string | null;
    quantite_demandee: number;
    /** Précommande seulement : plafond du chargement (R15, ADR 0019). */
    quantite_preparee?: number | null;
    quantite_chargee: number | null;
    type_ecart: string | null;
    commentaire_ecart: string | null;
}

const props = defineProps<{
    visible: boolean;
    commandeId: string;
    lignes: LigneProp[];
    motifsEcart: CatalogueMotifsEcart;
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
    confirmed: [];
}>();

const lignes = computed<LigneAQualifier[]>(() =>
    props.lignes.map((l) => {
        const preparee = l.quantite_preparee ?? null;
        const nonPrepare =
            preparee === null ? 0 : Math.max(0, l.quantite_demandee - preparee);

        return {
            id: l.id,
            article: l.produit_nom ?? '—',
            valeurs: { demandee: l.quantite_demandee },
            reference: l.quantite_demandee,
            plafond: preparee,
            detailPlafond: preparee === null ? null : `préparé ${preparee}`,
            nonPrepare,
            precision:
                nonPrepare > 0
                    ? `Préparée : ${preparee} ; ${nonPrepare} non préparés, motif posé automatiquement.`
                    : null,
        };
    }),
);
</script>

<template>
    <SaisieQuantitesDialog
        :visible="visible"
        titre="Valider le chargement"
        etape="chargement_vente"
        :motifs-ecart="motifsEcart"
        :colonnes="[{ cle: 'demandee', libelle: 'Demandée' }]"
        libelle-quantite="Chargée"
        nom-quantite="Quantité chargée"
        champ-quantite="quantite_chargee"
        :lignes="lignes"
        :url="`/backoffice/ventes/${commandeId}/statut/avancer`"
        libelle-valider="Valider le chargement"
        :succes="{
            summary: 'Chargement validé',
            detail: 'La commande est maintenant en livraison.',
        }"
        @update:visible="emit('update:visible', $event)"
        @confirmed="emit('confirmed')"
    >
        <template #consigne>
            Renseignez les quantités effectivement chargées (0 si rien n'a été
            chargé). Le type d'écart est calculé ; choisissez le motif de tout
            écart dans la liste (un seul motif par ligne).
        </template>
    </SaisieQuantitesDialog>
</template>
