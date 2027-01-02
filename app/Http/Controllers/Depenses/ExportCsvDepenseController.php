<?php

namespace App\Http\Controllers\Depenses;

use App\Http\Controllers\Controller;
use App\Models\Depense;
use App\Support\Depenses\DepenseListingService;
use App\Support\Depenses\DepensePerimetre;
use App\Support\Depenses\ExportCsvDepensesConsolidees;
use App\Support\Depenses\ListeConsolideeDepenses;
use App\Support\Depenses\OrigineDepenses;
use App\Support\Periodes\Periode;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportCsvDepenseController extends Controller
{
    public function __construct(
        private readonly DepenseListingService $listing,
        private readonly DepensePerimetre $perimetre,
        private readonly ListeConsolideeDepenses $consolidee,
    ) {}

    public function __invoke(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Depense::class);
        // Origine (ADR 0083) : `saisies` par défaut, fichier actuel à l'identique (DEPIMP-033).
        $origine = OrigineDepenses::depuisRequeteValidee($request);

        $user = auth()->user();
        $periode = Periode::depuisRequeteValidee($request);
        $filters = $request->only(['search', 'type', 'statut', 'categorie', 'vehicule', 'concerne', 'telephone_concerne', 'montant', 'proprietaire_id', 'vehicule_ids']);
        $siteIds = $this->perimetre->sitesFiltres($user, (array) $request->input('site_ids', []));

        $filename = 'depenses-'.now()->format('Y-m-d').'.csv';

        if ($origine !== ListeConsolideeDepenses::SAISIES) {
            $lignes = $this->consolidee->toutesLesLignes(
                $origine,
                $user,
                array_merge($filters, $request->only('statut_imputation')),
                $siteIds,
                (array) $request->input('site_ids', []),
                $periode,
            )['fusion'];

            return response()->streamDownload(function () use ($lignes) {
                $handle = fopen('php://output', 'w');
                fwrite($handle, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
                fputcsv($handle, ExportCsvDepensesConsolidees::ENTETES, ';');
                foreach ($lignes as $ligne) {
                    fputcsv($handle, ExportCsvDepensesConsolidees::ligne($ligne), ';');
                }
                fclose($handle);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $depenses = $this->listing->query($user, $filters, $siteIds, $periode)
            ->with(['depenseType', 'site', 'user', 'validateur', 'commandeVente:id,reference', 'transfertLogistique:id,reference'])
            ->get();

        [$labelCache, $vehiculeInfoCache] = $this->listing->preloadBeneficiaires($depenses->all());

        return response()->streamDownload(function () use ($depenses, $labelCache, $vehiculeInfoCache) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

            fputcsv($handle, ExportCsvDepensesConsolidees::ENTETES_DEPENSES_SAISIES, ';');

            foreach ($depenses as $d) {
                $row = $this->listing->transform($d, $labelCache, $vehiculeInfoCache);
                fputcsv($handle, [
                    $d->id,
                    $row['date_depense'],
                    $row['type']['libelle'] ?? '',
                    $row['type']['categorie_label'] ?? '',
                    $row['beneficiaire_label'] ?? '',
                    $row['beneficiaire_telephone'] ?? '',
                    $row['vehicule_nom'] ?? '',
                    number_format((float) $row['montant'], 0, ',', ' '),
                    '0',
                    $d->statut->label(),
                    $row['site']['nom'] ?? '',
                    $row['user']['name'] ?? '',
                    $row['validateur']['name'] ?? '',
                    $row['commentaire'] ?? '',
                ], ';');
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
