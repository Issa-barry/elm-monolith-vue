<script setup lang="ts">
import InfoTooltip from '@/components/InfoTooltip.vue';
import { partEnPourcentage } from '@/lib/pourcentages';
import type {
    AnomaliesRavitaillement,
    DetailAnomaliesRavitaillement,
} from '@/types/dashboard-carburant-pneus';
import { computed } from 'vue';
import { CARTE_APOLLO, TITRE_GRAPHIQUE_APOLLO } from '../commissions/apollo';
import type { CarteIndicateur, LigneIndicateurs } from '../shared/indicateurs';
import LignesIndicateursApollo from '../shared/LignesIndicateursApollo.vue';
import { nombreTexte, pluriel } from '../vehicules/nombres';
import CarburantPneusAnomaliesDetailWidget from './CarburantPneusAnomaliesDetailWidget.vue';
import { dateFr } from './format';

// Carte de conformité « Anomalies de ravitaillement » (docs/anomalies-ravitaillement.md) : pleins faits
// avant le seuil de commandes depuis le plein précédent, selon le compteur partagé de la règle
// DEPCARB-009. Indicateur principal : les véhicules distincts. Avant l'activation du contrôle de
// saisie, un plein sous le seuil est un écart **potentiel** à la règle, jamais présenté comme une
// fraude ; les pleins indéterminés sont comptés à part. Tous les chiffres viennent du serveur.
const props = defineProps<{
    anomalies: AnomaliesRavitaillement;
    detail: DetailAnomaliesRavitaillement | null;
    url: string;
}>();

const stats = computed(() =>
    props.anomalies.etat === 'ok' ? props.anomalies : null,
);

const lignes = computed((): LigneIndicateurs[] => {
    const s = stats.value;
    const cartes: CarteIndicateur[] = [];

    if (s) {
        const sousSeuil = s.pleins_sous_seuil;
        cartes.push(
            {
                id: 'anomalies-vehicules',
                titre: 'Véhicules concernés',
                icone: 'pi-truck',
                definition:
                    'Véhicules distincts ayant au moins un plein fait avant le nombre de commandes requis depuis leur plein précédent (anomalie avérée ou écart potentiel).',
                valeur: nombreTexte(s.vehicules),
                detail:
                    s.averees > 0
                        ? `dont ${pluriel(s.averees, 'anomalie avérée', 'anomalies avérées')}`
                        : s.vehicules > 0
                          ? 'écarts potentiels à la règle'
                          : 'aucun écart sur la période',
                ton:
                    s.averees > 0
                        ? 'danger'
                        : s.vehicules > 0
                          ? 'avertissement'
                          : 'neutre',
            },
            {
                id: 'anomalies-pleins',
                titre: 'Pleins sous le seuil',
                icone: 'pi-exclamation-triangle',
                definition: `Pleins dont le nombre de commandes depuis le plein précédent est inférieur au seuil. La part est calculée sur les ${pluriel(s.evaluables, 'plein évaluable', 'pleins évaluables')} (compte établi), pas sur les ${pluriel(s.pleins, 'plein')} de la période. Avant l’activation du contrôle de saisie, ce sont des écarts potentiels à la règle, pas des fraudes établies.`,
                valeur: nombreTexte(sousSeuil),
                // Une ligne : le nombre de pleins évaluables est dans l'infobulle.
                detail:
                    s.evaluables > 0
                        ? `${partEnPourcentage(sousSeuil, s.evaluables)} des pleins évaluables`
                        : 'aucun plein évaluable',
                ton: sousSeuil > 0 ? 'avertissement' : 'neutre',
            },
            {
                id: 'anomalies-regle',
                titre: 'Règle de référence',
                icone: 'pi-sliders-h',
                definition: `Nombre de commandes à réaliser après un plein avant le plein suivant (Paramètres → Dépenses). ${s.seuil_historise ? '' : 'Le seuil actuel est appliqué à tout l’historique.'} Seuls les pleins saisis après l’activation du contrôle peuvent être des anomalies avérées.`,
                valeur: pluriel(s.seuil, 'commande'),
                detail:
                    s.controle_actif && s.controle_depuis
                        ? `contrôlée depuis le ${dateFr(s.controle_depuis)}`
                        : 'contrôle désactivé',
            },
            {
                id: 'anomalies-indetermines',
                titre: 'Indéterminés',
                icone: 'pi-question-circle',
                definition:
                    'Pleins dont la conformité ne peut pas être établie : plein sans commande rattachée, plein précédent sans commande, ou vente de l’intervalle annulée après le plein. Jamais comptés comme anomalies.',
                valeur: nombreTexte(s.indeterminees),
                detail:
                    s.indeterminees > 0
                        ? 'non qualifiés, voir le détail'
                        : 'aucun',
            },
        );
    }

    return [
        {
            id: 'anomalies',
            titre: 'Anomalies de ravitaillement',
            precision:
                'pleins faits avant le nombre de commandes requis depuis le plein précédent',
            cartes,
        },
    ];
});

const agences = computed(() => {
    const s = stats.value;
    if (!s) return [];

    return s.agences.map((a) => ({
        ...a,
        part: partEnPourcentage(a.nombre, s.pleins_sous_seuil),
    }));
});
</script>

<template>
    <LignesIndicateursApollo :lignes="lignes" prefixe="carburant-pneus" />

    <div
        v-if="anomalies.etat === 'droits'"
        class="col-span-12 rounded-md border border-[var(--p-content-border-color)] bg-[var(--p-content-background)] px-4 py-3 text-sm text-[var(--p-text-muted-color)]"
        data-testid="anomalies-droits"
    >
        Les anomalies de ravitaillement comptent des ventes et des transferts :
        elles demandent aussi les droits de lecture des ventes et de la
        logistique, avec ces modules actifs.
    </div>

    <template v-if="stats">
        <p
            v-if="stats.vehicules_exclus"
            class="col-span-12 -mt-3 text-[13px] text-[var(--p-text-muted-color)]"
            data-testid="anomalies-vehicules-exclus"
        >
            Les véhicules ravitaillés ou ayant roulé dans des agences hors de
            votre périmètre ne sont pas analysés.
        </p>

        <div
            v-if="stats.pleins_sous_seuil + stats.indeterminees > 0"
            class="col-span-12"
        >
            <div :class="CARTE_APOLLO">
                <div class="mb-1 flex items-center gap-2">
                    <div :class="TITRE_GRAPHIQUE_APOLLO">
                        Détail des anomalies
                    </div>
                    <InfoTooltip
                        label="Lecture des anomalies de ravitaillement"
                    >
                        <span data-testid="anomalies-aide">
                            Chaque plein est placé par la commande qui lui est
                            rattachée ; on compte les commandes du véhicule,
                            toutes agences, créées après celle du plein
                            précédent et jusqu’à la sienne. Anomalie avérée :
                            plein saisi après l’activation du contrôle, qui
                            aurait dû le bloquer. Écart potentiel : plein
                            antérieur au contrôle. Indéterminé : conformité
                            impossible à établir. Le filtre agence retient les
                            pleins de l’agence ; le compte suit le véhicule dans
                            toutes les agences.
                        </span>
                    </InfoTooltip>
                </div>
                <p class="mb-5 text-[13px] text-[var(--p-text-muted-color)]">
                    Écarts et pleins indéterminés de la période, les plus
                    récents d’abord.
                </p>

                <table
                    v-if="agences.length"
                    class="mb-6 w-full max-w-xl text-sm"
                    data-testid="anomalies-agences"
                >
                    <thead>
                        <tr
                            class="border-b border-[var(--p-content-border-color)] text-left"
                        >
                            <th class="py-2 font-semibold">Agence</th>
                            <th
                                class="py-2 pl-4 text-right font-semibold whitespace-nowrap"
                            >
                                Pleins sous le seuil
                            </th>
                            <th
                                class="py-2 pl-4 text-right font-semibold whitespace-nowrap"
                            >
                                Part
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="a in agences"
                            :key="a.label"
                            class="border-b border-[var(--p-content-border-color)] last:border-0"
                        >
                            <td class="py-1.5">{{ a.label }}</td>
                            <td
                                class="py-1.5 pl-4 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ nombreTexte(a.nombre) }}
                            </td>
                            <td
                                class="py-1.5 pl-4 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ a.part }}
                            </td>
                        </tr>
                    </tbody>
                </table>

                <CarburantPneusAnomaliesDetailWidget
                    v-if="detail"
                    :detail="detail"
                    :url="url"
                />
            </div>
        </div>
    </template>
</template>
