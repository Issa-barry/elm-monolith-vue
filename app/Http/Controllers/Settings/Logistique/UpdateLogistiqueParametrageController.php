<?php

namespace App\Http\Controllers\Settings\Logistique;

use App\Enums\DeclencheurCommissionLogistique;
use App\Http\Controllers\Controller;
use App\Models\Parametre;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UpdateLogistiqueParametrageController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_if(! auth()->user()->can('parametres.update'), 403);

        $validated = $request->validate([
            'declencheur_commission_logistique' => ['required', Rule::in(array_column(DeclencheurCommissionLogistique::cases(), 'value'))],
            'approbation_reception_logistique_obligatoire' => ['required', 'boolean'],
            // Absent = inchangé : un écran ouvert avant la mise à jour ne le désactive pas.
            'mesures_transfert_exigees' => ['sometimes', 'required', 'boolean'],
        ]);

        $orgId = auth()->user()->organization_id;

        Parametre::setDeclencheurCommissionLogistique(
            $orgId,
            DeclencheurCommissionLogistique::from($validated['declencheur_commission_logistique']),
        );
        Parametre::setApprobationReceptionLogistiqueObligatoire(
            $orgId,
            (bool) $validated['approbation_reception_logistique_obligatoire'],
        );

        if (array_key_exists('mesures_transfert_exigees', $validated)) {
            Parametre::setMesuresTransfertExigees($orgId, (bool) $validated['mesures_transfert_exigees']);
        }

        Parametre::clearCache($orgId);

        return back()->with('success', 'Parametrage logistique mis a jour.');
    }
}
