<?php

namespace App\Support\Stock\Ecarts;

/** Part d'un écart attribuée à un motif. Le traitement est rempli par QualificationEcart. */
final readonly class PartEcart
{
    public function __construct(
        public MotifEcart $motif,
        public int $quantite,
        public ?string $commentaire = null,
        public ?TraitementEcart $traitement = null,
        public bool $inventaireAFaire = false,
    ) {}

    /** Un commentaire vide ou fait d'espaces n'est pas un commentaire (ECLOG-005). */
    public static function commentaire(?string $commentaire): ?string
    {
        $commentaire = trim((string) $commentaire);

        return $commentaire === '' ? null : $commentaire;
    }
}
