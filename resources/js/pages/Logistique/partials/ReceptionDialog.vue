<script setup lang="ts">
/**
 * Réception d'un transfert (ADR 0074, ADR 0081) : référence et plafond = chargé − revenu au site
 * source (D3, ADR 0029) ; l'excédent physique se déclare à part et reste hors stock jusqu'à sa
 * régularisation (ECLOG-010). La destination vue est toujours envoyée (ADR 0077). Saisie dans la
 * fenêtre commune SaisieQuantitesDialog.
 */
import SaisieQuantitesDialog, {
    type ColonneReference,
    type LigneAQualifier,
} from '@/components/stock/SaisieQuantitesDialog.vue';
import { type CatalogueMotifsEcart } from '@/lib/saisieQuantites';
import { computed } from 'vue';

interface LigneProp {
    id: number;
    produit_nom: string;
    quantite_chargee: number | null;
    quantite_recue: number | null;
    /** Déjà revenu au site source (ADR 0029) — absent ou 0 sans retour. */
    quantite_retournee?: number;
    ecart_type: string | null;
    ecart_motif: string | null;
}

const props = defineProps<{
    visible: boolean;
    transfertId: number;
    /**
     * Destination affichée à l'ouverture (ADR 0077), toujours envoyée : le serveur refuse la
     * réception si le transfert a été redirigé entre-temps.
     */
    destinationAttendueId: string | number | null;
    lignes: LigneProp[];
    motifsEcart: CatalogueMotifsEcart;
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
    confirmed: [];
}>();

const avecRetours = computed(() =>
    props.lignes.some((l) => (l.quantite_retournee ?? 0) > 0),
);

const colonnes = computed<ColonneReference[]>(() => [
    { cle: 'chargee', libelle: 'Chargé' },
    ...(avecRetours.value ? [{ cle: 'retournee', libelle: 'Retourné' }] : []),
]);

const lignes = computed<LigneAQualifier[]>(() =>
    props.lignes.map((l) => {
        const chargee = l.quantite_chargee ?? 0;
        const retournee = l.quantite_retournee ?? 0;
        const attendue = Math.max(0, chargee - retournee);

        return {
            id: l.id,
            article: l.produit_nom,
            valeurs: { chargee, retournee },
            reference: attendue,
            plafond: attendue,
            detailPlafond:
                retournee > 0
                    ? `chargé ${chargee}, retourné ${retournee}`
                    : `chargé ${chargee}`,
        };
    }),
);
</script>

<template>
    <SaisieQuantitesDialog
        :visible="visible"
        titre="Valider la réception"
        etape="reception_transfert"
        :motifs-ecart="motifsEcart"
        :colonnes="colonnes"
        libelle-quantite="Reçu"
        nom-quantite="Quantité reçue"
        id-quantite="reception-qte"
        champ-quantite="quantite_recue"
        :lignes="lignes"
        :url="`/backoffice/logistique/${transfertId}/statut/avancer`"
        :donnees="{ destination_attendue_id: destinationAttendueId }"
        excedent
        libelle-valider="Valider la réception"
        :succes="{
            summary: 'Réception validée',
            detail: 'Le transfert est maintenant réceptionné.',
        }"
        @update:visible="emit('update:visible', $event)"
        @confirmed="emit('confirmed')"
    >
        <template #consigne>
            Renseignez les quantités reçues à destination (0 si rien n'a été
            reçu, la marchandise cassée n'est pas comptée). Le type d'écart est
            calculé ; choisissez le motif de tout écart dans la liste (un seul
            motif par ligne). Une marchandise en trop dans le véhicule se
            déclare à part, comme excédent.
            <template v-if="avecRetours">
                La marchandise déjà revenue au site source est déduite : elle ne
                peut plus être réceptionnée.
            </template>
        </template>
    </SaisieQuantitesDialog>
</template>
