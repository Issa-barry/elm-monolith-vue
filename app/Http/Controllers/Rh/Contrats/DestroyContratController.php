<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Support\Rh\DroitsContrat;
use Illuminate\Http\RedirectResponse;

class DestroyContratController extends Controller
{
    public function __invoke(Contrat $contrat): RedirectResponse
    {
        $this->authorize('delete', $contrat);
        DroitsContrat::exigerPerimetre($contrat->employe);

        $employeId = $contrat->employe_id;
        $contrat->delete();

        return redirect()->route('employes.edit', $employeId)
            ->with('success', 'Contrat supprimé.');
    }
}
