<?php

namespace App\Http\Controllers\Api\Mobile\Logistique;

use App\Enums\StatutTransfert;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Logistique\TransfertResource;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\Logistique\LivreurCompteResolver;
use App\Services\TransfertLogistiqueService;
use App\Support\Logistique\SaisieEcartsApi;
use App\Support\Stock\Ecarts\SaisieEcarts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ConfirmerDepartController extends Controller
{
    public function __construct(private readonly LivreurCompteResolver $livreurs) {}

    public function __invoke(Request $request, TransfertLogistique $transfert): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->livreurs->concerne($user, $transfert)) {
            return response()->json(['message' => 'Accès non autorisé.'], 403);
        }

        if ($transfert->statut !== StatutTransfert::CHARGEMENT) {
            return response()->json(['message' => 'Le transfert n\'est pas en chargement.'], 422);
        }

        // Quantités déjà enregistrées par PUT /quantites-chargees ; le motif des écarts (un seul par
        // ligne, D8 révisée) est envoyé avec la validation (ADR 0081, ECLOG-012). Sans elle, l'ancien motif libre est
        // converti et tracé, ou refusé par le contrôle strict (lot 6).
        $request->validate([
            'lignes' => ['sometimes', 'array'],
            'lignes.*.id' => ['required_with:lignes', 'string'],
            ...SaisieEcarts::regles(),
            ...SaisieEcarts::reglesCommentaireGeneral(),
        ], SaisieEcarts::messages());

        try {
            $transfert = TransfertLogistiqueService::avancerStatut($transfert, StatutTransfert::CHARGEMENT, ecarts: $request->input('lignes'), viaApi: true, commentaire: SaisieEcarts::commentaireGeneral($request->input('commentaire')));
        } catch (ValidationException $e) {
            return SaisieEcartsApi::refus($e);
        }

        // Étape tracée par le service, dans sa transaction (TracabiliteEtapesTransfert).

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

        return response()->json(new TransfertResource($transfert));
    }
}
