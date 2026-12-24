<?php

namespace App\Support\Stock\Ecarts;

/**
 * Part d'un écart attribuée à un motif. Le traitement est rempli par QualificationEcart. Un surplus
 * de réception de transfert est un excédent, avec le traitement proposé par le réceptionnaire.
 */
final readonly class PartEcart
{
    public function __construct(
        public MotifEcart $motif,
        public int $quantite,
        public ?string $commentaire = null,
        public ?TraitementEcart $traitement = null,
        public bool $inventaireAFaire = false,
        public bool $excedent = false,
        public ?TraitementSurplus $traitementPropose = null,
        public ?string $commentairePropose = null,
    ) {}

    /** Un commentaire vide ou fait d'espaces n'est pas un commentaire. */
    public static function commentaire(?string $commentaire): ?string
    {
        $commentaire = trim((string) $commentaire);

        return $commentaire === '' ? null : $commentaire;
    }
}
