<script setup lang="ts">
import type { CartesEcarts } from '@/types/dashboard-ecarts';
import { computed } from 'vue';
import type { CarteIndicateur, LigneIndicateurs } from '../shared/indicateurs';
import LignesIndicateursApollo from '../shared/LignesIndicateursApollo.vue';
import { quantiteTexte } from '../stock/quantites';

// Cartes de Stat-Écarts (cartes Apollo partagées avec Stat-Stock et Stat-RH) : quatre par ligne sur
// grand écran, deux sur tablette, une sur téléphone. Manquants et surplus portent sur l'article
// choisi (jamais additionnés entre articles) ; transferts et anomalies se comptent tous articles.
const props = defineProps<{
    cartes: CartesEcarts;
    article: string | null;
}>();

const pluriel = (n: number, mot: string) => `${n} ${mot}${n > 1 ? 's' : ''}`;

const lignes = computed((): LigneIndicateurs[] => [
    {
        id: 'periode',
        titre: 'Sur la période',
        precision: props.article ?? 'aucun écart',
        cartes: [
            {
                id: 'ecarts-transferts',
                titre: 'Transferts avec écarts',
                icone: 'pi-truck',
                definition:
                    'Transferts reçus sur la période dont au moins une ligne a un reçu (plus retourné) différent du chargé — tous articles.',
                valeur: quantiteTexte(props.cartes.transferts),
                detail: pluriel(props.cartes.lignes, 'ligne') + ' en écart',
            },
            {
                id: 'ecarts-manquants',
                titre: 'Quantités manquantes',
                icone: 'pi-arrow-down',
                definition:
                    'Chargé mais non reçu, ligne par ligne, pour l’article choisi. Jamais remis en stock automatiquement.',
                valeur: quantiteTexte(props.cartes.manquants),
                ton: props.cartes.manquants > 0 ? 'avertissement' : 'neutre',
                detail: 'Sorties du départ, jamais arrivées',
            },
            {
                id: 'ecarts-surplus',
                titre: 'Quantités excédentaires',
                icone: 'pi-arrow-up',
                definition:
                    'Reçu au-delà du chargé, ligne par ligne, pour l’article choisi : entré à la réception sans être sorti du départ.',
                valeur: quantiteTexte(props.cartes.surplus),
                ton: props.cartes.surplus > 0 ? 'avertissement' : 'neutre',
                detail: 'Entrées sans sortie correspondante',
            },
            {
                id: 'ecarts-informatiques',
                titre: 'Anomalies informatiques',
                icone: 'pi-exclamation-triangle',
                definition:
                    'Lignes dont le journal du stock ne correspond pas aux quantités déclarées (sortie ≠ chargé ou entrée ≠ reçu) — tous articles.',
                valeur: quantiteTexte(props.cartes.informatiques),
                ton:
                    props.cartes.informatiques > 0 ? 'avertissement' : 'neutre',
                detail:
                    props.cartes.informatiques > 0
                        ? pluriel(
                              props.cartes.transferts_informatiques,
                              'transfert',
                          ) + ' concerné(s)'
                        : 'Journal conforme',
            },
        ] satisfies CarteIndicateur[],
    },
]);
</script>

<template>
    <LignesIndicateursApollo :lignes="lignes" prefixe="ecarts" />
</template>
