<?php

namespace App\Http\Controllers\Api\Backoffice\Logistique;

use App\Enums\StatutTransfert;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Logistique\ValidationAdminRequest;
use App\Http\Resources\Api\Logistique\TransfertResource;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\CommissionTriggerService;
use App\Services\MouvementStockService;
use App\Services\TransfertActiviteService;
use App\Services\TransfertEcartReceptionService;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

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
            $this->handleAccord($transfert, $user);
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

    private function handleAccord(TransfertLogistique $transfert, User $user): void
    {
        DB::transaction(function () use ($transfert, $user) {
            $transfert->update([
                'validation_reception' => 'accord',
                'validation_motif' => null,
                'validated_by' => $user->id,
                'validated_at' => now(),
            ]);

            // Déclencheur configurable (cf. CommissionTriggerService) : ne génère que
            // si le paramètre organisation est RECEPTION_EFFECTUEE (défaut, comportement
            // historique) — sous CHARGEMENT_VALIDE, la commission existe déjà.
            CommissionTriggerService::onTransfertReceptionEffectuee($transfert);
        });

        TransfertActiviteService::log($transfert, 'validation_accord', [], $user->id);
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
        $invalide = DB::transaction(function () use ($transfert) {
            // Même verrou que la réception et le retour (ADR 0029) ; les retours restent acquis.
            // Statut revérifié sous ce verrou, comme sur le web (ADR 0074).
            $verrouille = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();
            if (! $verrouille->isReception()) {
                return false;
            }

            $transfert->update([
                'validation_reception' => null,
                'validation_motif' => null,
                'validated_by' => null,
                'validated_at' => null,
                'statut' => StatutTransfert::TRANSIT->value,
                // La première réception reste datée : plus aucun changement de destination (ADR 0077)
                'premiere_reception_at' => $verrouille->premiereReceptionAConserver(),
                'date_arrivee_reelle' => null,
            ]);

            MouvementStockService::supprimerEntreeDestination($transfert);
            TransfertEcartReceptionService::retirerSignalements($transfert);

            return true;
        });

        if ($invalide) {
            TransfertActiviteService::log($transfert, 'reception_invalidee', [], $user->id);
        }

        return $invalide;
    }
}
