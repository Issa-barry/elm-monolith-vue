<?php

namespace App\Support\Stock\Sorties;

use App\Support\Paiements\OperationPaiement;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Une opération de sortie de stock envoyée par l'écran (demande, validation, remise, annulation ou
 * retour de pièces), avec la clé d'idempotence de l'ADR 0069 (en-tête Idempotency-Key, même format et
 * même empreinte que les paiements). Rejouer la même clé avec les mêmes paramètres restitue le résultat
 * d'origine (bon, retour, étape ou refus enregistré) ; la rejouer avec d'autres paramètres est refusé.
 */
final class OperationSortieStock
{
    public const MESSAGE_CLE_ABSENTE = "Clé d'opération absente ou invalide : rechargez la page puis recommencez. Rien n'a été enregistré.";

    public const MESSAGE_CLE_REUTILISEE = "Cette opération a déjà servi pour une saisie différente : rechargez la page puis recommencez. Rien n'a été enregistré.";

    private function __construct(
        public readonly string $cle,
        public readonly string $empreinte,
    ) {}

    /**
     * @param  array<string, mixed>  $parametres  tout ce qui définit la demande ou le retour
     *
     * @throws ValidationException
     */
    public static function depuisRequete(Request $request, array $parametres): self
    {
        $cle = OperationPaiement::cleDeLaRequete($request);
        if ($cle === null) {
            throw ValidationException::withMessages(['operation' => self::MESSAGE_CLE_ABSENTE]);
        }

        return new self($cle, OperationPaiement::empreinte($parametres));
    }

    /**
     * Le document déjà créé par cette opération est-il bien celui des mêmes paramètres ?
     *
     * @throws ValidationException
     */
    public function exigerMemeSaisie(?string $empreinteEnregistree): void
    {
        if ($empreinteEnregistree !== $this->empreinte) {
            throw ValidationException::withMessages(['operation' => self::MESSAGE_CLE_REUTILISEE]);
        }
    }
}
