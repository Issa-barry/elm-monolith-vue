<?php

namespace App\Http\Controllers\Rh\Fonctions;

use App\Http\Controllers\Controller;
use App\Models\FonctionRh;
use App\Support\Rh\DroitsFonctionRh;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fonctions RH en self-service, strictement isolées par organisation. Accès : permission
 * `rh-referentiels.gerer` (fonctions et services RH), qui remplace depuis le 27/10/2026 le contrôle
 * codé en dur sur le rôle admin_entreprise. Une fonction ne contient jamais de permission.
 *
 * Aucune fonction système, aucune suggestion de profil d'accès (décision finale du 2026-08-21) :
 * chaque organisation construit son propre vocabulaire de zéro. Pas de suppression : une fonction
 * déjà utilisée reste consultable dans l'historique d'un employé, seulement désactivable
 * (is_active) pour de nouvelles affectations.
 */
class IndexFonctionRhController extends Controller
{
    public function __invoke(): Response
    {
        abort_unless(DroitsFonctionRh::canManage(), 403);

        $fonctions = FonctionRh::where('organization_id', auth()->user()->organization_id)
            ->withCount('employes')
            ->orderBy('libelle')
            ->get()
            ->map(fn (FonctionRh $f) => $this->toRow($f));

        return Inertia::render('FonctionsRh/Index', [
            'fonctions' => $fonctions,
        ]);
    }

    private function toRow(FonctionRh $f): array
    {
        return [
            'id' => $f->id,
            'libelle' => $f->libelle,
            'code' => $f->code,
            'is_active' => $f->is_active,
            'employes_count' => $f->employes_count ?? 0,
        ];
    }
}
