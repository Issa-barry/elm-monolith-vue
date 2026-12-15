<?php

namespace App\Support\Depenses;

use App\Models\DepenseType;
use App\Models\Organization;
use Closure;
use Illuminate\Support\Str;

/**
 * Règles d'identification des types de dépense (docs/depenses-concernes.md, ADR 0076), partagées par
 * la création, la modification, l'import et la migration de reprise :
 *
 * - **libellé unique** par organisation, tous concernés confondus, sans tenir compte des majuscules,
 *   des accents ni des espaces en trop. Un type désactivé garde son libellé ; un type supprimé le
 *   libère (sa colonne `libelle_normalise` passe à NULL) ;
 * - **référence** : entier attribué automatiquement, de 1 à n par organisation, jamais réutilisé
 *   (les types supprimés gardent la leur) ;
 * - **code** technique : dérivé du libellé, jamais réutilisé ni modifié après la création, d'où un
 *   suffixe `_2`, `_3`… lorsqu'un type supprimé ou un libellé voisin (« Carburant-véhicule » et
 *   « Carburant véhicule ») porte déjà le même.
 */
final class RegistreTypesDepense
{
    public static function normaliserLibelle(string $libelle): string
    {
        $espacesReduits = preg_replace('/[\s\p{Z}]+/u', ' ', trim($libelle)) ?? $libelle;

        return mb_strtolower(trim(Str::ascii($espacesReduits)), 'UTF-8');
    }

    public static function typeDuMemeLibelle(string $organizationId, string $libelle, ?string $exclureId = null): ?DepenseType
    {
        return DepenseType::query()
            ->where('organization_id', $organizationId)
            ->where('libelle_normalise', self::normaliserLibelle($libelle))
            ->when($exclureId, fn ($q) => $q->whereKeyNot($exclureId))
            ->first();
    }

    public static function messageDoublon(DepenseType $existant): string
    {
        $message = "Le type de dépense « {$existant->libelle} » existe déjà (réf. {$existant->reference}, {$existant->categorie->label()}).";

        return $existant->is_active
            ? $message
            : $message.' Il est désactivé : réactivez-le plutôt que de créer un doublon.';
    }

    public static function regleLibelleUnique(string $organizationId, ?string $exclureId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($organizationId, $exclureId): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            $existant = self::typeDuMemeLibelle($organizationId, $value, $exclureId);
            if ($existant) {
                $fail(self::messageDoublon($existant));
            }
        };
    }

    public static function genererCode(string $libelle, string $organizationId): string
    {
        $base = Str::slug($libelle, '_');
        $code = $base;
        $suffixe = 2;

        while (DepenseType::withTrashed()->where('organization_id', $organizationId)->where('code', $code)->exists()) {
            $code = $base.'_'.$suffixe++;
        }

        return $code;
    }

    /**
     * Sérialise les créations d'une organisation (référence et code calculés d'après l'existant).
     * À appeler dans une transaction, avant toute création.
     */
    public static function verrouiller(string $organizationId): void
    {
        Organization::query()->whereKey($organizationId)->lockForUpdate()->value('id');
    }

    public static function prochaineReference(string $organizationId): int
    {
        return (int) DepenseType::withTrashed()->where('organization_id', $organizationId)->max('reference') + 1;
    }
}
