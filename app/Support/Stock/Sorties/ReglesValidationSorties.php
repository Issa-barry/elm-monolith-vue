<?php

namespace App\Support\Stock\Sorties;

use App\Models\RegleValidationRole;
use App\Models\Site;
use App\Support\Permissions\RoleAccess;
use App\Support\Permissions\RoleVisibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Paramètres → Sorties de stock (ADR 0079, 20/12/2026) : par rôle, la règle de validation du
 * domaine `sorties_stock` (agences couvertes et plafond), dans la table des règles des achats.
 * La permission `sorties-stock.valider` se coche dans l'écran Rôles et reste exigée : sans elle,
 * la règle n'a aucun effet ; sans règle, le rôle ne valide rien.
 *
 * Rôle protégé (super administrateur, décision du 25/12/2026) : sa règle est fixe (toutes les
 * agences, sans limite). L'écran l'affiche verrouillée, le serveur refuse toute autre valeur et la
 * rétablit à chaque enregistrement (RegleValidationRole::garantirRegleProtegeeSortiesStock).
 */
final class ReglesValidationSorties
{
    public const PERMISSION = 'sorties-stock.valider';

    public const MESSAGE_REGLE_FIXE = 'La règle du super administrateur est fixe : il valide toutes les sorties, dans toutes les agences, sans limite de montant.';

    /** @return list<array<string, mixed>> */
    public static function parRole(string $organizationId): array
    {
        $regles = RegleValidationRole::where('organization_id', $organizationId)
            ->where('domaine', RegleValidationRole::DOMAINE_SORTIES_STOCK)
            ->get()
            ->keyBy('role_name');

        return RoleVisibility::query($organizationId)->with('permissions')->orderBy('name')->get()
            ->map(function (Role $role) use ($regles) {
                $regle = $regles->get($role->name);
                if (RoleAccess::isProtected($role)) {
                    return [
                        'role_name' => $role->name,
                        'role_label' => $role->label ?: $role->name,
                        'a_permission' => $role->permissions->contains('name', self::PERMISSION),
                        'verrouille' => true,
                        'valide' => true,
                        'perimetre' => 'toutes_agences',
                        'sites' => [],
                        'sans_limite' => true,
                        'plafond' => null,
                    ];
                }

                return [
                    'role_name' => $role->name,
                    'role_label' => $role->label ?: $role->name,
                    'a_permission' => $role->permissions->contains('name', self::PERMISSION),
                    'verrouille' => false,
                    'valide' => $regle !== null,
                    'perimetre' => $regle?->perimetre ?? 'son_agence',
                    'sites' => $regle?->sites ?? [],
                    'sans_limite' => (bool) ($regle?->plafond_illimite ?? false),
                    'plafond' => $regle?->plafond !== null ? (float) $regle->plafond : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Remplace les règles des rôles envoyés. Un rôle décoché perd sa règle ; un rôle coché sans
     * plafond ni « sans limite » ne valide rien, comme aux achats. La règle du rôle protégé n'est
     * jamais modifiée par la saisie : toute autre valeur est refusée, puis elle est rétablie.
     *
     * @param  array<string, mixed>  $saisie
     */
    public static function enregistrer(string $organizationId, array $saisie): void
    {
        $sites = Site::where('organization_id', $organizationId)->pluck('id')->all();
        $roles = RoleVisibility::query($organizationId)->pluck('name')->all();

        $donnees = validator($saisie, [
            'regles' => ['present', 'array'],
            'regles.*.role_name' => ['required', 'string', Rule::in($roles)],
            'regles.*.valide' => ['required', 'boolean'],
            'regles.*.perimetre' => ['required', Rule::in(RegleValidationRole::PERIMETRES)],
            'regles.*.sites' => ['array'],
            'regles.*.sites.*' => ['string', Rule::in($sites)],
            'regles.*.sans_limite' => ['required', 'boolean'],
            'regles.*.plafond' => ['nullable', 'numeric', 'min:0'],
        ], ['regles.*.role_name.in' => 'Rôle inconnu pour cette organisation.'])->validate();

        foreach ($donnees['regles'] as $i => $regle) {
            if (RoleAccess::isProtectedName($regle['role_name'])
                && (! $regle['valide'] || $regle['perimetre'] !== 'toutes_agences' || ! $regle['sans_limite'])) {
                throw ValidationException::withMessages(["regles.{$i}.valide" => self::MESSAGE_REGLE_FIXE]);
            }
            if ($regle['valide'] && $regle['perimetre'] === 'agences_selectionnees' && empty($regle['sites'])) {
                throw ValidationException::withMessages(["regles.{$i}.sites" => 'Choisissez au moins une agence.']);
            }
            // Sans plafond ni « Sans limite », la règle ne permettrait de valider aucune sortie.
            if ($regle['valide'] && ! $regle['sans_limite'] && ($regle['plafond'] ?? null) === null) {
                throw ValidationException::withMessages(["regles.{$i}.plafond" => 'Saisissez un plafond ou cochez « Sans limite ».']);
            }
        }

        DB::transaction(function () use ($organizationId, $donnees) {
            foreach ($donnees['regles'] as $regle) {
                if (RoleAccess::isProtectedName($regle['role_name'])) {
                    continue;
                }
                $cle = ['organization_id' => $organizationId, 'domaine' => RegleValidationRole::DOMAINE_SORTIES_STOCK, 'role_name' => $regle['role_name']];
                if (! $regle['valide']) {
                    RegleValidationRole::where($cle)->delete();

                    continue;
                }
                RegleValidationRole::updateOrCreate($cle, [
                    'perimetre' => $regle['perimetre'],
                    'sites' => $regle['perimetre'] === 'agences_selectionnees' ? array_values(array_unique($regle['sites'])) : null,
                    'plafond_illimite' => $regle['sans_limite'],
                    'plafond' => $regle['sans_limite'] ? null : $regle['plafond'],
                ]);
            }
            RegleValidationRole::garantirRegleProtegeeSortiesStock($organizationId);
        });
    }
}
