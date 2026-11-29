<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Http\Controllers\Controller;
use App\Models\Employe;
use App\Services\Rh\PdgService;
use App\Services\Rh\SuppressionRhService;
use App\Support\Rh\PerimetreEmploye;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class DestroyEmployeController extends Controller
{
    public function __invoke(Employe $employe): RedirectResponse
    {
        $this->authorize('delete', $employe);
        abort_unless(PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);

        // Sous verrou du salarié (comme la création d'un contrat) : contrôle, retrait de la
        // désignation PDG et suppression ensemble, ou rien.
        DB::transaction(function () use ($employe) {
            $verrouille = Employe::whereKey($employe->id)->lockForUpdate()->firstOrFail();
            app(SuppressionRhService::class)->exigerEmployeSupprimable($verrouille);
            app(PdgService::class)->retirerSiPdg($verrouille);
            $verrouille->delete();
        });

        return redirect()->route('employes.index')
            ->with('success', "{$employe->nom_complet} a été supprimé.");
    }
}
