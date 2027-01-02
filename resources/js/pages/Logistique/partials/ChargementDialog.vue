<script setup lang="ts">
/**
 * Chargement d'un transfert (ADR 0074, ADR 0081) : référence = demandée, sans plafond ; sans
 * quantité demandée, aucun écart ne peut être calculé. Les pertes déclarées sortent du stock du
 * site source à la validation (ECLOG-008). Un transfert ne part jamais vide : tout à 0 bloque la
 * validation (ECLOG-015), comme le serveur (TransfertLogistiqueService). Saisie dans la fenêtre commune SaisieQuantitesDialog.
 */
import SaisieQuantitesDialog, {
    type LigneAQualifier,
} from '@/components/stock/SaisieQuantitesDialog.vue';
import { type CatalogueMotifsEcart } from '@/lib/saisieQuantites';
import { Truck } from 'lucide-vue-next';
import { computed } from 'vue';

interface LigneProp {
    id: number;
    produit_nom: string;
    quantite_demandee: number | null;
}

/** Même texte que TransfertLogistiqueService::MESSAGE_AUCUNE_MARCHANDISE_CHARGEE. */
const MESSAGE_AUCUNE_MARCHANDISE =
    "Aucune marchandise n'a été chargée. Vous ne pouvez pas valider le départ de ce transfert. Si aucun produit ne doit être transféré, veuillez annuler le transfert.";

const props = defineProps<{
    visible: boolean;
    transfertId: number;
    lignes: LigneProp[];
    motifsEcart: CatalogueMotifsEcart;
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
    confirmed: [];
}>();

const lignes = computed<LigneAQualifier[]>(() =>
    props.lignes.map((l) => ({
        id: l.id,
        article: l.produit_nom,
        valeurs: { demandee: l.quantite_demandee },
        reference: l.quantite_demandee,
        plafond: null,
    })),
);
</script>

<template>
    <SaisieQuantitesDialog
        :visible="visible"
        titre="Valider le chargement"
        etape="chargement_transfert"
        :motifs-ecart="motifsEcart"
        :colonnes="[{ cle: 'demandee', libelle: 'Qté demandée' }]"
        libelle-quantite="Qté chargée"
        nom-quantite="Quantité chargée"
        id-quantite="chargement-qte"
        champ-quantite="quantite_chargee"
        :lignes="lignes"
        :url="`/backoffice/logistique/${transfertId}/statut/avancer`"
        :message-tout-a-zero="MESSAGE_AUCUNE_MARCHANDISE"
        libelle-valider="Valider et partir en livraison"
        libelle-en-cours="Enregistrement…"
        :icone="Truck"
        :succes="{
            summary: 'Chargement validé',
            detail: 'Le transfert est en cours de livraison.',
        }"
        @update:visible="emit('update:visible', $event)"
        @confirmed="emit('confirmed')"
    >
        <template #consigne>
            Renseignez les quantités réellement chargées dans le véhicule (0
            pour un produit non chargé ; au moins un produit doit être chargé).
            Le type d'écart est calculé ; choisissez le motif de tout écart dans
            la liste (un seul motif par ligne).
        </template>
    </SaisieQuantitesDialog>
</template>
