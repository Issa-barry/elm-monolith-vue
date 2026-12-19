<?php

namespace App\Http\Controllers\Api\Backoffice\Logistique;

use App\Enums\StatutTransfert;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Logistique\SaisirQuantitesRecuesRequest;
use App\Http\Resources\Api\Logistique\TransfertResource;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Services\TransfertLogistiqueService;
use App\Support\Logistique\DestinationAttendueReception;
use App\Support\Logistique\SaisieEcartsApi;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaisirReceptionController extends Controller
{
    public function __invoke(SaisirQuantitesRecuesRequest $request, TransfertLogistique $transfert): JsonResponse
    {
        if ($transfert->statut !== StatutTransfert::TRANSIT) {
            return response()->json(['message' => 'Seul un transfert en transit peut être réceptionné.'], 422);
        }

        // Seules les quantités s'enregistrent ici ; un type ou un motif envoyé est l'ancien format (ADR 0081, lot 6).
        SaisieEcartsApi::controlerBrouillon($request, $transfert, 'reception', $request->validated()['lignes']);

        $lignesData = collect($request->validated()['lignes'])->keyBy('id');
        $destinationAttendueId = DestinationAttendueReception::lire($request, $transfert);

        try {
            $enregistre = DB::transaction(function () use ($transfert, $lignesData, $destinationAttendueId, $request) {
                // Même verrou que le retour et la validation de réception (ADR 0029), statut revérifié
                // (ADR 0074) ; la borne chargé − retourné et le motif d'un écart sont contrôlés à la
                // validation (TransfertLogistiqueService::checkReception()).
                $verrouille = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();
                if ($verrouille->statut !== StatutTransfert::TRANSIT) {
                    return false;
                }

                // Une redirection intervenue entre-temps ne laisse pas l'ancienne destination saisir
                // la réception de la nouvelle (ADR 0077).
                TransfertLogistiqueService::verifierReceptionnaire($verrouille, $destinationAttendueId, $request->user());

                $transfert->lignes()->each(function (TransfertLigne $ligne) use ($lignesData) {
                    if ($lignesData->has($ligne->id)) {
                        $data = $lignesData[$ligne->id];
                        $ligne->update([
                            'quantite_recue' => $data['quantite_recue'],
                            'ecart_type' => $data['ecart_type'] ?? null,
                            'ecart_motif' => SaisieQuantites::motif($data['ecart_motif'] ?? null),
                        ]);
                    }
                });

                return true;
            });
        } catch (ValidationException $e) {
            return DestinationAttendueReception::refus($e);
        }

        if (! $enregistre) {
            return response()->json(['message' => SaisieQuantites::MESSAGE_ETAPE_CHANGEE], 422);
        }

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

        return response()->json(new TransfertResource($transfert->fresh()));
    }
}
