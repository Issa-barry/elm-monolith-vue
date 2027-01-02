<script setup lang="ts">
import DetailEtapeActivite from '@/components/commande-vente/DetailEtapeActivite.vue';
import type {
    EncaissementAgences,
    EncaissementPayload,
    MoyenEncaissement,
} from '@/components/payment/moyensEncaissement';
import PaymentCard from '@/components/payment/PaymentCard.vue';
import TicketCommandeVente from '@/components/print/TicketCommandeVente.vue';
import StatusDot from '@/components/StatusDot.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import { useTicketPrint } from '@/composables/useTicketPrint';
import AppLayout from '@/layouts/AppLayout.vue';
import { resumeActivite, texteEtape } from '@/lib/activiteVente';
import {
    type CatalogueMotifsEcart,
    type TraitementSurplusOption,
} from '@/lib/saisieQuantites';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    CalendarClock,
    CheckCircle,
    CheckCircle2,
    ExternalLink,
    Eye,
    FileText,
    HandCoins,
    MoreVertical,
    Package,
    PackageCheck,
    PackageOpen,
    Pencil,
    Printer,
    Receipt,
    RotateCcw,
    Scale,
    ShieldAlert,
    Truck,
    XCircle,
} from 'lucide-vue-next';
import Dialog from 'primevue/dialog';
import Select from 'primevue/select';
import Textarea from 'primevue/textarea';
import { useToast } from 'primevue/usetoast';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import AnnulationExceptionnelleDialog from './partials/AnnulationExceptionnelleDialog.vue';
import ChargementDialog from './partials/ChargementDialog.vue';
import PrecommandeActions, {
    type PrecommandeData,
} from './partials/PrecommandeActions.vue';
import ReceptionDialog from './partials/ReceptionDialog.vue';
import ReceptionRetourDialog from './partials/ReceptionRetourDialog.vue';
import RegularisationDialog from './partials/RegularisationDialog.vue';
import RetourDialog from './partials/RetourDialog.vue';
import SurplusRefuses, {
    type SurplusRefuse,
} from './partials/SurplusRefuses.vue';

// ── Types ─────────────────────────────────────────────────────────────────────
interface AuditEntry {
    id: number;
    event_code: string;
    event_label: string;
    actor_name: string;
    old_values: Record<string, unknown> | null;
    new_values: Record<string, unknown> | null;
    created_at: string;
}

interface ActiviteEntry {
    id: string;
    action: string;
    action_label: string;
    user_name: string;
    created_at: string;
    details: Record<string, unknown> | null;
}

interface Encaissement {
    id: number;
    montant: number;
    date_encaissement: string;
    heure: string | null;
    mode_paiement: string;
    mode_paiement_label: string;
    operateur_mobile_money_label: string | null;
    reference_paiement: string | null;
    /** Acompte de précommande, reçu avant la remise (ADR 0019). */
    est_acompte: boolean;
    note: string | null;
    created_by: string | null;
    /** Agence qui a reçu l'argent (ADR 0012). */
    encaisse_a: string | null;
    /** Reçu par une autre agence que celle de la commande : un reversement est dû. */
    pour_autre_agence: boolean;
    /** Reversement à l'agence de la commande — seulement pour un encaissement reçu ailleurs. */
    reversement: {
        statut: string;
        statut_label: string;
        mouvement_reference: string | null;
    } | null;
}

interface FactureData {
    id: number;
    reference: string;
    montant_net: number;
    montant_encaisse: number;
    montant_restant: number;
    statut: string;
    statut_label: string;
    encaissements: Encaissement[];
}

interface LigneCommande {
    id: string;
    produit_id: string;
    produit_nom: string | null;
    quantite_demandee: number;
    quantite_chargee: number | null;
    quantite_livree: number | null;
    /** Cumul des retours de livraison de cette ligne (cf. CommandeVenteRetourService). */
    quantite_retournee: number;
    /** Ce qu'il reste à pouvoir retourner : chargé moins déjà retourné. */
    quantite_retournable: number;
    type_ecart: string | null;
    type_ecart_label: string | null;
    commentaire_ecart: string | null;
    type_ecart_reception: string | null;
    type_ecart_reception_label: string | null;
    commentaire_ecart_reception: string | null;
    ecart_chargement: number | null;
    ecart_livraison: number | null;
    prix_usine_snapshot: number;
    prix_vente_snapshot: number;
    // null pour les commandes créées avant la tarification par nature de client (backfillées en
    // 'usine'/'vente' à partir de mode_tarification_snapshot, cf. migration correspondante) —
    // reste défensivement optionnel ici au cas où une ligne y échapperait.
    prix_origine_snapshot?:
        | 'usine'
        | 'vente'
        | 'externe'
        | 'revendeur'
        | 'distributeur'
        | null;
    total_ligne: number;
}

const PRIX_ORIGINE_LABELS: Record<string, string> = {
    usine: 'Prix usine',
    vente: 'Prix vente',
    externe: 'Prix externe',
    revendeur: 'Prix revendeur',
    distributeur: 'Prix distributeur',
};

interface VehiculeDetail {
    nom: string;
    immatriculation: string | null;
    type: string | null;
    capacites: { categorie_nom: string; capacite_max: number }[];
    proprietaire_nom: string | null;
    proprietaire_telephone: string | null;
    proprietaire_code_phone_pays: string | null;
}

interface ClientDetail {
    nom: string;
    telephone: string | null;
    code_phone_pays: string | null;
    ville: string | null;
    adresse: string | null;
    cashback_eligible: boolean;
}

interface MembreEquipe {
    nom: string;
    telephone: string | null;
}

interface EquipeDetail {
    nom: string;
    taux_commission_proprietaire: number | null;
    chauffeur: MembreEquipe | null;
    convoyeurs: MembreEquipe[];
}

interface CommandeData {
    id: string;
    reference: string;
    statut: string;
    statut_label: string;
    statut_affichage: { value: string; label: string };
    statut_color: string;
    total_commande: number;
    mode_tarification_snapshot: string | null;
    mode_tarification_label: string | null;
    mode_remise_grossiste: string | null;
    mode_remise_grossiste_label: string | null;
    est_precommande: boolean;
    date_remise_prevue: string | null;
    en_retard: boolean;
    vehicule_nom: string | null;
    vehicule_detail: VehiculeDetail | null;
    livreur_nom: string | null;
    livreur_telephone: string | null;
    equipe_detail: EquipeDetail | null;
    client_nom: string | null;
    client_detail: ClientDetail | null;
    site_nom: string | null;
    motif_annulation: string | null;
    annulee_at: string | null;
    a_charger_at: string | null;
    chargement_demarre_at: string | null;
    chargement_valide_at: string | null;
    livree_at: string | null;
    reception_validee_at: string | null;
    closed_at: string | null;
    is_brouillon: boolean;
    is_a_charger: boolean;
    is_chargement_en_cours: boolean;
    is_livraison_en_cours: boolean;
    is_livree: boolean;
    is_facturation: boolean;
    is_cloturee: boolean;
    is_annulee: boolean;
    /** Retour TOTAL de la marchandise avant encaissement — statut terminal « Retournée ». */
    is_retournee: boolean;
    /** Annulée exceptionnellement (saisie par erreur) — statut terminal distinct d'« Annulée ». */
    is_annulee_erreur_saisie: boolean;
    annulation_exceptionnelle: {
        par: string | null;
        le: string | null;
        motif: string;
        montant_encaisse: number;
        code_envoye_a: string | null;
    } | null;
    can_modifier: boolean;
    can_confirmer: boolean;
    can_demarrer_chargement: boolean;
    can_valider_chargement: boolean;
    can_valider_reception: boolean;
    /** Retour de livraison possible : en livraison, rien d'encaissé, permission dédiée. */
    can_enregistrer_retour: boolean;
    can_annuler: boolean;
    /** Permission `ventes.annuler_exceptionnel` et commande éligible (cf. AnnulationExceptionnelleService). */
    can_annuler_exceptionnel: boolean;
    /** Permission `ventes.regulariser_apres_encaissement` et vente éligible (ADR 0043). */
    can_regulariser: boolean;
    can_encaisser: boolean;
    /** Précommande pas encore remise : le prochain encaissement est un acompte (ADR 0019). */
    encaissement_est_acompte: boolean;
    /** Caisse dédiée active de l'utilisateur sur le site de la facture — sans elle, « Espèces »
     * est désactivé dans PaymentCard (cf. CaisseAgentResolver::garantirCaissePourEspeces()). */
    peut_encaisser_especes: boolean;
    /** Moyens hors espèces de l'agence de la facture (un par support actif). */
    moyens_encaissement: MoyenEncaissement[];
    /** Agences d'encaissement de l'utilisateur (ADR 0012). */
    encaissement_agences: EncaissementAgences | null;
    created_at: string;
    created_by: string | null;
    lignes: LigneCommande[];
}

interface CommissionStatut {
    value: 'creee' | 'paye' | 'partiel' | 'impaye';
    label: string;
}

/** Statut de la DERNIÈRE tentative de génération de commission — distinct de
 * commission_statut (paiement de commissions déjà générées). Non-null
 * uniquement en cas d'anomalie ("à régulariser" ou "partiellement générée",
 * chantier 2A du 05/09/2026), cf. CommandeVenteCommissionStatus. */
interface CommissionGenerationStatut {
    value: 'erreur' | 'partiel';
    label: string;
    motif: string | null;
}

interface RetourLigneEntry {
    id: string;
    produit_nom: string | null;
    quantite: number;
    montant: number;
    /** Répartition constatée à la réception (ADR 0082) ; null tant que le retour est en attente. */
    quantite_recue_saine: number | null;
    quantite_cassee: number | null;
    quantite_perdue: number | null;
    quantite_restee_client: number | null;
    quantite_refus_annule: number | null;
    quantite_autre: number | null;
    justification_autre: string | null;
    quantite_mise_de_cote: number | null;
}

interface RetourEntry {
    id: string;
    /** `retour_livraison`, ou `regularisation` (quantité retirée après encaissement, ADR 0043). */
    nature: string;
    created_at: string;
    created_by: string;
    motif: string;
    motif_label: string;
    commentaire: string | null;
    quantite_totale: number;
    montant_retourne: number;
    retour_total: boolean;
    /** Réception à l'agence (ADR 0082). */
    statut_reception: 'en_attente_reception' | 'receptionne';
    statut_reception_label: string;
    livreur: string | null;
    receptionne_at: string | null;
    receptionne_par: string | null;
    commentaire_reception: string | null;
    derogation_meme_auteur: boolean;
    a_suivre: boolean;
    can_receptionner: boolean;
    /** Habilité mais déclarant (séparation des tâches) : raison affichée à la place de l'action. */
    reception_impossible: string | null;
    mise_de_cote_permise: boolean;
    lignes: RetourLigneEntry[];
}

interface MotifRetour {
    value: string;
    label: string;
}

interface EcartCommissionEntry {
    id: string;
    beneficiaire: string | null;
    montant_avant: number;
    montant_apres: number;
    montant_verse: number;
    ecart: number;
    sens: 'trop_percu' | 'complement' | 'aucun';
    sens_label: string;
    statut: string;
    statut_label: string;
    commentaire: string | null;
    regularise_par: string | null;
    regularise_at: string | null;
    can_marquer_regularise: boolean;
}

interface RegularisationEntry {
    id: string;
    confirmee_at: string | null;
    par: string;
    motif: string;
    montant_avant: number;
    montant_apres: number;
    excedent: number;
    traitement_excedent_label: string | null;
    commissions_avant: number;
    commissions_apres: number;
    lignes: {
        produit: string;
        quantite_avant: number;
        quantite_apres: number;
    }[];
    ecarts: EcartCommissionEntry[];
}

interface RegularisationRemboursement {
    trop_percu: number;
    rembourse: number;
    can_rembourser: boolean;
    decaissement: {
        moyens: MoyenEncaissement[];
        especes_disponibles: boolean;
        solde_especes: number | null;
    } | null;
}

// ── Props ─────────────────────────────────────────────────────────────────────
const props = defineProps<{
    commande: CommandeData;
    facture: FactureData | null;
    commission_statut: CommissionStatut | null;
    commission_generation_statut: CommissionGenerationStatut | null;
    historiques: AuditEntry[];
    activites: ActiviteEntry[];
    retours: RetourEntry[];
    motifs_retour: MotifRetour[];
    /** Motifs d'écart proposés par étape et par sens (ADR 0081). */
    motifs_ecart: CatalogueMotifsEcart;
    traitements_surplus: TraitementSurplusOption[];
    surplus_refuses: SurplusRefuse[];
    /** Données de la précommande (ADR 0019) — null pour une vente ordinaire. */
    precommande: PrecommandeData | null;
    /** Régularisations après encaissement (ADR 0043), la plus récente d'abord. */
    regularisations: RegularisationEntry[];
    /** Trop-perçu laissé par une régularisation « montant reçu », à rembourser. */
    regularisation_remboursement: RegularisationRemboursement | null;
}>();

const toast = useToast();

// ── Breadcrumbs ───────────────────────────────────────────────────────────────
const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Tableau de bord', href: '/backoffice/dashboard' },
    { title: 'Ventes', href: '/backoffice/ventes' },
    { title: props.commande.reference, href: '#' },
];

// ── Popups véhicule / équipe ──────────────────────────────────────────────────
const vehiculeDialogVisible = ref(false);
const equipeDialogVisible = ref(false);
const clientDialogVisible = ref(false);

// ── Formatage ─────────────────────────────────────────────────────────────────
function formatPhone(
    tel: string | null | undefined,
    dialCode?: string | null,
): string {
    if (!tel) return '—';
    const digits = tel.replace(/\D/g, '');
    if (!digits) return '—';

    let local: string | null = null;
    let resolvedDial = dialCode?.replace(/\D/g, '') ?? null;

    // Préfixe 00224 (ex: 0022462200...)
    if (digits.startsWith('00224') && digits.length >= 14) {
        local = digits.slice(5);
        resolvedDial = '224';
        // Préfixe 224 (ex: 22462200...)
    } else if (digits.startsWith('224') && digits.length >= 12) {
        local = digits.slice(3);
        resolvedDial = '224';
        // Numéro local 9 chiffres → Guinea par défaut
    } else if (digits.length === 9) {
        local = digits;
        resolvedDial = resolvedDial ?? '224';
        // Préfixe connu passé en paramètre
    } else if (resolvedDial && digits.startsWith(resolvedDial)) {
        local = digits.slice(resolvedDial.length);
        // Heuristique : 11 chiffres → 2 chiffres indicatif + 9 local
    } else if (digits.length === 11) {
        resolvedDial = digits.slice(0, 2);
        local = digits.slice(2);
        // Heuristique : 12 chiffres non-Guinea → 3 chiffres indicatif + 9 local
    } else if (digits.length === 12) {
        resolvedDial = digits.slice(0, 3);
        local = digits.slice(3);
    }

    if (!local) return tel;

    if (resolvedDial === '224') {
        return `+224 ${local.slice(0, 3)} ${local.slice(3, 5)} ${local.slice(5, 7)} ${local.slice(7, 9)}`;
    }

    const grouped = local.match(/.{1,2}/g)?.join(' ') ?? local;
    return `+${resolvedDial} ${grouped}`;
}

function formatGNF(val: number | string | null | undefined): string {
    const n = Math.round(Number(val ?? 0));
    const s = n.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    return s + ' GNF';
}

function ecartClass(ecart: number | null): string {
    if (ecart === null || ecart === 0) return 'text-muted-foreground';
    return ecart < 0 ? 'text-red-600' : 'text-amber-600';
}

function ecartLabel(ecart: number | null): string {
    if (ecart === null) return '—';
    if (ecart === 0) return '0';
    return (ecart > 0 ? '+' : '') + ecart;
}

// ── Audit helpers ─────────────────────────────────────────────────────────────
const auditEventTextColor: Record<string, string> = {
    created: 'text-blue-600 dark:text-blue-400',
    updated: 'text-amber-600 dark:text-amber-400',
    validated: 'text-emerald-600 dark:text-emerald-400',
    cancelled: 'text-red-600 dark:text-red-400',
    encaissement_added: 'text-violet-600 dark:text-violet-400',
    encaissement_deleted: 'text-orange-600 dark:text-orange-400',
    deleted: 'text-red-600 dark:text-red-400',
    chargement_valide: 'text-blue-600 dark:text-blue-400',
    reception_validee: 'text-emerald-600 dark:text-emerald-400',
};

const auditEventVerb: Record<string, string> = {
    created: 'Créée par',
    updated: 'Modifiée par',
    validated: 'Confirmée par',
    cancelled: 'Annulée par',
    encaissement_added: 'Encaissement ajouté par',
    encaissement_deleted: 'Encaissement supprimé par',
    deleted: 'Supprimée par',
    chargement_valide: 'Chargement validé par',
    reception_validee: 'Réception validée par',
};

const AUDIT_HIDDEN_FIELDS = new Set([
    'vehicule_id',
    'client_id',
    'statut',
    'client_nom',
]);

const AUDIT_FIELD_LABELS: Record<string, string> = {
    vehicule_nom: 'Véhicule',
    mode_remise: 'Mode de remise',
    total_commande: 'Total',
    montant: 'Montant',
    mode_paiement: 'Mode paiement',
    date_encaissement: 'Date encaissement',
    agence_encaissement: 'Encaissé à',
    lignes: 'Produits',
    chargement: 'Quantités chargées',
    reception: 'Quantités acceptées',
};

interface AuditLigne {
    produit_nom?: string;
    quantite_demandee?: number;
    prix_vente_snapshot?: number;
    total_ligne?: number;
}

function formatLignes(val: unknown): string {
    if (!Array.isArray(val) || val.length === 0) return '—';
    return (val as AuditLigne[])
        .map((l) => {
            const nom = l.produit_nom ?? '?';
            const qte = l.quantite_demandee ?? 0;
            const montant = Number(
                l.total_ligne ?? qte * Number(l.prix_vente_snapshot ?? 0),
            );
            return `${nom} × ${qte} — ${formatGNF(montant)}`;
        })
        .join('\n');
}

function formatAuditValue(key: string, val: unknown): string {
    if (val === null || val === undefined) return '—';
    if (key === 'total_commande' || key === 'montant')
        return formatGNF(Number(val));
    if (key === 'lignes') return formatLignes(val);
    if (key === 'chargement' || key === 'reception')
        return texteEtape(val, key);
    return String(val);
}

function auditDiffRows(
    entry: AuditEntry,
): { field: string; label: string; old: string; new: string }[] {
    const old = entry.old_values ?? {};
    const next = entry.new_values ?? {};
    const keys = new Set([...Object.keys(old), ...Object.keys(next)]);
    const rows: { field: string; label: string; old: string; new: string }[] =
        [];
    keys.forEach((k) => {
        if (AUDIT_HIDDEN_FIELDS.has(k)) return;
        rows.push({
            field: k,
            label: AUDIT_FIELD_LABELS[k] ?? k,
            old: formatAuditValue(k, old[k]),
            new: formatAuditValue(k, next[k]),
        });
    });
    return rows;
}

// ── Actions de transition ─────────────────────────────────────────────────────
const actionProcessing = ref(false);
const receptionDialogVisible = ref(false);
const retourDialogVisible = ref(false);
const retourAReceptionner = ref<RetourEntry | null>(null);
const receptionRetourVisible = ref(false);

function ouvrirReceptionRetour(retour: RetourEntry): void {
    retourAReceptionner.value = retour;
    receptionRetourVisible.value = true;
}

type QuantiteReception =
    | 'quantite_recue_saine'
    | 'quantite_cassee'
    | 'quantite_perdue'
    | 'quantite_restee_client'
    | 'quantite_refus_annule'
    | 'quantite_autre'
    | 'quantite_mise_de_cote';

// Répartition constatée à la réception, sans les catégories à zéro (ADR 0082).
const CATEGORIES_RECEPTION: [QuantiteReception, string][] = [
    ['quantite_recue_saine', 'saine'],
    ['quantite_cassee', 'cassée'],
    ['quantite_perdue', 'perdue'],
    ['quantite_restee_client', 'restée chez le client'],
    ['quantite_refus_annule', 'refus annulé'],
    ['quantite_autre', 'autre'],
    ['quantite_mise_de_cote', 'revenue en plus, mise de côté'],
];

function repartitionReception(rl: RetourLigneEntry): string {
    return CATEGORIES_RECEPTION.filter(([cle]) => (rl[cle] ?? 0) > 0)
        .map(([cle, libelle]) => `${rl[cle]} ${libelle}`)
        .join(' · ');
}

const SUIVI_COMMERCIAL: [QuantiteReception, string][] = [
    ['quantite_restee_client', 'restée(s) chez le client'],
    ['quantite_refus_annule', 'refus annulé(s)'],
    ['quantite_mise_de_cote', 'mise(s) de côté'],
];

function aSuivreDetail(retour: RetourEntry): string {
    return SUIVI_COMMERCIAL.map(
        ([cle, libelle]) =>
            [
                retour.lignes.reduce((s, rl) => s + (rl[cle] ?? 0), 0),
                libelle,
            ] as const,
    )
        .filter(([n]) => n > 0)
        .map(([n, libelle]) => `${n} ${libelle}`)
        .join(', ');
}

function confirmer() {
    if (actionProcessing.value) return;
    actionProcessing.value = true;
    router.patch(
        `/backoffice/ventes/${props.commande.id}/valider`,
        {},
        {
            onSuccess: () =>
                toast.add({
                    severity: 'success',
                    summary: 'Confirmée',
                    detail: 'Commande confirmée. En attente de chargement.',
                    life: 3000,
                }),
            onFinish: () => (actionProcessing.value = false),
        },
    );
}

function demarrerChargement() {
    if (actionProcessing.value) return;
    actionProcessing.value = true;
    router.post(
        `/backoffice/ventes/${props.commande.id}/statut/avancer`,
        {},
        {
            onSuccess: () =>
                toast.add({
                    severity: 'success',
                    summary: 'Chargement démarré',
                    detail: 'La facture a été créée. Le chargement peut commencer.',
                    life: 3000,
                }),
            // Refus du serveur (véhicule bloqué depuis la création de la vente, SUR-25).
            onError: (errors) =>
                toast.add({
                    severity: 'error',
                    summary: 'Chargement non démarré',
                    detail: Object.values(errors).flat().join(' '),
                }),
            onFinish: () => (actionProcessing.value = false),
        },
    );
}

// ── Relance génération commission ("à régulariser") ──────────────────────────
const relanceCommissionsProcessing = ref(false);

const { can } = usePermissions();
// Même règle de lecture que les écrans Commissions (User::canReadCommissions()).
const peutVoirMonitoring = computed(
    () => can('comptabilite.read') || can('commissions.read'),
);
const monitoringUrl = computed(
    () =>
        `/backoffice/comptabilite/commissions/monitoring?statut=toutes&reference=${encodeURIComponent(props.commande.reference)}`,
);

function relancerCommissions() {
    if (relanceCommissionsProcessing.value) return;
    relanceCommissionsProcessing.value = true;
    router.post(
        `/backoffice/ventes/${props.commande.id}/commissions/relancer`,
        {},
        {
            preserveScroll: true,
            onSuccess: () =>
                toast.add({
                    severity: 'success',
                    summary: 'Commissions générées',
                    detail: 'La génération a été relancée avec succès.',
                    life: 3000,
                }),
            onError: (errors) =>
                toast.add({
                    severity: 'error',
                    summary: 'Échec de la relance',
                    detail:
                        errors.commissions ??
                        'La génération a de nouveau échoué.',
                    life: 5000,
                }),
            onFinish: () => (relanceCommissionsProcessing.value = false),
        },
    );
}

// ── Chargement dialog ─────────────────────────────────────────────────────────
const chargementDialogVisible = ref(false);

// ── Annulation commande ───────────────────────────────────────────────────────
const MOTIFS_ANNULATION = [
    { value: 'erreur_saisie', label: 'Erreur de saisie' },
    { value: 'doublon', label: 'Doublon' },
    { value: 'rupture_stock', label: 'Rupture de stock' },
    { value: 'autre', label: 'Autre' },
];

const annulerDialogVisible = ref(false);
const annulerForm = useForm({
    motif_annulation_code: '' as string,
    motif_annulation_detail: '',
});

function submitAnnuler() {
    annulerForm.patch(`/backoffice/ventes/${props.commande.id}/annuler`, {
        onSuccess: () => {
            annulerDialogVisible.value = false;
            const flashError = (usePage().props as Record<string, any>).flash
                ?.error;
            if (flashError) {
                toast.add({
                    severity: 'error',
                    summary: 'Annulation impossible',
                    detail: flashError,
                    life: 7000,
                });
                return;
            }
            toast.add({
                severity: 'success',
                summary: 'Annulée',
                detail: 'Commande annulée avec succès.',
                life: 3000,
            });
        },
    });
}

const annulationExceptionnelleVisible = ref(false);

// ── Régularisation après encaissement (ADR 0043) ─────────────────────────────
const regularisationVisible = ref(false);

// Quantité vendue = chargée − déjà retirée (retours, régularisations) ; prix réellement facturé.
const lignesPourRegularisation = computed(() =>
    props.commande.lignes.map((l) => ({
        id: l.id,
        produit: l.produit_nom ?? 'Produit',
        quantite_vendue: (l.quantite_chargee ?? 0) - l.quantite_retournee,
        prix_unitaire: ligneUnitPrice(l),
    })),
);

const retoursLivraison = computed(() =>
    props.retours.filter((r) => r.nature !== 'regularisation'),
);

const ecartEnCours = ref<EcartCommissionEntry | null>(null);
const ecartCommentaire = ref('');
const ecartProcessing = ref(false);
const ecartErreur = ref<string | null>(null);

function ouvrirEcart(ecart: EcartCommissionEntry) {
    ecartEnCours.value = ecart;
    ecartCommentaire.value = '';
    ecartErreur.value = null;
}

function marquerEcartRegularise() {
    if (!ecartEnCours.value) return;
    ecartProcessing.value = true;
    ecartErreur.value = null;
    router.post(
        `/backoffice/ventes/${props.commande.id}/regularisation/ecarts/${ecartEnCours.value.id}/regularise`,
        { commentaire: ecartCommentaire.value.trim() },
        {
            preserveScroll: true,
            onSuccess: () => {
                ecartEnCours.value = null;
            },
            onError: (e) => {
                ecartErreur.value = Object.values(e).flat().join(' ');
            },
            onFinish: () => {
                ecartProcessing.value = false;
            },
        },
    );
}

const remboursementVisible = ref(false);
const remboursementProcessing = ref(false);
const remboursementErrors = ref<Record<string, string>>({});

function rembourserTropPercu(payload: EncaissementPayload) {
    remboursementProcessing.value = true;
    remboursementErrors.value = {};
    router.post(
        `/backoffice/ventes/${props.commande.id}/regularisation/remboursement`,
        { ...payload },
        {
            preserveScroll: true,
            onSuccess: () => {
                remboursementVisible.value = false;
            },
            onError: (e) => {
                remboursementErrors.value = e as Record<string, string>;
            },
            onFinish: () => {
                remboursementProcessing.value = false;
            },
        },
    );
}

const annulerDisabled = computed(
    () =>
        annulerForm.processing ||
        !annulerForm.motif_annulation_code ||
        (annulerForm.motif_annulation_code === 'autre' &&
            !annulerForm.motif_annulation_detail.trim()),
);

// ── Tabs ──────────────────────────────────────────────────────────────────────
type OngletVente =
    | 'informations'
    | 'produits'
    | 'facturation'
    | 'journal'
    | 'historique';

const activeTab = ref<OngletVente>('informations');

const ONGLETS: { key: OngletVente; label: string }[] = [
    { key: 'informations', label: 'Informations' },
    { key: 'produits', label: 'Produits' },
    { key: 'facturation', label: 'Facturation' },
    { key: 'journal', label: "Journal d'activité" },
    { key: 'historique', label: 'Historique' },
];

// Sur mobile, onglets et étapes défilent horizontalement : l'élément actif est recentré.
const tabNav = ref<HTMLElement | null>(null);
const stepperRef = ref<HTMLElement | null>(null);

function centrer(conteneur: HTMLElement | null, selecteur: string) {
    if (!conteneur || conteneur.scrollWidth <= conteneur.clientWidth) return;
    const cible = conteneur.querySelector<HTMLElement>(selecteur);
    if (cible)
        conteneur.scrollLeft =
            cible.offsetLeft - (conteneur.clientWidth - cible.offsetWidth) / 2;
}

watch(activeTab, async () => {
    await nextTick();
    centrer(tabNav.value, '[aria-selected="true"]');
});
onMounted(() => {
    centrer(tabNav.value, '[aria-selected="true"]');
    centrer(stepperRef.value, '[data-step-current]');
});

// ── Encaissement ──────────────────────────────────────────────────────────────
// Un seul choix "mode de paiement" côté UI, porté par PaymentCard : espèces + les moyens que les
// supports de trésorerie actifs de l'agence de la facture peuvent recevoir (`moyens_encaissement`,
// fourni par le backend — jamais une liste fixe, cf. docs/encaissements.md).
const encaisserDialogVisible = ref(false);
const encaisserProcessing = ref(false);
const encaisserErrors = ref<Record<string, string>>({});

function openEncaisserDialog() {
    encaisserErrors.value = {};
    encaisserDialogVisible.value = true;
}

function submitEncaisser(payload: EncaissementPayload) {
    if (!props.facture) return;
    encaisserProcessing.value = true;
    encaisserErrors.value = {};
    router.post(
        `/backoffice/factures/${props.facture.id}/encaissements`,
        payload,
        {
            preserveScroll: true,
            onSuccess: () => {
                encaisserDialogVisible.value = false;
                toast.add({
                    severity: 'success',
                    summary: 'Encaissement enregistré',
                    detail: `${formatGNF(payload.montant)} enregistré avec succès.`,
                    life: 3000,
                });
            },
            onError: (e) => {
                encaisserErrors.value = e as Record<string, string>;
            },
            onFinish: () => {
                encaisserProcessing.value = false;
            },
        },
    );
}

// ── Colonnes lignes conditionnelles ───────────────────────────────────────────
const showChargeeCol = computed(
    () => !props.commande.is_brouillon && !props.commande.is_a_charger,
);
// Colonnes "Reçue"/Écart/Motif — Grossiste + Livraison uniquement (cf. requiertReception ci-
// dessus), même triplet que Distributions/Show.vue, affiché dès que le chargement est connu
// (mêmes conditions que showChargeeCol : jamais avant, la réception suit toujours le chargement).
const showRecueCol = computed(
    () => showChargeeCol.value && requiertReception.value,
);
// Colonnes "Retournée"/"Livrée" — dès qu'au moins un retour de livraison a été enregistré (vente
// standard, cf. CommandeVenteRetourService) : livrée = chargée − retournée. Jamais pour une commande
// à réception explicite, qui n'a pas de retour (elle a la colonne "Reçue" ci-dessus).
const showRetourCols = computed(() => props.retours.length > 0);
const chargeeEtEcartColspan = computed(
    () =>
        2 +
        (showChargeeCol.value ? 3 : 0) +
        (showRecueCol.value ? 3 : 0) +
        (showRetourCols.value ? 2 : 0) +
        1,
);

// ── Prix affiché — "Prix appliqué" par ligne (cf. Ventes/Create.vue) : des lignes d'une même
// commande peuvent relever de politiques de prix différentes (ex: un produit fabricable au
// tarif Revendeur à côté d'un produit classique au prix de vente). L'origine est celle figée à
// la création (prix_origine_snapshot) — jamais recalculée depuis les tarifs actuels du produit.
// Repli sur mode_tarification_snapshot (globale) pour les lignes antérieures à ce snapshot.
const prixUnitLabel = 'Prix appliqué';
const totalColumnLabel = 'Total';
const totalCommandeLabel = 'Total commande';
function ligneOrigine(ligne: LigneCommande): string {
    return (
        ligne.prix_origine_snapshot ??
        (props.commande.mode_tarification_snapshot === 'prix_usine'
            ? 'usine'
            : 'vente')
    );
}
function ligneUnitPrice(ligne: LigneCommande): number {
    return ligneOrigine(ligne) === 'usine'
        ? ligne.prix_usine_snapshot
        : ligne.prix_vente_snapshot;
}
function ligneOrigineLabel(ligne: LigneCommande): string {
    return PRIX_ORIGINE_LABELS[ligneOrigine(ligne)] ?? '';
}

// Lignes transmises au dialogue de retour, avec le prix unitaire réellement facturé (même règle que
// ligneUnitPrice) pour prévisualiser le montant retourné — le montant définitif est toujours
// recalculé côté serveur.
const lignesPourRetour = computed(() =>
    props.commande.lignes.map((l) => ({
        id: l.id,
        produit_nom: l.produit_nom,
        quantite_chargee: l.quantite_chargee,
        quantite_retournee: l.quantite_retournee,
        quantite_retournable: l.quantite_retournable,
        prix_unitaire: ligneUnitPrice(l),
    })),
);

// ── Ticket impression ─────────────────────────────────────────────────────────
const page = usePage();
const orgNom = computed(
    () =>
        (
            page.props as Record<string, unknown> & {
                auth?: { user?: { organization?: { nom?: string } } };
            }
        ).auth?.user?.organization?.nom ?? 'Eau la maman',
);
const currentUserName = computed(
    () =>
        (
            page.props as Record<string, unknown> & {
                auth?: { user?: { name?: string } };
            }
        ).auth?.user?.name ?? '',
);
const ticketDialogVisible = ref(false);
const { printFromElement } = useTicketPrint();

function printTicketCommande(): void {
    printFromElement('ticket-commande-print');
}

// ── Timeline de progression ────────────────────────────────────────────────────
// Grossiste + Livraison (depuis le 06/09/2026, cf. docs/grossiste.md, chantier « Réception
// Grossiste ») exige désormais une réception explicite avant LIVREE, comme distribution_client
// (cf. Distributions/Show.vue) — une étape "Réception" s'intercale donc entre "Livraison en
// cours" et "Facturation" pour ce cas précis, jamais pour une vente classique ni un Enlèvement
// (mode_remise_grossiste n'est jamais 'livraison' pour ces deux derniers).
const requiertReception = computed(
    () => props.commande.mode_remise_grossiste === 'livraison',
);

const STEPS = computed(() => {
    const steps = [
        { key: 'creee', shortLabel: 'Créée', icon: FileText },
        { key: 'a_charger', shortLabel: 'À charger', icon: Package },
        {
            key: 'chargement',
            shortLabel: 'Chargement en cours',
            icon: PackageOpen,
        },
        { key: 'livraison', shortLabel: 'Livraison en cours', icon: Truck },
    ];
    if (requiertReception.value) {
        steps.push({
            key: 'reception',
            shortLabel: 'Réception à valider',
            icon: PackageCheck,
        });
    }
    steps.push(
        { key: 'facturation', shortLabel: 'Facturation', icon: Receipt },
        { key: 'commissions', shortLabel: 'Commissions', icon: HandCoins },
        { key: 'cloturee', shortLabel: 'Clôturée', icon: CheckCircle2 },
    );

    return steps;
});

// Position de "Facturation" dans STEPS — décalée d'un cran quand l'étape Réception est insérée.
const FACTURATION_STEP_IDX = computed(() => (requiertReception.value ? 5 : 4));
const CLOTUREE_STEP_IDX = computed(() => FACTURATION_STEP_IDX.value + 2);

const isCommandeDirecte = computed(() => !props.commande.vehicule_nom);

const currentStepIdx = computed(() => {
    if (
        props.commande.is_annulee ||
        props.commande.is_retournee ||
        props.commande.is_annulee_erreur_saisie
    )
        return -1;
    if (isCommandeDirecte.value) {
        if (props.commande.is_cloturee) return CLOTUREE_STEP_IDX.value;
        if (props.facture?.statut === 'payee')
            return FACTURATION_STEP_IDX.value + 1;
        return FACTURATION_STEP_IDX.value;
    }
    if (props.commande.is_livree) {
        return props.facture?.statut === 'payee'
            ? FACTURATION_STEP_IDX.value + 1
            : FACTURATION_STEP_IDX.value;
    }
    const map: Record<string, number> = {
        brouillon: 0,
        a_charger: 1,
        chargement_en_cours: 2,
        // Pour Grossiste + Livraison, le chargement est déjà validé dès ce statut : l'étape
        // actionnable courante est la Réception (4), pas "Livraison en cours" (3, déjà franchie) —
        // même convention que Distributions/Show.vue.
        livraison_en_cours: requiertReception.value ? 4 : 3,
        facturation: FACTURATION_STEP_IDX.value,
        cloturee: CLOTUREE_STEP_IDX.value,
    };
    return map[props.commande.statut] ?? 0;
});

function stepState(idx: number): 'done' | 'current' | 'future' {
    const cur = currentStepIdx.value;
    if (cur === -1) return 'future';
    if (isCommandeDirecte.value && idx >= 1 && idx <= 3) return 'future';
    if (idx < cur) return 'done';
    if (idx === cur) return 'current';
    return 'future';
}

function connectorIsActive(idx: number): boolean {
    if (currentStepIdx.value === -1) return false;
    if (isCommandeDirecte.value && idx < 4) return false;
    return idx < currentStepIdx.value;
}

// L'étape "Commissions" doit rester visuellement en anomalie tant que la dernière tentative de
// génération a échoué — jamais confondue avec "en cours" (bleu) ou "faite" (vert), cf. incident
// CMD-230826-004 où cet état n'était visible nulle part.
// PARTIEL (chantier 2A du 05/09/2026, indépendance des cibles) : une partie des commissions de
// l'opération a bien été générée, seule une autre cible reste à régulariser — distingué de ERREUR
// (rien n'a été généré) par une couleur WARNING (orange) plutôt que DANGER (rouge), cf. CLAUDE.md.
const COMMISSIONS_STEP_IDX = computed(() => FACTURATION_STEP_IDX.value + 1);
const commissionsEnErreur = computed(
    () => props.commission_generation_statut?.value === 'erreur',
);
const commissionsPartielles = computed(
    () => props.commission_generation_statut?.value === 'partiel',
);
const commissionsAvecAnomalie = computed(
    () => commissionsEnErreur.value || commissionsPartielles.value,
);

function stepLabel(idx: number, defaultLabel: string): string {
    return idx === COMMISSIONS_STEP_IDX.value && commissionsAvecAnomalie.value
        ? 'À régulariser'
        : defaultLabel;
}
</script>

<template>
    <Head :title="commande.reference" />

    <AppLayout :breadcrumbs="breadcrumbs" :hide-mobile-header="true">
        <!-- Mobile sticky header -->
        <div
            class="sticky top-0 z-20 border-b border-border/60 bg-background/95 backdrop-blur-sm sm:hidden"
        >
            <div class="relative flex items-center justify-center px-4 py-3">
                <Link
                    href="/backoffice/ventes"
                    class="absolute left-4 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground transition-transform active:scale-95"
                >
                    <ArrowLeft class="h-4 w-4" />
                </Link>
                <div class="text-center">
                    <h1 class="text-[17px] leading-tight font-semibold">
                        {{ commande.reference }}
                    </h1>
                    <p class="text-[11px] text-muted-foreground">
                        {{ commande.created_at }}
                    </p>
                </div>
                <!-- Actions mobile -->
                <div
                    v-if="
                        commande.can_modifier ||
                        commande.can_confirmer ||
                        commande.can_demarrer_chargement ||
                        commande.can_valider_chargement ||
                        commande.can_valider_reception ||
                        commande.can_enregistrer_retour ||
                        commande.can_annuler ||
                        commande.can_annuler_exceptionnel ||
                        commande.can_regulariser ||
                        can('ventes.read')
                    "
                    class="absolute right-4"
                >
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <Button variant="ghost" size="icon" class="h-9 w-9">
                                <MoreVertical class="h-5 w-5" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="w-64">
                            <DropdownMenuItem
                                class="cursor-pointer"
                                @click="ticketDialogVisible = true"
                            >
                                <Printer class="h-4 w-4" />
                                Imprimer ticket
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="can('ventes.read')"
                                as-child
                                data-testid="telecharger-bon-mobile"
                            >
                                <a
                                    :href="`/backoffice/ventes/${commande.id}/pdf?preview=1`"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="flex w-full cursor-pointer items-center gap-2"
                                >
                                    <Eye class="h-4 w-4" />
                                    Voir le bon de commande
                                </a>
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                v-if="commande.can_modifier"
                                as-child
                            >
                                <Link
                                    :href="`/backoffice/ventes/${commande.id}/edit`"
                                    class="flex w-full cursor-pointer items-center gap-2"
                                >
                                    <Pencil class="h-4 w-4" />
                                    Modifier
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="commande.can_confirmer"
                                class="cursor-pointer text-blue-600 focus:text-blue-600"
                                :disabled="actionProcessing"
                                @click="confirmer"
                            >
                                <CheckCircle class="h-4 w-4" />
                                Confirmer la commande
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="commande.can_demarrer_chargement"
                                class="cursor-pointer text-orange-600 focus:text-orange-600"
                                :disabled="actionProcessing"
                                @click="demarrerChargement"
                            >
                                <Truck class="h-4 w-4" />
                                Démarrer le chargement
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="commande.can_valider_chargement"
                                class="cursor-pointer text-blue-600 focus:text-blue-600"
                                @click="chargementDialogVisible = true"
                            >
                                <CheckCircle class="h-4 w-4" />
                                Valider le chargement
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="commande.can_valider_reception"
                                class="cursor-pointer text-teal-600 focus:text-teal-600"
                                @click="receptionDialogVisible = true"
                            >
                                <PackageCheck class="h-4 w-4" />
                                Valider la réception
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="commande.can_enregistrer_retour"
                                class="cursor-pointer text-orange-600 focus:text-orange-600"
                                @click="retourDialogVisible = true"
                            >
                                <RotateCcw class="h-4 w-4" />
                                Déclarer un retour
                            </DropdownMenuItem>
                            <DropdownMenuSeparator
                                v-if="
                                    commande.can_annuler &&
                                    (commande.can_modifier ||
                                        commande.can_confirmer ||
                                        commande.can_demarrer_chargement ||
                                        commande.can_valider_chargement ||
                                        commande.can_valider_reception ||
                                        commande.can_enregistrer_retour)
                                "
                            />
                            <DropdownMenuItem
                                v-if="commande.can_annuler"
                                class="cursor-pointer text-amber-600 focus:text-amber-600"
                                @click="annulerDialogVisible = true"
                            >
                                <XCircle class="h-4 w-4" />
                                Annuler la commande
                            </DropdownMenuItem>
                            <DropdownMenuSeparator
                                v-if="
                                    commande.can_annuler_exceptionnel &&
                                    (commande.can_modifier ||
                                        commande.can_confirmer ||
                                        commande.can_demarrer_chargement ||
                                        commande.can_valider_chargement ||
                                        commande.can_valider_reception ||
                                        commande.can_enregistrer_retour ||
                                        commande.can_annuler)
                                "
                            />
                            <DropdownMenuItem
                                v-if="commande.can_regulariser"
                                class="cursor-pointer text-amber-600 focus:text-amber-600"
                                @click="regularisationVisible = true"
                            >
                                <Scale class="h-4 w-4" />
                                Régulariser la vente
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="commande.can_annuler_exceptionnel"
                                class="cursor-pointer text-red-600 focus:text-red-600"
                                @click="annulationExceptionnelleVisible = true"
                            >
                                <ShieldAlert class="h-4 w-4" />
                                Annulation exceptionnelle
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </div>
        </div>

        <div
            class="vente-detail min-w-0 space-y-4 px-4 py-4 [overflow-wrap:anywhere] sm:space-y-5 sm:px-6 sm:py-6"
        >
            <!-- En-tête commande ─────────────────────────────────────────────── -->
            <div class="hidden items-start justify-between gap-4 sm:flex">
                <div class="flex items-start gap-4">
                    <Link href="/backoffice/ventes">
                        <Button
                            variant="ghost"
                            size="icon"
                            class="mt-1 h-8 w-8"
                        >
                            <ArrowLeft class="h-4 w-4" />
                        </Button>
                    </Link>
                    <div>
                        <p
                            class="text-xs font-semibold tracking-widest text-muted-foreground uppercase"
                        >
                            Détail commande
                        </p>
                        <h1 class="font-mono text-2xl font-bold tracking-wide">
                            {{ commande.reference }}
                        </h1>
                        <div class="mt-1 flex items-center gap-2">
                            <StatusDot
                                :status="commande.statut_affichage.value"
                                :label="commande.statut_affichage.label"
                            />
                            <span class="text-sm text-muted-foreground">{{
                                commande.created_at
                            }}</span>
                        </div>
                        <!-- Marqueur de type (pas un statut) — retard en ambre, jamais en rouge. -->
                        <div
                            v-if="commande.est_precommande"
                            class="mt-2 flex flex-wrap items-center gap-2 text-sm"
                        >
                            <span
                                class="inline-flex items-center gap-1 rounded border border-blue-300 px-2 py-0.5 text-xs font-medium text-blue-700 dark:border-blue-800 dark:text-blue-300"
                            >
                                <CalendarClock class="h-3.5 w-3.5" />
                                Précommande
                            </span>
                            <!-- Information de stock, pas une étape : la réservation suit la création. -->
                            <span
                                v-if="precommande?.stock_reserve"
                                class="text-muted-foreground"
                                data-testid="precommande-stock-reserve"
                                >Stock réservé ·</span
                            >
                            <span
                                v-if="commande.date_remise_prevue"
                                :class="
                                    commande.en_retard
                                        ? 'font-medium text-amber-700 dark:text-amber-400'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{
                                    commande.en_retard
                                        ? 'En retard — remise prévue le'
                                        : 'Remise prévue le'
                                }}
                                {{ commande.date_remise_prevue }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Boutons d'action selon statut -->
                <div class="flex items-center gap-2">
                    <!-- Imprimer ticket -->
                    <Button
                        variant="outline"
                        size="sm"
                        @click="ticketDialogVisible = true"
                    >
                        <Printer class="mr-2 h-4 w-4" />
                        Ticket
                    </Button>

                    <Button
                        v-if="can('ventes.read')"
                        as="a"
                        variant="outline"
                        size="sm"
                        :href="`/backoffice/ventes/${commande.id}/pdf?preview=1`"
                        target="_blank"
                        rel="noopener noreferrer"
                        data-testid="telecharger-bon"
                    >
                        <Eye class="mr-2 h-4 w-4" />
                        Voir le bon de commande
                    </Button>

                    <!-- Actions d'une précommande (PrecommandeActions, téléportées sur bureau) -->
                    <div v-if="precommande" id="precommande-actions" />

                    <!-- Modifier (brouillon) -->
                    <Link
                        v-if="commande.can_modifier"
                        :href="`/backoffice/ventes/${commande.id}/edit`"
                    >
                        <Button variant="outline" size="sm">
                            <Pencil class="mr-2 h-4 w-4" />
                            Modifier
                        </Button>
                    </Link>

                    <!-- Confirmer (brouillon) -->
                    <Button
                        v-if="commande.can_confirmer"
                        size="sm"
                        :disabled="actionProcessing"
                        @click="confirmer"
                    >
                        <CheckCircle class="mr-2 h-4 w-4" />
                        Confirmer
                    </Button>

                    <!-- Démarrer le chargement (a_charger) -->
                    <Button
                        v-if="commande.can_demarrer_chargement"
                        size="sm"
                        class="bg-orange-600 text-white hover:bg-orange-700"
                        :disabled="actionProcessing"
                        @click="demarrerChargement"
                    >
                        <Truck class="mr-2 h-4 w-4" />
                        Démarrer le chargement
                    </Button>

                    <!-- Valider le chargement (chargement_en_cours) -->
                    <Button
                        v-if="commande.can_valider_chargement"
                        size="sm"
                        @click="chargementDialogVisible = true"
                    >
                        <CheckCircle class="mr-2 h-4 w-4" />
                        Valider le chargement
                    </Button>

                    <!-- Valider la réception (livraison_en_cours, Grossiste + Livraison) -->
                    <Button
                        v-if="commande.can_valider_reception"
                        size="sm"
                        class="bg-teal-600 text-white hover:bg-teal-700"
                        @click="receptionDialogVisible = true"
                    >
                        <PackageCheck class="mr-2 h-4 w-4" />
                        Valider la réception
                    </Button>

                    <!-- Retour de livraison (livraison_en_cours, avant tout encaissement) -->
                    <Button
                        v-if="commande.can_enregistrer_retour"
                        variant="outline"
                        size="sm"
                        class="border-orange-300 text-orange-600 hover:bg-orange-50 dark:hover:bg-orange-950"
                        @click="retourDialogVisible = true"
                    >
                        <RotateCcw class="mr-2 h-4 w-4" />
                        Retour
                    </Button>

                    <!-- Annuler -->
                    <template v-if="commande.can_annuler">
                        <Button
                            variant="outline"
                            size="sm"
                            class="border-amber-300 text-amber-600 hover:bg-amber-50 dark:hover:bg-amber-950"
                            @click="annulerDialogVisible = true"
                        >
                            <XCircle class="mr-2 h-4 w-4" />
                            Annuler
                        </Button>
                    </template>

                    <!-- Régularisation après encaissement (ADR 0043) -->
                    <Button
                        v-if="commande.can_regulariser"
                        variant="outline"
                        size="sm"
                        class="border-amber-300 text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-950"
                        @click="regularisationVisible = true"
                    >
                        <Scale class="mr-2 h-4 w-4" />
                        Régulariser la vente
                    </Button>

                    <!-- Annulation exceptionnelle (commande saisie par erreur, même encaissée) -->
                    <Button
                        v-if="commande.can_annuler_exceptionnel"
                        variant="outline"
                        size="sm"
                        class="border-red-300 text-red-600 hover:bg-red-50 dark:hover:bg-red-950"
                        @click="annulationExceptionnelleVisible = true"
                    >
                        <ShieldAlert class="mr-2 h-4 w-4" />
                        Annulation exceptionnelle
                    </Button>
                </div>
            </div>

            <!-- Précommande : étapes, montants et actions (ADR 0019) -->
            <PrecommandeActions
                v-if="precommande"
                :commande-id="commande.id"
                :reference="commande.reference"
                :statut="commande.statut"
                :precommande="precommande"
            />

            <!-- Timeline de progression d'une vente. Une précommande n'a qu'une frise, celle de sa
                 carte ci-dessus : seul le bandeau d'annulation ou de retour s'affiche ici. -->
            <div
                v-if="
                    !commande.est_precommande ||
                    commande.is_annulee ||
                    commande.is_retournee ||
                    commande.is_annulee_erreur_saisie
                "
                class="rounded-xl border bg-card px-4 py-4 shadow-sm sm:px-6"
            >
                <!-- Annulée -->
                <div
                    v-if="commande.is_annulee"
                    class="flex items-center gap-2 text-red-600 dark:text-red-400"
                >
                    <XCircle class="h-5 w-5" />
                    <span class="font-semibold"
                        >Cette commande a été annulée.</span
                    >
                </div>

                <!-- Annulée exceptionnellement : saisie par erreur, régularisations effectuées -->
                <div
                    v-else-if="commande.is_annulee_erreur_saisie"
                    class="flex items-center gap-2 text-red-600 dark:text-red-400"
                >
                    <ShieldAlert class="h-5 w-5" />
                    <span class="font-semibold"
                        >Commande annulée exceptionnellement (erreur de saisie)
                        : encaissements contrepassés, facture annulée, stock
                        réintégré.</span
                    >
                </div>

                <!-- Retournée : retour TOTAL de la marchandise avant encaissement -->
                <div
                    v-else-if="commande.is_retournee"
                    class="flex items-center gap-2 text-orange-600 dark:text-orange-400"
                >
                    <RotateCcw class="h-5 w-5" />
                    <span class="font-semibold"
                        >La marchandise de cette commande est intégralement
                        revenue : commande retournée, facture annulée.</span
                    >
                </div>

                <!-- Progression normale : défile horizontalement sur mobile -->
                <div
                    v-else
                    ref="stepperRef"
                    data-testid="vente-stepper"
                    class="relative -mx-4 overflow-x-auto px-4 [overflow-wrap:normal] sm:mx-0 sm:overflow-visible sm:px-0"
                >
                    <div class="flex min-w-max items-center sm:min-w-0">
                        <template v-for="(step, idx) in STEPS" :key="step.key">
                            <!-- Étape -->
                            <div
                                class="flex w-[76px] shrink-0 flex-col items-center sm:w-auto sm:min-w-[80px]"
                                :data-step-current="
                                    stepState(idx) === 'current' || undefined
                                "
                            >
                                <div
                                    :class="[
                                        'flex h-9 w-9 items-center justify-center rounded-full transition-all',
                                        idx === COMMISSIONS_STEP_IDX &&
                                        commissionsEnErreur
                                            ? 'bg-red-500 text-white shadow-sm'
                                            : idx === COMMISSIONS_STEP_IDX &&
                                                commissionsPartielles
                                              ? 'bg-orange-500 text-white shadow-sm'
                                              : stepState(idx) === 'done'
                                                ? 'bg-emerald-500 text-white shadow-sm'
                                                : '',
                                        stepState(idx) === 'current' &&
                                        !(
                                            idx === COMMISSIONS_STEP_IDX &&
                                            commissionsAvecAnomalie
                                        )
                                            ? 'bg-blue-600 text-white shadow-md ring-4 ring-blue-100 dark:ring-blue-900/50'
                                            : '',
                                        stepState(idx) === 'future'
                                            ? 'bg-muted text-muted-foreground'
                                            : '',
                                    ]"
                                >
                                    <component
                                        :is="step.icon"
                                        class="h-4 w-4"
                                    />
                                </div>
                                <span
                                    :class="[
                                        'mt-1.5 text-center text-[11px] leading-tight font-medium',
                                        idx === COMMISSIONS_STEP_IDX &&
                                        commissionsEnErreur
                                            ? 'text-red-600 dark:text-red-400'
                                            : idx === COMMISSIONS_STEP_IDX &&
                                                commissionsPartielles
                                              ? 'text-orange-600 dark:text-orange-400'
                                              : stepState(idx) === 'current'
                                                ? 'text-blue-600 dark:text-blue-400'
                                                : '',
                                        stepState(idx) === 'done' &&
                                        !(
                                            idx === COMMISSIONS_STEP_IDX &&
                                            commissionsAvecAnomalie
                                        )
                                            ? 'text-emerald-600 dark:text-emerald-400'
                                            : '',
                                        stepState(idx) === 'future'
                                            ? 'text-muted-foreground'
                                            : '',
                                    ]"
                                >
                                    {{ stepLabel(idx, step.shortLabel) }}
                                </span>
                            </div>
                            <!-- Connecteur -->
                            <div
                                v-if="idx < STEPS.length - 1"
                                :class="[
                                    'mb-5 h-0.5 w-5 shrink-0 transition-all sm:w-auto sm:flex-1',
                                    connectorIsActive(idx)
                                        ? 'bg-emerald-400'
                                        : 'bg-border',
                                ]"
                            />
                        </template>
                    </div>
                </div>
            </div>

            <!-- Alerte persistante : commission "à régulariser" (rouge) ou "partielle" (orange, chantier 2A) -->
            <Alert
                v-if="commission_generation_statut"
                :variant="commissionsEnErreur ? 'destructive' : 'default'"
            >
                <AlertTriangle
                    :class="
                        commissionsPartielles
                            ? 'size-4 text-orange-500'
                            : 'size-4'
                    "
                />
                <AlertTitle>
                    {{
                        commissionsEnErreur
                            ? 'Commission à régulariser'
                            : 'Commission partiellement générée'
                    }}
                </AlertTitle>
                <AlertDescription>
                    <p v-if="commission_generation_statut.motif">
                        {{ commission_generation_statut.motif }}
                    </p>
                    <p class="mt-1">
                        {{
                            commissionsEnErreur
                                ? "Corrigez la configuration concernée puis relancez la génération — la commande reste payée mais ne peut pas se clôturer tant que ce n'est pas fait."
                                : "Les cibles correctement configurées ont bien reçu leur commission. Corrigez la configuration de la cible restante puis relancez la génération pour compléter — la commande ne peut pas se clôturer tant que ce n'est pas fait."
                        }}
                    </p>
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            :disabled="relanceCommissionsProcessing"
                            @click="relancerCommissions"
                        >
                            {{
                                relanceCommissionsProcessing
                                    ? 'Relance en cours…'
                                    : 'Relancer la génération'
                            }}
                        </Button>
                        <Button
                            v-if="peutVoirMonitoring"
                            as-child
                            size="sm"
                            variant="ghost"
                        >
                            <Link
                                :href="monitoringUrl"
                                data-testid="commande-lien-monitoring"
                            >
                                Voir dans le monitoring
                            </Link>
                        </Button>
                    </div>
                </AlertDescription>
            </Alert>

            <!-- Navigation par onglets ──────────────────────────────────────── -->
            <div
                ref="tabNav"
                role="tablist"
                aria-label="Rubriques de la commande"
                data-testid="vente-tabs"
                class="relative -mx-4 flex overflow-x-auto border-b px-4 [overflow-wrap:normal] sm:mx-0 sm:px-0"
            >
                <button
                    v-for="onglet in ONGLETS"
                    :key="onglet.key"
                    type="button"
                    role="tab"
                    :aria-selected="activeTab === onglet.key"
                    class="min-h-11 shrink-0 px-4 py-2 text-sm font-medium whitespace-nowrap transition-colors sm:min-h-0"
                    :class="
                        activeTab === onglet.key
                            ? 'border-b-2 border-primary text-primary'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    @click="activeTab = onglet.key"
                >
                    {{ onglet.label }}
                </button>
            </div>

            <!-- Onglet : Informations ───────────────────────────────────────── -->
            <div v-if="activeTab === 'informations'">
                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-5">
                    <div
                        class="mb-4 flex flex-col gap-2.5 sm:mb-5 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <h3
                            class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Informations
                        </h3>
                        <div
                            class="flex flex-wrap items-center gap-x-2 gap-y-1.5"
                            data-testid="vente-statuts"
                        >
                            <StatusDot
                                :status="commande.statut_affichage.value"
                                :label="commande.statut_affichage.label"
                            />
                            <button
                                v-if="facture"
                                type="button"
                                class="inline-flex items-center transition-opacity"
                                :class="
                                    facture.statut !== 'payee'
                                        ? 'cursor-pointer hover:opacity-80'
                                        : 'cursor-default'
                                "
                                @click="
                                    facture.statut !== 'payee' &&
                                    (activeTab = 'facturation')
                                "
                            >
                                <StatusDot
                                    :status="facture.statut"
                                    :label="`Facture : ${facture.statut_label}`"
                                />
                            </button>
                            <StatusDot
                                v-if="commission_statut"
                                :status="commission_statut.value"
                                :label="`Commission : ${commission_statut.label}`"
                            />
                            <StatusDot
                                v-if="commission_generation_statut"
                                :status="commission_generation_statut.value"
                                :label="`Commission : ${commission_generation_statut.label}`"
                            />
                        </div>
                    </div>
                    <div
                        data-info-grid
                        :class="
                            commande.livreur_nom
                                ? 'grid gap-4 sm:grid-cols-2 lg:grid-cols-5'
                                : 'grid gap-4 sm:grid-cols-2 lg:grid-cols-4'
                        "
                    >
                        <div>
                            <p class="text-xs text-muted-foreground">
                                Véhicule
                            </p>
                            <button
                                v-if="commande.vehicule_detail"
                                class="mt-0.5 flex items-center gap-1 font-medium text-primary hover:underline focus:outline-none"
                                @click="vehiculeDialogVisible = true"
                            >
                                {{ commande.vehicule_nom }}
                                <ExternalLink class="h-3 w-3 shrink-0" />
                            </button>
                            <p v-else class="mt-0.5 font-medium">—</p>
                            <p
                                v-if="commande.vehicule_detail?.immatriculation"
                                class="mt-0.5 text-xs text-muted-foreground"
                            >
                                {{ commande.vehicule_detail.immatriculation }}
                            </p>
                        </div>
                        <div v-if="commande.livreur_nom">
                            <p class="text-xs text-muted-foreground">Livreur</p>
                            <button
                                class="mt-0.5 flex items-center gap-1 font-medium text-primary hover:underline focus:outline-none"
                                @click="equipeDialogVisible = true"
                            >
                                {{ commande.livreur_nom }}
                                <ExternalLink class="h-3 w-3 shrink-0" />
                            </button>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                {{ formatPhone(commande.livreur_telephone) }}
                            </p>
                        </div>
                        <div>
                            <p class="text-xs text-muted-foreground">Client</p>
                            <button
                                v-if="commande.client_detail"
                                class="mt-0.5 flex items-center gap-1 font-medium text-primary hover:underline focus:outline-none"
                                @click="clientDialogVisible = true"
                            >
                                {{ commande.client_nom }}
                                <ExternalLink class="h-3 w-3 shrink-0" />
                            </button>
                            <p v-else class="mt-0.5 font-medium">—</p>
                            <p
                                v-if="commande.client_detail?.telephone"
                                class="mt-0.5 text-xs text-muted-foreground"
                            >
                                {{
                                    formatPhone(
                                        commande.client_detail.telephone,
                                        commande.client_detail.code_phone_pays,
                                    )
                                }}
                            </p>
                        </div>
                        <div>
                            <p class="text-xs text-muted-foreground">Site</p>
                            <p class="mt-0.5 font-medium">
                                {{ commande.site_nom ?? '—' }}
                            </p>
                        </div>
                        <div>
                            <p class="text-xs text-muted-foreground">
                                {{ totalCommandeLabel }}
                            </p>
                            <p class="mt-0.5 text-xl font-bold tabular-nums">
                                {{ formatGNF(commande.total_commande) }}
                            </p>
                            <p
                                v-if="
                                    commande.mode_tarification_snapshot ===
                                    'prix_usine'
                                "
                                class="mt-0.5 text-xs text-amber-600 dark:text-amber-400"
                            >
                                Calculé au prix usine — véhicule non pris en
                                charge par l'usine
                            </p>
                        </div>
                    </div>

                    <!-- Motif annulation -->
                    <div
                        v-if="commande.is_annulee && commande.motif_annulation"
                        class="mt-4 rounded-lg bg-red-50 p-4 dark:bg-red-950/30"
                    >
                        <p
                            class="mb-1 text-xs font-medium tracking-wider text-red-600 uppercase dark:text-red-400"
                        >
                            Motif d'annulation
                        </p>
                        <p class="text-sm">{{ commande.motif_annulation }}</p>
                    </div>

                    <!-- Trace de l'annulation exceptionnelle -->
                    <div
                        v-if="commande.annulation_exceptionnelle"
                        class="mt-4 rounded-lg border border-red-200 p-4 dark:border-red-900"
                    >
                        <p
                            class="mb-1 text-xs font-medium tracking-wider text-red-600 uppercase dark:text-red-400"
                        >
                            Annulation exceptionnelle
                        </p>
                        <p class="text-sm">
                            {{ commande.annulation_exceptionnelle.motif }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Par
                            {{ commande.annulation_exceptionnelle.par ?? '—' }}
                            le
                            {{ commande.annulation_exceptionnelle.le ?? '—' }}
                            · confirmée par code envoyé à
                            {{
                                commande.annulation_exceptionnelle
                                    .code_envoye_a ?? '—'
                            }}
                        </p>
                    </div>
                </div>
            </div>

            <!-- Onglet : Produits ───────────────────────────────────────────── -->
            <div v-else-if="activeTab === 'produits'">
                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-5">
                    <h3
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Lignes de commande
                    </h3>
                    <div
                        class="overflow-hidden overflow-x-auto rounded-lg border"
                    >
                        <table
                            class="w-full text-sm"
                            data-mobile-cards="lignes"
                        >
                            <thead>
                                <tr class="border-b bg-muted/40">
                                    <th
                                        class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                    >
                                        Produit
                                    </th>
                                    <th
                                        class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                        style="width: 80px"
                                    >
                                        Demandée
                                    </th>
                                    <th
                                        v-if="showChargeeCol"
                                        class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                        style="width: 80px"
                                    >
                                        Chargée
                                    </th>
                                    <th
                                        v-if="showChargeeCol"
                                        class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                        style="width: 70px"
                                    >
                                        Écart
                                    </th>
                                    <th
                                        v-if="showChargeeCol"
                                        class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                    >
                                        Motif d'écart
                                    </th>
                                    <th
                                        v-if="showRetourCols"
                                        class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                        style="width: 90px"
                                    >
                                        Retournée
                                    </th>
                                    <th
                                        v-if="showRetourCols"
                                        class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                        style="width: 80px"
                                    >
                                        Livrée
                                    </th>
                                    <th
                                        v-if="showRecueCol"
                                        class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                        style="width: 80px"
                                    >
                                        Reçue
                                    </th>
                                    <th
                                        v-if="showRecueCol"
                                        class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                                        style="width: 70px"
                                    >
                                        Écart
                                    </th>
                                    <th
                                        v-if="showRecueCol"
                                        class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                    >
                                        Motif d'écart
                                    </th>
                                    <th
                                        class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                                        style="width: 150px"
                                    >
                                        {{ prixUnitLabel }}
                                    </th>
                                    <th
                                        class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                                        style="width: 150px"
                                    >
                                        {{ totalColumnLabel }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr
                                    v-for="ligne in commande.lignes"
                                    :key="ligne.id"
                                    class="hover:bg-muted/10"
                                >
                                    <td
                                        data-titre
                                        class="px-4 py-3 font-medium"
                                    >
                                        {{ ligne.produit_nom ?? '—' }}
                                    </td>
                                    <td
                                        data-label="Demandée"
                                        class="px-4 py-3 text-center tabular-nums"
                                    >
                                        {{ ligne.quantite_demandee }}
                                    </td>
                                    <td
                                        data-label="Chargée"
                                        v-if="showChargeeCol"
                                        class="px-4 py-3 text-center tabular-nums"
                                    >
                                        {{ ligne.quantite_chargee ?? '—' }}
                                    </td>
                                    <td
                                        data-label="Écart chargement"
                                        v-if="showChargeeCol"
                                        class="px-4 py-3 text-center font-semibold tabular-nums"
                                        :class="
                                            ecartClass(ligne.ecart_chargement)
                                        "
                                    >
                                        {{ ecartLabel(ligne.ecart_chargement) }}
                                    </td>
                                    <td
                                        data-label="Motif d'écart"
                                        data-wide
                                        v-if="showChargeeCol"
                                        class="px-4 py-3 text-sm"
                                    >
                                        <span
                                            v-if="ligne.type_ecart_label"
                                            class="text-foreground"
                                            >{{ ligne.type_ecart_label }}</span
                                        >
                                        <span
                                            v-else
                                            class="text-muted-foreground"
                                            >—</span
                                        >
                                        <p
                                            v-if="ligne.commentaire_ecart"
                                            class="mt-0.5 text-xs text-muted-foreground"
                                        >
                                            {{ ligne.commentaire_ecart }}
                                        </p>
                                    </td>
                                    <td
                                        data-label="Retournée"
                                        v-if="showRetourCols"
                                        class="px-4 py-3 text-center tabular-nums"
                                        :class="
                                            ligne.quantite_retournee > 0
                                                ? 'font-semibold text-orange-600'
                                                : 'text-muted-foreground'
                                        "
                                    >
                                        {{ ligne.quantite_retournee }}
                                    </td>
                                    <td
                                        data-label="Livrée"
                                        v-if="showRetourCols"
                                        class="px-4 py-3 text-center font-semibold tabular-nums"
                                    >
                                        {{
                                            ligne.quantite_livree ??
                                            ligne.quantite_chargee ??
                                            '—'
                                        }}
                                    </td>
                                    <td
                                        data-label="Reçue"
                                        v-if="showRecueCol"
                                        class="px-4 py-3 text-center tabular-nums"
                                    >
                                        {{ ligne.quantite_livree ?? '—' }}
                                    </td>
                                    <td
                                        data-label="Écart réception"
                                        v-if="showRecueCol"
                                        class="px-4 py-3 text-center font-semibold tabular-nums"
                                        :class="
                                            ecartClass(ligne.ecart_livraison)
                                        "
                                    >
                                        {{ ecartLabel(ligne.ecart_livraison) }}
                                    </td>
                                    <td
                                        data-label="Motif d'écart"
                                        data-wide
                                        v-if="showRecueCol"
                                        class="px-4 py-3 text-sm"
                                    >
                                        <span
                                            v-if="
                                                ligne.type_ecart_reception_label
                                            "
                                            class="text-foreground"
                                            >{{
                                                ligne.type_ecart_reception_label
                                            }}</span
                                        >
                                        <span
                                            v-else
                                            class="text-muted-foreground"
                                            >—</span
                                        >
                                        <p
                                            v-if="
                                                ligne.commentaire_ecart_reception
                                            "
                                            class="mt-0.5 text-xs text-muted-foreground"
                                        >
                                            {{
                                                ligne.commentaire_ecart_reception
                                            }}
                                        </p>
                                    </td>
                                    <td
                                        :data-label="prixUnitLabel"
                                        class="px-4 py-3 text-right text-muted-foreground tabular-nums"
                                    >
                                        {{ formatGNF(ligneUnitPrice(ligne)) }}
                                        <p class="text-[11px]">
                                            {{ ligneOrigineLabel(ligne) }}
                                        </p>
                                    </td>
                                    <td
                                        :data-label="totalColumnLabel"
                                        class="px-4 py-3 text-right font-semibold tabular-nums"
                                    >
                                        {{ formatGNF(ligne.total_ligne) }}
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="border-t bg-muted/20">
                                    <td
                                        :colspan="chargeeEtEcartColspan"
                                        class="px-4 py-3 text-right text-sm font-semibold text-muted-foreground"
                                    >
                                        {{ totalColumnLabel }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right text-lg font-bold tabular-nums"
                                    >
                                        {{ formatGNF(commande.total_commande) }}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <!-- Retours de livraison enregistrés sur cette commande -->
                <div
                    v-if="retoursLivraison.length > 0"
                    class="mt-5 rounded-xl border bg-card p-4 shadow-sm sm:p-5"
                >
                    <h3
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Retours de livraison
                    </h3>
                    <ol class="space-y-4">
                        <li
                            v-for="retour in retoursLivraison"
                            :key="retour.id"
                            class="rounded-lg border px-4 py-3"
                        >
                            <div
                                class="flex flex-wrap items-baseline justify-between gap-2 text-sm"
                            >
                                <div>
                                    <strong>{{ retour.motif_label }}</strong>
                                    <span
                                        v-if="retour.retour_total"
                                        class="ml-2 text-xs font-medium text-orange-600"
                                        >Retour total</span
                                    >
                                    <StatusDot
                                        class="ml-3"
                                        :status="retour.statut_reception"
                                        :label="retour.statut_reception_label"
                                    />
                                    <p
                                        v-if="retour.commentaire"
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {{ retour.commentaire }}
                                    </p>
                                </div>
                                <span class="text-xs text-muted-foreground"
                                    >{{ retour.created_by }} —
                                    {{ retour.created_at }}</span
                                >
                            </div>
                            <ul class="mt-2 space-y-1 text-sm">
                                <li
                                    v-for="(rl, i) in retour.lignes"
                                    :key="i"
                                    class="flex items-center justify-between gap-3"
                                >
                                    <span
                                        >{{ rl.produit_nom ?? '—' }} ×
                                        {{ rl.quantite }}
                                        <span
                                            v-if="
                                                retour.statut_reception ===
                                                'receptionne'
                                            "
                                            class="block text-xs text-muted-foreground"
                                            >Reçu : {{ repartitionReception(rl)
                                            }}<template
                                                v-if="rl.justification_autre"
                                            >
                                                ({{
                                                    rl.justification_autre
                                                }})</template
                                            ></span
                                        ></span
                                    >
                                    <span class="tabular-nums">{{
                                        formatGNF(rl.montant)
                                    }}</span>
                                </li>
                            </ul>
                            <p
                                class="mt-2 border-t pt-2 text-right text-sm font-semibold tabular-nums"
                            >
                                {{ retour.quantite_totale }} retournée(s) —
                                {{ formatGNF(retour.montant_retourne) }}
                            </p>
                            <div
                                class="mt-2 space-y-1 text-xs text-muted-foreground"
                                :data-testid="`retour-reception-${retour.id}`"
                            >
                                <p v-if="retour.livreur">
                                    Livreur : {{ retour.livreur }}
                                </p>
                                <template
                                    v-if="
                                        retour.statut_reception ===
                                        'receptionne'
                                    "
                                >
                                    <p v-if="retour.receptionne_par">
                                        Réceptionné par
                                        {{ retour.receptionne_par }} —
                                        {{ retour.receptionne_at
                                        }}<template
                                            v-if="retour.derogation_meme_auteur"
                                        >
                                            (par le déclarant, réglage de
                                            l’organisation)</template
                                        >
                                    </p>
                                    <p v-if="retour.commentaire_reception">
                                        {{ retour.commentaire_reception }}
                                    </p>
                                    <p
                                        v-if="retour.a_suivre"
                                        class="font-medium text-amber-700 dark:text-amber-400"
                                    >
                                        À suivre commercialement :
                                        {{ aSuivreDetail(retour) }}.
                                    </p>
                                </template>
                                <template v-else>
                                    <p>
                                        La marchandise n’est pas encore entrée
                                        en stock ; le véhicule ne peut pas
                                        repartir en chargement avant la
                                        réception.
                                    </p>
                                    <p v-if="retour.reception_impossible">
                                        {{ retour.reception_impossible }}
                                    </p>
                                </template>
                            </div>
                            <div
                                v-if="
                                    retour.can_receptionner &&
                                    can('ventes.receptionner_retour')
                                "
                                class="mt-3 flex justify-end"
                            >
                                <Button
                                    size="sm"
                                    :data-testid="`receptionner-retour-${retour.id}`"
                                    @click="ouvrirReceptionRetour(retour)"
                                >
                                    Réceptionner le retour
                                </Button>
                            </div>
                        </li>
                    </ol>
                </div>

                <!-- Régularisations après encaissement (ADR 0043) -->
                <div
                    v-if="regularisations.length > 0"
                    class="mt-5 rounded-xl border bg-card p-4 shadow-sm sm:p-5"
                    data-testid="regularisations"
                >
                    <h3
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Régularisations après encaissement
                    </h3>
                    <ol class="space-y-4">
                        <li
                            v-for="r in regularisations"
                            :key="r.id"
                            class="rounded-lg border px-4 py-3 text-sm"
                        >
                            <div
                                class="flex flex-wrap items-baseline justify-between gap-2"
                            >
                                <p class="min-w-0 break-words">{{ r.motif }}</p>
                                <span class="text-xs text-muted-foreground"
                                    >{{ r.par }} — {{ r.confirmee_at }}</span
                                >
                            </div>
                            <ul class="mt-2 space-y-1">
                                <li
                                    v-for="(l, i) in r.lignes"
                                    :key="i"
                                    class="flex justify-between gap-3"
                                >
                                    <span>{{ l.produit }}</span>
                                    <span class="tabular-nums"
                                        >{{ l.quantite_avant }} →
                                        <strong>{{
                                            l.quantite_apres
                                        }}</strong></span
                                    >
                                </li>
                            </ul>
                            <dl
                                class="mt-2 grid gap-1 border-t pt-2 sm:grid-cols-2"
                            >
                                <div class="flex justify-between gap-3">
                                    <dt class="text-muted-foreground">
                                        Facture
                                    </dt>
                                    <dd class="tabular-nums">
                                        {{ formatGNF(r.montant_avant) }} →
                                        <strong>{{
                                            formatGNF(r.montant_apres)
                                        }}</strong>
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-3">
                                    <dt class="text-muted-foreground">
                                        Commissions
                                    </dt>
                                    <dd class="tabular-nums">
                                        {{ formatGNF(r.commissions_avant) }} →
                                        <strong>{{
                                            formatGNF(r.commissions_apres)
                                        }}</strong>
                                    </dd>
                                </div>
                                <div
                                    v-if="r.excedent > 0"
                                    class="flex justify-between gap-3 sm:col-span-2"
                                >
                                    <dt class="text-muted-foreground">
                                        Excédent {{ formatGNF(r.excedent) }}
                                    </dt>
                                    <dd>{{ r.traitement_excedent_label }}</dd>
                                </div>
                            </dl>
                            <div
                                v-if="r.ecarts.length"
                                class="mt-3 border-t pt-2"
                            >
                                <p
                                    class="mb-1 text-xs font-medium text-muted-foreground"
                                >
                                    Commissions déjà payées — écarts
                                </p>
                                <ul class="space-y-2">
                                    <li
                                        v-for="e in r.ecarts"
                                        :key="e.id"
                                        class="flex flex-wrap items-center justify-between gap-2"
                                    >
                                        <span class="min-w-0">
                                            {{ e.beneficiaire ?? '—' }} : versé
                                            {{ formatGNF(e.montant_verse) }}, dû
                                            {{ formatGNF(e.montant_apres) }}
                                            <span
                                                v-if="e.sens !== 'aucun'"
                                                class="font-medium text-amber-700 dark:text-amber-400"
                                            >
                                                — {{ e.sens_label }}
                                                {{
                                                    formatGNF(Math.abs(e.ecart))
                                                }}
                                            </span>
                                            <span
                                                v-if="e.commentaire"
                                                class="block text-xs text-muted-foreground"
                                                >{{ e.commentaire }} ({{
                                                    e.regularise_par
                                                }}, {{ e.regularise_at }})</span
                                            >
                                        </span>
                                        <span class="flex items-center gap-2">
                                            <StatusDot
                                                :status="e.statut"
                                                :label="e.statut_label"
                                            />
                                            <Button
                                                v-if="e.can_marquer_regularise"
                                                variant="outline"
                                                size="sm"
                                                @click="ouvrirEcart(e)"
                                            >
                                                Marquer régularisé
                                            </Button>
                                        </span>
                                    </li>
                                </ul>
                            </div>
                        </li>
                    </ol>
                </div>
            </div>

            <!-- Onglet : Facturation ────────────────────────────────────────── -->
            <div v-else-if="activeTab === 'facturation'">
                <!-- Trop-perçu laissé par une régularisation « montant reçu » (ADR 0043) -->
                <div
                    v-if="regularisation_remboursement"
                    class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm dark:border-amber-900 dark:bg-amber-950/40"
                >
                    <div>
                        <p
                            class="font-semibold text-amber-800 dark:text-amber-300"
                        >
                            Trop-perçu à rembourser :
                            {{
                                formatGNF(
                                    regularisation_remboursement.trop_percu,
                                )
                            }}
                        </p>
                        <p class="mt-0.5 text-amber-900 dark:text-amber-200">
                            Montant encaissé au-delà de la facture régularisée.
                        </p>
                    </div>
                    <Button
                        v-if="
                            regularisation_remboursement.can_rembourser &&
                            regularisation_remboursement.decaissement
                        "
                        size="sm"
                        @click="remboursementVisible = true"
                    >
                        <HandCoins class="mr-2 h-4 w-4" />
                        Rembourser le trop-perçu
                    </Button>
                </div>
                <SurplusRefuses
                    v-if="surplus_refuses?.length"
                    class="mb-4"
                    :commande-id="commande.id"
                    :surplus="surplus_refuses"
                />
                <div
                    v-if="facture"
                    class="rounded-xl border bg-card p-4 shadow-sm sm:p-5"
                >
                    <div
                        class="mb-4 flex flex-col gap-3 sm:mb-5 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <h3
                            class="text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Facturation
                        </h3>
                        <div
                            class="flex flex-col-reverse items-stretch gap-3 sm:flex-row sm:items-center sm:gap-2"
                        >
                            <span
                                v-if="facture && facture.montant_restant > 0"
                                class="block"
                                :title="
                                    !commande.can_encaisser
                                        ? 'L\'encaissement est possible uniquement après validation du chargement.'
                                        : ''
                                "
                            >
                                <Button
                                    size="sm"
                                    class="h-11 w-full sm:h-8 sm:w-auto"
                                    :disabled="!commande.can_encaisser"
                                    @click="openEncaisserDialog"
                                >
                                    <HandCoins class="mr-2 h-4 w-4" />
                                    {{
                                        commande.encaissement_est_acompte
                                            ? 'Ajouter un acompte'
                                            : 'Encaisser'
                                    }}
                                    {{ formatGNF(facture.montant_restant) }}
                                </Button>
                            </span>
                            <StatusDot
                                :status="facture.statut"
                                :label="facture.statut_label"
                            />
                        </div>
                    </div>

                    <!-- KPIs -->
                    <div
                        class="mb-6 grid gap-2 sm:grid-cols-3 sm:gap-3"
                        data-testid="facturation-kpis"
                    >
                        <div
                            class="flex items-center justify-between gap-3 rounded-lg border bg-muted/30 px-4 py-3 sm:block"
                        >
                            <p class="text-xs text-muted-foreground">
                                Total facturé
                            </p>
                            <p
                                class="text-base font-bold whitespace-nowrap tabular-nums sm:mt-0.5 sm:text-lg"
                            >
                                {{ formatGNF(facture.montant_net) }}
                            </p>
                        </div>
                        <div
                            class="flex items-center justify-between gap-3 rounded-lg border bg-muted/30 px-4 py-3 sm:block"
                        >
                            <p class="text-xs text-muted-foreground">
                                Déjà encaissé
                            </p>
                            <p
                                class="text-base font-bold whitespace-nowrap tabular-nums sm:mt-0.5 sm:text-lg"
                            >
                                {{ formatGNF(facture.montant_encaisse) }}
                            </p>
                        </div>
                        <div
                            class="flex items-center justify-between gap-3 rounded-lg border bg-muted/30 px-4 py-3 sm:block"
                        >
                            <p class="text-xs text-muted-foreground">
                                Restant dû
                            </p>
                            <p
                                class="text-base font-bold whitespace-nowrap tabular-nums sm:mt-0.5 sm:text-lg"
                            >
                                {{ formatGNF(facture.montant_restant) }}
                            </p>
                        </div>
                    </div>

                    <!-- Historique encaissements -->
                    <div v-if="facture.encaissements.length > 0">
                        <p
                            class="mb-3 text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Historique des encaissements
                        </p>
                        <div class="overflow-hidden rounded-lg border">
                            <table
                                class="w-full text-sm"
                                data-mobile-cards="encaissements"
                            >
                                <thead>
                                    <tr class="border-b bg-muted/40">
                                        <th
                                            class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                        >
                                            Date
                                        </th>
                                        <th
                                            class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                        >
                                            Heure
                                        </th>
                                        <th
                                            class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                                        >
                                            Mode
                                        </th>
                                        <th
                                            class="hidden px-4 py-2.5 text-left font-medium text-muted-foreground md:table-cell"
                                        >
                                            Référence
                                        </th>
                                        <th
                                            class="px-4 py-2.5 text-right font-medium text-muted-foreground"
                                        >
                                            Montant
                                        </th>
                                        <th
                                            class="hidden px-4 py-2.5 text-left font-medium text-muted-foreground sm:table-cell"
                                        >
                                            Par
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr
                                        v-for="enc in facture.encaissements"
                                        :key="enc.id"
                                        class="hover:bg-muted/10"
                                    >
                                        <td
                                            data-label="Date"
                                            class="px-4 py-3 tabular-nums"
                                        >
                                            {{ enc.date_encaissement }}
                                        </td>
                                        <td
                                            data-label="Heure"
                                            class="px-4 py-3 text-muted-foreground tabular-nums"
                                        >
                                            {{ enc.heure ?? '—' }}
                                        </td>
                                        <td
                                            data-label="Mode"
                                            data-wide
                                            class="px-4 py-3 text-muted-foreground"
                                        >
                                            {{
                                                enc.operateur_mobile_money_label ??
                                                enc.mode_paiement_label
                                            }}
                                            <div
                                                v-if="enc.encaisse_a"
                                                class="mt-0.5 text-xs"
                                                data-testid="encaissement-autre-agence"
                                            >
                                                <span class="text-foreground"
                                                    >Encaissé à
                                                    {{ enc.encaisse_a }}</span
                                                >
                                                <StatusDot
                                                    v-if="enc.reversement"
                                                    :status="
                                                        enc.reversement.statut
                                                    "
                                                    :label="
                                                        enc.reversement
                                                            .statut_label
                                                    "
                                                    class="mt-0.5"
                                                />
                                                <span
                                                    v-if="
                                                        enc.reversement
                                                            ?.mouvement_reference
                                                    "
                                                    class="block text-muted-foreground"
                                                    >{{
                                                        enc.reversement
                                                            .mouvement_reference
                                                    }}</span
                                                >
                                            </div>
                                        </td>
                                        <td
                                            data-label="Référence"
                                            class="hidden px-4 py-3 text-muted-foreground md:table-cell"
                                        >
                                            {{ enc.reference_paiement ?? '—' }}
                                            <span
                                                v-if="enc.est_acompte"
                                                class="ml-1 text-xs font-medium text-blue-700 dark:text-blue-300"
                                                >· Acompte</span
                                            >
                                        </td>
                                        <td
                                            data-label="Montant"
                                            class="px-4 py-3 text-right font-semibold tabular-nums"
                                        >
                                            {{ formatGNF(enc.montant) }}
                                        </td>
                                        <td
                                            data-label="Par"
                                            class="hidden px-4 py-3 text-muted-foreground sm:table-cell"
                                        >
                                            {{ enc.created_by ?? '—' }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <p v-else class="text-sm text-muted-foreground">
                        Aucun encaissement enregistré.
                    </p>
                </div>
                <div
                    v-else
                    class="rounded-xl border bg-card p-8 text-center text-sm text-muted-foreground shadow-sm"
                >
                    Aucune facture associée à cette commande.
                </div>
            </div>

            <!-- Onglet : Journal d'activité ─────────────────────────────────── -->
            <div v-else-if="activeTab === 'journal'">
                <div
                    v-if="activites.length > 0"
                    class="rounded-xl border bg-card p-4 shadow-sm sm:p-5"
                >
                    <h3
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Journal d'activité
                    </h3>
                    <ol class="relative border-l border-border">
                        <li
                            v-for="act in activites"
                            :key="act.id"
                            class="mb-5 ml-4 last:mb-0"
                        >
                            <span
                                class="absolute -left-1.5 mt-1.5 h-3 w-3 rounded-full border border-background bg-primary"
                            />
                            <div
                                class="flex flex-wrap items-baseline gap-1 text-xs"
                            >
                                <strong class="text-foreground">{{
                                    act.user_name
                                }}</strong>
                                <span class="text-muted-foreground">{{
                                    act.action_label
                                }}</span>
                                <span class="text-muted-foreground"
                                    >— {{ act.created_at }}</span
                                >
                            </div>
                            <p
                                v-if="resumeActivite(act.details)"
                                data-testid="activite-resume"
                                class="mt-1 text-xs text-foreground tabular-nums"
                            >
                                {{ resumeActivite(act.details) }}
                            </p>
                            <DetailEtapeActivite
                                :action="act.action"
                                :details="act.details"
                            />
                            <p
                                v-if="act.details?.motif"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                Motif : {{ act.details.motif }}
                            </p>
                        </li>
                    </ol>
                </div>
                <div
                    v-else
                    class="rounded-xl border bg-card p-8 text-center text-sm text-muted-foreground shadow-sm"
                >
                    Aucune activité enregistrée.
                </div>
            </div>

            <!-- Onglet : Historique ─────────────────────────────────────────── -->
            <div v-else-if="activeTab === 'historique'">
                <div class="rounded-xl border bg-card p-4 shadow-sm sm:p-5">
                    <h3
                        class="mb-5 text-sm font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Historique des modifications
                    </h3>
                    <div
                        v-if="historiques.length === 0"
                        class="py-6 text-center text-sm text-muted-foreground"
                    >
                        Aucun historique disponible.
                    </div>

                    <ol v-else class="relative border-l border-border">
                        <li
                            v-for="entry in historiques"
                            :key="entry.id"
                            class="mb-6 ml-4 last:mb-0"
                        >
                            <span
                                class="absolute -left-1.5 mt-1.5 h-3 w-3 rounded-full border border-background bg-border"
                            />
                            <div
                                class="flex flex-wrap items-baseline gap-1 text-xs"
                            >
                                <span
                                    class="font-semibold"
                                    :class="
                                        auditEventTextColor[entry.event_code] ??
                                        'text-muted-foreground'
                                    "
                                >
                                    {{
                                        auditEventVerb[entry.event_code] ??
                                        entry.event_label
                                    }}
                                </span>
                                <strong>{{ entry.actor_name }}</strong>
                                <span class="text-muted-foreground"
                                    >— {{ entry.created_at }}</span
                                >
                            </div>

                            <div
                                v-if="
                                    (entry.old_values &&
                                        Object.keys(entry.old_values).length >
                                            0) ||
                                    (entry.new_values &&
                                        Object.keys(entry.new_values).length >
                                            0)
                                "
                                class="mt-2 overflow-hidden rounded-lg border text-xs"
                            >
                                <table class="w-full">
                                    <thead>
                                        <tr class="border-b bg-muted/40">
                                            <th
                                                class="px-3 py-1.5 text-left font-medium text-muted-foreground"
                                            >
                                                Champ
                                            </th>
                                            <th
                                                v-if="entry.old_values"
                                                class="px-3 py-1.5 text-left font-medium text-muted-foreground"
                                            >
                                                Avant
                                            </th>
                                            <th
                                                v-if="entry.new_values"
                                                class="px-3 py-1.5 text-left font-medium text-muted-foreground"
                                            >
                                                Après
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y">
                                        <tr
                                            v-for="row in auditDiffRows(entry)"
                                            :key="row.field"
                                            class="hover:bg-muted/10"
                                        >
                                            <td
                                                class="px-3 py-1.5 font-medium text-muted-foreground"
                                            >
                                                {{ row.label }}
                                            </td>
                                            <td
                                                v-if="entry.old_values"
                                                class="px-3 py-1.5 whitespace-pre-line"
                                            >
                                                {{ row.old }}
                                            </td>
                                            <td
                                                v-if="entry.new_values"
                                                class="px-3 py-1.5 whitespace-pre-line"
                                            >
                                                {{ row.new }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </li>
                    </ol>
                </div>
            </div>
        </div>

        <!-- Dialog Encaissement -->
        <PaymentCard
            v-model:visible="encaisserDialogVisible"
            :title="
                commande.encaissement_est_acompte
                    ? 'Ajouter un acompte'
                    : 'Encaisser un paiement'
            "
            :solde="facture?.montant_restant ?? 0"
            :moyens="commande.moyens_encaissement"
            :especes-disponibles="commande.peut_encaisser_especes"
            :processing="encaisserProcessing"
            :errors="encaisserErrors"
            :encaissement-agences="commande.encaissement_agences"
            @submit="submitEncaisser"
        />

        <!-- Dialog Annulation -->
        <Dialog
            v-model:visible="annulerDialogVisible"
            modal
            header="Annuler la commande"
            :style="{ width: '480px' }"
            :breakpoints="{ '640px': 'calc(100vw - 1rem)' }"
        >
            <div class="space-y-4">
                <p class="text-sm text-muted-foreground">
                    Vous êtes sur le point d'annuler la commande
                    <span class="font-mono font-semibold">{{
                        commande.reference
                    }}</span
                    >. Cette action est irréversible.
                </p>
                <div>
                    <Label
                        for="annulation-motif-code"
                        class="mb-1.5 block text-sm"
                    >
                        Motif <span class="text-destructive">*</span>
                    </Label>
                    <Select
                        id="annulation-motif-code"
                        v-model="annulerForm.motif_annulation_code"
                        :options="MOTIFS_ANNULATION"
                        option-label="label"
                        option-value="value"
                        placeholder="Sélectionner un motif"
                        class="w-full"
                        fluid
                        :class="{
                            'p-invalid':
                                annulerForm.errors.motif_annulation_code,
                        }"
                    />
                    <p
                        v-if="annulerForm.errors.motif_annulation_code"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ annulerForm.errors.motif_annulation_code }}
                    </p>
                </div>
                <div v-if="annulerForm.motif_annulation_code === 'autre'">
                    <Label
                        for="annulation-motif-detail"
                        class="mb-1.5 block text-sm"
                    >
                        Précision <span class="text-destructive">*</span>
                    </Label>
                    <Textarea
                        id="annulation-motif-detail"
                        v-model="annulerForm.motif_annulation_detail"
                        rows="3"
                        class="w-full"
                        placeholder="Indiquez la raison de l'annulation..."
                        :class="{
                            'p-invalid':
                                annulerForm.errors.motif_annulation_detail,
                        }"
                    />
                    <p
                        v-if="annulerForm.errors.motif_annulation_detail"
                        class="mt-1 text-xs text-destructive"
                    >
                        {{ annulerForm.errors.motif_annulation_detail }}
                    </p>
                </div>
            </div>
            <template #footer>
                <div class="flex justify-end gap-2">
                    <Button
                        variant="outline"
                        @click="annulerDialogVisible = false"
                        >Retour</Button
                    >
                    <Button
                        variant="destructive"
                        :disabled="annulerDisabled"
                        @click="submitAnnuler"
                    >
                        <XCircle class="mr-2 h-4 w-4" />
                        {{
                            annulerForm.processing
                                ? 'Annulation…'
                                : "Confirmer l'annulation"
                        }}
                    </Button>
                </div>
            </template>
        </Dialog>

        <!-- Dialog Ticket -->
        <Dialog
            v-model:visible="ticketDialogVisible"
            modal
            header="Ticket commande"
            :style="{ width: '380px' }"
            :breakpoints="{ '640px': 'calc(100vw - 1rem)' }"
        >
            <div class="flex justify-center py-2">
                <div id="ticket-commande-print">
                    <TicketCommandeVente
                        :commande="commande"
                        :org-nom="orgNom"
                        :current-user="currentUserName"
                    />
                </div>
            </div>
            <template #footer>
                <div class="flex justify-end gap-2">
                    <Button
                        variant="outline"
                        @click="ticketDialogVisible = false"
                        >Fermer</Button
                    >
                    <Button @click="printTicketCommande">
                        <Printer class="mr-2 h-4 w-4" />
                        Imprimer
                    </Button>
                </div>
            </template>
        </Dialog>

        <!-- Dialog Détail véhicule -->
        <Dialog
            v-model:visible="vehiculeDialogVisible"
            modal
            header="Détail véhicule"
            :style="{ width: '28rem' }"
            :breakpoints="{ '640px': 'calc(100vw - 1rem)' }"
        >
            <div class="space-y-3 px-1 py-2">
                <div class="flex justify-between">
                    <span class="text-sm text-muted-foreground">Nom</span>
                    <span class="text-sm font-medium">{{
                        commande.vehicule_detail?.nom ?? '—'
                    }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-sm text-muted-foreground"
                        >Immatriculation</span
                    >
                    <span class="text-sm font-medium">{{
                        commande.vehicule_detail?.immatriculation ?? '—'
                    }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-sm text-muted-foreground">Type</span>
                    <span class="text-sm font-medium">{{
                        commande.vehicule_detail?.type ?? '—'
                    }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-sm text-muted-foreground">Capacité</span>
                    <span class="text-sm font-medium">
                        <template
                            v-if="!commande.vehicule_detail?.capacites.length"
                        >
                            —
                        </template>
                        <template v-else>
                            <span
                                v-for="(c, i) in commande.vehicule_detail
                                    .capacites"
                                :key="c.categorie_nom"
                            >
                                {{ i > 0 ? ' · ' : '' }}{{ c.categorie_nom }} :
                                {{ c.capacite_max }}
                            </span>
                        </template>
                    </span>
                </div>
                <div class="border-t pt-3">
                    <p
                        class="mb-2 text-xs font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        Propriétaire
                    </p>
                    <div class="flex justify-between">
                        <span class="text-sm text-muted-foreground">Nom</span>
                        <span class="text-sm font-medium">{{
                            commande.vehicule_detail?.proprietaire_nom ?? '—'
                        }}</span>
                    </div>
                    <div
                        v-if="commande.vehicule_detail?.proprietaire_telephone"
                        class="mt-2 flex justify-between"
                    >
                        <span class="text-sm text-muted-foreground"
                            >Téléphone</span
                        >
                        <span class="text-sm font-medium">
                            {{
                                formatPhone(
                                    commande.vehicule_detail
                                        .proprietaire_telephone,
                                    commande.vehicule_detail
                                        .proprietaire_code_phone_pays,
                                )
                            }}
                        </span>
                    </div>
                </div>
            </div>
            <template #footer>
                <Button
                    variant="outline"
                    size="sm"
                    @click="vehiculeDialogVisible = false"
                    >Fermer</Button
                >
            </template>
        </Dialog>

        <!-- Dialog Équipe de livraison -->
        <Dialog
            v-model:visible="equipeDialogVisible"
            modal
            header="Équipe de livraison"
            :style="{ width: '30rem' }"
            :breakpoints="{ '640px': 'calc(100vw - 1rem)' }"
        >
            <div class="space-y-4 px-1 py-2">
                <div class="flex justify-between">
                    <span class="text-sm text-muted-foreground">Équipe</span>
                    <span class="text-sm font-medium">{{
                        commande.equipe_detail?.nom ?? '—'
                    }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-sm text-muted-foreground">Véhicule</span>
                    <span class="text-sm font-medium">{{
                        commande.vehicule_nom ?? '—'
                    }}</span>
                </div>
                <div
                    v-if="
                        commande.equipe_detail?.taux_commission_proprietaire !=
                        null
                    "
                    class="flex justify-between"
                >
                    <span class="text-sm text-muted-foreground"
                        >Taux propriétaire</span
                    >
                    <span class="text-sm font-medium"
                        >{{
                            commande.equipe_detail.taux_commission_proprietaire
                        }}
                        %</span
                    >
                </div>
                <div
                    v-if="commande.equipe_detail?.chauffeur"
                    class="border-t pt-3"
                >
                    <p
                        class="mb-2 text-xs font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        Chauffeur principal
                    </p>
                    <div class="flex items-center justify-between">
                        <span class="text-sm font-medium">{{
                            commande.equipe_detail.chauffeur.nom
                        }}</span>
                        <span class="text-sm text-muted-foreground">
                            {{
                                formatPhone(
                                    commande.equipe_detail.chauffeur.telephone,
                                )
                            }}
                        </span>
                    </div>
                </div>
                <div
                    v-if="commande.equipe_detail?.convoyeurs?.length"
                    class="border-t pt-3"
                >
                    <p
                        class="mb-2 text-xs font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        Convoyeurs
                    </p>
                    <div
                        v-for="conv in commande.equipe_detail.convoyeurs"
                        :key="conv.nom"
                        class="flex items-center justify-between py-1"
                    >
                        <span class="text-sm font-medium">{{ conv.nom }}</span>
                        <span class="text-sm text-muted-foreground">{{
                            formatPhone(conv.telephone)
                        }}</span>
                    </div>
                </div>
            </div>
            <template #footer>
                <Button
                    variant="outline"
                    size="sm"
                    @click="equipeDialogVisible = false"
                    >Fermer</Button
                >
            </template>
        </Dialog>

        <!-- Dialog Client -->
        <Dialog
            v-model:visible="clientDialogVisible"
            modal
            header="Détail client"
            :style="{ width: '28rem' }"
            :breakpoints="{ '640px': 'calc(100vw - 1rem)' }"
        >
            <div class="space-y-3 px-1 py-2">
                <div class="flex justify-between">
                    <span class="text-sm text-muted-foreground">Nom</span>
                    <span class="text-sm font-medium">{{
                        commande.client_detail?.nom ?? '—'
                    }}</span>
                </div>
                <div
                    v-if="commande.client_detail?.telephone"
                    class="flex justify-between"
                >
                    <span class="text-sm text-muted-foreground">Téléphone</span>
                    <span class="text-sm font-medium">
                        {{
                            formatPhone(
                                commande.client_detail.telephone,
                                commande.client_detail.code_phone_pays,
                            )
                        }}
                    </span>
                </div>
                <div class="border-t pt-3">
                    <p
                        class="mb-2 text-xs font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        Localisation
                    </p>
                    <div class="flex justify-between">
                        <span class="text-sm text-muted-foreground">Ville</span>
                        <span class="text-sm font-medium">{{
                            commande.client_detail?.ville ?? '—'
                        }}</span>
                    </div>
                    <div
                        v-if="commande.client_detail?.adresse"
                        class="mt-2 flex justify-between"
                    >
                        <span class="text-sm text-muted-foreground"
                            >Adresse</span
                        >
                        <span
                            class="max-w-[60%] text-right text-sm font-medium"
                            >{{ commande.client_detail.adresse }}</span
                        >
                    </div>
                </div>
                <div class="flex justify-between border-t pt-3">
                    <span class="text-sm text-muted-foreground">Cashback</span>
                    <span
                        class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                        :class="
                            commande.client_detail?.cashback_eligible
                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300'
                                : 'bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400'
                        "
                    >
                        {{
                            commande.client_detail?.cashback_eligible
                                ? 'Éligible'
                                : 'Non éligible'
                        }}
                    </span>
                </div>
            </div>
            <template #footer>
                <Button
                    variant="outline"
                    size="sm"
                    @click="clientDialogVisible = false"
                    >Fermer</Button
                >
            </template>
        </Dialog>

        <!-- Dialog Chargement -->
        <ChargementDialog
            v-model:visible="chargementDialogVisible"
            :commande-id="commande.id"
            :lignes="commande.lignes"
            :motifs-ecart="motifs_ecart"
        />

        <!-- Dialog Réception (Grossiste + Livraison uniquement, cf. requiertReception) -->
        <ReceptionDialog
            v-model:visible="receptionDialogVisible"
            :commande-id="commande.id"
            :lignes="commande.lignes"
            :motifs-ecart="motifs_ecart"
            :traitements-surplus="traitements_surplus"
        />

        <!-- Dialog Retour de livraison (vente standard en livraison, avant tout encaissement) -->
        <RetourDialog
            v-model:visible="retourDialogVisible"
            :commande-id="commande.id"
            :lignes="lignesPourRetour"
            :motifs="motifs_retour"
            :montant-facture="facture ? facture.montant_net : null"
        />

        <!-- Réception à l'agence d'un retour déclaré (ADR 0082) -->
        <ReceptionRetourDialog
            v-model:visible="receptionRetourVisible"
            :commande-id="commande.id"
            :retour="retourAReceptionner"
        />

        <!-- Régularisation après encaissement (ADR 0043) -->
        <RegularisationDialog
            v-if="commande.can_regulariser"
            v-model:visible="regularisationVisible"
            :commande-id="commande.id"
            :reference="commande.reference"
            :lignes="lignesPourRegularisation"
        />

        <PaymentCard
            v-if="regularisation_remboursement?.decaissement"
            v-model:visible="remboursementVisible"
            title="Rembourser le trop-perçu"
            sens="decaissement"
            solde-label="Trop-perçu à rembourser"
            :solde="regularisation_remboursement.trop_percu"
            :info-rows="[{ label: 'Commande', value: commande.reference }]"
            :moyens="regularisation_remboursement.decaissement.moyens"
            :especes-disponibles="
                regularisation_remboursement.decaissement.especes_disponibles
            "
            :solde-especes="
                regularisation_remboursement.decaissement.solde_especes
            "
            :processing="remboursementProcessing"
            :errors="remboursementErrors"
            @submit="rembourserTropPercu"
        />

        <Dialog
            :visible="ecartEnCours !== null"
            modal
            header="Marquer l'écart comme régularisé"
            :style="{ width: 'min(520px, calc(100vw - 2rem))' }"
            :closable="!ecartProcessing"
            @update:visible="
                (v: boolean) => !v && !ecartProcessing && (ecartEnCours = null)
            "
        >
            <div v-if="ecartEnCours" class="space-y-3 text-sm">
                <p>
                    {{ ecartEnCours.beneficiaire ?? 'Bénéficiaire' }} —
                    {{ ecartEnCours.sens_label }} :
                    <strong>{{
                        formatGNF(Math.abs(ecartEnCours.ecart))
                    }}</strong>
                </p>
                <p class="text-muted-foreground">
                    Décrivez comment le trop-perçu a été récupéré (retenue,
                    remboursement par le bénéficiaire…). Aucun montant ni aucun
                    paiement n'est modifié.
                </p>
                <label for="ecart-commentaire" class="font-medium">
                    Commentaire <span class="text-red-600">*</span>
                </label>
                <Textarea
                    id="ecart-commentaire"
                    v-model="ecartCommentaire"
                    rows="3"
                    maxlength="2000"
                    class="w-full"
                    :disabled="ecartProcessing"
                />
                <p v-if="ecartErreur" class="text-red-600 dark:text-red-400">
                    {{ ecartErreur }}
                </p>
            </div>
            <template #footer>
                <Button
                    variant="outline"
                    :disabled="ecartProcessing"
                    @click="ecartEnCours = null"
                >
                    Annuler
                </Button>
                <Button
                    :disabled="
                        ecartProcessing || ecartCommentaire.trim().length < 10
                    "
                    @click="marquerEcartRegularise"
                >
                    <span
                        v-if="ecartProcessing"
                        class="mr-2 inline-block h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent"
                    />
                    Marquer régularisé
                </Button>
            </template>
        </Dialog>

        <!-- Dialog Annulation exceptionnelle (commande saisie par erreur) -->
        <AnnulationExceptionnelleDialog
            v-if="commande.can_annuler_exceptionnel"
            v-model:visible="annulationExceptionnelleVisible"
            :commande-id="commande.id"
        />
    </AppLayout>
</template>

<style scoped>
@media (max-width: 639px) {
    /* Informations : lignes libellé / valeur, comme les fiches Véhicule et Propriétaire. */
    .vente-detail [data-info-grid] {
        gap: 0;
    }
    .vente-detail [data-info-grid] > div {
        display: grid;
        grid-template-columns: 7rem minmax(0, 1fr);
        align-items: start;
        gap: 0.125rem 0.75rem;
        border-top: 1px solid var(--border);
        padding: 0.75rem 0;
    }
    .vente-detail [data-info-grid] > div:first-child {
        border-top: 0;
        padding-top: 0;
    }
    .vente-detail [data-info-grid] > div:last-child {
        padding-bottom: 0;
    }
    .vente-detail [data-info-grid] > div > :first-child {
        grid-column: 1;
        padding-top: 0.125rem;
    }
    .vente-detail [data-info-grid] > div > :not(:first-child) {
        grid-column: 2;
        margin-top: 0;
    }

    /* Tableaux : une carte par ligne. */
    .vente-detail [data-mobile-cards],
    .vente-detail [data-mobile-cards] tbody,
    .vente-detail [data-mobile-cards] tfoot {
        display: block;
        min-width: 0;
    }
    .vente-detail [data-mobile-cards] thead {
        display: none;
    }
    .vente-detail [data-mobile-cards] tbody tr {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 0.75rem;
        padding: 0.875rem 1rem;
    }
    .vente-detail [data-mobile-cards] tbody td {
        display: block;
        min-width: 0;
        padding: 0;
        text-align: left;
    }
    .vente-detail [data-mobile-cards] td[data-label]::before {
        content: attr(data-label);
        display: block;
        margin-bottom: 0.125rem;
        color: var(--muted-foreground);
        font: 400 0.75rem var(--font-sans);
    }
    .vente-detail [data-mobile-cards] td[data-titre],
    .vente-detail [data-mobile-cards] td[data-wide] {
        grid-column: 1 / -1;
    }
    .vente-detail [data-mobile-cards] tfoot tr {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 0.75rem;
        padding: 0.875rem 1rem;
    }
    .vente-detail [data-mobile-cards] tfoot td {
        display: block;
        padding: 0;
    }
}
</style>
