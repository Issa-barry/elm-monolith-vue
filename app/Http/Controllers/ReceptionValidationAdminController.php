<?php

namespace App\Http\Controllers;

use App\Models\TransfertLogistique;
use App\Services\Logistique\ApprobationReceptionService;
use App\Services\TransfertActiviteService;
use App\Services\TransfertLogistiqueService;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReceptionValidationAdminController extends Controller
{
    /**
     * POST /logistique/{transfert}/validation-reception
     *
     * Approbation d'une réception saisie (`logistique.approuver_reception`, ADR 0084) :
     *  - accord    → commission auto-générée, idempotent ; clôture si plus rien n'est dû
     *  - refus     → décision enregistrée (soft, sans revert)
     *  - invalider → revert statut RECEPTION → TRANSIT pour permettre une nouvelle saisie
     */
    public function store(Request $request, TransfertLogistique $transfert_logistique): RedirectResponse
    {
        $this->authorize('validerReceptionAdmin', $transfert_logistique);

        $data = $request->validate([
            'decision' => ['required', 'in:accord,refus,invalider'],
            'motif' => ['required_if:decision,refus', 'nullable', 'string', 'max:1000'],
            // Traitement des surplus retenu à l'accord, par part ; à défaut, celui proposé à la réception.
            'traitements' => ['sometimes', 'array'],
            'traitements.*.traitement' => ['nullable', 'string', 'in:'.implode(',', array_column(TraitementSurplus::pour(EtapeEcart::RECEPTION_TRANSFERT), 'value'))],
            'traitements.*.commentaire' => ['nullable', 'string', 'max:500'],
        ], [
            'decision.required' => 'La décision est obligatoire.',
            'decision.in' => 'Décision invalide.',
            'motif.required_if' => 'Le motif de refus est obligatoire.',
        ]);

        // État revérifié ici : Gate::before laisse passer le super admin quel que soit le statut. Un
        // transfert clôturé ne se refuse ni ne se renvoie (TRL-030).
        if (! $transfert_logistique->isReception() && $data['decision'] !== 'invalider') {
            return back()->withErrors(['decision' => ApprobationReceptionService::MESSAGE_PAS_EN_RECEPTION]);
        }

        if ($data['decision'] === 'accord') {
            $restes = ApprobationReceptionService::approuver(
                $transfert_logistique,
                $request->user(),
                $data['traitements'] ?? [],
                'validation_admin_accord',
            );

            $redirection = redirect()->route('logistique.show', $transfert_logistique)
                ->with('success', 'Réception approuvée. Commission générée automatiquement.');

            return $restes === [] ? $redirection : $redirection->with('warning', implode(' ', $restes));
        }

        if ($data['decision'] === 'refus') {
            $transfert_logistique->update([
                'validation_reception' => 'refus',
                'validated_by' => auth()->id(),
                'validated_at' => now(),
                'validation_motif' => $data['motif'] ?? null,
            ]);

            TransfertActiviteService::log($transfert_logistique, 'validation_admin_refus', [
                'motif' => $data['motif'] ?? null,
            ]);

            return redirect()->route('logistique.show', $transfert_logistique)
                ->with('info', 'Réception refusée.');
        }

        // decision = invalider : remettre en TRANSIT pour permettre une nouvelle réception, sous le
        // verrou du transfert ; statut revérifié (Gate::before du super admin). Même service que l'API.
        $invalide = TransfertLogistiqueService::invaliderReception($transfert_logistique, auth()->id());

        if (! $invalide) {
            return back()->withErrors([
                'decision' => 'Seule une réception enregistrée peut être renvoyée en livraison.',
            ]);
        }

        // Invalidation tracée par le service, dans sa transaction, avec les quantités annulées.
        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('info', 'Réception renvoyée. Le transfert est de nouveau en livraison.');
    }
}
