<?php

namespace App\Services\Stock;

use App\Enums\MotifAjustementStock;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\MouvementStock;
use App\Models\ProduitVariante;
use App\Services\MouvementStockService;
use App\Support\Stock\Ecarts\EcartQualifie;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Pertes déclarées au chargement (ADR 0081, ECLOG-008, D11) : chaque part traitée en perte (Casse,
 * Perte, Détérioration) sort du stock du site de chargement, rattachée à sa part du journal
 * (source = EcartRepartition). La marchandise perdue ne part pas avec le véhicule : elle n'est
 * jamais dans la quantité chargée, et la réception ne crée aucun mouvement pour elle (ECLOG-009).
 *
 * Le motif de stock (`notes`) est le libellé d'ajustement Casse ou Perte : l'historique du stock
 * et la carte « Pertes et casses » de Stat-Stock les classent comme les pertes saisies à la main.
 * Appelé par le service de l'étape, dans sa transaction et sous le verrou de l'opération : une
 * étape refusée ne sort rien, une étape rejouée est refusée avant d'arriver ici.
 */
final class PertesChargementService
{
    public const MESSAGE_DISPONIBILITE = 'Les pertes déclarées au chargement (casse, perte, détérioration) sortent aussi du stock du site : déclarez la quantité réellement perdue ou corrigez d\'abord le stock par un ajustement d\'inventaire.';

    /**
     * Quantité perdue au chargement, par ligne : contrôlée contre le disponible avec le chargé.
     *
     * @param  array<string, EcartQualifie>  $ecarts  indexés par ligne
     * @return array<string, int>
     */
    public static function quantitesParLigne(array $ecarts): array
    {
        $pertes = [];
        foreach ($ecarts as $ligneId => $ecart) {
            /** @var EcartQualifie $ecart */
            if ($ecart->etape->estChargement() && $ecart->quantitePerte() > 0) {
                $pertes[$ligneId] = $ecart->quantitePerte();
            }
        }

        return $pertes;
    }

    /**
     * Sort du stock du site de la saisie chaque part en perte de ce chargement. Ignore un produit
     * sans gestion de stock. `$allowNegative` : politique de vente sans stock pour une vente,
     * toujours faux pour un transfert (ECLOG-008).
     */
    public static function sortir(EcartSaisie $saisie, bool $allowNegative): void
    {
        self::exigerTransaction();

        if (! $saisie->etape->estChargement()) {
            throw new LogicException('Seul un chargement sort ses pertes du stock : à la réception, la marchandise est déjà sortie au départ.');
        }

        $pertes = $saisie->repartitions->filter(fn (EcartRepartition $p) => $p->traitement === TraitementEcart::PERTE && $p->quantite > 0);
        if ($pertes->isEmpty() || ! self::gereStock($saisie->produit_variante_id)) {
            return;
        }

        foreach ($pertes as $part) {
            MouvementStockService::appliquer(
                varianteId: $saisie->produit_variante_id,
                siteId: $saisie->site_id,
                orgId: $saisie->organization_id,
                type: 'sortie',
                quantite: $part->quantite,
                sourceType: EcartRepartition::class,
                sourceId: $part->id,
                userId: $saisie->auteur_id,
                notes: self::motifStock($part->motif)->label(),
                allowNegative: $allowNegative,
            );
        }
    }

    /**
     * Annulation exceptionnelle de l'opération (D11) : les sorties « perte » de ses chargements
     * reviennent en stock par contre-mouvement. Idempotent (annule_par_id) : aucune double
     * réintégration.
     */
    public static function annuler(Model $operation): void
    {
        self::exigerTransaction();

        foreach (self::partsEnPerte($operation) as $part) {
            MouvementStockService::annulerSortieStock(EcartRepartition::class, $part->id, $part->saisie->site_id);
        }
    }

    /**
     * Quantité perdue au chargement encore sortie du stock, par ligne de l'opération : ce que
     * l'annulation exceptionnelle remettra en stock.
     *
     * @return array<string, int> indexé par ligne
     */
    public static function quantitesAReintegrer(Model $operation): array
    {
        $parts = self::partsEnPerte($operation);
        if ($parts->isEmpty()) {
            return [];
        }

        $sorties = MouvementStock::query()
            ->where('source_type', EcartRepartition::class)
            ->whereIn('source_id', $parts->pluck('id'))
            ->where('type', 'sortie')
            ->whereNull('annule_par_id')
            ->pluck('quantite', 'source_id');

        $quantites = [];
        foreach ($parts as $part) {
            $ligneId = (string) $part->saisie->ligne_id;
            $quantites[$ligneId] = ($quantites[$ligneId] ?? 0) + (int) ($sorties[$part->id] ?? 0);
        }

        return $quantites;
    }

    /** Casse et Détérioration sous le motif de stock Casse ; Perte sous Perte. */
    public static function motifStock(MotifEcart $motif): MotifAjustementStock
    {
        return $motif === MotifEcart::PERTE ? MotifAjustementStock::PERTE : MotifAjustementStock::CASSE;
    }

    /** @return Collection<int, EcartRepartition> */
    private static function partsEnPerte(Model $operation)
    {
        return EcartRepartition::query()
            ->with('saisie')
            ->where('traitement', TraitementEcart::PERTE->value)
            ->whereHas('saisie', fn ($q) => $q
                ->where('operation_type', $operation->getMorphClass())
                ->where('operation_id', $operation->getKey())
                ->whereIn('etape', [EtapeEcart::CHARGEMENT_VENTE->value, EtapeEcart::CHARGEMENT_TRANSFERT->value]))
            ->get();
    }

    private static function gereStock(string $varianteId): bool
    {
        return (bool) ProduitVariante::with('produit.produitType')->find($varianteId)?->produit?->produitType?->gere_stock;
    }

    private static function exigerTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Les pertes du chargement sortent dans la transaction de l\'étape.');
        }
    }
}
