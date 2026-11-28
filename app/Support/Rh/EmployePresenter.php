<?php

namespace App\Support\Rh;

use App\Models\Employe;
use App\Models\EmployeCoordonneesPaiement;

/**
 * Présentation d'un salarié pour les écrans RH : ligne de la liste (`toRow`) et dossier complet de la
 * fiche et du formulaire de modification (`toDetail`). Les salaires et les données sensibles ne sont
 * envoyés qu'avec la permission correspondante.
 */
final class EmployePresenter
{
    public static function toRow(Employe $e): array
    {
        $contrat = $e->contratActif;

        return [
            'id' => $e->id,
            'matricule' => $e->matricule,
            'nom_complet' => $e->nom_complet,
            'nom' => $e->nom,
            'prenom' => $e->prenom,
            'email' => $e->email,
            'telephone' => $e->telephone,
            'type_employe' => $e->type_employe->value,
            'type_employe_label' => $e->type_employe->label(),
            'statut' => $e->statut->value,
            'statut_label' => $e->statut->label(),
            'site_id' => $e->site_id,
            'site' => $e->site ? "{$e->site->nom} ({$e->site->code})" : null,
            'fonction_rh_id' => $e->fonction_rh_id,
            'fonction_libelle' => $e->fonction?->libelle,
            'service_rh_id' => $e->service_rh_id,
            'service_libelle' => $e->service?->libelle,
            'date_embauche' => $e->date_embauche?->format('d/m/Y'),
            'contrat_actif' => $contrat ? [
                'id' => $contrat->id,
                'type_contrat' => $contrat->type_contrat->value,
                'type_contrat_label' => $contrat->type_contrat->label(),
                'date_debut' => $contrat->date_debut?->format('d/m/Y'),
                'date_fin' => $contrat->date_fin?->format('d/m/Y'),
            ] : null,
        ];
    }

    public static function toDetail(Employe $employe): array
    {
        $employe->load([
            'personne', 'site:id,nom,code', 'fonction:id,libelle', 'service:id,libelle', 'contratActif',
            'contrats' => fn ($q) => $q->orderByDesc('date_debut'),
            'affectations.site:id,nom,code', 'affectations.fonction:id,libelle',
        ]);

        $user = auth()->user();
        $voitSalaires = $user->can('rh-remunerations.read');
        $personne = $employe->personne;

        return array_merge(self::toRow($employe), [
            // Identité civile
            'date_naissance' => $personne?->date_naissance?->format('Y-m-d'),
            'lieu_naissance' => $personne?->lieu_naissance,
            'civilite' => $personne?->civilite?->value,
            'civilite_label' => $personne?->civilite?->label(),
            'nationalite' => $personne?->nationalite,
            // Dossier (date au format du champ de saisie ; l'affichage la reformate)
            'date_embauche_iso' => $employe->date_embauche?->format('Y-m-d'),
            'date_sortie' => $employe->date_sortie?->format('Y-m-d'),
            'motif_sortie' => $employe->motif_sortie,
            'contact_urgence_nom' => $employe->contact_urgence_nom,
            'contact_urgence_lien' => $employe->contact_urgence_lien,
            'contact_urgence_telephone' => $employe->contact_urgence_telephone,
            // Absent (null) sans la permission : jamais envoyé au navigateur.
            'donnees_sensibles' => $user->can('rh-employes.donnees_sensibles') ? self::donneesSensibles($employe) : null,
            'contrats' => $employe->contrats->map(fn ($c) => [
                'id' => $c->id,
                'type_contrat' => $c->type_contrat->value,
                'type_contrat_label' => $c->type_contrat->label(),
                'statut_contrat' => $c->statut_contrat->value,
                'statut_contrat_label' => $c->statut_contrat->label(),
                'date_debut' => $c->date_debut?->format('d/m/Y'),
                'date_fin' => $c->date_fin?->format('d/m/Y'),
                // Salaire : seulement avec `rh-remunerations.read`.
                'salaire_base' => $voitSalaires ? $c->salaire_base : null,
            ])->values(),
            // Historique d'affectation (site + fonction) — le plus récent en premier, cf.
            // Employe::affectations() (orderByDesc('debut_at')).
            'affectations' => $employe->affectations->map(fn ($a) => [
                'id' => $a->id,
                'site' => $a->site ? "{$a->site->nom} ({$a->site->code})" : null,
                'fonction_libelle' => $a->fonction?->libelle,
                'debut_at' => $a->debut_at?->format('d/m/Y H:i'),
                'fin_at' => $a->fin_at?->format('d/m/Y H:i'),
                'active' => $a->fin_at === null,
                'motif' => $a->motif,
            ])->values(),
        ]);
    }

    /**
     * Les coordonnées de paiement saisies avant le 30/10/2026 restent consultables sur la fiche
     * (lecture seule) : elles ne sont plus modifiables depuis le dossier RH.
     *
     * @return array{numero_cnss: ?string, paiement_mode: ?string, paiement_mode_label: ?string, paiement_etablissement: ?string, paiement_numero_compte: ?string, paiement_titulaire: ?string} */
    private static function donneesSensibles(Employe $employe): array
    {
        $coordonnees = $employe->coordonneesPaiement;

        return [
            'numero_cnss' => $employe->numero_cnss,
            'paiement_mode' => $coordonnees?->mode,
            'paiement_mode_label' => $coordonnees ? (EmployeCoordonneesPaiement::MODES[$coordonnees->mode] ?? $coordonnees->mode) : null,
            'paiement_etablissement' => $coordonnees?->etablissement,
            'paiement_numero_compte' => $coordonnees?->numero_compte,
            'paiement_titulaire' => $coordonnees?->titulaire,
        ];
    }
}
