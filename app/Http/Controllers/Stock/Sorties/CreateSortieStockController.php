<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\ActivationSortiesStockService;
use App\Support\Stock\Sorties\PresentationSortieStock;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CreateSortieStockController extends Controller
{
    public function __invoke(Request $request, PresentationSortieStock $presentation): Response
    {
        $this->authorize('create', SortieStock::class);
        abort_unless(ActivationSortiesStockService::estActive($request->user()->organization_id), 404);

        return Inertia::render('Stock/Sorties/Form', [
            'sortie' => null,
            'options' => $presentation->optionsFormulaire($request->user()),
        ]);
    }
}
