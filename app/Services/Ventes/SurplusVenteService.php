<?php

namespace App\Services\Ventes;

use App\Models\CommandeVente;
use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\ProduitVariante;
use App\Models\User;
use App\Services\CommandeVenteActiviteService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Surplus de la réception d'une vente refusé par le client (ADR 0081, révision du 20/12/2026) : ni
 * facturé ni sorti du stock (pour le système, il n'a jamais quitté le site), il revient au site avec
 * le livreur. Son retour est une décision prise dès la réception, son arrivée se confirme sur la
 * fiche de la vente. D'ici là, la vente s'encaisse normalement mais son véhicule ne peut pas charger
 * de nouveau (BlocageSurplusVehiculeService, lu par BlocageChargementVehiculeService, révision du
 * 21/12/2026).
 */
final class SurplusVenteService
{
    /**
     * Retour décidé à la réception pour chaque surplus refusé, dans la transaction de la réception :
     * la part passe « Retour en cours » jusqu'à la confirmation de son arrivée.
     */
    public static function enregistrerRefus(CommandeVente $commande, ?string $auteurId): int
    {
        $parts = self::surplus($commande)
            ->where('traitement_propose', TraitementSurplus::REFUSER->value)
            ->whereDoesntHave('regularisations')
            ->get();

        foreach ($parts as $part) {
            EcartRegularisation::create([
                'organization_id' => $part->organization_id,
                'ecart_repartition_id' => $part->id,
                'decision' => DecisionRegularisation::RETOUR_SURPLUS,
                'quantite' => $part->quantite,
                'auteur_id' => $auteurId,
                'decide_at' => now(),
            ]);
            $part->actualiserStatutRegularisation();
        }

        return $parts->count();
    }

    public static function confirmerArrivee(CommandeVente $commande, string $regularisationId, ?string $auteurId): EcartRegularisation
    {
        return DB::transaction(function () use ($commande, $regularisationId, $auteurId) {
            $commande = CommandeVente::whereKey($commande->id)->lockForUpdate()->firstOrFail();

            $decision = EcartRegularisation::whereKey($regularisationId)
                ->where('organization_id', $commande->organization_id)
                ->where('decision', DecisionRegularisation::RETOUR_SURPLUS->value)
                ->lockForUpdate()
                ->first();

            if ($decision === null || ! self::surplus($commande)->whereKey($decision->ecart_repartition_id)->exists()) {
                throw ValidationException::withMessages(['regularisation' => 'Ce surplus refusé n\'appartient pas à une réception active de cette vente.']);
            }
            if ($decision->estCompensee()) {
                throw ValidationException::withMessages(['regularisation' => 'Ce retour a été annulé par une compensation.']);
            }
            if ($decision->arrivee_confirmee_at !== null) {
                throw ValidationException::withMessages(['regularisation' => 'L\'arrivée de ce surplus au site est déjà confirmée.']);
            }

            $decision->update(['arrivee_confirmee_at' => now(), 'arrivee_confirmee_par_id' => $auteurId]);
            $decision->repartition->actualiserStatutRegularisation();

            CommandeVenteActiviteService::log($commande, 'surplus_arrivee_confirmee', [
                'quantite' => $decision->quantite,
                'produit_variante_id' => $decision->repartition->saisie->produit_variante_id,
            ], $auteurId);

            return $decision->fresh();
        });
    }

    /**
     * Surplus refusés de la fiche, avec l'action que l'utilisateur peut faire.
     *
     * @return list<array<string, mixed>>
     */
    public static function pourFiche(CommandeVente $commande, ?User $user): array
    {
        $peutConfirmer = $user !== null && $user->can('confirmerArriveeSurplus', $commande);

        $parts = self::surplus($commande)->with(['saisie', 'regularisations'])->orderBy('created_at')->get();
        $produits = ProduitVariante::with('produit:id,nom')
            ->whereIn('id', $parts->pluck('saisie.produit_variante_id')->unique())
            ->get()
            ->mapWithKeys(fn (ProduitVariante $v) => [$v->id => $v->produit?->nom]);

        return $parts
            ->map(function (EcartRepartition $part) use ($peutConfirmer, $produits) {
                $retour = $part->regularisations
                    ->first(fn (EcartRegularisation $r) => $r->decision === DecisionRegularisation::RETOUR_SURPLUS && ! $r->estCompensee());

                return [
                    'id' => $part->id,
                    'produit' => $produits->get($part->saisie?->produit_variante_id) ?? 'Produit',
                    'quantite' => $part->quantite,
                    'motif_label' => $part->motif->label(),
                    'traitement_label' => $part->traitement_propose?->label(),
                    'statut' => $part->regularisation_statut,
                    'statut_label' => $part->statutRegularisationLabel(),
                    'regularisation_id' => $retour?->id,
                    'arrivee_confirmee_at' => $retour?->arrivee_confirmee_at?->format('d/m/Y H:i'),
                    'peut_confirmer_arrivee' => $peutConfirmer && $retour !== null && $retour->arrivee_confirmee_at === null,
                ];
            })
            ->values()
            ->all();
    }

    /** @return Builder<EcartRepartition> */
    private static function surplus(CommandeVente $commande): Builder
    {
        return EcartRepartition::query()
            ->where('est_excedent', true)
            ->whereHas('saisie', fn (Builder $q) => $q
                ->where('organization_id', $commande->organization_id)
                ->where('operation_type', $commande->getMorphClass())
                ->where('operation_id', $commande->getKey())
                ->where('etape', EtapeEcart::RECEPTION_VENTE->value)
                ->where('statut', EcartSaisie::STATUT_ACTIF));
    }
}
