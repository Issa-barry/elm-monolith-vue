<?php

namespace App\Services\Rh;

use App\Enums\StatutAffectationRemuneration;
use App\Enums\StatutContrat;
use App\Enums\StatutDocumentContrat;
use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\Employe;
use App\Models\PaieLigne;
use App\Models\TransmissionPaieLigne;
use Illuminate\Validation\ValidationException;

/**
 * Suppression d'un salarié ou d'un contrat (décisions A2 et A3 du 29/11/2026) : réservée aux
 * saisies faites par erreur. Supprimer retire la donnée de la paie sans laisser de trace ; un
 * salarié connu de la paie part donc par « Enregistrer le départ », un contrat actif se termine ou
 * se rompt et un contrat signé se corrige depuis « Modifier ».
 */
class SuppressionRhService
{
    /** À appeler sous verrou du salarié : la création d'un contrat verrouille aussi le salarié. */
    public function exigerEmployeSupprimable(Employe $employe): void
    {
        $message = match (true) {
            $employe->contrats()->where('statut_contrat', StatutContrat::ACTIF->value)->exists() => 'Ce salarié a un contrat actif : il ne peut pas être supprimé. Enregistrez son départ depuis sa fiche.',
            $this->aDesDonneesDePaie($employe) => 'Ce salarié a des données de paie (contrat, prime ou avantage, paie) : il ne peut pas être supprimé. Enregistrez son départ depuis sa fiche.',
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['employe' => $message]);
        }
    }

    public function exigerContratSupprimable(Contrat $contrat): void
    {
        $message = match (true) {
            $contrat->statut_contrat === StatutContrat::ACTIF => 'Un contrat actif ne peut pas être supprimé : terminez-le ou rompez-le depuis « Modifier ».',
            $contrat->documents()->where('statut', StatutDocumentContrat::SIGNE->value)->exists() => 'Ce contrat a une version signée : il ne peut pas être supprimé. Corrigez-le depuis « Modifier ».',
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['contrat' => $message]);
        }
    }

    /**
     * Le contrat porte le salaire de base (ADR 0040) : tout contrat, même terminé, est une donnée
     * de paie, comme une prime ou un avantage non annulé et une ligne de transmission ou de paie.
     */
    private function aDesDonneesDePaie(Employe $employe): bool
    {
        return $employe->contrats()->exists()
            || AffectationRemuneration::where('employe_id', $employe->id)->where('statut', '!=', StatutAffectationRemuneration::ANNULEE->value)->exists()
            || TransmissionPaieLigne::where('employe_id', $employe->id)->exists()
            || PaieLigne::where('employe_id', $employe->id)->exists();
    }
}
