<?php

namespace App\Support\Stock\Ecarts;

use App\Support\Paiements\OperationPaiement;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Annulation d'une régularisation envoyée par l'écran, avec la clé d'opération de l'ADR 0069 (en-tête
 * Idempotency-Key). Rejouer la même clé avec la même saisie rend l'annulation déjà enregistrée ; la
 * rejouer avec une autre saisie est refusé (ADR 0084, TRL-038).
 */
final class OperationRegularisation
{
    public const MESSAGE_CLE_REUTILISEE = "Cette opération a déjà servi pour une saisie différente : rechargez la page puis recommencez. Rien n'a été enregistré.";

    private function __construct(
        public readonly string $cle,
        public readonly string $empreinte,
    ) {}

    /**
     * Null sans clé : une décision ne s'annule de toute façon qu'une fois.
     *
     * @param  array<string, mixed>  $parametres
     */
    public static function depuisRequete(Request $request, array $parametres): ?self
    {
        $cle = OperationPaiement::cleDeLaRequete($request);

        return $cle === null ? null : new self($cle, OperationPaiement::empreinte($parametres));
    }

    /** @throws ValidationException */
    public function exigerMemeSaisie(?string $empreinteEnregistree): void
    {
        if ($empreinteEnregistree !== $this->empreinte) {
            throw ValidationException::withMessages(['operation' => self::MESSAGE_CLE_REUTILISEE]);
        }
    }
}
