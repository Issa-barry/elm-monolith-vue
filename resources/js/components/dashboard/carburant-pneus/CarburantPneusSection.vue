<script setup lang="ts">
import type {
    AnomaliesRavitaillement,
    DetailAnomaliesRavitaillement,
    FrequenceRavitaillement,
    HistoriqueCarburantPneus,
    IntervallesRavitaillement,
    SectionCarburantPneus,
} from '@/types/dashboard-carburant-pneus';
import { computed } from 'vue';
import { montantCompact, montantGnf } from '../commissions/apollo';
import DepensesBarresWidget from '../depenses/DepensesBarresWidget.vue';
import type { CarteIndicateur, LigneIndicateurs } from '../shared/indicateurs';
import LignesIndicateursApollo from '../shared/LignesIndicateursApollo.vue';
import { nombreTexte, pluriel } from '../vehicules/nombres';
import CarburantPneusAnomaliesWidget from './CarburantPneusAnomaliesWidget.vue';
import CarburantPneusEvolutionWidget from './CarburantPneusEvolutionWidget.vue';
import CarburantPneusFrequenceWidget from './CarburantPneusFrequenceWidget.vue';
import CarburantPneusHistoriqueWidget from './CarburantPneusHistoriqueWidget.vue';
import CarburantPneusIntervallesWidget from './CarburantPneusIntervallesWidget.vue';
import CarburantPneusVehiculesWidget from './CarburantPneusVehiculesWidget.vue';

// Une section de Stat-Carburant & Pneus (carburant véhicules, groupe électrogène, pneumatiques) :
// cartes, évolution, répartition par agence, classement des véhicules (sections par véhicule) et
// historique. Montants : dépenses validées ; les soumises sont comptées à part. Les rubriques d'une
// même section restent séparées (achats de pneus et « Pneumatique »).
const props = defineProps<{
    section: SectionCarburantPneus;
    historique: HistoriqueCarburantPneus;
    url: string;
    /** Fréquence de ravitaillement du véhicule choisi : carburant véhicules seulement. */
    frequence?: FrequenceRavitaillement | null;
    frequenceIntervalles?: IntervallesRavitaillement | null;
    /** Anomalies de ravitaillement, tous véhicules : carburant véhicules seulement. */
    anomalies?: AnomaliesRavitaillement | null;
    anomaliesDetail?: DetailAnomaliesRavitaillement | null;
}>();

function typesComptes(types: string[]): string {
    return types.length
        ? `Types comptés : ${types.join(', ')}.`
        : 'Aucun type de dépense correspondant dans votre organisation.';
}

function carteMontant(
    id: string,
    titre: string,
    icone: string,
    montant: number,
    nombre: number,
    definition: string,
): CarteIndicateur {
    return {
        id,
        titre,
        icone,
        definition,
        valeur: `${montantCompact(montant)} GNF`,
        valeurComplete: montantGnf(montant),
        detail: `${montantGnf(montant)} · ${pluriel(nombre, 'dépense')}`,
    };
}

const lignes = computed((): LigneIndicateurs[] => {
    const s = props.section;
    const cartes: CarteIndicateur[] = [];

    if (s.rubriques.length > 1) {
        // Une carte par rubrique : montant et nombre de dépenses par type, jamais additionnés.
        for (const r of s.rubriques) {
            cartes.push(
                carteMontant(
                    `${s.cle}-${r.cle}`,
                    r.libelle,
                    r.cle === 'pneumatique' ? 'pi-wrench' : 'pi-wallet',
                    r.montant,
                    r.nombre,
                    `Dépenses validées datées dans la période. ${typesComptes(r.types)}${r.cle === 'pneumatique' ? ' Affichées à part : elles ne sont pas assimilées à des achats de pneus.' : ''}`,
                ),
            );
        }
    } else {
        const r = s.rubriques[0];
        cartes.push(
            carteMontant(
                `${s.cle}-montant`,
                'Montant validé',
                'pi-wallet',
                s.validees.montant,
                s.validees.nombre,
                `Dépenses validées datées dans la période. ${typesComptes(r?.types ?? [])}`,
            ),
            {
                id: `${s.cle}-nombre`,
                titre: 'Dépenses validées',
                icone: 'pi-receipt',
                definition:
                    'Nombre de dépenses au statut Validé datées dans la période.',
                valeur: nombreTexte(s.validees.nombre),
                detail: 'sur la période',
            },
        );
    }

    cartes.push({
        id: `${s.cle}-en-attente`,
        titre: 'En attente de validation',
        icone: 'pi-clock',
        definition:
            'Dépenses soumises, pas encore validées : comptées à part, jamais dans les montants validés.',
        valeur: nombreTexte(s.en_attente.nombre),
        detail:
            s.en_attente.nombre > 0
                ? montantGnf(s.en_attente.montant)
                : 'Aucune dépense en attente',
    });

    return [
        {
            id: s.cle,
            titre: s.titre,
            precision: 'dépenses validées, sur la période',
            cartes,
        },
    ];
});

const avecCommande = computed(() => props.section.cle === 'carburant');
</script>

<template>
    <div
        class="grid grid-cols-12 gap-4 sm:gap-5"
        :data-testid="`section-${section.cle}`"
    >
        <p
            v-if="!section.types_trouves"
            class="col-span-12 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200"
            :data-testid="`${section.cle}-sans-type`"
        >
            Aucun type de dépense suivi par cette section n’existe dans votre
            organisation.
        </p>

        <LignesIndicateursApollo
            :lignes="lignes"
            prefixe="carburant-pneus"
            sans-titre
        />

        <CarburantPneusAnomaliesWidget
            v-if="anomalies"
            :anomalies="anomalies"
            :detail="anomaliesDetail ?? null"
            :url="url"
        />
        <template v-if="frequence">
            <CarburantPneusFrequenceWidget :frequence="frequence" />
            <div
                v-if="frequence.etat === 'ok' && frequenceIntervalles"
                class="col-span-12"
            >
                <CarburantPneusIntervallesWidget
                    :intervalles="frequenceIntervalles"
                    :url="url"
                    :seuil-jours="frequence.seuil_jours"
                />
            </div>
        </template>
        <div class="col-span-12">
            <CarburantPneusEvolutionWidget
                :rubriques="section.rubriques"
                :tranches="section.evolution.tranches"
            />
        </div>
        <div class="col-span-12">
            <DepensesBarresWidget
                titre="Répartition par agence"
                :parts="section.agences"
                :testid-vide="`${section.cle}-agences-vide`"
                qualificatif="validées"
            />
        </div>
        <div v-if="section.vehicules !== null" class="col-span-12">
            <CarburantPneusVehiculesWidget
                :vehicules="section.vehicules"
                :rubriques="section.rubriques"
                :total="section.validees.montant"
                :prefixe="section.cle"
            />
        </div>
        <div class="col-span-12">
            <CarburantPneusHistoriqueWidget
                :section="section.cle"
                :historique="historique"
                :url="url"
                :avec-type="section.rubriques.length > 1"
                :avec-vehicule="section.par_vehicule"
                :avec-commande="avecCommande"
            />
        </div>
    </div>
</template>
