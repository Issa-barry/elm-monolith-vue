<?php

namespace App\Http\Controllers\Stock\Transferts;

use App\Http\Controllers\Controller;
use App\Models\TransfertStock;
use App\Support\Documents\BonTransfertStockDocument;
use App\Support\Documents\DocumentPdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PdfTransfertStockController extends Controller
{
    public function __invoke(Request $request, TransfertStock $transfert): Response
    {
        abort_unless($transfert->organization_id === $request->user()->organization_id, 404);
        $this->authorize('view', $transfert);

        $transfert->load('organization');

        return DocumentPdfRenderer::reponse(BonTransfertStockDocument::depuis($transfert, $transfert->organization), $request->boolean('preview'));
    }
}
