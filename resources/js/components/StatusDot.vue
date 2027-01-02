<script setup lang="ts">
import { cn } from '@/lib/utils';
import { computed, type HTMLAttributes } from 'vue';

// Table de couleur centralisée : tout nouveau statut s'ajoute UNIQUEMENT ici.
// Le statut brut (ex: "livraison_en_cours") suffit, pas besoin de map locale.
const STATUS_COLOR_MAP: Record<string, string> = {
    // Vert — succès / terminé
    actif: 'bg-emerald-500',
    active: 'bg-emerald-500',
    valide: 'bg-emerald-500',
    validee: 'bg-emerald-500',
    // Fusion de fiches Contacts exécutée (lot 9b).
    executee: 'bg-emerald-500',
    // Période de paie validée (StatutPeriodePaie::VALIDE_RH) : salaires payables.
    valide_rh: 'bg-emerald-500',
    approuve: 'bg-emerald-500',
    paye: 'bg-emerald-500',
    payee: 'bg-emerald-500',
    livre: 'bg-emerald-500',
    livree: 'bg-emerald-500',
    cloture: 'bg-emerald-500',
    cloturee: 'bg-emerald-500',
    receptionnee: 'bg-emerald-500',
    // Facture fournisseur dont la pièce comptable est passée (ADR 0022).
    comptabilisee: 'bg-emerald-500',
    reception: 'bg-emerald-500',
    termine: 'bg-emerald-500',
    // Contrat de travail généré et signé : version figée (ADR 0044).
    signe: 'bg-emerald-500',
    disponible: 'bg-emerald-500',
    couvert: 'bg-emerald-500',
    recu: 'bg-emerald-500',
    verse: 'bg-emerald-500',
    // Partage préparé conforme au nouveau barème (reconfiguration groupée, ADR 0006) ; quantité
    // saisie égale à la référence (sens d'un écart logistique, ADR 0081).
    conforme: 'bg-emerald-500',
    // Sens calculé d'un écart logistique (ADR 0081) : l'écart est permis, avec un motif.
    surplus: 'bg-amber-500',
    manquant: 'bg-amber-500',
    // Écart de commission après régularisation de vente, réglé (ADR 0043).
    regularise: 'bg-emerald-500',
    // Écart de commission encore à régulariser (ADR 0043) : attention, rien n'est bloqué
    // hormis le paiement de la fiche concernée.
    a_regulariser: 'bg-amber-500',
    // ADR 0066 : client créé à l'inscription, nature commerciale à confirmer.
    a_qualifier: 'bg-amber-500',
    // État d'un véhicule actif dans Stat-Véhicules (TableauDeBordVehiculesService) : utilisable
    // pour tous ses usages, ou au moins un usage bloqué par sa configuration.
    operationnel: 'bg-emerald-500',
    a_configurer: 'bg-amber-500',
    // Partage Livreur d'un véhicule (liste des véhicules, PartageConformiteVehiculesService).
    fait: 'bg-emerald-500',
    non_requis: 'bg-zinc-400 dark:bg-zinc-500',
    // Statut d'un employé (StatutEmploye) : suspendu = attention, sorti = parti de l'entreprise.
    suspendu: 'bg-amber-400',
    sorti: 'bg-zinc-400 dark:bg-zinc-500',
    // Anomalie du contrôle des encaissements close sans régularisation (motif obligatoire).
    fausse_alerte: 'bg-zinc-400 dark:bg-zinc-500',
    // Monitoring des commissions (CommissionAnomalieStatut) : commission finalement générée.
    regularisee: 'bg-emerald-500',
    // Surplus de réception renvoyé au site source, arrivée pas encore confirmée.
    retour_en_cours: 'bg-blue-500',
    // Écart de transfert classé sans suite (ADR 0081) : traité, sans mouvement.
    classee_sans_suite: 'bg-zinc-400 dark:bg-zinc-500',
    // Contrôle des encaissements (StatutAnomalieEncaissement, ADR 0036) : clôturée après disparition
    // de l'écart ; alerte envoyée (AnomalieEncaissementNotification).
    resolue: 'bg-emerald-500',
    envoyee: 'bg-emerald-500',

    // Bleu — en cours
    en_cours: 'bg-blue-500',
    // Affectation de prime validée qui n'a pas encore commencé (ADR 0039).
    a_venir: 'bg-sky-400',
    // Transmission de paie transmise à la Comptabilité (ADR 0040).
    transmise: 'bg-emerald-500',
    chargement: 'bg-blue-500',
    chargement_en_cours: 'bg-blue-500',
    livraison_en_cours: 'bg-blue-500',
    transit: 'bg-blue-500',
    fonds_en_transit: 'bg-blue-500',
    envoye: 'bg-blue-500',
    calculee: 'bg-blue-500',
    // Période de paie calculée, pas encore validée (StatutPeriodePaie::CALCULE).
    calcule: 'bg-blue-500',
    repartition_validee: 'bg-blue-500',
    // Vente encaissée en totalité, en attente du versement des commissions avant clôture
    // (CommandeVente::statutAffichage()).
    commissions_a_verser: 'bg-blue-500',
    // Encaissement reçu pour une autre agence, reversement parti mais pas encore reçu (ADR 0012).
    en_cours_versement: 'bg-blue-500',
    // Précommande enregistrée, stock réservé, pas encore remise (StatutCommandeVente::RESERVEE,
    // ADR 0019). À ne pas confondre avec `reserve` (gris, règlement inter-agences).
    reservee: 'bg-blue-500',
    // Précommande prête au retrait, en attente du client (StatutCommandeVente::PREPAREE).
    preparee: 'bg-teal-500',
    // Précommande remise au client par retrait (CommandeVente::statutAffichage(), affichage seul).
    retiree: 'bg-emerald-500',
    // Bon de sortie de stock remis : pièces sorties du stock (StatutSortieStock::REMISE, ADR 0079).
    remise: 'bg-emerald-500',
    // MessageLog.status (App\Enums\MessageLogStatus) — "sent" = Nimba a accepté
    // l'envoi, jamais une confirmation de livraison (pas de statut "delivered"
    // en P1, cf. docblock de l'enum) : même couleur "en cours" que "envoye".
    sent: 'bg-blue-500',

    // Gris — brouillon / créé / pas commencé / neutralisé
    brouillon: 'bg-zinc-400 dark:bg-zinc-500',
    creee: 'bg-zinc-400 dark:bg-zinc-500',
    a_charger: 'bg-zinc-400 dark:bg-zinc-500',
    a_verifier: 'bg-zinc-400 dark:bg-zinc-500',
    inactif: 'bg-zinc-400 dark:bg-zinc-500',
    inactive: 'bg-zinc-400 dark:bg-zinc-500',
    contrepassee: 'bg-zinc-400 dark:bg-zinc-500',
    // Contrat de travail rompu (StatutContrat::ROMPU) : fin anticipée, pas une erreur.
    rompu: 'bg-zinc-400 dark:bg-zinc-500',
    // Import RH abandonné avant confirmation (StatutImportRh::ABANDONNE) : rien n'a été appliqué.
    abandonne: 'bg-zinc-400 dark:bg-zinc-500',
    // Type de prime fermé aux nouvelles attributions (StatutTypeRemuneration::FERME) : les
    // bénéficiaires actuels sont maintenus, ce n'est pas une anomalie.
    ferme: 'bg-zinc-400 dark:bg-zinc-500',
    // Affectation de prime terminée à sa date de fin (état dérivé des dates, ADR 0039).
    terminee: 'bg-zinc-400 dark:bg-zinc-500',
    // Transmission de paie : version remplacée par une suivante, ou brouillon abandonné (ADR 0040).
    remplacee: 'bg-zinc-400 dark:bg-zinc-500',
    // Contrat de travail généré : version à signer remplacée par une nouvelle génération (ADR 0044).
    remplace: 'bg-zinc-400 dark:bg-zinc-500',
    abandonnee: 'bg-zinc-400 dark:bg-zinc-500',
    // Validation RH d'une transmission de paie annulée (version conservée, ADR 0047).
    validation_annulee: 'bg-zinc-400 dark:bg-zinc-500',
    // Étape de la paie du mois vue de la Comptabilité (ReprisePaieService::etape, ADR 0047).
    paie_aucune: 'bg-zinc-400 dark:bg-zinc-500',
    paie_a_recalculer: 'bg-orange-500',
    paie_brouillon: 'bg-orange-500',
    paie_prete_a_valider: 'bg-blue-500',
    paie_validee_rh: 'bg-emerald-500',
    paie_reprise: 'bg-emerald-500',
    // Monitoring des commissions : plus aucune commission due (opération annulée, barème retiré).
    sans_objet: 'bg-zinc-400 dark:bg-zinc-500',
    // Encaissement inter-agences retenu dans un règlement en préparation (ADR 0012).
    reserve: 'bg-zinc-400 dark:bg-zinc-500',
    // Fusion de fiches Contacts annulée (lot 9b) : décision volontaire, pas une anomalie.
    fusion_annulee: 'bg-zinc-400 dark:bg-zinc-500',
    // Fusion annulée en partie : des éléments demandent une intervention (lot 9b).
    fusion_annulee_partiellement: 'bg-orange-500',

    // Rouge — impayé / rejeté / annulé
    impaye: 'bg-red-500',
    impayee: 'bg-red-500',
    a_payer: 'bg-red-500',
    rejete: 'bg-red-500',
    rejetee: 'bg-red-500',
    annule: 'bg-red-500',
    annulee: 'bg-red-500',
    // Vente annulée exceptionnellement (saisie par erreur) — cf. StatutCommandeVente::ANNULEE_ERREUR_SAISIE.
    annulee_erreur_saisie: 'bg-red-500',
    // Mouvement de fonds retourné. Le transfert logistique « retourné » (StatutTransfert::RETOURNE,
    // orange, ADR 0029) partage la même valeur : ses écrans passent `dot-class` (statut_dot_class
    // calculé côté serveur), jamais `status`.
    retourne: 'bg-red-500',
    ko: 'bg-red-500',
    expiree: 'bg-red-500',
    echoue: 'bg-red-500',
    erreur: 'bg-red-500',
    // Monitoring des commissions : commission attendue mais absente (erreur réelle à corriger).
    non_generee: 'bg-red-500',
    echec_recurrent: 'bg-red-500',
    // Alerte du contrôle des encaissements non délivrée (SMTP, quota) : retentée au contrôle suivant.
    echec: 'bg-red-500',
    // MessageLog.status — cf. commentaire "sent" plus haut.
    failed: 'bg-red-500',
    rupture: 'bg-red-500',

    // Orange — partiel / en attente / soumis
    // Vente retournée (retour total avant encaissement) : attention, pas une erreur — cf.
    // StatutCommandeVente::RETOURNEE. À ne pas confondre avec `retourne` (rouge, mouvement de fonds).
    retournee: 'bg-orange-500',
    conteste: 'bg-orange-500',
    partiel: 'bg-orange-500',
    partielle: 'bg-orange-500',
    partiellement_paye: 'bg-orange-500',
    partiellement_verse: 'bg-orange-500',
    en_attente: 'bg-orange-500',
    // Bon de sortie de stock en attente de validation (StatutSortieStock::DEMANDEE, ADR 0079).
    demandee: 'bg-orange-500',
    // Transfert de stock entre sites (StatutTransfertStock, ADR 0079, lot 5) : demande à valider,
    // marchandise en transit (information), clos non reçu (perte constatée, opération terminée).
    demande: 'bg-orange-500',
    expedie: 'bg-blue-500',
    non_recu: 'bg-amber-500',
    // Contrôle des encaissements : anomalie détectée, pas encore prise en charge.
    nouvelle: 'bg-amber-500',
    // Précommande en cours de préparation (StatutCommandeVente::A_PREPARER).
    a_preparer: 'bg-orange-500',
    // Bon de commande fournisseur en attente de validation / reçu en partie (StatutCommandeAchat).
    a_valider: 'bg-orange-500',
    // Contrat de travail généré, pas encore signé (ADR 0044) : à faire, pas une erreur.
    a_signer: 'bg-orange-500',
    partiellement_receptionnee: 'bg-orange-500',
    // Facture fournisseur réglée en partie (StatutFactureFournisseur, lot 4).
    partiellement_payee: 'bg-orange-500',
    // Facture d'achat validée et pas encore payée, affichée « Impayée » comme une facture de vente
    // (StatutFactureFournisseur::statutAffichage()) : à régler, pas une erreur.
    facture_impayee: 'bg-amber-500',
    // Statut de facturation d'un bon de commande (liste des achats) : quantités reçues sans
    // facture, ou facturées en partie — à faire, pas une erreur.
    a_facturer: 'bg-orange-500',
    partiellement_facturee: 'bg-orange-500',
    // MessageLog.status — cf. commentaire "sent" ci-dessus.
    pending: 'bg-orange-500',
    a_reverifier: 'bg-orange-500',
    // Reconfiguration groupée des partages (ADR 0006) : partage à saisir/corriger, équipe modifiée
    // depuis la préparation, ou saisie non encore enregistrée dans le brouillon.
    a_corriger: 'bg-orange-500',
    a_revalider: 'bg-orange-500',
    // Partage Livreur à faire / véhicule sans équipe : commandes refusées sur la catégorie.
    a_faire: 'bg-orange-500',
    sans_equipe: 'bg-orange-500',
    // Part du parrain (PARRAIN-021/022) : à définir / à répartir = part à 0 GNF jamais confirmée
    // (ventes refusées après la date d'activation de l'organisation) ; définie = décidée.
    a_repartir: 'bg-orange-500',
    a_definir: 'bg-amber-500',
    definie: 'bg-emerald-500',
    modifie: 'bg-blue-500',
    pending_validation: 'bg-orange-500',
    soumis: 'bg-orange-500',
    expire_bientot: 'bg-amber-500',
    // Stat-RH : CDD actif dont la fin prévue est passée, sans renouvellement ni départ — à traiter, pas
    // une erreur (la fin prévue ne fait jamais sortir le salarié).
    echeance_depassee: 'bg-orange-500',
    analyse: 'bg-orange-500',
    stock_faible: 'bg-amber-500',
    a_financer: 'bg-orange-500',
    // Encaissement reçu pour une autre agence, pas encore reversé : à faire, pas une erreur (ADR 0012).
    a_verser: 'bg-amber-500',
    // Agence qui doit remettre des fonds à la trésorerie principale : à faire, pas une erreur (ADR 0016).
    a_remettre: 'bg-amber-500',
    // Le site central lui-même (ADR 0017) : une information, pas une situation à traiter.
    tresorerie_principale: 'bg-blue-500',
    // Remises des agences au Trésor principal (ADR 0016).
    remise_en_cours: 'bg-blue-500',
    partiellement_remis: 'bg-amber-500',
    remis: 'bg-emerald-500',
    rien_a_remettre: 'bg-emerald-500',
    donnees_incompletes: 'bg-amber-500',
    stock_negatif: 'bg-orange-500',
    // Soldes de retenues de paie (ADR 0075) : report placé sur une paie ouverte = information ; solde
    // gardé (salarié sorti, dépense retirée) = à traiter au cas par cas ; report désactivé = neutre.
    // `en_attente` (orange) sert aussi au solde qui attend une paie ouverte.
    report_en_cours: 'bg-blue-500',
    suspendu_salarie_sorti: 'bg-amber-500',
    suspendu_depense_retiree: 'bg-amber-500',
    report_desactive: 'bg-zinc-400 dark:bg-zinc-500',
    // Retour de livraison (ADR 0082) : déclaré, la marchandise attend sa réception à l'agence et
    // bloque le véhicule ; réceptionné, la partie logistique est close.
    en_attente_reception: 'bg-amber-500',
    receptionne: 'bg-emerald-500',
};

const DEFAULT_DOT_CLASS = 'bg-zinc-400 dark:bg-zinc-500';

const SIZE_CLASS: Record<'sm' | 'md' | 'lg', string> = {
    sm: 'h-1.5 w-1.5',
    md: 'h-2.5 w-2.5',
    lg: 'h-3 w-3',
};

const props = withDefaults(
    defineProps<{
        label: string;
        /** Statut brut (ex: "livraison_en_cours") — résolu via STATUS_COLOR_MAP. */
        status?: string | null;
        /** Override explicite, prioritaire sur `status`. */
        dotClass?: string;
        size?: 'sm' | 'md' | 'lg';
        class?: HTMLAttributes['class'];
    }>(),
    {
        status: null,
        dotClass: undefined,
        size: 'md',
    },
);

const resolvedDotClass = computed(() => {
    if (props.dotClass) return props.dotClass;
    if (props.status) {
        return (
            STATUS_COLOR_MAP[props.status.toLowerCase()] ?? DEFAULT_DOT_CLASS
        );
    }
    return DEFAULT_DOT_CLASS;
});
</script>

<template>
    <span
        :class="
            cn(
                'inline-flex items-center gap-2 text-xs font-medium whitespace-nowrap text-foreground',
                props.class,
            )
        "
    >
        <span
            :class="
                cn('shrink-0 rounded-full', SIZE_CLASS[size], resolvedDotClass)
            "
        />
        <span>{{ label }}</span>
    </span>
</template>
