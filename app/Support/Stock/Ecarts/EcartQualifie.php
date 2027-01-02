<?php

namespace App\Support\Stock\Ecarts;

/** Résultat d'une qualification valide : ce que le journal enregistre (ADR 0081). */
final readonly class EcartQualifie
{
    /** @param list<PartEcart> $parts parts qualifiées, parts automatiques comprises */
    public function __construct(
        public EtapeEcart $etape,
        public int $reference,
        public int $saisie,
        public int $ecart,
        public SensEcart $sens,
        public array $parts,
        public int $excedent = 0,
    ) {}

    /** Quantité de l'écart et de l'excédent traitée en perte. */
    public function quantitePerte(): int
    {
        return $this->quantiteTraitee(TraitementEcart::PERTE);
    }

    public function quantiteTraitee(TraitementEcart $traitement): int
    {
        return array_sum(array_map(
            fn (PartEcart $part) => $part->traitement === $traitement ? $part->quantite : 0,
            $this->parts,
        ));
    }

    /** Résumé lisible des motifs, pour les colonnes d'écart existantes des lignes (JOURNAL-005). */
    public function resume(): ?string
    {
        if ($this->parts === []) {
            return null;
        }

        return implode(' ; ', array_map(
            fn (PartEcart $part) => $part->motif->label().' '.$part->quantite
                .($part->commentaire !== null ? ' ('.$part->commentaire.')' : ''),
            $this->parts,
        ));
    }
}
