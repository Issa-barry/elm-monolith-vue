<?php

namespace App\Enums;

/**
 * Motif obligatoire d'un changement de destination de transfert (ADR 0077, amendement du
 * 08/12/2026, cf. ChangementDestinationTransfertService). « Autre » exige un commentaire ; pour les
 * autres motifs, le commentaire est facultatif.
 */
enum MotifChangementDestination: string
{
    case ERREUR_DESTINATION_INITIALE = 'erreur_destination_initiale';
    case DEMANDE_SITE_DESTINATAIRE = 'demande_site_destinataire';
    case DEMANDE_DIRECTION = 'demande_direction';
    case AUTRE = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::ERREUR_DESTINATION_INITIALE => 'Erreur de destination initiale',
            self::DEMANDE_SITE_DESTINATAIRE => 'Demande du site destinataire',
            self::DEMANDE_DIRECTION => 'Demande de la direction',
            self::AUTRE => 'Autre',
        };
    }

    public function exigeCommentaire(): bool
    {
        return $this === self::AUTRE;
    }

    /** @return array<array{value:string,label:string}> */
    public static function options(): array
    {
        return array_map(
            fn (self $case) => ['value' => $case->value, 'label' => $case->label()],
            self::cases()
        );
    }
}
