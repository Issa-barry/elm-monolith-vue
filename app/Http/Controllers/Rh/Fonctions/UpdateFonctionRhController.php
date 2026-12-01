<?php

namespace App\Http\Controllers\Rh\Fonctions;

use App\Http\Controllers\Controller;
use App\Models\FonctionRh;
use App\Services\Rh\FonctionRhNamingService;
use App\Support\Rh\DroitsFonctionRh;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class UpdateFonctionRhController extends Controller
{
    public function __construct(private readonly FonctionRhNamingService $naming) {}

    public function __invoke(Request $request, FonctionRh $fonctionRh): RedirectResponse
    {
        abort_unless(DroitsFonctionRh::canManage(), 403);
        DroitsFonctionRh::authorizeSameOrganization($fonctionRh);

        $data = $request->validate([
            'libelle' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:10'],
        ]);

        $orgId = $fonctionRh->organization_id;

        if ($this->naming->libelleTaken($data['libelle'], $orgId, $fonctionRh->id)) {
            throw ValidationException::withMessages([
                'libelle' => "Une fonction équivalente existe déjà (« {$data['libelle']} ») — choisissez un libellé différent.",
            ]);
        }

        $code = filled($data['code'] ?? null) ? $this->naming->normalizeTrinome($data['code']) : null;

        if ($code !== null && $this->naming->codeTaken($code, $orgId, $fonctionRh->id)) {
            throw ValidationException::withMessages([
                'code' => "Ce trinôme est déjà utilisé par une autre fonction (« {$code} »).",
            ]);
        }

        $fonctionRh->update([
            'libelle' => $data['libelle'],
            'code' => $code ?? $fonctionRh->code,
        ]);

        return back()->with('success', 'Fonction mise à jour.');
    }
}
