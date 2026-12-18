<?php

namespace App\Support\Stock\Valorisation;

use App\Enums\NatureValorisation;
use App\Models\MouvementStock;

/**
 * Ce que l'appelant de MouvementStockService::appliquer() sait de la valeur de son mouvement
 * (ADR 0079, STK-022). Sans contexte, un mouvement est « standard » : valorisé au CUMP du moment.
 *
 * `deltaTransit` est la variation de la quantité en transit de l'organisation causée par le
 * mouvement : un départ de transfert met la quantité sortie en transit (+), une réception la retire
 * du transit (−). La quantité valorisée varie de (variation des sites + variation du transit) :
 * un départ ne la change pas, une réception incomplète la diminue de la perte.
 *
 * Le contexte n'a d'effet que sur une variante dont la valorisation est ouverte.
 */
final class ContexteValorisation
{
    /**
     * @param  array{source_type: string, source_id: string, site_id: string}|null  $origine  Sortie dont la marchandise revient (retour)
     */
    private function __construct(
        public readonly NatureValorisation $nature,
        public readonly int $deltaTransit = 0,
        public readonly ?string $cout = null,
        public readonly ?array $origine = null,
        public readonly ?MouvementStock $mouvementAnnule = null,
        public readonly bool $calculerDepuisEtat = false,
    ) {}

    public static function standard(): self
    {
        return new self(NatureValorisation::STANDARD);
    }

    /** Entrée d'une réception d'achat au coût de la ligne de réception (STK-021). */
    public static function achat(string|int|float $cout): self
    {
        return new self(NatureValorisation::ACHAT, cout: (string) $cout);
    }

    /** Départ ou réception d'un transfert logistique. */
    public static function transfert(int $deltaTransit): self
    {
        return new self(NatureValorisation::TRANSFERT, deltaTransit: $deltaTransit);
    }

    /** Retour d'une marchandise sortie, à la valeur unitaire de la sortie d'origine. */
    public static function retour(string $sourceTypeOrigine, string $sourceIdOrigine, string $siteIdOrigine, int $deltaTransit = 0): self
    {
        return new self(
            NatureValorisation::RETOUR,
            deltaTransit: $deltaTransit,
            origine: ['source_type' => $sourceTypeOrigine, 'source_id' => $sourceIdOrigine, 'site_id' => $siteIdOrigine],
        );
    }

    /** Contre-mouvement : annule exactement l'effet du mouvement d'origine sur la valorisation. */
    public static function annulation(MouvementStock $mouvementAnnule): self
    {
        return new self(NatureValorisation::ANNULATION, mouvementAnnule: $mouvementAnnule);
    }

    /**
     * Contre-mouvement d'une partie d'un mouvement, sans effet sur le transit : la quantité retirée,
     * à la valeur unitaire du mouvement visé. Compensation d'un retour au site source dont l'entrée
     * est partagée entre plusieurs écarts (ADR 0081, REGUL-005) : elle reste en place.
     */
    public static function annulationPartielle(MouvementStock $mouvementVise): self
    {
        return new self(NatureValorisation::ANNULATION, mouvementAnnule: $mouvementVise, calculerDepuisEtat: true);
    }

    /**
     * Contre-mouvement d'une réception de transfert invalidée : la marchandise reçue quitte le site
     * et la quantité de la ligne revient en transit. L'effet est recalculé depuis l'état de la ligne
     * (retours enregistrés depuis la réception compris), à la valeur unitaire du mouvement annulé.
     */
    public static function annulationTransfert(MouvementStock $mouvementAnnule, int $deltaTransit): self
    {
        return new self(
            NatureValorisation::ANNULATION,
            deltaTransit: $deltaTransit,
            mouvementAnnule: $mouvementAnnule,
            calculerDepuisEtat: true,
        );
    }
}
