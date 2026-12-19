<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Support\Documents\BonSortieStockDocument;
use App\Support\Documents\DocumentPdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PdfSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie): Response
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('view', $sortie);

        $sortie->load('organization');

        return DocumentPdfRenderer::reponse(BonSortieStockDocument::depuis($sortie, $sortie->organization), $request->boolean('preview'));
    }
}
