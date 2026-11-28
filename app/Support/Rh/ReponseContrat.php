<?php

namespace App\Support\Rh;

use App\Enums\StatutContrat;
use App\Models\Contrat;
use Illuminate\Http\RedirectResponse;

/** Redirection et messages après la création ou la modification d'un contrat. */
final class ReponseContrat
{
    /**
     * Vers la page du contrat (PDF, versions) pour qui peut la consulter, sinon vers la fiche du
     * salarié comme avant. Un échec du PDF est dit en clair, le contrat reste enregistré.
     * `$accesContrat` : résultat de Rh\Contrats\VerifieAccesContrat::aAccesContrat() pour l'acteur.
     */
    public static function apresEnregistrement(Contrat $contrat, string $succes, ?string $erreurPdf, bool $accesContrat): RedirectResponse
    {
        $redirection = $accesContrat
            ? redirect()->route('contrats.document', $contrat)
            : redirect()->route('employes.edit', $contrat->employe_id);

        if ($erreurPdf !== null) {
            return $redirection->with('success', $succes)->with('error', 'Le PDF du contrat n’a pas pu être préparé. '.$erreurPdf);
        }

        return $redirection->with('success', $contrat->statut_contrat === StatutContrat::ACTIF
            ? $succes.' Le PDF du contrat est prêt ; il reste à le faire signer.'
            : $succes);
    }
}
