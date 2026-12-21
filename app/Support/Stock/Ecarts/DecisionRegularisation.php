<?php

namespace App\Support\Stock\Ecarts;

/**
 * Décision prise sur une part « À régulariser » d'un transfert (ADR 0081, REGUL-003, REGUL-005,
 * REGUL-009). Les quatre décisions de la fiche du transfert, le retour au site source après la
 * réception (D18) et la compensation, qui annule une décision sans jamais la modifier.
 */
enum DecisionRegularisation: string
{
    /** Excédent venu du site source : sortie au site source + entrée à destination. */
    case PROVENANCE_SOURCE_CONFIRMEE = 'provenance_source_confirmee';

    /** Excédent d'origine inconnue : entrée à destination seulement (permission distincte). */
    case PROVENANCE_INCONNUE = 'provenance_inconnue';

    /** Erreur de chargement : la marchandise n'est jamais partie, entrée au site source. */
    case RETROUVE_SITE_SOURCE = 'retrouve_site_source';

    /** Aucun mouvement, commentaire obligatoire. */
    case CLASSEE_SANS_SUITE = 'classee_sans_suite';

    /** Retour au site source après la réception : entrée au site source par la ligne de retour. */
    case RETOUR_SITE_SOURCE = 'retour_site_source';

    /**
     * Surplus renvoyé au site source : aucun mouvement, le système ne l'en a jamais sorti. La part
     * reste « Retour en cours » jusqu'à la confirmation de son arrivée (révision du 20/12/2026).
     */
    case RETOUR_SURPLUS = 'retour_surplus';

    /** Annulation d'une décision (REGUL-005) : contre-mouvements, la part redevient en attente. */
    case COMPENSATION = 'compensation';

    public const PERMISSION_REGULARISER = 'logistique.regulariser_ecarts';

    public const PERMISSION_SANS_PROVENANCE = 'logistique.regulariser_ecarts_sans_provenance';

    public const PERMISSION_ANNULER = 'logistique.annuler_regularisation';

    public function label(): string
    {
        return match ($this) {
            self::PROVENANCE_SOURCE_CONFIRMEE => 'Provenance du site source confirmée',
            self::PROVENANCE_INCONNUE => 'Provenance inconnue',
            self::RETROUVE_SITE_SOURCE => 'Retrouvé au site source',
            self::CLASSEE_SANS_SUITE => 'Classé sans suite',
            self::RETOUR_SITE_SOURCE => 'Retour au site source',
            self::RETOUR_SURPLUS => 'Surplus retourné au site source',
            self::COMPENSATION => 'Compensation',
        };
    }

    /** Décisions prises depuis la fiche du transfert (REGUL-003). */
    public static function deFiche(): array
    {
        return [self::PROVENANCE_SOURCE_CONFIRMEE, self::PROVENANCE_INCONNUE, self::RETROUVE_SITE_SOURCE, self::RETOUR_SURPLUS, self::CLASSEE_SANS_SUITE];
    }

    public function estDeFiche(): bool
    {
        return in_array($this, self::deFiche(), true);
    }

    /**
     * La décision s'applique-t-elle à cette part (REGUL-003) ? Un surplus (excédent), quel que soit
     * son motif, n'a que les décisions de l'excédent : il n'a jamais quitté le site source pour le
     * système, un retour qui l'y ferait entrer le compterait deux fois.
     */
    public function applicableA(MotifEcart $motif, bool $excedent = false): bool
    {
        $excedent = $excedent || $motif === MotifEcart::EXCEDENT_CONSTATE;

        return match ($this) {
            self::PROVENANCE_SOURCE_CONFIRMEE, self::PROVENANCE_INCONNUE, self::RETOUR_SURPLUS => $excedent,
            self::RETROUVE_SITE_SOURCE => ! $excedent && $motif === MotifEcart::ERREUR_CHARGEMENT,
            self::CLASSEE_SANS_SUITE => true,
            self::RETOUR_SITE_SOURCE => ! $excedent && in_array($motif, self::motifsRetournables(), true),
            self::COMPENSATION => false,
        };
    }

    /** Permission exigée pour prendre la décision, sans permission implicite (ADR 0081, section 9). */
    public function permission(): ?string
    {
        return match ($this) {
            self::PROVENANCE_SOURCE_CONFIRMEE, self::RETROUVE_SITE_SOURCE, self::RETOUR_SURPLUS, self::CLASSEE_SANS_SUITE => self::PERMISSION_REGULARISER,
            self::PROVENANCE_INCONNUE => self::PERMISSION_SANS_PROVENANCE,
            self::COMPENSATION => self::PERMISSION_ANNULER,
            // Le retour a sa propre permission (logistique.enregistrer_retour).
            self::RETOUR_SITE_SOURCE => null,
        };
    }

    public function commentaireObligatoire(): bool
    {
        return in_array($this, [self::PROVENANCE_INCONNUE, self::CLASSEE_SANS_SUITE, self::COMPENSATION], true);
    }

    /**
     * Mouvements que la décision crée : [site => sens], « source » ou « destination » du transfert.
     * Une décision qui en crée bloque l'invalidation de la réception tant qu'elle n'est pas
     * compensée (REGUL-006).
     *
     * @return array<'source'|'destination', 'entree'|'sortie'>
     */
    public function mouvements(): array
    {
        return match ($this) {
            self::PROVENANCE_SOURCE_CONFIRMEE => ['source' => 'sortie', 'destination' => 'entree'],
            self::PROVENANCE_INCONNUE => ['destination' => 'entree'],
            self::RETROUVE_SITE_SOURCE, self::RETOUR_SITE_SOURCE => ['source' => 'entree'],
            self::CLASSEE_SANS_SUITE, self::RETOUR_SURPLUS, self::COMPENSATION => [],
        };
    }

    public function creeMouvement(): bool
    {
        return $this->mouvements() !== [];
    }

    /** Décisions qui créent un mouvement : celles que REGUL-006 oppose à l'invalidation. */
    public static function avecMouvement(): array
    {
        return array_values(array_filter(self::cases(), fn (self $d) => $d->creeMouvement()));
    }

    /** Motifs dont une part peut revenir au site source après la réception (D18). */
    public static function motifsRetournables(): array
    {
        return [MotifEcart::RAMENE_SITE_SOURCE, MotifEcart::ERREUR_CHARGEMENT];
    }
}
