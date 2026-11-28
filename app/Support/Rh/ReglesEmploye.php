<?php

namespace App\Support\Rh;

use App\Enums\Civilite;
use App\Enums\StatutEmploye;
use App\Enums\TypeEmploye;
use App\Models\Employe;
use App\Services\Rh\RechercheEmployeParTelephone;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Règles de saisie du dossier salarié, communes à la création et à la modification : règles et
 * messages de validation, téléphones (employé et contact d'urgence) et unicité de l'e-mail dans
 * l'organisation.
 */
final class ReglesEmploye
{
    /** Pays de référence quand l'employé n'a pas de téléphone : le premier pays du sélecteur (Guinée). */
    private const INDICATIF_PAR_DEFAUT = '+224';

    /**
     * Résout un téléphone saisi via PhoneCountryInput.vue (numéro complet, ex: "+224613855281")
     * en composantes pays — même mécanisme que InstallationService::resolveTelephone(), pas de
     * second champ `code_pays` à valider séparément (à la différence de PhoneHandlerTrait, conçu
     * pour des formulaires à deux champs comme ProprietaireController). Lève une erreur de
     * validation explicite plutôt que de laisser passer un numéro non exploitable.
     *
     * @return array{telephone: string, code_pays: string, pays: string, code_phone_pays: string}
     */
    public static function resolveTelephone(string $telephone): array
    {
        // Même normalisation que « Rechercher » (espaces, « 00 » initial…) : même clé, même résultat.
        $info = RechercheEmployeParTelephone::normaliser($telephone);

        if ($info === null) {
            throw ValidationException::withMessages([
                'telephone' => 'Numéro invalide ou indicatif non reconnu. Utilisez le format international (ex : +224613855281).',
            ]);
        }

        return [
            'telephone' => $info['telephone'],
            'code_pays' => $info['code_pays'],
            'pays' => $info['pays'],
            'code_phone_pays' => $info['indicatif'],
        ];
    }

    /**
     * Téléphone du contact d'urgence : même pays que le téléphone de l'employé (non modifiable dans
     * le formulaire, revérifié ici), enregistré au format international. Une valeur déjà
     * enregistrée et renvoyée telle quelle est conservée sans être revalidée : un dossier ancien
     * reste modifiable.
     */
    public static function telephoneUrgence(array $data, ?string $indicatifEmploye, ?string $actuel = null): ?string
    {
        $saisi = trim((string) ($data['contact_urgence_telephone'] ?? ''));
        if ($saisi === '') {
            return null;
        }
        if ($actuel !== null && $saisi === $actuel) {
            return $actuel;
        }

        $indicatif = $indicatifEmploye ?: self::INDICATIF_PAR_DEFAUT;
        $info = RechercheEmployeParTelephone::normaliser($saisi, $indicatif);
        if ($info === null) {
            throw ValidationException::withMessages([
                'contact_urgence_telephone' => 'Numéro du contact d’urgence invalide : vérifiez le nombre de chiffres.',
            ]);
        }
        if ($info['indicatif'] !== $indicatif) {
            throw ValidationException::withMessages([
                'contact_urgence_telephone' => "Le numéro du contact d’urgence doit être du même pays que celui de l’employé ({$indicatif}).",
            ]);
        }

        return $info['telephone'];
    }

    /** Remplace unique:employes,email — email vit désormais sur personnes. */
    public static function assertEmailUniqueInOrg(?string $email, string $orgId, ?string $ignoreEmployeId = null): void
    {
        if (! $email) {
            return;
        }

        // Même forme que Personne::setEmailAttribute() — ne pas dépendre de la collation SGBD.
        $email = strtolower(trim($email));

        $exists = Employe::where('organization_id', $orgId)
            ->whereHas('personne', fn ($q) => $q->where('email', $email))
            ->when($ignoreEmployeId, fn ($q) => $q->where('id', '!=', $ignoreEmployeId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'email' => 'Cette adresse e-mail est déjà utilisée.',
            ]);
        }
    }

    /**
     * Règles communes à la création et à la modification. Les champs du dossier sont tous
     * facultatifs : les dossiers existants restent valides sans saisie complémentaire. La date de
     * sortie et son motif ne passent jamais par ce formulaire (DepartEmployeService).
     */
    public static function regles(string $orgId, ?Employe $employe = null): array
    {
        $estSorti = $employe?->statut === StatutEmploye::SORTI;
        // Nationalité : liste fermée ; une valeur enregistrée avant la liste reste acceptée telle quelle.
        $nationalites = array_filter([...Nationalites::libelles(), $employe?->personne?->nationalite]);

        return [
            'nom' => 'required|string|max:100',
            'prenom' => 'required|string|max:100',
            'email' => ['nullable', 'email', 'max:255'],
            // Obligatoire à la création : « Nouvel employé » passe toujours par la recherche du
            // numéro (anti-doublon). Facultatif en modification : une fiche ancienne sans numéro
            // reste modifiable.
            'telephone' => [$employe === null ? 'required' : 'nullable', 'string', 'max:50'],
            'type_employe' => ['required', Rule::in(TypeEmploye::values())],
            'site_id' => ['nullable', Rule::exists('sites', 'id')->where('organization_id', $orgId)],
            'fonction_rh_id' => ['nullable', Rule::exists('fonctions_rh', 'id')->where('organization_id', $orgId)],
            'service_rh_id' => ['nullable', Rule::exists('services_rh', 'id')->where('organization_id', $orgId)],
            'statut' => $estSorti
                ? ['nullable']
                : ['required', Rule::in(array_column(OptionsEmploye::statutsSaisissables(), 'value'))],
            // Identité civile (portée par Personne)
            'date_naissance' => ['nullable', 'date', 'before:today'],
            'lieu_naissance' => ['nullable', 'string', 'max:100'],
            'civilite' => ['nullable', Rule::in(Civilite::values())],
            'nationalite' => ['nullable', 'string', 'max:60', Rule::in($nationalites)],
            // Dossier
            'date_embauche' => array_filter([
                'nullable', 'date',
                $employe?->date_sortie ? 'before_or_equal:'.$employe->date_sortie->toDateString() : null,
            ]),
            'contact_urgence_nom' => ['nullable', 'string', 'max:150'],
            'contact_urgence_lien' => ['nullable', Rule::in([...LiensContactUrgence::LISTE, LiensContactUrgence::AUTRE])],
            'contact_urgence_lien_precision' => ['nullable', 'required_if:contact_urgence_lien,'.LiensContactUrgence::AUTRE, 'string', 'max:50'],
            'contact_urgence_telephone' => ['nullable', 'string', 'max:30'],
            // Donnée sensible : ignorée sans `rh-employes.donnees_sensibles` (cf. DossierEmployeService::enregistrerDonneesSensibles())
            'numero_cnss' => ['nullable', 'string', 'max:30'],
        ];
    }

    public static function messages(): array
    {
        return [
            'nom.required' => 'Le nom est obligatoire.',
            'prenom.required' => 'Le prénom est obligatoire.',
            'telephone.required' => 'Le numéro de téléphone est obligatoire : il permet de vérifier que l’employé n’est pas déjà enregistré.',
            'email.email' => "L'adresse e-mail est invalide.",
            'type_employe.required' => 'Le type d\'employé est obligatoire.',
            'type_employe.in' => 'Type d\'employé invalide.',
            'statut.required' => 'Le statut est obligatoire.',
            'statut.in' => 'Statut invalide. Le départ d’un salarié s’enregistre avec « Enregistrer le départ » sur sa fiche.',
            'site_id.exists' => 'Site invalide.',
            'service_rh_id.exists' => 'Service invalide.',
            'date_naissance.before' => 'La date de naissance doit être antérieure à aujourd\'hui.',
            'date_embauche.before_or_equal' => 'La date d\'embauche ne peut pas suivre la date de sortie du salarié.',
            'civilite.in' => 'Civilité invalide.',
            'nationalite.in' => 'Choisissez une nationalité dans la liste.',
            'contact_urgence_lien.in' => 'Choisissez un lien dans la liste.',
            'contact_urgence_lien_precision.required_if' => 'Précisez le lien avec le contact.',
            'contact_urgence_lien_precision.max' => 'La précision du lien est limitée à 50 caractères.',
        ];
    }
}
