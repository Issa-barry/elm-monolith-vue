<script setup lang="ts">
/**
 * Réception d'une vente ou d'une distribution (ADR 0074, ADR 0081) : référence = chargé net des
 * retours, sans plafond (D2 révisée le 17/12/2026) : le client peut accepter plus, le surplus sort
 * du stock de l'agence. Saisie dans la fenêtre commune SaisieQuantitesDialog.
 */
import SaisieQuantitesDialog, {
    type LigneAQualifier,
} from '@/components/stock/SaisieQuantitesDialog.vue';
import { type CatalogueMotifsEcart } from '@/lib/saisieQuantites';
import { computed } from 'vue';

interface LigneProp {
    id: string;
    produit_nom: string | null;
    quantite_chargee: number | null;
    quantite_demandee: number;
    /** Déjà retourné pendant la livraison : déduit du chargé. */
    quantite_retournee?: number;
    quantite_livree: number | null;
    type_ecart_reception: string | null;
    commentaire_ecart_reception: string | null;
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
        const chargee = l.quantite_chargee ?? l.quantite_demandee;

        return {
            id: l.id,
            article: l.produit_nom ?? '—',
            valeurs: { chargee },
            reference: Math.max(0, chargee - (l.quantite_retournee ?? 0)),
            plafond: null,
        };
    }),
);
</script>

<template>
    <SaisieQuantitesDialog
        :visible="visible"
        titre="Valider la réception"
        etape="reception_vente"
        :motifs-ecart="motifsEcart"
        :colonnes="[{ cle: 'chargee', libelle: 'Chargée' }]"
        libelle-quantite="Reçue"
        nom-quantite="Quantité reçue"
        champ-quantite="quantite_livree"
        :lignes="lignes"
        :url="`/backoffice/ventes/${commandeId}/statut/avancer`"
        libelle-valider="Valider la réception"
        :succes="{
            summary: 'Réception validée',
            detail: 'La commande est maintenant livrée.',
        }"
        @update:visible="emit('update:visible', $event)"
        @confirmed="emit('confirmed')"
    >
        <template #consigne>
            Renseignez les quantités effectivement acceptées par le client (0 si
            rien n'a été accepté, la marchandise cassée n'est pas comptée). Une
            quantité supérieure à la quantité chargée est acceptée : le surplus
            sort du stock de l'agence. Le type d'écart est calculé ; choisissez
            le motif de tout écart, ou répartissez-le entre plusieurs motifs. La
            facture est recalculée sur les quantités acceptées.
        </template>
    </SaisieQuantitesDialog>
</template>
