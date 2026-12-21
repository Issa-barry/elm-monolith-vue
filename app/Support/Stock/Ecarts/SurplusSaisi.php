<?php

namespace App\Support\Stock\Ecarts;

/**
 * Surplus saisi dans la quantité reçue d'un transfert (ADR 0081, révision du 20/12/2026) : motif
 * choisi dans la liste des surplus et traitement proposé par le réceptionnaire. Les valeurs sont
 * brutes ; QualificationEcart les contrôle.
 */
final readonly class SurplusSaisi
{
    public function __construct(
        public ?string $motif,
        public ?string $traitement,
        public ?string $commentaireTraitement = null,
    ) {}

    /**
     * Lecture de la saisie d'une ligne : motif `ecarts[0].motif`, traitement `traitement_surplus`,
     * justification `commentaire_surplus`.
     *
     * @param  array<string, mixed>  $donnees
     */
    public static function depuis(array $donnees): self
    {
        $ecarts = $donnees['ecarts'] ?? null;
        $motif = is_array($ecarts) && is_array($ecarts[0] ?? null) ? ($ecarts[0]['motif'] ?? null) : null;

        return new self(
            is_scalar($motif) ? (string) $motif : null,
            is_scalar($donnees['traitement_surplus'] ?? null) ? (string) $donnees['traitement_surplus'] : null,
            is_scalar($donnees['commentaire_surplus'] ?? null) ? (string) $donnees['commentaire_surplus'] : null,
        );
    }
}
