<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Http\Controllers\Controller;
use App\Models\Employe;
use App\Models\Site;
use App\Services\Rh\EmployeAffectationService;
use App\Support\Rh\PerimetreEmploye;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Transfert explicite de site depuis l'écran RH (distinct de UpdateEmployeController : action
 * ciblée, avec son propre motif "transfert", conserve la fonction actuelle de l'employé inchangée).
 */
class TransfererSiteEmployeController extends Controller
{
    public function __invoke(Request $request, Employe $employe): RedirectResponse
    {
        $this->authorize('update', $employe);
        abort_unless(PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);

        $orgId = auth()->user()->organization_id;

        $data = $request->validate([
            'site_id' => ['required', Rule::exists('sites', 'id')->where('organization_id', $orgId)],
        ], [
            'site_id.required' => 'Le site est obligatoire.',
        ]);

        $site = Site::findOrFail($data['site_id']);

        app(EmployeAffectationService::class)->definir($employe, $site, $employe->fonction, auth()->user(), 'transfert');

        return redirect()->route('employes.edit', $employe)
            ->with('success', "{$employe->nom_complet} a été transféré vers {$site->nom}.");
    }
}
