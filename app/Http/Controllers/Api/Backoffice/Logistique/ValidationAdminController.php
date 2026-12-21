<?php

namespace App\Http\Controllers\Api\Backoffice\Logistique;

use App\Enums\StatutTransfert;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Logistique\ValidationAdminRequest;
use App\Http\Resources\Api\Logistique\TransfertResource;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\CommissionTriggerService;
use App\Services\Logistique\SurplusReceptionService;
use App\Services\TransfertActiviteService;
use App\Services\TransfertLogistiqueService;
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
            $this->handleAccord($transfert, $user, $request->validated()['traitements'] ?? []);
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

    /** @param  array<string, array{traitement?: ?string, commentaire?: ?string}>  $traitements */
    private function handleAccord(TransfertLogistique $transfert, User $user, array $traitements): void
    {
        DB::transaction(function () use ($transfert, $user, $traitements) {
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

            // Traitements des surplus exécutés après l'accord, dans la même transaction (REGUL-002).
            SurplusReceptionService::executerApresAccord($transfert, $user, $traitements);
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
        // Même service que le web : verrou du transfert, statut revérifié, saisies de réception
        // remplacées au journal des écarts (ADR 0081) ; les retours restent acquis.
        // L'invalidation est tracée par le service, dans sa transaction, avec les quantités annulées.
        return TransfertLogistiqueService::invaliderReception($transfert, $user->id);
    }
}
