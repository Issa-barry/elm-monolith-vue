<?php

namespace App\Http\Controllers\Rh\Contrats;

use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Services\Rh\SuppressionRhService;
use App\Support\Rh\DroitsContrat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class DestroyContratController extends Controller
{
    public function __invoke(Contrat $contrat): RedirectResponse
    {
        $this->authorize('delete', $contrat);
        DroitsContrat::exigerPerimetreContrat($contrat);

        $employeId = $contrat->employe_id;
        // Ni actif ni signé : un tel contrat se termine ou se corrige depuis « Modifier ».
        DB::transaction(function () use ($contrat) {
            $verrouille = Contrat::whereKey($contrat->id)->lockForUpdate()->firstOrFail();
            app(SuppressionRhService::class)->exigerContratSupprimable($verrouille);
            $verrouille->delete();
        });

        return redirect()->route('employes.edit', $employeId)
            ->with('success', 'Contrat supprimé.');
    }
}
