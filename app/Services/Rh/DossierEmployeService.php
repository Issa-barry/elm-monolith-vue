<?php

namespace App\Services\Rh;

use App\Enums\Civilite;
use App\Enums\StatutAffectationRemuneration;
use App\Models\Absence;
use App\Models\AffectationRemuneration;
use App\Models\Employe;
use App\Support\Rh\LiensContactUrgence;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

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

    /** Décision A9 du 29/11/2026 : refuse une date d'embauche qui suit le premier événement RH. */
    public function exigerDateEmbaucheCoherente(Employe $employe, ?string $date): void
    {
        $incoherence = $this->incoherenceDateEmbauche($employe, $date);
        if ($incoherence !== null) {
            throw ValidationException::withMessages(['date_embauche' => $incoherence]);
        }
    }

    /**
     * La date d'embauche ne suit jamais le premier contrat, la première absence ou la première
     * prime ou avantage enregistrés (annulés exclus) : on corrige d'abord ces éléments. Une date
     * inchangée n'est pas recontrôlée (données antérieures à la règle). Message, ou null.
     */
    public function incoherenceDateEmbauche(Employe $employe, ?string $date): ?string
    {
        $date = $date === null ? null : Carbon::parse($date)->toDateString();
        if ($date === null || $date === $employe->date_embauche?->toDateString()) {
            return null;
        }

        $premier = $this->premierEvenementRh($employe);
        if ($premier === null || $date <= $premier['date']) {
            return null;
        }

        return "La date d'embauche ne peut pas suivre le premier événement RH enregistré ("
            .$premier['libelle'].' du '.Carbon::parse($premier['date'])->format('d/m/Y')."). Corrigez d'abord cet élément.";
    }

    /** @return array{date: string, libelle: string}|null */
    private function premierEvenementRh(Employe $employe): ?array
    {
        $dates = array_map(fn ($d) => substr((string) $d, 0, 10), array_filter([
            'contrat' => $employe->contrats()->min('date_debut'),
            'absence' => Absence::where('employe_id', $employe->id)->enregistrees()->min('date_debut'),
            'prime ou avantage' => AffectationRemuneration::where('employe_id', $employe->id)
                ->where('statut', '!=', StatutAffectationRemuneration::ANNULEE->value)->min('date_debut'),
        ]));
        if ($dates === []) {
            return null;
        }
        asort($dates);
        $libelle = array_key_first($dates);

        return ['date' => $dates[$libelle], 'libelle' => $libelle];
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
