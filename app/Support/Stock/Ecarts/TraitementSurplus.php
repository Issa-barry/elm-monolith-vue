<?php

namespace App\Support\Stock\Ecarts;

use LogicException;

/**
 * Traitement d'un surplus de réception choisi par le réceptionnaire (ADR 0081, révision du
 * 20/12/2026), selon l'étape :
 *
 * - réception d'un transfert : conserver, retourner ou classer. Ce n'est qu'une proposition : la
 *   décision correspondante n'est prise qu'à l'accord de la réception, par un utilisateur qui en a
 *   la permission (REGUL-002, REGUL-008) ;
 * - réception d'une vente : accepté (facturé, commissionné, sorti du stock, comme avant) ou refusé
 *   par le client (ni facturé ni sorti du stock, retour au site à confirmer).
 */
enum TraitementSurplus: string
{
    case CONSERVER = 'conserver';
    case RETOURNER = 'retourner';
    case CLASSER = 'classer';
    case ACCEPTER = 'accepter';
    case REFUSER = 'refuser';

    public function label(): string
    {
        return match ($this) {
            self::CONSERVER => 'Conserver à destination',
            self::RETOURNER => 'Retourner au site source',
            self::CLASSER => 'Classer sans suite',
            self::ACCEPTER => 'Accepté par le client',
            self::REFUSER => 'Refusé par le client',
        };
    }

    /** Décision de régularisation correspondante ; un surplus accepté n'en appelle aucune. */
    public function decision(): DecisionRegularisation
    {
        return match ($this) {
            self::CONSERVER => DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE,
            self::RETOURNER, self::REFUSER => DecisionRegularisation::RETOUR_SURPLUS,
            self::CLASSER => DecisionRegularisation::CLASSEE_SANS_SUITE,
            self::ACCEPTER => throw new LogicException('Un surplus accepté par le client n\'appelle aucune régularisation.'),
        };
    }

    public function commentaireObligatoire(): bool
    {
        return $this === self::CLASSER;
    }

    /** @return list<self> */
    public static function pour(EtapeEcart $etape): array
    {
        return match ($etape) {
            EtapeEcart::RECEPTION_TRANSFERT => [self::CONSERVER, self::RETOURNER, self::CLASSER],
            EtapeEcart::RECEPTION_VENTE => [self::ACCEPTER, self::REFUSER],
            default => [],
        };
    }

    /** Choix rappelés dans le message d'un traitement manquant. */
    public static function choix(EtapeEcart $etape): string
    {
        return $etape === EtapeEcart::RECEPTION_VENTE
            ? 'accepté ou refusé par le client'
            : 'conserver à destination, retourner au site source ou classer sans suite';
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(EtapeEcart $etape = EtapeEcart::RECEPTION_TRANSFERT): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::pour($etape));
    }
}
