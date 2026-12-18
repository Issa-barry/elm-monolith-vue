<?php

namespace App\Services\Stock;

use App\Models\MouvementStock;
use App\Models\ValorisationOuverture;
use App\Models\VarianteValorisation;
use Illuminate\Support\Collection;

/**
 * Contrôle de cohérence de la valorisation au CUMP (ADR 0079, STK-027), en lecture seule : pour
 * chaque variante ouverte, compare
 *  - la quantité valorisée aux quantités physiques (stocks des sites + transit) ;
 *  - la quantité et la valeur valorisées au journal (ouverture + effets des mouvements valorisés) ;
 *  - et signale tout mouvement non valorisé écrit après l'ouverture.
 * Aucun écart n'est corrigé : il est seulement listé.
 */
class RapprochementValorisationService
{
    /** Tolérance d'arrondi sur la valeur (GNF). */
    private const TOLERANCE_VALEUR = 0.01;

    /**
     * @return Collection<int, array{organization_id: string, produit_variante_id: string, quantite_valorisee: int, quantite_physique: int, quantite_transit: int, quantite_journal: int, valeur: float, valeur_journal: float, mouvements_non_valorises: int, ecarts: list<string>}>
     */
    public function rapprocher(?string $organizationId = null): Collection
    {
        return VarianteValorisation::query()
            ->when($organizationId, fn ($q) => $q->where('organization_id', $organizationId))
            ->orderBy('organization_id')
            ->orderBy('produit_variante_id')
            ->get()
            ->map(fn (VarianteValorisation $valorisation) => $this->rapprocherVariante($valorisation));
    }

    /**
     * @return array{organization_id: string, produit_variante_id: string, quantite_valorisee: int, quantite_physique: int, quantite_transit: int, quantite_journal: int, valeur: float, valeur_journal: float, mouvements_non_valorises: int, ecarts: list<string>}
     */
    private function rapprocherVariante(VarianteValorisation $valorisation): array
    {
        $varianteId = $valorisation->produit_variante_id;
        $etat = ValorisationStockService::etatQuantites($varianteId, $valorisation->organization_id);
        $ouverture = ValorisationOuverture::where('produit_variante_id', $varianteId)->first();

        // Journal depuis l'ouverture seulement : une valorisation effacée puis rouverte (purge d'un
        // environnement de formation) ne reprend pas les effets de l'ancienne.
        $mouvements = MouvementStock::where('produit_variante_id', $varianteId)
            ->where('organization_id', $valorisation->organization_id)
            ->where('created_at', '>=', $valorisation->ouverte_le);

        $quantiteJournal = (int) ($ouverture?->quantite ?? 0)
            + (int) (clone $mouvements)->whereNotNull('valorisation_quantite')->sum('valorisation_quantite');
        $valeurJournal = round((float) ($ouverture?->valeur ?? 0)
            + (float) (clone $mouvements)->whereNotNull('valorisation_valeur')->sum('valorisation_valeur'), 2);
        $nonValorises = (clone $mouvements)
            ->whereNull('nature_valorisation')
            ->where('created_at', '>', $valorisation->ouverte_le)
            ->count();

        $valeur = (float) $valorisation->valeur;
        $ecarts = [];
        if ($ouverture === null) {
            $ecarts[] = 'ouverture introuvable';
        }
        if ($valorisation->quantite !== $etat['quantite']) {
            $ecarts[] = "quantité valorisée {$valorisation->quantite} ≠ sites + transit {$etat['quantite']}";
        }
        if ($valorisation->quantite !== $quantiteJournal) {
            $ecarts[] = "quantité valorisée {$valorisation->quantite} ≠ journal {$quantiteJournal}";
        }
        if (abs($valeur - $valeurJournal) > self::TOLERANCE_VALEUR) {
            $ecarts[] = "valeur {$valeur} ≠ journal {$valeurJournal}";
        }
        if ($nonValorises > 0) {
            $ecarts[] = "{$nonValorises} mouvement(s) non valorisé(s) après l'ouverture";
        }

        return [
            'organization_id' => $valorisation->organization_id,
            'produit_variante_id' => $varianteId,
            'quantite_valorisee' => $valorisation->quantite,
            'quantite_physique' => $etat['quantite'],
            'quantite_transit' => $etat['quantite_transit'],
            'quantite_journal' => $quantiteJournal,
            'valeur' => $valeur,
            'valeur_journal' => $valeurJournal,
            'mouvements_non_valorises' => $nonValorises,
            'ecarts' => $ecarts,
        ];
    }
}
