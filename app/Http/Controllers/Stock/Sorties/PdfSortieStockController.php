<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Support\Documents\BonSortieStockDocument;
use App\Support\Documents\DocumentPdfRenderer;
use App\Support\Stock\Sorties\JournalConsultationSorties;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PdfSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, JournalConsultationSorties $journal): Response
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('view', $sortie);

        $sortie->load('organization');
        $apercu = $request->boolean('preview');
        $journal->pdf($sortie, $request->user(), $apercu);

        return DocumentPdfRenderer::reponse(BonSortieStockDocument::depuis($sortie, $sortie->organization), $apercu);
    }
}
