<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Enums\DestinationSortie;
use App\Enums\StatutSortieStock;
use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\Vehicule;
use App\Services\Stock\RetenuesSortiesStockService;
use App\Support\Periodes\Periode;
use App\Support\Stock\Sorties\PerimetreConsultationSorties;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Onglet « Pièces » de la fiche véhicule (ADR 0079, STK-068) : les lignes des sorties remises vers
 * ce véhicule, avec la valeur et le propriétaire figés à la remise et les quantités retournées.
 * Visible avec `vehicules.read` et `sorties-stock.read`, dans le périmètre de consultation des
 * sorties. Période sur la date d'intervention (moteur des périodes, ADR 0057).
 */
class PiecesVehiculeController extends Controller
{
    private const PAR_PAGE = 20;

    public function __invoke(Request $request, Vehicule $vehicule, PerimetreConsultationSorties $perimetre): JsonResponse
    {
        $this->authorize('view', $vehicule);
        $this->authorize('viewAny', SortieStock::class);

        $periode = Periode::depuisRequeteValidee($request);

        $sorties = $perimetre->appliquer(SortieStock::query(), $request->user())
            ->where('destination', DestinationSortie::VEHICULE->value)
            ->where('vehicule_id', $vehicule->id)
            ->where('statut', StatutSortieStock::REMISE->value);
        $periode->appliquer($sorties, 'date_intervention', colonneDate: true);

        $paginator = SortieStockLigne::query()
            ->select('sortie_stock_lignes.*')
            ->join('sorties_stock', 'sorties_stock.id', '=', 'sortie_stock_lignes.sortie_stock_id')
            ->whereIn('sortie_stock_lignes.sortie_stock_id', $sorties->select('sorties_stock.id'))
            ->with('sortie')
            ->orderByDesc('sorties_stock.date_intervention')
            ->orderByDesc('sorties_stock.numero')
            ->orderBy('sortie_stock_lignes.id')
            ->paginate(self::PAR_PAGE);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (SortieStockLigne $ligne) => self::ligne($ligne))->values(),
            'total' => $paginator->total(),
            'par_page' => $paginator->perPage(),
            'page' => $paginator->currentPage(),
            'periode' => [...$periode->pourFront(), 'libelle' => $periode->libelle()],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function ligne(SortieStockLigne $ligne): array
    {
        $sortie = $ligne->sortie;

        return [
            'id' => $ligne->id,
            'sortie_id' => $sortie->id,
            'numero' => $sortie->numero,
            'date_intervention' => $sortie->date_intervention?->format('d/m/Y'),
            'produit' => $ligne->libelle_snapshot,
            'reference' => $ligne->reference_snapshot,
            'numero_serie' => $ligne->numero_serie,
            'repere' => $ligne->repere,
            'quantite' => $ligne->quantite,
            'qte_retournee' => $ligne->qte_retournee,
            // Valeur figée à la remise (STK-046) ; null pour une variante sans valorisation.
            'valeur' => $ligne->montant !== null ? (float) $ligne->montant : null,
            'proprietaire_nom' => $sortie->proprietaire_nom,
            // Statut de retenue sur les fiches du propriétaire (STK-064).
            'retenue' => app(RetenuesSortiesStockService::class)->libelle($sortie),
        ];
    }
}
