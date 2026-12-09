<?php

namespace App\Http\Controllers\Depenses\Types;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDepenseTypeRequest;
use App\Models\DepenseType;
use App\Support\Depenses\RegistreTypesDepense;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StoreDepenseTypeController extends Controller
{
    public function __invoke(StoreDepenseTypeRequest $request): RedirectResponse
    {
        $this->authorize('create', DepenseType::class);

        $orgId = auth()->user()->organization_id;

        try {
            DB::transaction(function () use ($request, $orgId) {
                RegistreTypesDepense::verrouiller($orgId);

                // Revérifié sous verrou : un même libellé a pu être créé depuis la validation.
                $existant = RegistreTypesDepense::typeDuMemeLibelle($orgId, $request->libelle);
                if ($existant) {
                    throw ValidationException::withMessages(['libelle' => RegistreTypesDepense::messageDoublon($existant)]);
                }

                DepenseType::create([
                    ...$request->validated(),
                    'organization_id' => $orgId,
                    'code' => RegistreTypesDepense::genererCode($request->libelle, $orgId),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return back()->withErrors([
                'libelle' => 'Un type de dépense portant ce libellé existe déjà dans cette organisation.',
            ]);
        }

        return back()->with('success', 'Type de dépense créé.');
    }
}
