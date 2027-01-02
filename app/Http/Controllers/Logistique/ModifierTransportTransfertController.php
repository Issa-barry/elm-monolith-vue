<?php

namespace App\Http\Controllers\Logistique;

use App\Http\Controllers\Controller;
use App\Models\TransfertLogistique;
use App\Services\Logistique\CreationTransfertService;
use App\Services\Logistique\TransportTransfertService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Organiser ou modifier le transport d'un transfert avant l'expédition (ADR 0084, TRL-007 à TRL-009) :
 * véhicule de la flotte ou autre moyen. Le statut est relu par le service, sous verrou.
 */
class ModifierTransportTransfertController extends Controller
{
    public function __construct(
        private readonly TransportTransfertService $transports,
        private readonly CreationTransfertService $creation,
    ) {}

    public function __invoke(Request $request, TransfertLogistique $transfert_logistique): RedirectResponse
    {
        $this->authorize('organiserTransport', $transfert_logistique);

        $regles = TransportTransfertService::regles($transfert_logistique->organization_id);
        $data = $request->validate(
            [...$regles, 'mode_transport' => ['required', ...$regles['mode_transport']]],
            TransportTransfertService::messages(),
        );

        $this->transports->changer($transfert_logistique, $data, $this->creation);

        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('success', 'Transport mis à jour.');
    }
}
