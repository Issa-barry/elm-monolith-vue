<?php

namespace App\Http\Controllers\Api\Backoffice\Logistique;

use App\Enums\StatutTransfert;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Logistique\TransfertResource;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Notifications\TransfertReceptionneeNotification;
use App\Services\Notification\BeneficiaireUserResolver;
use App\Services\Notification\NotificationDispatcher;
use App\Services\Notification\PushBodyFormatter;
use App\Services\TransfertLogistiqueService;
use App\Support\Logistique\DestinationAttendueReception;
use App\Support\Stock\Ecarts\SaisieEcarts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class ValiderReceptionController extends Controller
{
    public function __invoke(Request $request, TransfertLogistique $transfert): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($transfert->statut !== StatutTransfert::TRANSIT) {
            return response()->json(['message' => 'Seul un transfert en transit peut être réceptionné.'], 422);
        }

        // Destination affichée à l'ouverture de la réception (ADR 0077) : refus si elle a changé ;
        // obligatoire une fois la transition des applications mobiles terminée.
        $destinationAttendueId = DestinationAttendueReception::lire($request, $transfert);

        // Motif des écarts (un seul par ligne, D8 révisée) et excédent envoyés avec la validation
        // (ADR 0081, ECLOG-012) ; sans eux, l'ancien type et le motif libre de PUT /reception sont
        // convertis et tracés, ou refusés par le contrôle strict (lot 6).
        $request->validate([
            'lignes' => ['sometimes', 'array'],
            'lignes.*.id' => ['required_with:lignes', 'string'],
            ...SaisieEcarts::regles(),
            ...SaisieEcarts::reglesExcedent(),
            ...SaisieEcarts::reglesCommentaireGeneral(),
        ], SaisieEcarts::messages());

        try {
            // Saisie déjà enregistrée par PUT /reception ; la destination vue et les droits du
            // réceptionnaire sont relus sous le verrou de la transition (ADR 0077).
            $transfert = TransfertLogistiqueService::avancerStatut($transfert, StatutTransfert::TRANSIT, null, $destinationAttendueId, $user, $request->input('lignes'), viaApi: true, commentaire: SaisieEcarts::commentaireGeneral($request->input('commentaire')));
        } catch (ValidationException $e) {
            return DestinationAttendueReception::refus($e);
        }

        // Étape tracée par le service, dans sa transaction (TracabiliteEtapesTransfert).

        $this->notifierReception($transfert);

        $transfert->load([
            'siteSource:id,nom',
            'siteDestination:id,nom',
            'vehicule:id,nom_vehicule,immatriculation',
            'equipeLivraison:id,vehicule_id', 'equipeLivraison.vehicule:id,nom_vehicule',
            'lignes.variante:id,produit_id,sku',
            // image_url est un accesseur (dérivé de produit_medias, pas une colonne) : on charge
            // la relation medias plutôt que de la lister dans un select() limité aux colonnes.
            'lignes.variante.produit:id,nom',
            'lignes.variante.produit.medias',
            'commission.parts',
        ]);

        return response()->json(new TransfertResource($transfert));
    }

    /**
     * "Livraison terminée" pour le propriétaire du véhicule uniquement — jamais
     * le livreur, qui vient lui-même d'effectuer l'action (cf. rapport
     * notifications phase 1, 2026-08-27). Jamais de rethrow : un échec d'envoi
     * ne doit jamais faire annuler une réception déjà validée.
     */
    private function notifierReception(TransfertLogistique $transfert): void
    {
        try {
            $vehicule = $transfert->vehicule()->with('proprietaire')->first();
            $proprietaire = $vehicule?->proprietaire;
            if (! $proprietaire) {
                return;
            }

            $destinataire = BeneficiaireUserResolver::resolve('proprietaire', $proprietaire->id);
            $notif = new TransfertReceptionneeNotification($transfert->id, $transfert->reference);
            $notifData = $destinataire ? $notif->toArray($destinataire) : null;

            NotificationDispatcher::send(
                $notif,
                [$destinataire],
                'livraisons',
                $notifData ? fn () => [
                    'title' => $notifData['titre'],
                    'body' => PushBodyFormatter::format($notifData),
                    'data' => ['type' => 'transfer.received', 'transfert_id' => $transfert->id],
                ] : null,
            );
        } catch (Throwable $e) {
            Log::error('TransfertReceptionneeNotification : envoi échoué', [
                'transfert_id' => $transfert->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
