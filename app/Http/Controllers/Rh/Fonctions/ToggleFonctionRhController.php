<?php

namespace App\Http\Controllers\Rh\Fonctions;

use App\Http\Controllers\Controller;
use App\Models\FonctionRh;
use App\Support\Rh\DroitsFonctionRh;
use Illuminate\Http\RedirectResponse;

/** Active/désactive une fonction — jamais de suppression (historique des affectations conservé). */
class ToggleFonctionRhController extends Controller
{
    public function __invoke(FonctionRh $fonctionRh): RedirectResponse
    {
        abort_unless(DroitsFonctionRh::canManage(), 403);
        DroitsFonctionRh::authorizeSameOrganization($fonctionRh);

        $fonctionRh->update(['is_active' => ! $fonctionRh->is_active]);

        return back()->with('success', $fonctionRh->is_active ? 'Fonction activée.' : 'Fonction désactivée.');
    }
}
