<?php

namespace App\Support\Stock\Sorties;

use App\Models\RegleValidationRole;
use App\Models\Site;
use App\Support\Permissions\RoleVisibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Paramètres → Sorties de stock (ADR 0079, 20/12/2026) : par rôle, la règle de validation du
 * domaine `sorties_stock` (agences couvertes et plafond), dans la table des règles des achats.
 * La permission `sorties-stock.valider` se coche dans l'écran Rôles et reste exigée : sans elle,
 * la règle n'a aucun effet ; sans règle, le rôle ne valide rien, super administrateur compris.
 */
final class ReglesValidationSorties
{
    public const PERMISSION = 'sorties-stock.valider';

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

                return [
                    'role_name' => $role->name,
                    'role_label' => $role->label ?: $role->name,
                    'a_permission' => $role->permissions->contains('name', self::PERMISSION),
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
     * plafond ni « sans limite » ne valide rien, comme aux achats.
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
            if ($regle['valide'] && $regle['perimetre'] === 'agences_selectionnees' && empty($regle['sites'])) {
                throw ValidationException::withMessages(["regles.{$i}.sites" => 'Choisissez au moins une agence.']);
            }
        }

        DB::transaction(function () use ($organizationId, $donnees) {
            foreach ($donnees['regles'] as $regle) {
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
        });
    }
}
