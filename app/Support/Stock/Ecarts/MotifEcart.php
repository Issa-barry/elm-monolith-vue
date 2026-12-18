<?php

namespace App\Support\Stock\Ecarts;

/**
 * Référentiel des motifs d'écart (ADR 0081, D4). Un motif n'est permis qu'aux étapes et dans les
 * sens prévus par docs/ecarts-logistiques.md ; son traitement en découle. Les motifs automatiques
 * sont créés par le serveur et jamais proposés à l'utilisateur.
 */
enum MotifEcart: string
{
    case CASSE = 'casse';
    case PERTE = 'perte';
    case DETERIORATION = 'deterioration';
    case NON_PREPARE = 'non_prepare';
    case NON_PREPARE_PRECOMMANDE = 'non_prepare_precommande';
    case CAPACITE_VEHICULE = 'capacite_vehicule';
    case STOCK_PHYSIQUE_INSUFFISANT = 'stock_physique_insuffisant';
    case ERREUR_CHARGEMENT = 'erreur_chargement';
    case RAMENE_SITE_SOURCE = 'ramene_site_source';
    case REFUS_CLIENT = 'refus_client';
    case ERREUR_PREPARATION = 'erreur_preparation';
    case AJOUT_DEMANDE = 'ajout_demande';
    case ERREUR_COMPTAGE = 'erreur_comptage';
    case EXCEDENT_CONSTATE = 'excedent_constate';
    case AUTRE = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::CASSE => 'Casse',
            self::PERTE => 'Perte',
            self::DETERIORATION => 'Détérioration',
            self::NON_PREPARE => 'Non préparé',
            self::NON_PREPARE_PRECOMMANDE => 'Non préparé (précommande)',
            self::CAPACITE_VEHICULE => 'Capacité du véhicule',
            self::STOCK_PHYSIQUE_INSUFFISANT => 'Stock physique insuffisant',
            self::ERREUR_CHARGEMENT => 'Erreur de chargement',
            self::RAMENE_SITE_SOURCE => 'Ramené au site source',
            self::REFUS_CLIENT => 'Refus du client',
            self::ERREUR_PREPARATION => 'Erreur de préparation',
            self::AJOUT_DEMANDE => 'Ajout demandé',
            self::ERREUR_COMPTAGE => 'Erreur de comptage',
            self::EXCEDENT_CONSTATE => 'Excédent constaté',
            self::AUTRE => 'Autre',
        };
    }

    /** Créé par le serveur (précommande, excédent déclaré à part), jamais choisi dans la liste. */
    public function estAutomatique(): bool
    {
        return $this === self::NON_PREPARE_PRECOMMANDE || $this === self::EXCEDENT_CONSTATE;
    }

    public function commentaireObligatoire(): bool
    {
        return $this === self::AUTRE;
    }

    /**
     * Sens dans lesquels le motif peut qualifier un écart à cette étape ; l'excédent est hors du
     * calcul du sens. Une erreur de chargement explique aussi un surplus accepté par le client à la
     * réception d'une vente (D2 révisée le 17/12/2026) : plus a été chargé que déclaré.
     */
    public function permisPourSens(SensEcart $sens, EtapeEcart $etape): bool
    {
        return match ($this) {
            self::ERREUR_PREPARATION, self::ERREUR_COMPTAGE, self::AUTRE => $sens !== SensEcart::CONFORME,
            self::AJOUT_DEMANDE => $sens === SensEcart::SURPLUS,
            self::EXCEDENT_CONSTATE => false,
            self::ERREUR_CHARGEMENT => $sens === SensEcart::MANQUANT
                || ($sens === SensEcart::SURPLUS && $etape === EtapeEcart::RECEPTION_VENTE),
            default => $sens === SensEcart::MANQUANT,
        };
    }

    /** Traitement de la part à cette étape ; null quand le motif n'y est pas permis. */
    public function traitement(EtapeEcart $etape): ?TraitementEcart
    {
        $chargement = $etape->estChargement();

        return match ($this) {
            self::CASSE, self::PERTE, self::DETERIORATION => TraitementEcart::PERTE,
            self::NON_PREPARE, self::CAPACITE_VEHICULE, self::STOCK_PHYSIQUE_INSUFFISANT,
            self::ERREUR_PREPARATION, self::AJOUT_DEMANDE => $chargement ? TraitementEcart::DOCUMENTE : null,
            self::NON_PREPARE_PRECOMMANDE => $etape === EtapeEcart::CHARGEMENT_VENTE ? TraitementEcart::DOCUMENTE : null,
            self::ERREUR_CHARGEMENT => match ($etape) {
                EtapeEcart::RECEPTION_TRANSFERT => TraitementEcart::A_REGULARISER,
                EtapeEcart::RECEPTION_VENTE => TraitementEcart::DOCUMENTE,
                default => null,
            },
            self::RAMENE_SITE_SOURCE, self::EXCEDENT_CONSTATE => $etape === EtapeEcart::RECEPTION_TRANSFERT ? TraitementEcart::A_REGULARISER : null,
            self::REFUS_CLIENT => $etape === EtapeEcart::RECEPTION_VENTE ? TraitementEcart::DOCUMENTE : null,
            self::ERREUR_COMPTAGE, self::AUTRE => TraitementEcart::DOCUMENTE,
        };
    }

    /**
     * Le stock du site est probablement faux : la part le signale, sans rien corriger. Un surplus de
     * vente n'en fait pas partie : il sort du stock à la réception.
     */
    public function inventaireAFaire(EtapeEcart $etape, SensEcart $sens): bool
    {
        return ($this === self::STOCK_PHYSIQUE_INSUFFISANT && $etape->estChargement())
            || ($this === self::ERREUR_CHARGEMENT && $etape === EtapeEcart::RECEPTION_VENTE && $sens === SensEcart::MANQUANT);
    }

    /** Motifs proposés à l'utilisateur pour une étape et un sens. */
    public static function proposes(EtapeEcart $etape, SensEcart $sens): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $motif) => ! $motif->estAutomatique()
                && $motif->permisPourSens($sens, $etape)
                && $motif->traitement($etape) !== null,
        ));
    }

    /**
     * Motifs proposés par les écrans pour chaque étape et chaque sens : la liste déroulante suit le
     * sens calculé pendant la saisie. Le serveur revérifie tout à la validation.
     *
     * @return array<string, array{surplus: list<array{value: string, label: string}>, manquant: list<array{value: string, label: string}>}>
     */
    public static function catalogue(): array
    {
        $catalogue = [];
        foreach (EtapeEcart::cases() as $etape) {
            $catalogue[$etape->value] = [
                SensEcart::SURPLUS->value => self::options($etape, SensEcart::SURPLUS),
                SensEcart::MANQUANT->value => self::options($etape, SensEcart::MANQUANT),
            ];
        }

        return $catalogue;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(EtapeEcart $etape, SensEcart $sens): array
    {
        return array_map(
            fn (self $motif) => ['value' => $motif->value, 'label' => $motif->label()],
            self::proposes($etape, $sens),
        );
    }
}
