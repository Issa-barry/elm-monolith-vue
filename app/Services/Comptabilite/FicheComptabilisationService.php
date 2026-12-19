<?php

namespace App\Services\Comptabilite;

use App\Enums\EvenementComptable;
use App\Enums\StatutPieceComptable;
use App\Models\PaiementFiche;
use App\Models\PaiementFichePaiement;
use App\Models\PaiementFicheReaffectation;
use App\Models\PieceComptable;
use App\Services\Commission\AgencePayeuseCommissionService;
use Illuminate\Support\Carbon;

/**
 * Traduit les événements du workflow Période/Fiche (déjà existant, inchangé)
 * en écritures comptables SYSCOHADA pour propriétaires, livreurs, sites et
 * consultants (beneficiaire_type 'proprietaire'/'livreur'/'site'/'prestataire').
 * Le type 'salarie' n'y apparaît jamais : la paie suit un circuit dédié
 * (PaieLigne/PaiePaiement → PaieComptabilisationService), pas PaiementFiche.
 *
 * Déclencheur d'engagement volontairement à la VALIDATION de la fiche, pas à
 * chaque CommissionPart générée : avant validation les montants peuvent
 * encore bouger (ajustements, dépenses véhicule imputées) — comptabiliser à
 * chaque commande produirait des contrepassations en cascade à chaque
 * recalcul. Le rattachement à la bonne période comptable en cas de retard de
 * validation est couvert par RegularisationClotureService, pas ici.
 */
class FicheComptabilisationService
{
    // 'site' et 'prestataire' (commission consultant) ajoutés le 2026-08-22 :
    // PeriodeCalculatorService::calculerSites()/calculerConsultants() génèrent
    // bien des PaiementFiche pour ces deux types (PaiementFiche::getBeneficiaireModel()
    // les résout déjà) — seule cette liste les excluait, laissant leur validation
    // et leur paiement totalement hors comptabilité générale.
    // 'parrain' ajouté le 2026-10-23 (ADR 0035) : sa part est prise sur l'enveloppe Livreur, sa
    // charge va sur son propre compte (622500) pour suivre le coût du parrainage.
    private const TYPES_SUPPORTES = ['proprietaire', 'livreur', 'site', 'prestataire', 'parrain'];

    private const EVENEMENT_VALIDATION = [
        'livreur' => EvenementComptable::FICHE_LIVREUR_VALIDEE,
        'proprietaire' => EvenementComptable::FICHE_PROPRIETAIRE_VALIDEE,
        'site' => EvenementComptable::FICHE_SITE_VALIDEE,
        'prestataire' => EvenementComptable::FICHE_CONSULTANT_VALIDEE,
        'parrain' => EvenementComptable::FICHE_PARRAIN_VALIDEE,
    ];

    private const EVENEMENT_PAIEMENT = [
        'livreur' => EvenementComptable::PAIEMENT_LIVREUR,
        'proprietaire' => EvenementComptable::PAIEMENT_PROPRIETAIRE,
        'site' => EvenementComptable::PAIEMENT_SITE,
        'prestataire' => EvenementComptable::PAIEMENT_CONSULTANT,
        'parrain' => EvenementComptable::PAIEMENT_PARRAIN,
    ];

    public function __construct(
        private readonly EcritureComptableService $ecritures,
    ) {}

    public function comptabiliserFicheValidee(PaiementFiche $fiche): ?PieceComptable
    {
        if (! in_array($fiche->beneficiaire_type, self::TYPES_SUPPORTES, true)) {
            return null;
        }

        $beneficiaire = $fiche->getBeneficiaireModel();
        if (! $beneficiaire) {
            return null;
        }

        $futRegularisee = $this->reprendreRegularisationSiExistante($fiche);

        $evenement = self::EVENEMENT_VALIDATION[$fiche->beneficiaire_type];

        // Déductions réellement appliquées = brut − net. Quand les déductions dépassent le brut,
        // la fiche ne doit rien (net 0) et l'excédent est reporté sur la fiche suivante (ADR 0010,
        // ADR 0079 STK-066) : il reste au débit de l'avance jusqu'à la fiche qui l'impute (ligne
        // REPORT). Créditer l'avance du total des déductions déséquilibrait la pièce, refusée.
        // Quand des retours de pièces l'emportent sur les déductions (ADR 0079, STK-065), le net
        // dépasse le brut : l'avance est débitée de la différence au lieu d'être créditée.
        $brut = (float) $fiche->montant_brut;
        $net = (float) $fiche->montant_net;
        $deductionsAppliquees = round($brut - $net, 2);
        if ($brut <= 0.009 && $net <= 0.009) {
            return null;
        }

        $lignes = [];
        if ($brut > 0.009) {
            $lignes[] = [
                'role' => 'charge_commission',
                'sens' => 'debit',
                'montant' => $brut,
            ];
        }

        if ($net > 0.009) {
            $lignes[] = [
                'role' => 'dette_tiers',
                'sens' => 'credit',
                'montant' => $net,
                'tiers_type' => $fiche->beneficiaire_type,
                'tiers_model' => $beneficiaire,
            ];
        }

        if (abs($deductionsAppliquees) > 0.009) {
            $lignes[] = [
                'role' => 'avance_tiers_'.$fiche->beneficiaire_type,
                'sens' => $deductionsAppliquees > 0 ? 'credit' : 'debit',
                'montant' => abs($deductionsAppliquees),
                'tiers_type' => $fiche->beneficiaire_type,
                'tiers_model' => $beneficiaire,
            ];
        }

        // Cas normal : la fiche est validée avant que sa période comptable ne soit
        // clôturée → on rattache l'écriture à la date de fin de la période métier
        // (bon mois, cf. rattachement à l'exercice). Cas retard : une régularisation
        // de clôture existait déjà (période comptable désormais clôturée) → on ne
        // peut plus/ne doit plus reposter dans cette période fermée, l'écriture
        // définitive part sur la date réelle de validation (aujourd'hui). "Aujourd'hui"
        // peut très bien retomber dans la même période comptable déjà clôturée (ex:
        // clôture d'août le 20, validation réelle le 25 — toujours "en août") : on
        // autorise donc explicitement le verrou à sauter UNIQUEMENT dans ce cas précis
        // (reprise d'une régularisation déjà comptabilisée), jamais pour un événement
        // ordinaire.
        $dateComptable = $futRegularisee ? now() : Carbon::parse($fiche->periode?->date_fin ?? now());

        return $this->ecritures->comptabiliser(
            evenement: $evenement,
            source: $fiche,
            organizationId: $fiche->organization_id,
            dateComptable: $dateComptable,
            libelle: "Fiche {$fiche->reference} — {$fiche->beneficiaire_nom}",
            lignes: $lignes,
            siteId: $fiche->site_id,
            ignorerVerrouPeriode: $futRegularisee,
        );
    }

    public function comptabiliserPaiementFiche(PaiementFichePaiement $paiement): ?PieceComptable
    {
        $fiche = $paiement->fiche;
        if (! $fiche || ! in_array($fiche->beneficiaire_type, self::TYPES_SUPPORTES, true)) {
            return null;
        }

        $beneficiaire = $fiche->getBeneficiaireModel();
        if (! $beneficiaire) {
            return null;
        }

        $evenement = self::evenementPaiementPour($fiche->beneficiaire_type);

        // Depuis l'ADR 0009, la sortie vise le compte du support réellement débité (caisse dédiée
        // du payeur, wallet, banque) : son solde baisse. Un paiement antérieur, sans support,
        // garde la résolution par compta_mappings — jamais reclassé.
        $support = $paiement->compteTresorerie;
        $ligneTresorerie = $support
            ? [
                'compte_comptable_id' => $support->compte_comptable_id,
                'journal_role' => 'tresorerie',
                'moyen_paiement' => $paiement->mode_paiement,
                'sens' => 'credit',
                'montant' => (float) $paiement->montant,
                'libelle' => "Paiement fiche {$fiche->reference} — {$support->libelle}",
            ]
            : [
                'role' => 'tresorerie',
                'sens' => 'credit',
                'montant' => (float) $paiement->montant,
                // "mobile_money:orange" si un wallet précis est renseigné, sinon
                // "mobile_money" tout court — CompteMappingResolver sait retomber du
                // premier vers le second si aucun mapping dédié n'est configuré.
                'moyen_paiement' => $paiement->moyen_paiement_detail
                    ? $paiement->mode_paiement.':'.$paiement->moyen_paiement_detail
                    : $paiement->mode_paiement,
            ];

        $lignes = [
            [
                'role' => 'dette_tiers',
                'sens' => 'debit',
                'montant' => (float) $paiement->montant,
                'tiers_type' => $fiche->beneficiaire_type,
                'tiers_model' => $beneficiaire,
            ],
            $ligneTresorerie,
        ];

        return $this->ecritures->comptabiliser(
            evenement: $evenement,
            source: $paiement,
            organizationId: $paiement->organization_id,
            dateComptable: Carbon::parse($paiement->date_paiement ?? now()),
            libelle: "Paiement fiche {$fiche->reference} — {$fiche->beneficiaire_nom}",
            lignes: $lignes,
            siteId: $paiement->site_id,
            createdBy: $paiement->created_by,
        );
    }

    /** Fiche dont la validation a déjà été comptabilisée : la changer d'agence produira deux pièces. */
    public function estConstatee(PaiementFiche $fiche): bool
    {
        $evenement = self::EVENEMENT_VALIDATION[$fiche->beneficiaire_type] ?? null;

        return $evenement !== null && $this->ecritures->pieceExistantePour($fiche->organization_id, $fiche, $evenement) !== null;
    }

    /**
     * Fiche de commission déjà constatée qui change d'agence payeuse (véhicule réaffecté, ADR 0020 ;
     * politique de paiement modifiée, ADR 0061) : déplace le reste
     * dû et la charge correspondante de l'agence d'origine vers la nouvelle, pour que la dette soit
     * soldée là où elle est payée. Sans effet si la fiche n'a jamais été constatée (pas de pièce de
     * validation) ou s'il ne reste rien à payer.
     *
     * @return array{0: PieceComptable, 1: PieceComptable}|null
     */
    public function comptabiliserReaffectation(PaiementFicheReaffectation $reaffectation): ?array
    {
        $fiche = $reaffectation->fiche;
        $type = $fiche?->beneficiaire_type;
        if (! in_array($type, AgencePayeuseCommissionService::TYPES, true) || (float) $reaffectation->montant <= 0.009) {
            return null;
        }

        if (! $this->ecritures->pieceExistantePour($fiche->organization_id, $fiche, self::EVENEMENT_VALIDATION[$type])) {
            return null;
        }

        $beneficiaire = $fiche->getBeneficiaireModel();
        if (! $beneficiaire) {
            return null;
        }

        $montant = (float) $reaffectation->montant;
        $dette = fn (string $sens) => [
            'role' => "dette_tiers_{$type}",
            'sens' => $sens,
            'montant' => $montant,
            'tiers_type' => $type,
            'tiers_model' => $beneficiaire,
        ];
        $charge = fn (string $sens) => ['role' => "charge_commission_{$type}", 'sens' => $sens, 'montant' => $montant];
        $libelle = "Fiche {$fiche->reference} — {$fiche->beneficiaire_nom} : changement d'agence";

        return [
            $this->ecritures->comptabiliser(
                evenement: EvenementComptable::FICHE_REAFFECTEE_SORTIE,
                source: $reaffectation,
                organizationId: $reaffectation->organization_id,
                dateComptable: Carbon::parse($reaffectation->created_at ?? now()),
                libelle: $libelle,
                lignes: [$dette('debit'), $charge('credit')],
                siteId: $reaffectation->site_origine_id,
            ),
            $this->ecritures->comptabiliser(
                evenement: EvenementComptable::FICHE_REAFFECTEE_ENTREE,
                source: $reaffectation,
                organizationId: $reaffectation->organization_id,
                dateComptable: Carbon::parse($reaffectation->created_at ?? now()),
                libelle: $libelle,
                lignes: [$charge('debit'), $dette('credit')],
                siteId: $reaffectation->site_destination_id,
            ),
        ];
    }

    /**
     * Exposé publiquement pour PaiementFichePaiement::deleted() : retrouver
     * quel événement a produit la pièce à contrepasser quand un paiement est
     * supprimé, sans dupliquer cette table de correspondance.
     */
    public static function evenementPaiementPour(string $beneficiaireType): ?EvenementComptable
    {
        return self::EVENEMENT_PAIEMENT[$beneficiaireType] ?? null;
    }

    private function reprendreRegularisationSiExistante(PaiementFiche $fiche): bool
    {
        $regularisation = PieceComptable::query()
            ->where('organization_id', $fiche->organization_id)
            ->where('source_type', $fiche->getMorphClass())
            ->where('source_id', $fiche->getKey())
            ->where('type_evenement', EvenementComptable::REGULARISATION_CLOTURE_FICHE->value)
            ->where('statut', StatutPieceComptable::VALIDEE->value)
            ->first();

        if (! $regularisation) {
            return false;
        }

        $this->ecritures->contrepasser($regularisation, 'Reprise — fiche validée définitivement');

        return true;
    }
}
