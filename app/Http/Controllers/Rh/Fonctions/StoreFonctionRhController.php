<?php

namespace App\Http\Controllers\Rh\Fonctions;

use App\Http\Controllers\Controller;
use App\Models\FonctionRh;
use App\Services\Rh\FonctionRhNamingService;
use App\Support\Rh\DroitsFonctionRh;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class StoreFonctionRhController extends Controller
{
    public function __construct(private readonly FonctionRhNamingService $naming) {}

    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(DroitsFonctionRh::canManage(), 403);

        $orgId = auth()->user()->organization_id;
        abort_if(! $orgId, 403, "Votre compte n'est associé à aucune organisation.");

        $data = $request->validate([
            'libelle' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:10'],
        ]);

        if ($this->naming->libelleTaken($data['libelle'], $orgId)) {
            throw ValidationException::withMessages([
                'libelle' => "Une fonction équivalente existe déjà (« {$data['libelle']} ») — choisissez un libellé différent.",
            ]);
        }

        $code = filled($data['code'] ?? null)
            ? $this->naming->normalizeTrinome($data['code'])
            : null;

        if ($code !== null && $this->naming->codeTaken($code, $orgId)) {
            throw ValidationException::withMessages([
                'code' => "Ce trinôme est déjà utilisé par une autre fonction (« {$code} »).",
            ]);
        }

        $fonction = FonctionRh::create([
            'organization_id' => $orgId,
            'libelle' => $data['libelle'],
            'code' => $code ?? $this->naming->uniqueTrinome($data['libelle'], $orgId),
            'is_active' => true,
        ]);

        // Toujours back() + flash de l'id créé, jamais de redirection vers une autre page : la
        // création se fait exclusivement en popup (écran Fonctions RH ou sélecteur embarqué dans
        // un formulaire Employé/validation de compte), mirroring StoreCategorieController.
        return back()
            ->with('success', 'Fonction créée.')
            ->with('created_fonction_rh_id', $fonction->id);
    }
}
