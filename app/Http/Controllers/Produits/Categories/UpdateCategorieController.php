<?php

namespace App\Http\Controllers\Produits\Categories;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Produits\UpdateCategorieRequest;
use App\Models\Categorie;
use App\Services\AuditLogService;
use App\Support\Produits\CategorieAuditSnapshot;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class UpdateCategorieController extends Controller
{
    public function __construct(private readonly AuditLogService $auditService) {}

    public function __invoke(UpdateCategorieRequest $request, Categorie $categorie): RedirectResponse
    {
        $this->authorize('update', $categorie);

        // Verrou de la catégorie (ADR 0079, STK-013) : une étape de sortie qui relit la chaîne de
        // catégories sous verrou attend la fin de ce changement, ou le voit déjà appliqué.
        DB::transaction(function () use ($request, $categorie) {
            $verrouillee = Categorie::whereKey($categorie->id)->lockForUpdate()->firstOrFail();
            $avant = CategorieAuditSnapshot::pour($verrouillee);

            $verrouillee->update($request->validated());

            [$ancien, $nouveau] = $this->auditService->diffFields($avant, CategorieAuditSnapshot::pour($verrouillee), array_keys($avant));
            if ($ancien !== null || $nouveau !== null) {
                $this->auditService->record($verrouillee, AuditEvent::UPDATED, $request->user(), $ancien, $nouveau);
            }
        });

        return back()->with('success', 'Catégorie mise à jour avec succès.');
    }
}
