<?php

namespace App\Http\Controllers\Settings\Ventes;

use App\Enums\DeclencheurCommissionVente;
use App\Enums\ModeConfirmationAnnulationExceptionnelle;
use App\Http\Controllers\Controller;
use App\Models\Parametre;
use App\Support\Permissions\RoleVisibility;
use App\Support\Permissions\VenteParametragePermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class UpdateVenteParametrageController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = auth()->user();
        abort_if(! $user->can('parametres.update'), 403);

        VenteParametragePermissions::ensureExist();

        $validated = $request->validate([
            'quantity_edit_role_names' => ['array'],
            'quantity_edit_role_names.*' => ['string', Rule::exists('roles', 'name')],
            'price_edit_role_names' => ['array'],
            'price_edit_role_names.*' => ['string', Rule::exists('roles', 'name')],
            'autoriser_saisie_dessous_qte_max' => ['required', 'boolean'],
            'controle_impayes_actif' => ['required', 'boolean'],
            'seuil_impayes_max' => ['required', 'integer', 'min:0'],
            'declencheur_commission_vente' => ['required', Rule::in(array_column(DeclencheurCommissionVente::cases(), 'value'))],
            'repartition_parrain_obligatoire_du' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'annulation_exceptionnelle_confirmation' => ['sometimes', Rule::enum(ModeConfirmationAnnulationExceptionnelle::class)],
            // Retour de livraison (ADR 0082, RETREC-014) : dérogation à la séparation des tâches.
            'retour_reception_par_declarant' => ['sometimes', 'boolean'],
            // Acompte des précommandes (ADR 0019, D6) : taux saisi librement par l'organisation.
            'precommande_acompte_obligatoire' => ['sometimes', 'boolean'],
            'precommande_acompte_min_pct' => ['required_with:precommande_acompte_obligatoire', 'integer', 'min:0', 'max:100'],
        ], [
            'precommande_acompte_min_pct.max' => "Le taux d'acompte ne peut pas dépasser 100 %.",
            'repartition_parrain_obligatoire_du.date_format' => "La date d'activation doit être une date valide.",
        ]);

        // Acompte obligatoire ⇒ taux strictement positif : un acompte « obligatoire » de 0 % n'exigerait
        // rien. Vérifié avant toute écriture.
        if (($validated['precommande_acompte_obligatoire'] ?? false) && (int) $validated['precommande_acompte_min_pct'] < 1) {
            throw ValidationException::withMessages([
                'precommande_acompte_min_pct' => "Quand l'acompte est obligatoire, son taux doit être supérieur à 0 %.",
            ]);
        }

        $orgId = $user->organization_id;

        // Niveau de confirmation des annulations exceptionnelles : le CHANGER exige en plus
        // `ventes.annuler_exceptionnel` (décision du 24/09/2026) — administrer les paramètres de
        // vente ne permet pas d'abaisser la protection d'une opération qu'on ne peut pas effectuer.
        // Vérifié avant toute écriture : un refus ne laisse aucun autre paramètre à moitié modifié.
        $modeConfirmation = isset($validated['annulation_exceptionnelle_confirmation'])
            ? ModeConfirmationAnnulationExceptionnelle::from($validated['annulation_exceptionnelle_confirmation'])
            : null;
        if ($modeConfirmation !== null && $modeConfirmation !== Parametre::getModeConfirmationAnnulationExceptionnelle($orgId)) {
            abort_unless(
                $user->can('ventes.annuler_exceptionnel'),
                403,
                'Seul un utilisateur autorisé à effectuer les annulations exceptionnelles peut modifier leur niveau de confirmation.',
            );
        }

        // Dérogation « le déclarant d'un retour peut le réceptionner » : la CHANGER exige en plus
        // `ventes.receptionner_retour` (ADR 0082, RETREC-014), vérifié avant toute écriture.
        $receptionParDeclarant = array_key_exists('retour_reception_par_declarant', $validated)
            ? (bool) $validated['retour_reception_par_declarant']
            : null;
        if ($receptionParDeclarant !== null && $receptionParDeclarant !== Parametre::isVentesRetourReceptionParDeclarantAutorisee($orgId)) {
            abort_unless(
                $user->can('ventes.receptionner_retour'),
                403,
                'Seul un utilisateur autorisé à réceptionner les retours peut modifier cette règle.',
            );
        }

        $enabledQuantityRoleNames = collect($validated['quantity_edit_role_names'] ?? [])
            ->values()
            ->all();
        $enabledPriceRoleNames = collect($validated['price_edit_role_names'] ?? [])
            ->values()
            ->all();

        // Scopé + restreint à ce qui est réellement modifiable par cet acteur : un rôle
        // système (organization_id null) reste visible dans la liste (cf. EditVenteParametrageController)
        // mais son état de case à cocher ne doit jamais être mutable depuis l'écran de paramétrage
        // d'une organisation — sinon toggle une organisation A modifierait silencieusement le
        // rôle partagé de l'organisation B (cf. audit § fuite cross-tenant en écriture).
        $roles = RoleVisibility::query($orgId)
            ->whereNotIn('name', ['super_admin'])
            ->get()
            ->filter(fn (Role $role) => RoleVisibility::isWritableBy($role, $orgId, $user->isSuperAdmin()));

        foreach ($roles as $role) {
            if (in_array($role->name, $enabledQuantityRoleNames, true)) {
                $role->givePermissionTo(VenteParametragePermissions::QUANTITY_UPDATE_PERMISSION);
            } else {
                $role->revokePermissionTo(VenteParametragePermissions::QUANTITY_UPDATE_PERMISSION);
            }

            if (in_array($role->name, $enabledPriceRoleNames, true)) {
                $role->givePermissionTo(VenteParametragePermissions::UNIT_PRICE_UPDATE_PERMISSION);
            } else {
                $role->revokePermissionTo(VenteParametragePermissions::UNIT_PRICE_UPDATE_PERMISSION);
            }
        }

        Parametre::setVentesAutorisationSaisieDessousQteMax($orgId, (bool) $validated['autoriser_saisie_dessous_qte_max']);

        Parametre::setVentesControleImpayes(
            $orgId,
            (bool) $validated['controle_impayes_actif'],
            (int) $validated['seuil_impayes_max'],
        );

        Parametre::setDeclencheurCommissionVente(
            $orgId,
            DeclencheurCommissionVente::from($validated['declencheur_commission_vente']),
        );

        if ($modeConfirmation !== null) {
            Parametre::setModeConfirmationAnnulationExceptionnelle($orgId, $modeConfirmation);
        }

        if ($receptionParDeclarant !== null) {
            Parametre::setVentesRetourReceptionParDeclarant($orgId, $receptionParDeclarant);
        }

        if (array_key_exists('repartition_parrain_obligatoire_du', $validated)) {
            Parametre::setRepartitionParrainObligatoireDu($orgId, $validated['repartition_parrain_obligatoire_du']);
        }

        if (array_key_exists('precommande_acompte_obligatoire', $validated)) {
            Parametre::setPrecommandeAcompte(
                $orgId,
                (bool) $validated['precommande_acompte_obligatoire'],
                (int) $validated['precommande_acompte_min_pct'],
            );
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Parametre::clearCache($orgId);

        return back()->with('success', 'Parametrage ventes mis a jour.');
    }
}
