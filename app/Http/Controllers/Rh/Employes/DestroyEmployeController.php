<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Http\Controllers\Controller;
use App\Models\Employe;
use App\Services\Rh\PdgService;
use App\Support\Rh\PerimetreEmploye;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class DestroyEmployeController extends Controller
{
    public function __invoke(Employe $employe): RedirectResponse
    {
        $this->authorize('delete', $employe);
        abort_unless(PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);

        // Retrait de la désignation PDG et suppression ensemble, ou ni l'un ni l'autre.
        DB::transaction(function () use ($employe) {
            app(PdgService::class)->retirerSiPdg($employe);
            $employe->delete();
        });

        return redirect()->route('employes.index')
            ->with('success', "{$employe->nom_complet} a été supprimé.");
    }
}
