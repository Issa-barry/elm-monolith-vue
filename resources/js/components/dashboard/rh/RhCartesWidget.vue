<script setup lang="ts">
import { formatPourcentage, partEnPourcentage } from '@/lib/pourcentages';
import { formatGNF } from '@/lib/utils';
import type {
    AbsencesRh,
    ContratsRh,
    EffectifsRh,
    FinCddRh,
    PaieRh,
    PrimesRh,
} from '@/types/dashboard-rh';
import { computed } from 'vue';
import { montantCompact } from '../commissions/apollo';
import type { LigneIndicateurs } from '../shared/indicateurs';
import LignesIndicateursApollo from '../shared/LignesIndicateursApollo.vue';
import { nombreTexte, pluriel } from './nombres';

// Cartes de Stat-RH, cartes Apollo partagées avec Stat-Stock (LignesIndicateursApollo) : quatre par
// ligne sur grand écran, deux sur tablette, une sur téléphone. Une ligne par liste RH, affichée seulement avec
// sa permission (le serveur n'envoie pas le bloc sinon) :
// - Effectifs (à ce jour ; entrées et sorties de la période) ;
// - Contrats (à ce jour) ;
// - Absences (jours écoulés de la période) ;
// - Primes (lot R2 : mois de paie de la période, version validée par les RH ou calcul provisoire) ;
// - Paie (lot R2 : mois validés par la Comptabilité).
// Montants abrégés comme Stat-Dépenses (« 1,7 M »), montant complet en infobulle.
const props = defineProps<{
    effectifs: EffectifsRh | null;
    sansDateEmbauche: number | null;
    contrats: ContratsRh | null;
    finsCdd: FinCddRh[] | null;
    absences: AbsencesRh | null;
    primes?: PrimesRh | null;
    paie?: PaieRh | null;
}>();

function montant(valeur: number): { valeur: string; valeurComplete: string } {
    return {
        valeur: montantCompact(valeur),
        valeurComplete: formatGNF(valeur),
    };
}

/** « paie de novembre 2026 », « paie d’octobre 2026 » ou « 3 mois de paie, septembre 2026 – novembre 2026 ». */
function moisTexte(libelles: string[]): string {
    const bas = libelles.map((l) => l.toLowerCase());
    if (bas.length === 1)
        return `paie ${/^[aeiou]/.test(bas[0]) ? 'd’' : 'de '}${bas[0]}`;

    return `${bas.length} mois de paie, ${bas[0]} – ${bas[bas.length - 1]}`;
}

function precisionPrimes(p: PrimesRh): string {
    if (p.mois.length === 0) return 'aucun mois de paie écoulé sur la période';
    const valides = p.mois.filter((m) => m.statut === 'valide').length;
    const provisoires = p.mois.filter((m) => m.statut === 'provisoire').length;
    let etat = 'aucune paie validée';
    if (provisoires === 0 && valides > 0) etat = 'validée par les RH';
    else if (valides === 0 && provisoires > 0)
        etat = 'provisoire, recalculée à chaque saisie';
    else if (valides > 0)
        etat = `${valides} validé${valides > 1 ? 's' : ''} par les RH, ${provisoires} provisoire${provisoires > 1 ? 's' : ''}`;

    return `${moisTexte(p.mois.map((m) => m.libelle))}, ${etat}`;
}

function etatPrimes(p: PrimesRh): string {
    const provisoires = p.mois.filter((m) => m.statut === 'provisoire').length;
    const valides = p.mois.filter((m) => m.statut === 'valide').length;
    if (provisoires > 0 && valides > 0) return 'En partie provisoire';
    if (provisoires > 0) return 'Provisoire, avant validation RH';

    return valides > 0 ? 'Validées par les RH' : 'Aucune paie sur la période';
}

function lignePrimes(p: PrimesRh): LigneIndicateurs {
    return {
        id: 'primes',
        titre: 'Primes',
        precision: precisionPrimes(p),
        cartes: [
            {
                id: 'primes-versees',
                titre: 'Primes versées',
                icone: 'pi-wallet',
                definition:
                    'Primes, indemnités et allocations du mois : version validée par les RH, sinon calcul du moment à partir des primes attribuées et validées (provisoire).',
                ...montant(p.primes),
                detail: etatPrimes(p),
            },
            {
                id: 'beneficiaires',
                titre: 'Bénéficiaires',
                icone: 'pi-users',
                definition:
                    'Salariés qui reçoivent au moins une prime ou un avantage en nature sur les mois comptés.',
                valeur: nombreTexte(p.beneficiaires),
                detail: `sur ${pluriel(p.salaries, 'salarié')} de la paie`,
            },
            {
                id: 'part-primes',
                titre: 'Part des primes',
                icone: 'pi-percentage',
                definition:
                    'Primes versées ÷ total versé (salaires de base + primes versées). Les avantages en nature ne sont pas versés.',
                valeur:
                    p.total_verse > 0
                        ? partEnPourcentage(p.primes, p.total_verse)
                        : '—',
                detail: `du total versé, ${formatGNF(p.total_verse)}`,
            },
            {
                id: 'avantages',
                titre: 'Avantages en nature',
                icone: 'pi-gift',
                definition:
                    'Avantages en nature valorisés (logement, véhicule…) : comptés dans la rémunération, jamais dans le net à payer.',
                ...montant(p.avantages),
                detail: 'Hors net à payer',
            },
        ],
    };
}

function lignePaie(p: PaieRh): LigneIndicateurs {
    return {
        id: 'paie',
        titre: 'Paie',
        precision:
            p.mois.length === 0
                ? 'aucun mois validé par la Comptabilité sur la période'
                : `${moisTexte(p.mois)}, validée par la Comptabilité`,
        cartes: [
            {
                id: 'masse-salariale',
                titre: 'Masse salariale',
                icone: 'pi-money-bill',
                definition:
                    'Total brut (salaires de base + primes versées) des mois validés par la Comptabilité : Validé RH, payé ou clôturé.',
                ...montant(p.masse_salariale),
                detail: `${pluriel(p.salaries, 'salarié')} · brut`,
            },
            {
                id: 'paie-primes',
                titre: 'Dont primes',
                icone: 'pi-wallet',
                definition:
                    'Primes, indemnités et allocations comprises dans la masse salariale validée.',
                ...montant(p.primes),
                detail: `${partEnPourcentage(p.primes, p.masse_salariale)} de la masse salariale`,
            },
            {
                id: 'paye',
                titre: 'Payé',
                icone: 'pi-check-circle',
                definition:
                    'Paiements de salaire enregistrés sur ces mois (sorties de trésorerie réelles).',
                ...montant(p.paye),
                detail: `sur ${formatGNF(p.net)} net à payer`,
            },
            {
                id: 'reste',
                titre: 'Reste à payer',
                icone: 'pi-clock',
                definition:
                    'Net à payer − paiements enregistrés, salarié par salarié.',
                ...montant(p.reste),
                ton: p.reste > 0 ? 'avertissement' : 'neutre',
                detail: `${pluriel(p.salaries_a_payer, 'salarié')} à payer`,
            },
        ],
    };
}

function ligneEffectifs(e: EffectifsRh): LigneIndicateurs {
    const sansDate = props.sansDateEmbauche ?? 0;

    return {
        id: 'effectifs',
        titre: 'Effectifs',
        precision: 'à ce jour ; entrées et sorties sur la période',
        cartes: [
            {
                id: 'actifs',
                titre: 'Salariés actifs',
                icone: 'pi-users',
                definition:
                    'Salariés au statut Actif aujourd’hui, dans les agences du filtre.',
                valeur: nombreTexte(e.actifs),
                detail: `${nombreTexte(e.actifs + e.suspendus)} présents avec les suspendus`,
            },
            {
                id: 'suspendus',
                titre: 'Salariés suspendus',
                icone: 'pi-pause-circle',
                definition:
                    'Salariés au statut Suspendu aujourd’hui : toujours dans l’effectif.',
                valeur: nombreTexte(e.suspendus),
                detail: 'Statut Suspendu',
            },
            {
                id: 'entrees',
                titre: 'Entrées',
                icone: 'pi-sign-in',
                definition:
                    'Salariés dont la date d’embauche tombe dans la période. Un dossier sans date d’embauche n’est jamais compté.',
                valeur: nombreTexte(e.entrees),
                detail:
                    sansDate > 0
                        ? `${nombreTexte(sansDate)} sans date d’embauche`
                        : 'Date d’embauche dans la période',
            },
            {
                id: 'sorties',
                titre: 'Sorties',
                icone: 'pi-sign-out',
                definition:
                    'Départs enregistrés dont la date de sortie effective tombe dans la période.',
                valeur: nombreTexte(e.sorties),
                detail: 'Départs de la période',
            },
        ],
    };
}

function ligneContrats(c: ContratsRh, fins: FinCddRh[]): LigneIndicateurs {
    const depassees = fins.filter(
        (f) => f.statut === 'echeance_depassee',
    ).length;

    return {
        id: 'contrats',
        titre: 'Contrats',
        precision: 'à ce jour',
        cartes: [
            {
                id: 'cdi',
                titre: 'CDI en cours',
                icone: 'pi-briefcase',
                definition:
                    'Salariés actifs ou suspendus dont le contrat actif est un CDI.',
                valeur: nombreTexte(c.cdi),
                detail: 'Durée indéterminée',
            },
            {
                id: 'cdd',
                titre: 'CDD en cours',
                icone: 'pi-calendar',
                definition:
                    'Salariés actifs ou suspendus dont le contrat actif est un CDD.',
                valeur: nombreTexte(c.cdd),
                detail: 'Durée déterminée',
            },
            {
                id: 'sans-contrat',
                titre: 'Sans contrat en cours',
                icone: 'pi-file',
                definition:
                    'Salariés actifs sans contrat au statut Actif (aucun contrat, ou contrats terminés ou rompus).',
                valeur: nombreTexte(c.sans_contrat),
                detail: 'Salariés actifs',
            },
            {
                id: 'fins-cdd',
                titre: 'Fins de CDD à traiter',
                icone: 'pi-calendar-times',
                definition:
                    'CDD en cours dont la fin prévue est dépassée ou atteinte dans les 30 jours : renouvellement, nouveau contrat ou départ à décider.',
                valeur: nombreTexte(fins.length),
                ton: fins.length > 0 ? 'avertissement' : 'neutre',
                detail: `${depassees} ${depassees > 1 ? 'dépassées' : 'dépassée'} · ${fins.length - depassees} sous 30 jours`,
            },
        ],
    };
}

// Taux calculé sur les seuls salariés dont la période d'emploi est connue (date d'embauche, et date
// de sortie s'ils sont sortis). Le nombre de salariés retenus et exclus et les jours attendus ne
// sont envoyés qu'avec l'accès aux fiches salariés : sinon, seul le taux est affiché.
function definitionTaux(a: AbsencesRh): string {
    const base =
        'Jours d’absence ÷ jours de présence attendus, en jours calendaires écoulés de la période, sur les seuls salariés dont la date d’embauche (et la date de sortie s’ils sont sortis) est connue.';

    return a.jours_attendus === null || a.jours_attendus === 0
        ? base
        : `${base} ${nombreTexte(a.jours_attendus)} jours attendus.`;
}

function detailTaux(a: AbsencesRh): string {
    if (a.taux_motif === 'periode')
        return 'Période bornée et commencée requise';
    if (a.salaries_taux !== null && a.salaries_exclus !== null) {
        return `${nombreTexte(a.salaries_taux)} pris en compte · ${pluriel(a.salaries_exclus, 'exclu')}`;
    }

    return a.taux_motif === 'aucun_salarie'
        ? 'Aucune date d’embauche connue'
        : 'Salariés à date d’embauche connue';
}

function ligneAbsences(a: AbsencesRh): LigneIndicateurs {
    return {
        id: 'absences',
        titre: 'Absences',
        precision: a.jusqu_au
            ? `jours écoulés de la période, jusqu’au ${new Date(`${a.jusqu_au}T00:00:00`).toLocaleDateString('fr-FR')}`
            : 'période pas encore commencée',
        cartes: [
            {
                id: 'jours-absence',
                titre: 'Jours d’absence',
                icone: 'pi-calendar-minus',
                definition:
                    'Jours calendaires d’absence enregistrée (annulées exclues), dates incluses, sur les jours écoulés de la période.',
                valeur: nombreTexte(a.jours),
                detail: `${pluriel(a.absences, 'absence')} · ${pluriel(a.salaries, 'salarié')}`,
            },
            {
                id: 'taux',
                titre: 'Taux d’absentéisme',
                icone: 'pi-percentage',
                definition: definitionTaux(a),
                valeur: a.taux === null ? '—' : formatPourcentage(a.taux),
                detail: detailTaux(a),
            },
            {
                id: 'injustifiees',
                titre: 'Absences injustifiées',
                icone: 'pi-ban',
                definition:
                    'Jours d’absence au seul motif « Absence injustifiée ».',
                valeur: nombreTexte(a.injustifiees_jours),
                detail: `${pluriel(a.injustifiees_jours, 'jour')} · ${pluriel(a.injustifiees_absences, 'absence')}`,
            },
            {
                id: 'absents',
                titre: 'Absents aujourd’hui',
                icone: 'pi-user-minus',
                definition:
                    'Salariés dont une absence enregistrée couvre aujourd’hui.',
                valeur: nombreTexte(a.absents_aujourdhui),
                detail: `${pluriel(a.a_venir, 'absence')} à venir`,
            },
        ],
    };
}

const lignes = computed((): LigneIndicateurs[] => {
    const resultat: LigneIndicateurs[] = [];
    if (props.effectifs) resultat.push(ligneEffectifs(props.effectifs));
    if (props.contrats)
        resultat.push(ligneContrats(props.contrats, props.finsCdd ?? []));
    if (props.absences) resultat.push(ligneAbsences(props.absences));
    if (props.primes) resultat.push(lignePrimes(props.primes));
    if (props.paie) resultat.push(lignePaie(props.paie));

    return resultat;
});
</script>

<template>
    <LignesIndicateursApollo :lignes="lignes" prefixe="rh" />
</template>
