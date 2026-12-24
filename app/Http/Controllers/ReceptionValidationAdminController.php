<?php

namespace App\Http\Controllers;

use App\Models\CommissionEnveloppe;
use App\Models\TransfertLogistique;
use App\Services\CommissionTriggerService;
use App\Services\Logistique\SurplusReceptionService;
use App\Services\TransfertActiviteService;
use App\Services\TransfertLogistiqueService;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReceptionValidationAdminController extends Controller
{
    /**
     * POST /logistique/{transfert}/validation-reception
     *
     * Décision admin sur une réception saisie :
     *  - accord    → commission auto-générée, idempotent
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

        if ($data['decision'] === 'accord') {
            // Accord et génération dans une seule transaction, comme l'API mobile
            // (ValidationAdminController::handleAccord()) : un accord n'est jamais enregistré sans
            // que sa génération ait laissé une trace (incident TRF-271026-016) — sinon le bouton
            // « Approuver » disparaît et le monitoring ne voit rien.
            $restes = DB::transaction(function () use ($transfert_logistique, $data) {
                $transfert_logistique->update([
                    'validation_reception' => 'accord',
                    'validated_by' => auth()->id(),
                    'validated_at' => now(),
                    'validation_motif' => null,
                ]);

                // Déclencheur configurable (cf. CommissionTriggerService) : ne génère que si le
                // paramètre organisation est RECEPTION_EFFECTUEE (défaut, comportement historique)
                // — sous CHARGEMENT_VALIDE, la commission existe déjà depuis le départ du transfert
                // (aucune régénération, cf. idempotence de CommissionEnveloppeGenerator). Montant
                // toujours résolu par CommissionRegle (Paramètres > Commissions > Transferts
                // logistiques), plus aucune saisie manuelle par transfert depuis le 03/09/2026.
                CommissionTriggerService::onTransfertReceptionEffectuee($transfert_logistique);

                // Même action : les traitements de surplus sont exécutés après l'accord (REGUL-002).
                return SurplusReceptionService::executerApresAccord($transfert_logistique, auth()->user(), $data['traitements'] ?? []);
            });

            $enveloppe = CommissionEnveloppe::where('source_type', TransfertLogistique::class)
                ->where('source_id', $transfert_logistique->id)
                ->first();

            if ($enveloppe) {
                TransfertActiviteService::log($transfert_logistique, 'validation_admin_accord', [
                    'commission_enveloppe_id' => $enveloppe->id,
                    'montant_total' => $enveloppe->montant_total,
                ]);
            } else {
                TransfertActiviteService::log($transfert_logistique, 'validation_admin_accord');
            }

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
