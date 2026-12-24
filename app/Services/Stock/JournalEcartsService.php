<?php

namespace App\Services\Stock;

use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Support\Stock\Ecarts\EcartQualifie;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Écriture du journal des écarts (ADR 0081, JOURNAL-001 à 003). Appelé par le service de l'étape,
 * dans sa transaction et sous le verrou de l'opération (transfert ou commande) : le journal ne
 * prend aucun verrou propre et ne décide d'aucun mouvement de stock.
 */
final class JournalEcartsService
{
    /**
     * Enregistre la saisie validée d'une ligne et sa répartition. Une seule saisie active par ligne
     * et par étape : une réception invalidée doit d'abord être remplacée (remplacer()).
     *
     * @param  array{organization_id: string, produit_variante_id: string, site_id: string, site_origine_id?: ?string, auteur_id?: ?string, equipe_livraison_id?: ?string, vehicule_id?: ?string}  $contexte
     */
    public static function enregistrer(EcartQualifie $ecart, Model $ligne, Model $operation, array $contexte): EcartSaisie
    {
        self::exigerTransaction();

        if ($operation->getAttribute('organization_id') !== $contexte['organization_id']) {
            throw new LogicException('Le journal des écarts s\'écrit dans l\'organisation de l\'opération.');
        }

        $existantes = EcartSaisie::query()
            ->where('ligne_type', $ligne->getMorphClass())
            ->where('ligne_id', $ligne->getKey())
            ->where('etape', $ecart->etape->value);

        if ((clone $existantes)->where('statut', EcartSaisie::STATUT_ACTIF)->exists()) {
            throw new LogicException("Une saisie active existe déjà pour cette ligne ({$ecart->etape->label()}) : elle doit être remplacée avant une nouvelle saisie.");
        }

        $saisie = EcartSaisie::create([
            'organization_id' => $contexte['organization_id'],
            'etape' => $ecart->etape,
            'ligne_type' => $ligne->getMorphClass(),
            'ligne_id' => $ligne->getKey(),
            'operation_type' => $operation->getMorphClass(),
            'operation_id' => $operation->getKey(),
            'produit_variante_id' => $contexte['produit_variante_id'],
            'site_id' => $contexte['site_id'],
            'site_origine_id' => $contexte['site_origine_id'] ?? null,
            'quantite_reference' => $ecart->reference,
            'quantite_saisie' => $ecart->saisie,
            'ecart' => $ecart->ecart,
            'sens' => $ecart->sens,
            'quantite_excedent' => $ecart->excedent,
            'passage' => ((int) (clone $existantes)->max('passage')) + 1,
            'auteur_id' => $contexte['auteur_id'] ?? null,
            'equipe_livraison_id' => $contexte['equipe_livraison_id'] ?? null,
            'vehicule_id' => $contexte['vehicule_id'] ?? null,
            'constate_at' => now(),
            'statut' => EcartSaisie::STATUT_ACTIF,
        ]);

        foreach ($ecart->parts as $rang => $part) {
            EcartRepartition::create([
                'organization_id' => $contexte['organization_id'],
                'ecart_saisie_id' => $saisie->id,
                'rang' => $rang,
                'motif' => $part->motif,
                'quantite' => $part->quantite,
                'commentaire' => $part->commentaire,
                'traitement' => $part->traitement,
                'inventaire_a_faire' => $part->inventaireAFaire,
                'est_excedent' => $part->excedent,
                'traitement_propose' => $part->traitementPropose,
                'traitement_propose_commentaire' => $part->commentairePropose,
                'regularisation_statut' => $part->traitement === TraitementEcart::A_REGULARISER
                    ? EcartRepartition::REGULARISATION_EN_ATTENTE
                    : null,
            ]);
        }

        return $saisie->load('repartitions');
    }

    /** Réception invalidée (JOURNAL-002) : la saisie active passe au statut remplacé. */
    public static function remplacer(Model $ligne, EtapeEcart $etape, ?string $auteurId, ?string $motif): int
    {
        self::exigerTransaction();

        return self::cloturer(
            EcartSaisie::query()
                ->where('ligne_type', $ligne->getMorphClass())
                ->where('ligne_id', $ligne->getKey())
                ->where('etape', $etape->value),
            EcartSaisie::STATUT_REMPLACE,
            $auteurId,
            $motif,
        );
    }

    /** Opération annulée pour erreur de saisie (JOURNAL-003) : toutes ses saisies actives. */
    public static function annulerOperation(Model $operation, ?string $auteurId, string $motif): int
    {
        self::exigerTransaction();

        return self::cloturer(
            EcartSaisie::query()
                ->where('operation_type', $operation->getMorphClass())
                ->where('operation_id', $operation->getKey()),
            EcartSaisie::STATUT_ANNULE,
            $auteurId,
            $motif,
        );
    }

    /** @return Collection<int, EcartSaisie> toutes les saisies d'une ligne, des plus anciennes aux plus récentes */
    public static function historique(Model $ligne): Collection
    {
        return EcartSaisie::query()
            ->with('repartitions')
            ->where('ligne_type', $ligne->getMorphClass())
            ->where('ligne_id', $ligne->getKey())
            ->orderBy('etape')
            ->orderBy('passage')
            ->get();
    }

    /** @param Builder<EcartSaisie> $requete */
    private static function cloturer($requete, string $statut, ?string $auteurId, ?string $motif): int
    {
        $saisies = $requete->where('statut', EcartSaisie::STATUT_ACTIF)->get();

        foreach ($saisies as $saisie) {
            $saisie->update([
                'statut' => $statut,
                'annule_par_id' => $auteurId,
                'annule_at' => now(),
                'annulation_motif' => $motif !== null ? mb_substr($motif, 0, 500) : null,
            ]);
        }

        return $saisies->count();
    }

    /** Le journal s'écrit avec l'étape, jamais seul : une étape refusée ne laisse aucune saisie (ECLOG-011). */
    private static function exigerTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Le journal des écarts s\'écrit dans la transaction de l\'étape.');
        }
    }
}
