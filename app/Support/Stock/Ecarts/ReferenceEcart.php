<?php

namespace App\Support\Stock\Ecarts;

use App\Models\CommandeVenteLigne;
use App\Models\TransfertLigne;

/**
 * Quantité de référence, plafond et part non préparée de chaque étape (ADR 0081, D3, D5). Seul
 * endroit où ces bornes sont lues sur les lignes : les services d'étape ne les recalculent pas.
 */
final readonly class ReferenceEcart
{
    public function __construct(
        public int $reference,
        public ?int $plafond,
        public int $nonPrepare = 0,
    ) {}

    /**
     * Référence = demandée (D5). Précommande préparée : plafond = préparée (R15, ADR 0019) et la part
     * demandée − préparée est « Non préparé (précommande) » (ECLOG-006).
     */
    public static function chargementVente(CommandeVenteLigne $ligne, bool $precommande): self
    {
        $demandee = (int) $ligne->quantite_demandee;
        $preparee = $precommande ? $ligne->quantite_preparee : null;

        return $preparee === null
            ? new self($demandee, null)
            : new self($demandee, (int) $preparee, max(0, $demandee - (int) $preparee));
    }

    /** Référence = demandée ; null sans quantité demandée : aucun écart ne peut être calculé. */
    public static function chargementTransfert(TransfertLigne $ligne): ?self
    {
        return $ligne->quantite_demandee === null ? null : new self((int) $ligne->quantite_demandee, null);
    }

    /** Référence et plafond = chargé − revenu au site source (ADR 0029, D3). */
    public static function receptionTransfert(TransfertLigne $ligne): self
    {
        $attendue = max(0, (int) $ligne->quantite_chargee - (int) $ligne->quantite_retournee);

        return new self($attendue, $attendue);
    }

    /**
     * Référence = chargé, net d'un éventuel retour ; aucun plafond (D2 révisée le 17/12/2026) : le
     * client peut accepter plus que le chargé déclaré, le surplus est facturé et sort du stock à la
     * réception. Même repli sur la quantité demandée que le service de vente.
     */
    public static function receptionVente(CommandeVenteLigne $ligne): self
    {
        $chargee = $ligne->quantite_chargee ?? (int) $ligne->quantite_demandee;

        return new self(max(0, (int) $chargee - (int) $ligne->quantite_retournee), null);
    }
}
