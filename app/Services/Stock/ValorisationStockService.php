<?php

namespace App\Services\Stock;

use App\Enums\NatureValorisation;
use App\Enums\StatutTransfert;
use App\Enums\StatutTransfertStock;
use App\Models\CommandeAchat;
use App\Models\MouvementStock;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\TransfertLigne;
use App\Models\TransfertStockLigne;
use App\Models\User;
use App\Models\ValorisationOuverture;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Valorisation du stock au coût unitaire moyen pondéré (CUMP), à l'échelle de l'organisation
 * (ADR 0079, STK-020 à STK-027). Ce n'est pas un second moteur de stock : la quantité physique
 * reste gérée par MouvementStockService::appliquer(), qui appelle valoriser() pour chaque
 * mouvement.
 *
 * - Seule une variante « ouverte » est valorisée (ligne de `variante_valorisations`). Une variante
 *   non ouverte n'a aucune valeur : ses mouvements restent sans valeur, exactement comme avant.
 * - Quantité valorisée = somme des stocks des sites + quantité en transit (STK-020) ; la valeur
 *   valorisée suit la même définition.
 * - Ordre des verrous : stock du site (appliquer()), puis produit, puis valorisation. Le verrou du
 *   produit est celui que la resynchronisation de `produits.qte_stock` prend déjà à chaque
 *   mouvement : aucun ordre de verrouillage nouveau n'est introduit. Une ouverture prend le verrou du
 *   produit en premier, dans sa propre transaction : tout mouvement de la variante attend sa fin,
 *   puis voit la valorisation créée et la met à jour.
 */
class ValorisationStockService
{
    private const ECHELLE_CUMP = 4;

    private const ECHELLE_VALEUR = 2;

    /**
     * Valorise un mouvement en cours d'écriture : met à jour la valorisation de la variante et
     * renvoie les colonnes de valeur du mouvement. Renvoie [] si la variante n'est pas ouverte.
     * À appeler dans la transaction du mouvement, après la mise à jour du stock du site.
     *
     * @param  int  $deltaSites  variation du stock du site (+quantité pour une entrée, −quantité pour une sortie)
     * @return array<string, mixed>
     */
    public static function valoriser(string $produitId, string $varianteId, int $deltaSites, int $quantite, ContexteValorisation $contexte): array
    {
        Produit::whereKey($produitId)->lockForUpdate()->value('id');

        $valorisation = VarianteValorisation::where('produit_variante_id', $varianteId)->lockForUpdate()->first();
        if ($valorisation === null) {
            return [];
        }

        $quantiteAvant = $valorisation->quantite;
        $valeurAvant = BigDecimal::of((string) $valorisation->valeur);
        $cump = BigDecimal::of((string) $valorisation->cump);
        $nouveauCump = $cump;

        switch ($contexte->nature) {
            case NatureValorisation::ACHAT:
                $variation = $deltaSites;
                $unite = BigDecimal::of((string) $contexte->cout);
                // STK-021 : stock valorisé nul ou négatif → le CUMP repart du coût reçu.
                if ($quantiteAvant <= 0) {
                    $nouveauCump = $unite;
                    $valeurApres = $unite->multipliedBy($quantiteAvant + $variation);
                } else {
                    $valeurApres = $valeurAvant->plus($unite->multipliedBy($variation));
                }
                break;

            case NatureValorisation::RETOUR:
                $variation = $deltaSites + $contexte->deltaTransit;
                $unite = self::valeurUnitaireDOrigine($contexte->origine) ?? $cump;
                $valeurApres = $valeurAvant->plus($unite->multipliedBy($variation));
                break;

            case NatureValorisation::ANNULATION:
                $unite = self::valeurUnitaireAnnulee($contexte, $cump);
                [$variation, $ecart] = self::effetAnnulation($contexte, $deltaSites, $cump);
                $valeurApres = $valeurAvant->plus($ecart);
                break;

            default: // TRANSFERT, STANDARD
                $variation = $deltaSites + $contexte->deltaTransit;
                $unite = $cump;
                $valeurApres = $valeurAvant->plus($cump->multipliedBy($variation));
        }

        $quantiteApres = $quantiteAvant + $variation;
        // Aucun reliquat d'arrondi sur un stock épuisé : la dernière sortie emporte toute la valeur.
        $valeurApres = $quantiteApres === 0 ? BigDecimal::zero() : $valeurApres->toScale(self::ECHELLE_VALEUR, RoundingMode::HalfUp);
        if ($quantiteApres > 0) {
            $nouveauCump = $valeurApres->dividedBy($quantiteApres, self::ECHELLE_CUMP, RoundingMode::HalfUp);
        }

        $valorisation->update([
            'quantite' => $quantiteApres,
            'valeur' => (string) $valeurApres,
            'cump' => (string) $nouveauCump->toScale(self::ECHELLE_CUMP, RoundingMode::HalfUp),
        ]);

        $unite = $unite->toScale(self::ECHELLE_CUMP, RoundingMode::HalfUp);

        return [
            'nature_valorisation' => $contexte->nature->value,
            'valeur_unitaire' => (string) $unite,
            'valeur_totale' => (string) $unite->multipliedBy($quantite)->toScale(self::ECHELLE_VALEUR, RoundingMode::HalfUp),
            'valorisation_quantite' => $variation,
            'valorisation_valeur' => (string) $valeurApres->minus($valeurAvant)->toScale(self::ECHELLE_VALEUR, RoundingMode::HalfUp),
        ];
    }

    /**
     * Variation de quantité et de valeur d'un contre-mouvement, partagée par valoriser() et par
     * l'aperçu d'une annulation (EffetCompensationService) : effet exact du mouvement annulé, inversé,
     * ou, pour une annulation calculée depuis l'état, quantité retirée à sa valeur unitaire. Un
     * mouvement sans valeur est repris au coût moyen du moment.
     *
     * @return array{int, BigDecimal}
     */
    public static function effetAnnulation(ContexteValorisation $contexte, int $deltaSites, BigDecimal $cump): array
    {
        $annule = $contexte->mouvementAnnule;

        if (! $contexte->calculerDepuisEtat && $annule?->valorisation_quantite !== null) {
            return [-$annule->valorisation_quantite, BigDecimal::of((string) $annule->valorisation_valeur)->negated()];
        }

        $variation = $deltaSites + $contexte->deltaTransit;

        return [$variation, self::valeurUnitaireAnnulee($contexte, $cump)->multipliedBy($variation)];
    }

    private static function valeurUnitaireAnnulee(ContexteValorisation $contexte, BigDecimal $cump): BigDecimal
    {
        $unitaire = $contexte->mouvementAnnule?->valeur_unitaire;

        return $unitaire !== null ? BigDecimal::of((string) $unitaire) : $cump;
    }

    /**
     * Lecture sans verrou : une valorisation n'est jamais supprimée, une réponse positive est donc
     * définitive.
     */
    public static function estOuverte(string $varianteId): bool
    {
        return VarianteValorisation::where('produit_variante_id', $varianteId)->exists();
    }

    /**
     * Quantité d'une ligne de transfert logistique effectivement sortie du site source (sortie
     * active), base du transit de la ligne.
     */
    public static function quantiteSortieTransfert(TransfertLigne $ligne, string $siteSourceId): int
    {
        return (int) MouvementStock::where('source_type', TransfertLigne::class)
            ->where('source_id', $ligne->id)
            ->where('site_id', $siteSourceId)
            ->where('type', 'sortie')
            ->whereNull('annule_par_id')
            ->sum('quantite');
    }

    /**
     * Quantité en transit d'une variante (STK-020, STK-031) : pour chaque ligne d'un transfert
     * logistique parti et non réceptionné, quantité sortie du site source moins quantité revenue au
     * site source. Une ligne réceptionnée n'est plus en transit : ce qui n'a pas été reçu est une
     * perte. S'y ajoutent les transferts de stock expédiés et non reçus (lot 5) : toute leur quantité
     * expédiée.
     */
    public static function quantiteEnTransit(string $varianteId, string $organizationId): int
    {
        return self::quantiteEnTransitLogistique($varianteId, $organizationId)
            + (int) TransfertStockLigne::query()
                ->where('produit_variante_id', $varianteId)
                ->where('organization_id', $organizationId)
                ->whereHas('transfert', fn ($q) => $q->where('statut', StatutTransfertStock::EXPEDIE->value))
                ->sum('qte_expediee');
    }

    private static function quantiteEnTransitLogistique(string $varianteId, string $organizationId): int
    {
        $sortie = MouvementStock::query()
            ->selectRaw('COALESCE(SUM(mouvements_stock.quantite), 0)')
            ->where('mouvements_stock.source_type', TransfertLigne::class)
            ->whereColumn('mouvements_stock.source_id', 'transfert_lignes.id')
            ->whereColumn('mouvements_stock.site_id', 'transferts_logistiques.site_source_id')
            ->where('mouvements_stock.type', 'sortie')
            ->whereNull('mouvements_stock.annule_par_id');

        return (int) DB::table('transfert_lignes')
            ->join('transferts_logistiques', 'transferts_logistiques.id', '=', 'transfert_lignes.transfert_logistique_id')
            ->where('transfert_lignes.variante_id', $varianteId)
            ->where('transferts_logistiques.organization_id', $organizationId)
            ->where('transferts_logistiques.statut', StatutTransfert::TRANSIT->value)
            ->select(['transfert_lignes.quantite_retournee'])
            ->selectSub($sortie, 'sortie')
            ->get()
            ->sum(fn ($ligne) => (int) $ligne->sortie - (int) $ligne->quantite_retournee);
    }

    /**
     * Quantités physiques constatées pour une variante : par site, total des sites, transit.
     *
     * @return array{sites: list<array{site_id: string, site_nom: string|null, quantite: int}>, quantite_sites: int, quantite_transit: int, quantite: int}
     */
    public static function etatQuantites(string $varianteId, string $organizationId): array
    {
        $sites = VarianteStock::where('produit_variante_id', $varianteId)
            ->where('organization_id', $organizationId)
            ->with('site:id,nom')
            ->orderBy('site_id')
            ->get()
            ->map(fn (VarianteStock $s) => [
                'site_id' => $s->site_id,
                'site_nom' => $s->site?->nom,
                'quantite' => (int) $s->qte_stock,
            ])
            ->values()
            ->all();

        $quantiteSites = array_sum(array_column($sites, 'quantite'));
        $transit = self::quantiteEnTransit($varianteId, $organizationId);

        return [
            'sites' => $sites,
            'quantite_sites' => $quantiteSites,
            'quantite_transit' => $transit,
            'quantite' => $quantiteSites + $transit,
        ];
    }

    /**
     * Ouverture déclarée de la valorisation d'une variante (stock initial) : fixe le CUMP de la
     * quantité existante. Ne crée, ne modifie ni ne déplace aucun stock, et n'écrit aucune écriture
     * comptable. Refusée si la variante est déjà ouverte, si son produit ne gère pas de stock, si
     * la quantité de l'organisation est négative ou si elle a changé depuis son affichage.
     *
     * Transaction propre, dont la première requête verrouille le produit : les quantités lues
     * ensuite incluent tout mouvement validé avant ce verrou, et tout mouvement en cours attend la
     * fin de l'ouverture puis la met à jour.
     */
    public static function ouvrir(
        ProduitVariante $variante,
        string $cump,
        string $motif,
        ?string $justificatif,
        int $quantiteAttendue,
        User $auteur,
    ): VarianteValorisation {
        return DB::transaction(function () use ($variante, $cump, $motif, $justificatif, $quantiteAttendue, $auteur) {
            $produit = Produit::whereKey($variante->produit_id)->lockForUpdate()->firstOrFail();

            if (! $produit->produitType?->gere_stock) {
                throw ValidationException::withMessages(['variante_id' => 'Ce produit ne gère pas de stock : il n\'a pas de valorisation.']);
            }
            if (VarianteValorisation::where('produit_variante_id', $variante->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['variante_id' => 'La valorisation de cette variante est déjà ouverte.']);
            }

            $etat = self::etatQuantites($variante->id, $produit->organization_id);

            if ($etat['quantite'] !== $quantiteAttendue) {
                throw ValidationException::withMessages([
                    'quantite_attendue' => "Le stock a changé depuis l'affichage : {$quantiteAttendue} attendus, {$etat['quantite']} constatés (sites et transit). Vérifiez les quantités puis recommencez.",
                ]);
            }
            if ($etat['quantite'] < 0) {
                throw ValidationException::withMessages([
                    'quantite_attendue' => "Le stock de l'organisation est négatif ({$etat['quantite']}) : régularisez-le par un ajustement d'inventaire avant d'ouvrir la valorisation.",
                ]);
            }

            return self::creer($produit, $variante->id, $etat, BigDecimal::of($cump), ValorisationOuverture::ORIGINE_DECLAREE, [
                'motif' => $motif,
                'justificatif' => $justificatif,
                'created_by' => $auteur->id,
            ]);
        });
    }

    /**
     * Ouverture à la première réception d'achat : seulement si la variante n'est pas ouverte et que
     * la quantité de l'organisation (sites + transit) est nulle ou négative — elle n'a alors aucune
     * valeur inconnue. Le CUMP de départ est le coût de la ligne de commande ; la réception le
     * confirme ensuite (STK-021). Un stock positif sans valeur n'est jamais ouvert ici : il faut une
     * ouverture déclarée.
     *
     * Transaction propre, à appeler AVANT la transaction de la réception (même raison que ouvrir()).
     */
    public static function ouvrirAvantReceptionAchat(string $varianteId, string $cout, CommandeAchat $commande, ?string $auteurId): ?VarianteValorisation
    {
        $produitId = ProduitVariante::whereKey($varianteId)->value('produit_id');
        if ($produitId === null || self::estOuverte($varianteId)) {
            return null;
        }

        return DB::transaction(function () use ($produitId, $varianteId, $cout, $commande, $auteurId) {
            $produit = Produit::whereKey($produitId)->lockForUpdate()->firstOrFail();

            if (! $produit->produitType?->gere_stock
                || $produit->organization_id !== $commande->organization_id
                || VarianteValorisation::where('produit_variante_id', $varianteId)->lockForUpdate()->exists()) {
                return null;
            }

            $etat = self::etatQuantites($varianteId, $produit->organization_id);
            if ($etat['quantite'] > 0) {
                return null;
            }

            return self::creer($produit, $varianteId, $etat, BigDecimal::of($cout), ValorisationOuverture::ORIGINE_RECEPTION_ACHAT, [
                'motif' => "Première réception d'achat (commande {$commande->reference})",
                'source_type' => CommandeAchat::class,
                'source_id' => $commande->id,
                'created_by' => $auteurId,
            ]);
        });
    }

    /**
     * Valorisation des variantes d'un produit, pour l'affichage. Une variante non ouverte est
     * absente du résultat.
     *
     * @param  list<string>  $varianteIds
     * @return Collection<string, array<string, mixed>>
     */
    public static function resumePourVariantes(array $varianteIds, string $organizationId): Collection
    {
        $ouvertures = ValorisationOuverture::whereIn('produit_variante_id', $varianteIds)
            ->with('createur.personne')
            ->get()
            ->keyBy('produit_variante_id');

        return VarianteValorisation::whereIn('produit_variante_id', $varianteIds)
            ->where('organization_id', $organizationId)
            ->get()
            ->mapWithKeys(function (VarianteValorisation $v) use ($ouvertures, $organizationId) {
                $ouverture = $ouvertures->get($v->produit_variante_id);

                return [$v->produit_variante_id => [
                    'quantite' => $v->quantite,
                    'quantite_transit' => self::quantiteEnTransit($v->produit_variante_id, $organizationId),
                    'valeur' => (float) $v->valeur,
                    'cump' => (float) $v->cump,
                    'ouverte_le' => $v->ouverte_le?->toISOString(),
                    'origine' => $ouverture?->libelleOrigine(),
                    'ouverte_par' => $ouverture?->createur
                        ? trim(($ouverture->createur->prenom ?? '').' '.($ouverture->createur->nom ?? ''))
                        : null,
                ]];
            });
    }

    /**
     * @param  array{sites: list<array<string, mixed>>, quantite_sites: int, quantite_transit: int, quantite: int}  $etat
     * @param  array<string, mixed>  $trace
     */
    private static function creer(Produit $produit, string $varianteId, array $etat, BigDecimal $cump, string $origine, array $trace): VarianteValorisation
    {
        $cump = $cump->toScale(self::ECHELLE_CUMP, RoundingMode::HalfUp);
        $valeur = $cump->multipliedBy($etat['quantite'])->toScale(self::ECHELLE_VALEUR, RoundingMode::HalfUp);

        ValorisationOuverture::create([
            'organization_id' => $produit->organization_id,
            'produit_variante_id' => $varianteId,
            'origine' => $origine,
            'quantite_sites' => $etat['quantite_sites'],
            'quantite_transit' => $etat['quantite_transit'],
            'quantite' => $etat['quantite'],
            'cump' => (string) $cump,
            'valeur' => (string) $valeur,
            'detail_sites' => $etat['sites'],
        ] + $trace);

        return VarianteValorisation::create([
            'organization_id' => $produit->organization_id,
            'produit_variante_id' => $varianteId,
            'quantite' => $etat['quantite'],
            'valeur' => (string) $valeur,
            'cump' => (string) $cump,
            'ouverte_le' => now(),
        ]);
    }

    /**
     * Valeur unitaire de la sortie dont la marchandise revient (STK-022 b) ; null si cette sortie
     * n'a pas été valorisée (antérieure à l'ouverture) : le retour est alors valorisé au CUMP.
     *
     * @param  array{source_type: string, source_id: string, site_id: string}|null  $origine
     */
    private static function valeurUnitaireDOrigine(?array $origine): ?BigDecimal
    {
        if ($origine === null) {
            return null;
        }

        $valeur = MouvementStock::where('source_type', $origine['source_type'])
            ->where('source_id', $origine['source_id'])
            ->where('site_id', $origine['site_id'])
            ->where('type', 'sortie')
            ->whereNotNull('valeur_unitaire')
            ->orderBy('occurrence')
            ->value('valeur_unitaire');

        return $valeur !== null ? BigDecimal::of((string) $valeur) : null;
    }
}
