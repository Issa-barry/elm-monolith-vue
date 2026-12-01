<?php

namespace App\Support\Rh;

use App\Models\Contrat;

/** Ligne d'un contrat, commune à la liste et au formulaire de modification. */
final class ContratPresenter
{
    public static function toRow(Contrat $c): array
    {
        $c->loadMissing(['employe:id,personne_id,matricule', 'employe.personne']);

        return [
            'id' => $c->id,
            'employe_id' => $c->employe_id,
            'employe_nom_complet' => $c->employe ? trim("{$c->employe->prenom} {$c->employe->nom}") : null,
            'employe_matricule' => $c->employe?->matricule,
            'type_contrat' => $c->type_contrat->value,
            'type_contrat_label' => $c->type_contrat->label(),
            'statut_contrat' => $c->statut_contrat->value,
            'statut_contrat_label' => $c->statut_contrat->label(),
            'date_debut' => $c->date_debut?->format('Y-m-d'),
            'date_fin' => $c->date_fin?->format('Y-m-d'),
            // Salaire : seulement avec `rh-remunerations.read`.
            'salaire_base' => auth()->user()?->can('rh-remunerations.read') ? $c->salaire_base : null,
            'periode_essai_duree' => $c->periode_essai_duree,
            'periode_essai_unite' => $c->periode_essai_unite,
            'heures_hebdomadaires' => $c->heures_hebdomadaires,
            'motif_cdd' => $c->motif_cdd,
            // Dernière version générée du contrat de travail (ADR 0044), null tant qu'aucune.
            'document_courant' => $c->relationLoaded('documentCourant') && $c->documentCourant ? [
                'version' => $c->documentCourant->version,
                'statut' => $c->documentCourant->statut->value,
                'statut_label' => $c->documentCourant->statut->label(),
            ] : null,
        ];
    }
}
