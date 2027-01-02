<?php

namespace App\Http\Controllers\Depenses;

use App\Enums\CategorieDepense;
use App\Enums\StatutDepense;
use App\Http\Controllers\Controller;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Services\DroitCreationDepenseService;
use App\Support\Depenses\DepenseListingService;
use App\Support\Depenses\DepensePerimetre;
use App\Support\Depenses\ImputationsStockListing;
use App\Support\Depenses\ListeConsolideeDepenses;
use App\Support\Periodes\Periode;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class IndexDepenseController extends Controller
{
    public function __construct(
        private readonly DepenseListingService $listing,
        private readonly DroitCreationDepenseService $droitCreationDepense,
        private readonly DepensePerimetre $perimetre,
        private readonly ListeConsolideeDepenses $consolidee,
        private readonly ImputationsStockListing $imputationsStock,
    ) {}

    public function __invoke(Request $request): Response
    {
        $this->authorize('viewAny', Depense::class);
        $request->validate([
            'origine' => ['nullable', 'string', Rule::in(ListeConsolideeDepenses::ORIGINES)],
            // Le statut d'imputation ne concerne que les sorties de stock : avec les dépenses saisies
            // seules, il est refusé avec un message plutôt qu'ignoré en silence.
            'statut_imputation' => [
                'nullable', 'string', Rule::in(ImputationsStockListing::STATUTS_IMPUTATION),
                'prohibited_unless:origine,'.ListeConsolideeDepenses::STOCK.','.ListeConsolideeDepenses::TOUTES,
            ],
        ], [
            'origine.in' => 'Origine inconnue : choisissez Dépenses saisies, Issues du stock ou Toutes.',
            'statut_imputation.in' => "Statut d'imputation inconnu.",
            'statut_imputation.prohibited_unless' => "Le statut d'imputation ne concerne que les sorties de stock : choisissez l'origine Issues du stock ou Toutes.",
        ]);

        $user = auth()->user();
        $orgId = $user->organization_id;
        $periode = Periode::depuisRequeteValidee($request);
        $filters = $request->only(['search', 'type', 'statut', 'categorie', 'vehicule', 'concerne', 'telephone_concerne', 'montant', 'proprietaire_id', 'vehicule_ids']);
        if (isset($filters['vehicule_ids'])) {
            $filters['vehicule_ids'] = array_values(array_filter((array) $filters['vehicule_ids']));
        }
        $siteIds = $this->perimetre->sitesFiltres($user, (array) $request->input('site_ids', []));

        // Origine (ADR 0083) : `saisies` par défaut, la liste actuelle à l'identique (DEPIMP-001) ;
        // `stock` et `toutes` ajoutent les imputations issues du stock, lues depuis les bons.
        $origine = (string) ($request->input('origine') ?: ListeConsolideeDepenses::SAISIES);
        $droitValidation = $this->droitCreationDepense->droitValidationPour($user, $orgId);
        $statsImputationsStock = null;
        $filtresRenvoyes = array_merge($filters, ['site_ids' => $siteIds ?? []], $periode->valeursFiltre());

        if ($origine === ListeConsolideeDepenses::SAISIES) {
            // Statistiques : seule requête de la liste à indication d'index (DepenseListingService::queryStatistiques).
            $stats = $this->consolidee->statistiquesDepenses($user, $filters, $siteIds, $periode);

            // Total de la pagination repris des statistiques (même requête, mêmes filtres) : une lecture
            // complète de la période en moins à chaque affichage (docs/depenses-filtres.md).
            $paginator = $this->listing->query($user, $filters, $siteIds, $periode)
                ->with(['depenseType', 'site', 'user', 'validateur', 'commandeVente:id,reference', 'transfertLogistique:id,reference'])
                ->paginate(30, total: $stats['total'])
                ->withQueryString();

            [$beneficiaireCache, $vehiculeInfoCache] = $this->listing->preloadBeneficiaires($paginator->items());
            $depenses = $paginator->through(fn (Depense $d) => $this->listing->transform($d, $beneficiaireCache, $vehiculeInfoCache, $user, $droitValidation));
        } else {
            $filtresConsolides = array_merge($filters, $request->only('statut_imputation'));
            $resultat = $this->consolidee->lister(
                $origine,
                $user,
                $filtresConsolides,
                $siteIds,
                (array) $request->input('site_ids', []),
                $periode,
                (int) $request->input('page', 1),
                $droitValidation,
            );
            $depenses = $resultat['paginator']->withQueryString();
            $stats = $resultat['stats'];
            $statsImputationsStock = $resultat['stats_imputations_stock'];
            $filtresRenvoyes = array_merge($filtresRenvoyes, ['origine' => $origine], $request->only('statut_imputation'));
        }

        $types = DepenseType::where('organization_id', $orgId)
            ->ordered()
            ->get(['id', 'libelle', 'categorie']);

        return Inertia::render('Depenses/Index', [
            'depenses' => $depenses,
            'types' => $types->map(fn ($t) => ['id' => $t->id, 'libelle' => $t->libelle, 'categorie' => $t->categorie->value]),
            // Filtre Agence : agences du périmètre de consultation, calculé par le serveur.
            'sites' => $this->perimetre->sitesProposes($user),
            'voit_toutes_agences' => $this->perimetre->voitToutesLesAgences($user),
            'proprietaires' => $this->listing->optionsProprietaires($orgId),
            'vehicules' => $this->listing->optionsVehicules($orgId),
            'categories' => CategorieDepense::options(),
            'statuts' => StatutDepense::options(),
            'filters' => $filtresRenvoyes,
            'stats' => $stats,
            'can_create' => $user->can('depenses.create'),
            // ADR 0083 : choix de l'origine proposé seulement avec la permission des bons (DEPIMP-023).
            'origine' => $origine,
            'peut_voir_imputations_stock' => $this->imputationsStock->peutVoir($user),
            'statuts_imputation' => ImputationsStockListing::optionsStatutsImputation(),
            'stats_imputations_stock' => $statsImputationsStock,
        ]);
    }
}
