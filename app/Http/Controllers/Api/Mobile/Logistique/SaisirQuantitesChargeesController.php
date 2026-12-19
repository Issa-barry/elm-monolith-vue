<?php

namespace App\Http\Controllers\Api\Mobile\Logistique;

use App\Enums\StatutTransfert;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Logistique\SaisirQuantitesChargeesRequest;
use App\Http\Resources\Api\Logistique\TransfertResource;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\Logistique\LivreurCompteResolver;
use App\Support\Logistique\SaisieEcartsApi;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SaisirQuantitesChargeesController extends Controller
{
    public function __construct(private readonly LivreurCompteResolver $livreurs) {}

    public function __invoke(SaisirQuantitesChargeesRequest $request, TransfertLogistique $transfert): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->livreurs->concerne($user, $transfert)) {
            return response()->json(['message' => 'Accès non autorisé.'], 403);
        }

        if ($transfert->statut !== StatutTransfert::CHARGEMENT) {
            return response()->json(['message' => 'Le transfert n\'est pas en chargement.'], 422);
        }

        // Seules les quantités s'enregistrent ici ; un motif envoyé est l'ancien format (ADR 0081, lot 6).
        SaisieEcartsApi::controlerBrouillon($request, $transfert, 'chargement', $request->validated()['lignes']);

        $lignesData = collect($request->validated()['lignes'])->keyBy('id');

        $enregistre = DB::transaction(function () use ($transfert, $lignesData) {
            // Statut revérifié sous le verrou du départ : une quantité chargée modifiée après la
            // sortie de stock la fausserait (ADR 0074).
            $verrouille = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();
            if ($verrouille->statut !== StatutTransfert::CHARGEMENT) {
                return false;
            }

            $transfert->lignes()->each(function (TransfertLigne $ligne) use ($lignesData) {
                if ($lignesData->has($ligne->id)) {
                    $data = $lignesData[$ligne->id];
                    $ligne->update([
                        'quantite_chargee' => $data['quantite_chargee'],
                        'motif_ecart_chargement' => SaisieQuantites::motif($data['motif_ecart_chargement'] ?? null),
                    ]);
                }
            });

            return true;
        });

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
        ]);

        return response()->json(new TransfertResource($transfert->fresh()));
    }
}
