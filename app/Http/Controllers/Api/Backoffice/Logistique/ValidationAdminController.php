<?php

namespace App\Http\Controllers\Api\Backoffice\Logistique;

use App\Enums\StatutTransfert;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Logistique\ValidationAdminRequest;
use App\Http\Resources\Api\Logistique\TransfertResource;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\Logistique\ApprobationReceptionService;
use App\Services\TransfertActiviteService;
use App\Services\TransfertLogistiqueService;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Http\JsonResponse;

class ValidationAdminController extends Controller
{
    public function __invoke(ValidationAdminRequest $request, TransfertLogistique $transfert): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($transfert->statut !== StatutTransfert::RECEPTION) {
            return response()->json(['message' => 'Seul un transfert réceptionné peut être validé.'], 422);
        }

        $decision = $request->validated()['decision'];
        $motif = $request->validated()['motif'] ?? null;

        if ($decision === 'invalider') {
            if (! $this->handleInvalider($transfert, $user)) {
                return response()->json(['message' => SaisieQuantites::MESSAGE_ETAPE_CHANGEE], 422);
            }
        } elseif ($decision === 'accord') {
            ApprobationReceptionService::approuver($transfert, $user, $request->validated()['traitements'] ?? [], 'validation_accord');
        } else {
            $this->handleRefus($transfert, $motif, $user);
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
            'activites',
        ]);

        return response()->json(new TransfertResource($transfert->fresh()));
    }

    private function handleRefus(TransfertLogistique $transfert, ?string $motif, User $user): void
    {
        $transfert->update([
            'validation_reception' => 'refus',
            'validation_motif' => $motif,
            'validated_by' => $user->id,
            'validated_at' => now(),
        ]);

        TransfertActiviteService::log($transfert, 'validation_refus', ['motif' => $motif], $user->id);
    }

    private function handleInvalider(TransfertLogistique $transfert, User $user): bool
    {
        // Même service que le web : verrou du transfert, statut revérifié, saisies de réception
        // remplacées au journal des écarts (ADR 0081) ; les retours restent acquis.
        // L'invalidation est tracée par le service, dans sa transaction, avec les quantités annulées.
        return TransfertLogistiqueService::invaliderReception($transfert, $user->id);
    }
}
