<?php

namespace App\Services\Rh;

use App\Enums\Civilite;
use App\Models\Employe;
use App\Support\Rh\LiensContactUrgence;

/**
 * Données du dossier salarié écrites à la création et à la modification : identité civile portée
 * par Personne, champs du dossier Employe et données sensibles (N° CNSS). Appelé dans la
 * transaction de chaque action, qui reste dans son contrôleur.
 */
class DossierEmployeService
{
    /**
     * Nom en majuscules, prénom avec une majuscule initiale par mot : même forme à la création et à
     * la modification.
     *
     * @return array{nom: string, prenom: string}
     */
    public function nomEtPrenom(array $data): array
    {
        return [
            'nom' => mb_strtoupper($data['nom'], 'UTF-8'),
            'prenom' => mb_convert_case(mb_strtolower($data['prenom'], 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
        ];
    }

    /**
     * Le sexe n'est plus saisi : il est déduit de la civilité pour garder `personnes.sexe` cohérent.
     *
     * @return array<string, mixed>
     */
    public function identiteCivile(array $data): array
    {
        $civilite = Civilite::tryFrom((string) ($data['civilite'] ?? ''));

        return [
            'date_naissance' => $data['date_naissance'] ?? null,
            'lieu_naissance' => $data['lieu_naissance'] ?? null,
            'civilite' => $civilite?->value,
            'sexe' => $civilite?->sexe(),
            'nationalite' => $data['nationalite'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public function dossierEmploye(array $data): array
    {
        return [
            'service_rh_id' => $data['service_rh_id'] ?? null,
            // Absente à la création (premier contrat) : la date existante n'est alors pas touchée.
            ...(array_key_exists('date_embauche', $data) ? ['date_embauche' => $data['date_embauche']] : []),
            'contact_urgence_nom' => $data['contact_urgence_nom'] ?? null,
            'contact_urgence_lien' => LiensContactUrgence::valeur($data['contact_urgence_lien'] ?? null, $data['contact_urgence_lien_precision'] ?? null),
            'contact_urgence_telephone' => $data['contact_urgence_telephone'] ?? null,
        ];
    }

    /**
     * N° CNSS : seulement avec `rh-employes.donnees_sensibles`. Sans cette permission, la valeur
     * envoyée est ignorée et la donnée existante reste intacte.
     *
     * Le mode de paiement du salaire n'est plus saisi dans le dossier RH (choisi par la Comptabilité
     * au paiement) : les coordonnées déjà enregistrées ne sont ni modifiées ni supprimées ici.
     */
    public function enregistrerDonneesSensibles(Employe $employe, array $data): void
    {
        if (! auth()->user()->can('rh-employes.donnees_sensibles')) {
            return;
        }

        $employe->update(['numero_cnss' => $data['numero_cnss'] ?? null]);
    }
}
