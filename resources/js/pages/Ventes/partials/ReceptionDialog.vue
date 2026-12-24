<script setup lang="ts">
/**
 * Réception d'une vente ou d'une distribution (ADR 0074, ADR 0081) : référence = chargé net des
 * retours, sans plafond (D2 révisée le 17/12/2026). Un surplus est calculé puis, à une seconde
 * étape, accepté par le client (facturé, sorti du stock de l'agence) ou refusé (ni facturé ni sorti
 * du stock, retour au site à confirmer ; véhicule bloqué d'ici là), révision du 21/12/2026.
 * Saisie dans la fenêtre commune SaisieQuantitesDialog.
 */
import SaisieQuantitesDialog, {
    type LigneAQualifier,
} from '@/components/stock/SaisieQuantitesDialog.vue';
import {
    type CatalogueMotifsEcart,
    type TraitementSurplusOption,
} from '@/lib/saisieQuantites';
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
    /** Accepté / refusé par le client, envoyés par le serveur. */
    traitementsSurplus?: TraitementSurplusOption[];
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
    confirmed: [];
}>();

const lignes = computed<LigneAQualifier[]>(() =>
    props.lignes.map((l) => {
        const chargee = l.quantite_chargee ?? l.quantite_demandee;
        const reference = Math.max(0, chargee - (l.quantite_retournee ?? 0));

        // Seuil du surplus, jamais bloquant ici : au-delà, la quantité est un surplus à traiter.
        return {
            id: l.id,
            article: l.produit_nom ?? '—',
            valeurs: { chargee },
            reference,
            plafond: reference,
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
        surplus
        :traitements-surplus="traitementsSurplus ?? []"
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
            Renseignez les quantités effectivement reçues chez le client (0 si
            rien n'a été accepté, la marchandise cassée n'est pas comptée). Le
            type d'écart est calculé ; choisissez le motif de tout écart dans la
            liste (un seul motif par ligne). Une quantité supérieure à la
            quantité chargée est un surplus : vous indiquerez ensuite si le
            client l'accepte. La facture est recalculée sur les quantités
            acceptées.
        </template>
        <template #consigne-surplus>
            Indiquez si le client accepte chaque surplus. Accepté : il est
            facturé et sort du stock de l'agence. Refusé : il n'est ni facturé
            ni sorti du stock, et revient à l'agence avec le livreur ; son
            arrivée se confirme sur la fiche, et le véhicule ne peut pas
            préparer de nouveau chargement d'ici là.
        </template>
    </SaisieQuantitesDialog>
</template>
