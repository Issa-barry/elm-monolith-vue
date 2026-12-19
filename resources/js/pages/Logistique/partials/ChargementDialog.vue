<script setup lang="ts">
/**
 * Chargement d'un transfert (ADR 0074, ADR 0081) : référence = demandée, sans plafond ; sans
 * quantité demandée, aucun écart ne peut être calculé. Les pertes déclarées sortent du stock du
 * site source à la validation (ECLOG-008). Saisie dans la fenêtre commune SaisieQuantitesDialog.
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
            Renseignez les quantités réellement chargées dans le véhicule (0 si
            rien n'a été chargé). Le type d'écart est calculé ; choisissez le
            motif de tout écart, ou répartissez-le entre plusieurs motifs.
        </template>
    </SaisieQuantitesDialog>
</template>
