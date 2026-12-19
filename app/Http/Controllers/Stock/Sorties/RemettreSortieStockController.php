<?php

namespace App\Http\Controllers\Stock\Sorties;

use App\Http\Controllers\Controller;
use App\Models\SortieStock;
use App\Services\Stock\SortieStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RemettreSortieStockController extends Controller
{
    public function __invoke(Request $request, SortieStock $sortie, SortieStockService $service): RedirectResponse
    {
        abort_unless($sortie->organization_id === $request->user()->organization_id, 404);
        $this->authorize('remettre', $sortie);

        $data = $request->validate(
            ['date_remise' => ['required', 'date', 'before_or_equal:today']],
            [
                'date_remise.required' => 'La date de remise est obligatoire.',
                'date_remise.before_or_equal' => 'La date de remise ne peut pas être dans le futur.',
            ],
        );
        $service->remettre($sortie, $request->user(), $data['date_remise']);

        return back()->with('success', 'Sortie remise : le stock du site a été diminué.');
    }
}
