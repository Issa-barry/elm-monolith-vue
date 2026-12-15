<?php

namespace App\Http\Controllers\Depenses;

use App\Enums\AuditEvent;
use App\Enums\StatutDepense;
use App\Http\Controllers\Controller;
use App\Models\Depense;
use App\Services\AuditLogService;
use App\Services\Depenses\CommandeCarburantService;
use App\Services\Depenses\FrequenceCarburantService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class SoumettreDepenseController extends Controller
{
    public function __construct(
        private readonly AuditLogService $audit,
        private readonly CommandeCarburantService $commandeCarburant,
        private readonly FrequenceCarburantService $frequenceCarburant,
    ) {}

    public function __invoke(Depense $depense): RedirectResponse
    {
        $this->authorize('view', $depense);

        $submittable = [StatutDepense::BROUILLON, StatutDepense::REJETE, StatutDepense::ANNULE];
        if (! in_array($depense->statut, $submittable, true)) {
            return back()->withErrors(['statut' => 'Cette dépense ne peut pas être soumise.']);
        }

        // ADR 0031 : une dépense dont le type exige une commande (brouillon antérieur à la règle,
        // ou ancienne exception « sans commande ») ne part en validation qu'une fois rattachée.
        if ($depense->depenseType?->commande_obligatoire
            && ! $depense->commande_vente_id
            && ! $depense->transfert_logistique_id) {
            return back()->withErrors(['commande' => 'Rattachez cette dépense à une commande de vente ou à un transfert logistique avant de la soumettre.']);
        }

        // Unicité (DEPCARB-004) : une dépense rejetée ou annulée a libéré sa commande ; si une autre
        // dépense l'a prise entre-temps, celle-ci ne peut pas repartir en validation avec elle. Même
        // reprise pour la fréquence des pleins du véhicule (DEPCARB-009).
        $erreur = DB::transaction(function () use ($depense) {
            $erreur = $this->commandeCarburant->verrouillerUnicite($depense->commande_vente_id, $depense->transfert_logistique_id, $depense->id)
                ?? $this->frequenceCarburant->verrouillerEtVerifier($depense->organization_id, $depense->beneficiaire_id, $depense->commande_vente_id, $depense->transfert_logistique_id, $depense->id);
            if ($erreur === null) {
                $depense->update(['statut' => StatutDepense::SOUMIS]);
            }

            return $erreur;
        });
        if ($erreur !== null) {
            return back()->withErrors(['commande' => ucfirst($erreur).' Choisissez une autre commande.']);
        }

        $this->audit->record($depense, AuditEvent::SUBMITTED, auth()->user(), null, null, [
            'module' => 'depenses',
            'site_id' => $depense->site_id,
            'description' => 'Dépense soumise pour validation',
        ]);

        return back()->with('success', 'Dépense soumise pour validation.');
    }
}
