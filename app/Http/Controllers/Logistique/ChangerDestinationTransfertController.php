<?php

namespace App\Http\Controllers\Logistique;

use App\Enums\MotifChangementDestination;
use App\Http\Controllers\Controller;
use App\Models\TransfertLogistique;
use App\Services\Logistique\ChangementDestinationTransfertService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ChangerDestinationTransfertController extends Controller
{
    /**
     * Changer la destination d'un transfert en chargement ou en livraison en cours (ADR 0077, cf.
     * ChangementDestinationTransfertService) : la nouvelle destination réceptionnera, l'ancienne
     * ne le peut plus. Motif choisi dans MotifChangementDestination ; commentaire obligatoire pour
     * « Autre », revérifié par le service pour tout appelant.
     */
    public function __invoke(Request $request, TransfertLogistique $transfert_logistique): RedirectResponse
    {
        $this->authorize('changerDestination', $transfert_logistique);

        $data = $request->validate([
            'destination_attendue_id' => ['required', 'string'],
            'nouvelle_destination_id' => ['required', 'string'],
            'motif' => ['required', Rule::enum(MotifChangementDestination::class)],
            'commentaire' => [
                'nullable',
                'string',
                'max:'.ChangementDestinationTransfertService::COMMENTAIRE_LONGUEUR_MAX,
                'required_if:motif,'.MotifChangementDestination::AUTRE->value,
            ],
            'date_arrivee_prevue' => ['nullable', 'date', 'after_or_equal:today'],
        ], [
            'destination_attendue_id.required' => 'Actualisez la page avant de changer la destination.',
            'nouvelle_destination_id.required' => 'Choisissez la nouvelle destination.',
            'motif.required' => 'Choisissez le motif du changement.',
            'motif.enum' => 'Le motif choisi n\'est pas valide.',
            'commentaire.required_if' => ChangementDestinationTransfertService::MESSAGE_COMMENTAIRE_REQUIS,
            'commentaire.max' => ChangementDestinationTransfertService::MESSAGE_COMMENTAIRE_TROP_LONG,
            'date_arrivee_prevue.date' => 'La date d\'arrivée prévue est invalide.',
            'date_arrivee_prevue.after_or_equal' => 'La date d\'arrivée prévue ne peut pas être antérieure à aujourd\'hui.',
        ]);

        try {
            ChangementDestinationTransfertService::changer(
                $transfert_logistique,
                $data['destination_attendue_id'],
                $data['nouvelle_destination_id'],
                MotifChangementDestination::from($data['motif']),
                $data['commentaire'] ?? null,
                $data['date_arrivee_prevue'] ?? null,
                $request->user(),
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('success', 'Destination changée : le transfert sera réceptionné par la nouvelle destination.');
    }
}
