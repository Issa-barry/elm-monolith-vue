<?php

namespace App\Services\Stock;

use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\TransfertLigne;
use App\Models\TransfertRetourLigne;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Régularisation des parts « À régulariser » d'un transfert (ADR 0081). À ce jour : le retour au
 * site source après la réception (D18, REGUL-009), qui ne porte que sur les parts « Ramené au site
 * source » ou « Erreur de chargement » encore en attente et vaut décision tracée au journal. Appelé
 * sous le verrou du transfert (TransfertRetourService) : deux retours simultanés relisent la quantité
 * en attente l'un après l'autre et ne régularisent jamais deux fois la même quantité (REGUL-010).
 */
final class RegularisationEcartsService
{
    /**
     * Quantité qui peut encore revenir au site source après la réception, ou null quand la réception
     * n'est pas au journal (réception antérieure à l'ADR 0081 : la règle de l'ADR 0029 s'applique).
     */
    public static function quantiteRetournableApresReception(TransfertLigne $ligne): ?int
    {
        $parts = self::partsRetournables($ligne);

        return $parts?->sum(fn (EcartRepartition $part) => $part->quantiteEnAttente());
    }

    /**
     * Impute un retour après la réception aux parts en attente, « Ramené au site source » d'abord :
     * une décision par part, rattachée à la ligne de retour qui porte l'entrée au site source. Sans
     * effet pour une réception hors journal.
     *
     * @throws LogicException si la quantité dépasse ce qui est en attente : le service de retour l'a bornée avant
     */
    public static function imputerRetour(TransfertLigne $ligne, TransfertRetourLigne $retourLigne, int $quantite, ?string $auteurId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Un retour se régularise dans la transaction du retour, sous le verrou du transfert.');
        }

        $parts = self::partsRetournables($ligne);
        if ($parts === null) {
            return;
        }

        $reste = $quantite;

        foreach ($parts as $part) {
            $enAttente = $part->quantiteEnAttente();
            $imputee = min($enAttente, $reste);
            if ($imputee <= 0) {
                continue;
            }

            EcartRegularisation::create([
                'organization_id' => $part->organization_id,
                'ecart_repartition_id' => $part->id,
                'decision' => DecisionRegularisation::RETOUR_SITE_SOURCE,
                'quantite' => $imputee,
                'source_type' => $retourLigne->getMorphClass(),
                'source_id' => $retourLigne->getKey(),
                'auteur_id' => $auteurId,
                'decide_at' => now(),
            ]);

            if ($imputee === $enAttente) {
                $part->update(['regularisation_statut' => EcartRepartition::REGULARISATION_REGULARISEE]);
            }

            $reste -= $imputee;
        }

        if ($reste > 0) {
            throw new LogicException("Retour de {$quantite} supérieur à la quantité en attente de régularisation.");
        }
    }

    /**
     * Parts retournables de la réception active de la ligne, dans l'ordre d'imputation ; null sans
     * réception au journal.
     *
     * @return ?Collection<int, EcartRepartition>
     */
    private static function partsRetournables(TransfertLigne $ligne): ?Collection
    {
        $saisie = EcartSaisie::query()
            ->where('ligne_type', $ligne->getMorphClass())
            ->where('ligne_id', $ligne->getKey())
            ->where('etape', EtapeEcart::RECEPTION_TRANSFERT->value)
            ->where('statut', EcartSaisie::STATUT_ACTIF)
            ->first();

        if ($saisie === null) {
            return null;
        }

        $ordre = DecisionRegularisation::motifsRetournables();

        return $saisie->repartitions()
            ->where('traitement', TraitementEcart::A_REGULARISER->value)
            ->whereIn('motif', array_map(fn ($motif) => $motif->value, $ordre))
            ->get()
            ->sortBy(fn (EcartRepartition $part) => array_search($part->motif, $ordre, true))
            ->values();
    }
}
