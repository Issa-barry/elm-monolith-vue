<?php

namespace App\Enums;

enum TypeLignePaiement: string
{
    case COMMISSION_VENTE = 'commission_vente';
    case COMMISSION_LOGISTIQUE = 'commission_logistique';
    case SALAIRE = 'salaire';
    case PRIME = 'prime';
    case AVANCE = 'avance';
    case DEPENSE = 'depense';
    case RETENUE = 'retenue';
    case AJUSTEMENT = 'ajustement';
    // Déduction reportée d'une fiche figée (payée) dont le solde était négatif (ADR 0010).
    case REPORT = 'report';
    // Retenue d'un bon de sortie de stock remis vers un véhicule du bénéficiaire (ADR 0079, STK-062).
    case SORTIE_STOCK = 'sortie_stock';
    // Retour d'une pièce déjà retenue sur une fiche figée (ADR 0079, STK-065) : montant positif qui
    // réduit les déductions, jamais le brut.
    case SORTIE_STOCK_RETOUR = 'sortie_stock_retour';

    public function label(): string
    {
        return match ($this) {
            self::REPORT => 'Report de déduction',
            self::COMMISSION_VENTE => 'Commission vente',
            self::COMMISSION_LOGISTIQUE => 'Commission logistique',
            self::SALAIRE => 'Salaire de base',
            self::PRIME => 'Prime',
            self::AVANCE => 'Avance',
            self::DEPENSE => 'Dépense déduite',
            self::RETENUE => 'Retenue',
            self::AJUSTEMENT => 'Ajustement',
            self::SORTIE_STOCK => 'Retenue sortie de stock',
            self::SORTIE_STOCK_RETOUR => 'Retour de sortie de stock',
        };
    }

    public function isDeduction(): bool
    {
        return in_array($this, [self::AVANCE, self::DEPENSE, self::RETENUE, self::REPORT, self::SORTIE_STOCK, self::SORTIE_STOCK_RETOUR], true);
    }

    /**
     * Brut et total des déductions d'un ensemble de lignes (tableaux du calcul ou modèles) : une
     * ligne positive est un gain, une ligne négative une déduction ; un retour de sortie (positif)
     * réduit les déductions, qui peuvent alors devenir négatives (STK-065).
     *
     * @param  iterable<int, array<string, mixed>|object>  $lignes
     * @return array{brut: float, deductions: float}
     */
    public static function totaux(iterable $lignes): array
    {
        $brut = 0.0;
        $deductions = 0.0;
        foreach ($lignes as $ligne) {
            $montant = (float) data_get($ligne, 'montant');
            $type = data_get($ligne, 'type_ligne');
            if (($type instanceof self ? $type : self::tryFrom((string) $type)) === self::SORTIE_STOCK_RETOUR) {
                $deductions -= $montant;
            } elseif ($montant > 0) {
                $brut += $montant;
            } else {
                $deductions -= $montant;
            }
        }

        return ['brut' => round($brut, 2), 'deductions' => round($deductions, 2)];
    }

    public function isGain(): bool
    {
        return in_array($this, [self::COMMISSION_VENTE, self::COMMISSION_LOGISTIQUE, self::SALAIRE, self::PRIME], true);
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function options(): array
    {
        return array_map(
            fn (self $c) => ['value' => $c->value, 'label' => $c->label()],
            self::cases(),
        );
    }
}
