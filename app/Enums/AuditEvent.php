<?php

namespace App\Enums;

enum AuditEvent: string
{
    case CREATED = 'created';
    case UPDATED = 'updated';
    case VALIDATED = 'validated';
    case CANCELLED = 'cancelled';
    case ENCAISSEMENT_ADDED = 'encaissement_added';
    case ENCAISSEMENT_DELETED = 'encaissement_deleted';
    case DELETED = 'deleted';
    case STOCK_ADJUSTED = 'stock_adjusted';
    case PAID = 'paid';
    case REJECTED = 'rejected';
    case SUBMITTED = 'submitted';
    case EXPORTED = 'exported';
    case PRINTED = 'printed';
    // Consultation d'un document sensible (fiche d'un bon de sortie de stock, 25/12/2026).
    case VIEWED = 'viewed';
    case AUTO_GENERATED = 'auto_generated';
    case AUTO_RECALCULATED = 'auto_recalculated';
    case FRAIS_ADDED = 'frais_added';
    case FRAIS_DELETED = 'frais_deleted';
    case PAYMENT_CANCELLED = 'payment_cancelled';
    case STATUS_CHANGED = 'status_changed';
    case COMMENTED = 'commented';
    case ANOMALIE_DETECTEE = 'anomalie_detectee';
    case ANOMALIE_ECART_DISPARU = 'anomalie_ecart_disparu';
    case ANOMALIE_REAPPARUE = 'anomalie_reapparue';
    // RH : fin d'effet d'une affectation de prime, transmission mensuelle à la Comptabilité (ADR 0039, 0040).
    case ENDED = 'ended';
    case TRANSMITTED = 'transmitted';
    // Rattachement d'un compte à une fiche parrain, consultant ou interlocuteur (ADR 0050).
    case COMPTE_RATTACHE = 'compte_rattache';
    case COMPTE_DETACHE = 'compte_detache';
    // Étapes logistiques d'une vente : quantités saisies, écarts, motifs et montant recalculé (ADR 0081).
    case CHARGEMENT_VALIDE = 'chargement_valide';
    case RECEPTION_VALIDEE = 'reception_validee';
    // Réception d'un retour de livraison à l'agence : répartition de la quantité déclarée (ADR 0082).
    case RETOUR_RECEPTIONNE = 'retour_receptionne';

    public function label(): string
    {
        return match ($this) {
            self::CREATED => 'Créé',
            self::UPDATED => 'Modifié',
            self::VALIDATED => 'Validé',
            self::CANCELLED => 'Annulé',
            self::ENCAISSEMENT_ADDED => 'Encaissement enregistré',
            self::ENCAISSEMENT_DELETED => 'Encaissement supprimé',
            self::DELETED => 'Supprimé',
            self::STOCK_ADJUSTED => 'Stock ajusté',
            self::PAID => 'Paiement enregistré',
            self::REJECTED => 'Rejeté',
            self::SUBMITTED => 'Soumis',
            self::EXPORTED => 'Exporté',
            self::PRINTED => 'Imprimé',
            self::VIEWED => 'Consulté',
            self::AUTO_GENERATED => 'Génération automatique',
            self::AUTO_RECALCULATED => 'Recalcul automatique',
            self::FRAIS_ADDED => 'Dépense ajoutée',
            self::FRAIS_DELETED => 'Dépense supprimée',
            self::PAYMENT_CANCELLED => 'Paiement annulé',
            self::STATUS_CHANGED => 'Changement de statut',
            self::COMMENTED => 'Commentaire',
            self::ANOMALIE_DETECTEE => 'Anomalie détectée',
            self::ANOMALIE_ECART_DISPARU => 'Écart disparu',
            self::ANOMALIE_REAPPARUE => 'Écart réapparu',
            self::ENDED => "Fin d'effet",
            self::TRANSMITTED => 'Transmis',
            self::COMPTE_RATTACHE => 'Compte rattaché',
            self::COMPTE_DETACHE => 'Compte détaché',
            self::CHARGEMENT_VALIDE => 'Chargement validé',
            self::RECEPTION_VALIDEE => 'Réception validée',
            self::RETOUR_RECEPTIONNE => 'Retour réceptionné',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::CREATED => 'blue',
            self::UPDATED => 'amber',
            self::VALIDATED => 'emerald',
            self::CANCELLED => 'red',
            self::ENCAISSEMENT_ADDED => 'violet',
            self::ENCAISSEMENT_DELETED => 'orange',
            self::DELETED => 'red',
            self::STOCK_ADJUSTED => 'teal',
            self::PAID => 'green',
            self::REJECTED => 'red',
            self::SUBMITTED => 'blue',
            self::EXPORTED => 'slate',
            self::PRINTED => 'slate',
            self::VIEWED => 'slate',
            self::AUTO_GENERATED => 'cyan',
            self::AUTO_RECALCULATED => 'cyan',
            self::FRAIS_ADDED => 'orange',
            self::FRAIS_DELETED => 'red',
            self::PAYMENT_CANCELLED => 'red',
            self::STATUS_CHANGED => 'amber',
            self::COMMENTED => 'slate',
            self::ANOMALIE_DETECTEE => 'red',
            self::ANOMALIE_ECART_DISPARU => 'emerald',
            self::ANOMALIE_REAPPARUE => 'orange',
            self::ENDED => 'slate',
            self::TRANSMITTED => 'green',
            self::COMPTE_RATTACHE => 'emerald',
            self::COMPTE_DETACHE => 'slate',
            self::CHARGEMENT_VALIDE => 'blue',
            self::RECEPTION_VALIDEE => 'emerald',
            self::RETOUR_RECEPTIONNE => 'teal',
        };
    }
}
