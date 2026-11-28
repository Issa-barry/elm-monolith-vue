<?php

namespace App\Http\Controllers;

use App\Enums\Civilite;
use App\Enums\StatutEmploye;
use App\Enums\TypeEmploye;
use App\Models\Employe;
use App\Models\FonctionRh;
use App\Models\Personne;
use App\Models\Site;
use App\Services\MatriculeService;
use App\Services\Rh\EmployeAffectationService;
use App\Services\Rh\PdgService;
use App\Services\Rh\RechercheEmployeParTelephone;
use App\Support\Rh\LiensContactUrgence;
use App\Support\Rh\Nationalites;
use App\Support\Rh\OptionsEmploye;
use App\Support\Rh\PerimetreEmploye;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Actions d'écriture du dossier salarié (création, modification, transfert de site, suppression).
 * La liste, la fiche et les formulaires sont dans `Rh\Employes\{Index,Show,Create,Edit}EmployeController`
 * (lot RH-1a, 28/11/2026) ; ces actions-ci seront découpées au lot RH-1b.
 */
class EmployeController extends Controller
{
    /**
     * Résout un téléphone saisi via PhoneCountryInput.vue (numéro complet, ex: "+224613855281")
     * en composantes pays — même mécanisme que InstallationService::resolveTelephone(), pas de
     * second champ `code_pays` à valider séparément (à la différence de PhoneHandlerTrait, conçu
     * pour des formulaires à deux champs comme ProprietaireController). Lève une erreur de
     * validation explicite plutôt que de laisser passer un numéro non exploitable.
     *
     * @return array{telephone: string, code_pays: string, pays: string, code_phone_pays: string}
     */
    private function resolveTelephone(string $telephone): array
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

    /** Pays de référence quand l'employé n'a pas de téléphone : le premier pays du sélecteur (Guinée). */
    private const INDICATIF_PAR_DEFAUT = '+224';

    /**
     * Téléphone du contact d'urgence : même pays que le téléphone de l'employé (non modifiable dans
     * le formulaire, revérifié ici), enregistré au format international. Une valeur déjà
     * enregistrée et renvoyée telle quelle est conservée sans être revalidée : un dossier ancien
     * reste modifiable.
     */
    private function telephoneUrgence(array $data, ?string $indicatifEmploye, ?string $actuel = null): ?string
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

    /**
     * Un numéro déjà utilisé par une AUTRE Personne de l'organisation ferait échouer
     * `$employe->personne->update()` sur la contrainte unique (organization_id,
     * telephone_normalise) avec une QueryException brute (500) plutôt qu'une erreur de formulaire
     * — cf. personnes table. Pas de garde équivalente côté store() : Personne::resoudreOuCreer()
     * gère déjà ce cas en RATTACHANT la Personne existante (une même personne pouvant cumuler
     * plusieurs rôles), seul un second Employe sur cette Personne est rejeté
     * (cf. assertPasDejaEmploye()).
     */
    private function assertTelephoneUniqueInOrg(string $telephone, string $orgId, string $ignorePersonneId): void
    {
        $exists = Personne::where('organization_id', $orgId)
            ->where('telephone_normalise', Personne::normaliserTelephone($telephone))
            ->where('id', '!=', $ignorePersonneId)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'telephone' => 'Ce numéro de téléphone est déjà utilisé par une autre personne de votre organisation.',
            ]);
        }
    }

    /** Remplace unique:employes,email — email vit désormais sur personnes. */
    private function assertEmailUniqueInOrg(?string $email, string $orgId, ?string $ignoreEmployeId = null): void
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
     * Une Personne porte au plus un Employe actif (Personne::employe() est un hasOne, et
     * AccountValidationService rattache le compte au premier trouvé) : un second dossier RH
     * dédoublerait la paie et l'historique d'affectation. Un employé supprimé (soft delete)
     * ne bloque pas une réembauche.
     */
    private function assertPasDejaEmploye(Personne $personne, string $orgId): void
    {
        $existant = Employe::where('organization_id', $orgId)
            ->where('personne_id', $personne->id)
            ->first();

        if ($existant !== null) {
            throw ValidationException::withMessages([
                'telephone' => "Cette personne est déjà enregistrée comme employé ({$existant->nom_complet}, matricule {$existant->matricule}).",
            ]);
        }
    }

    /**
     * Personne réutilisée depuis un autre rôle (livreur créé au seul téléphone, client avec
     * nom_complet uniquement...) : on complète seulement les champs vides avec la saisie RH,
     * jamais d'écrasement d'une valeur déjà connue — l'employé n'existerait sinon que par un
     * nom vide.
     */
    private function completerIdentiteManquante(Personne $personne, array $identite): void
    {
        $manquants = array_filter(
            $identite,
            fn ($valeur, $champ) => filled($valeur) && blank($personne->getAttribute($champ)),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($manquants !== []) {
            $personne->update($manquants);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Employe::class);

        $orgId = auth()->user()->organization_id;
        abort_if(! $orgId, 403);

        $data = $request->validate($this->regles($orgId), $this->messages());

        $this->assertEmailUniqueInOrg($data['email'] ?? null, $orgId);

        // La date d'embauche n'est pas saisie à la création : elle vient du premier contrat
        // (ContratService::creer()) ou se renseigne ensuite dans la fiche.
        unset($data['date_embauche']);

        $telephoneInfo = filled($data['telephone'] ?? null) ? $this->resolveTelephone($data['telephone']) : null;
        $data['contact_urgence_telephone'] = $this->telephoneUrgence($data, $telephoneInfo['code_phone_pays'] ?? null);

        $identite = [
            'nom' => mb_strtoupper($data['nom'], 'UTF-8'),
            'prenom' => mb_convert_case(mb_strtolower($data['prenom'], 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
            'email' => $data['email'] ?? null,
            ...$this->identiteCivile($data),
        ];

        try {
            $employe = $this->creerEmploye($orgId, $data, $identite, $telephoneInfo);
        } catch (UniqueConstraintViolationException) {
            // Même numéro enregistré au même instant par quelqu'un d'autre : la contrainte
            // (organization_id, telephone_normalise) a refusé la seconde personne.
            throw ValidationException::withMessages([
                'telephone' => 'Ce numéro vient d’être enregistré par quelqu’un d’autre. Cliquez de nouveau sur « Rechercher » pour voir le dossier existant.',
            ]);
        }

        return redirect()->route('employes.edit', $employe)
            ->with('success', "{$employe->nom_complet} a été créé avec succès.");
    }

    /**
     * Contrôle anti-doublon qui fait foi (la recherche préalable n'est qu'une aide) : personne
     * retrouvée par téléphone normalisé, verrouillée, et refus d'un second dossier employé.
     */
    private function creerEmploye(string $orgId, array $data, array $identite, ?array $telephoneInfo): Employe
    {
        return DB::transaction(function () use ($orgId, $data, $identite, $telephoneInfo) {
            $personne = Personne::resoudreOuCreer($orgId, [
                ...$identite,
                'telephone' => $telephoneInfo['telephone'] ?? null,
                'code_pays' => $telephoneInfo['code_pays'] ?? null,
                'pays' => $telephoneInfo['pays'] ?? null,
                'code_phone_pays' => $telephoneInfo['code_phone_pays'] ?? null,
            ]);

            // Verrou sur la Personne : deux créations simultanées avec le même téléphone ne
            // peuvent pas toutes les deux passer assertPasDejaEmploye().
            $personne = Personne::whereKey($personne->id)->lockForUpdate()->firstOrFail();
            $this->assertPasDejaEmploye($personne, $orgId);
            $this->completerIdentiteManquante($personne, $identite);

            $employe = Employe::create([
                'organization_id' => $orgId,
                'personne_id' => $personne->id,
                'matricule' => app(MatriculeService::class)->generate($orgId, Employe::class),
                'type_employe' => $data['type_employe'],
                'statut' => $data['statut'],
                ...$this->dossierEmploye($data),
            ]);

            $this->enregistrerDonneesSensibles($employe, $data);

            // Le site/la fonction passent TOUJOURS par EmployeAffectationService — jamais une
            // écriture directe de employes.site_id ici, sans quoi le cache et l'historique
            // divergeraient dès la création (cf. plan §2).
            $site = isset($data['site_id']) ? Site::find($data['site_id']) : null;
            $fonction = isset($data['fonction_rh_id']) ? FonctionRh::find($data['fonction_rh_id']) : null;
            if ($site !== null) {
                app(EmployeAffectationService::class)->definir($employe, $site, $fonction, auth()->user());
            }

            return $employe;
        });
    }

    public function update(Request $request, Employe $employe): RedirectResponse
    {
        $this->authorize('update', $employe);
        abort_unless(PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);

        // Organisation de l'employé, pas celle de l'acteur : le Gate::before du super
        // administrateur laisse passer la Policy.
        $orgId = $employe->organization_id;

        $data = $request->validate($this->regles($orgId, $employe), $this->messages());

        // Départ : seulement par « Enregistrer / Annuler le départ » (DepartEmployeService).
        if ($employe->statut === StatutEmploye::SORTI) {
            $data['statut'] = StatutEmploye::SORTI->value;
        }

        $this->assertEmailUniqueInOrg($data['email'] ?? null, $orgId, $employe->id);

        $telephoneInfo = filled($data['telephone'] ?? null) ? $this->resolveTelephone($data['telephone']) : null;
        if ($telephoneInfo !== null) {
            $this->assertTelephoneUniqueInOrg($telephoneInfo['telephone'], $orgId, $employe->personne_id);
        } else {
            $this->assertTelephonePeutEtreEfface($employe->personne);
        }
        $data['contact_urgence_telephone'] = $this->telephoneUrgence($data, $telephoneInfo['code_phone_pays'] ?? null, $employe->contact_urgence_telephone);

        DB::transaction(function () use ($employe, $data, $telephoneInfo) {
            $employe->personne->update([
                'nom' => mb_strtoupper($data['nom'], 'UTF-8'),
                'prenom' => mb_convert_case(mb_strtolower($data['prenom'], 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
                'email' => $data['email'] ?? null,
                'telephone' => $telephoneInfo['telephone'] ?? null,
                'telephone_normalise' => $telephoneInfo !== null ? Personne::normaliserTelephone($telephoneInfo['telephone']) : null,
                'code_pays' => $telephoneInfo['code_pays'] ?? null,
                'pays' => $telephoneInfo['pays'] ?? null,
                'code_phone_pays' => $telephoneInfo['code_phone_pays'] ?? null,
                ...$this->identiteCivile($data),
            ]);

            $employe->update([
                'type_employe' => $data['type_employe'],
                'statut' => $data['statut'],
                ...$this->dossierEmploye($data),
            ]);

            $this->enregistrerDonneesSensibles($employe, $data);

            // cf. store() : jamais d'écriture directe de employes.site_id/fonction_rh_id, toujours
            // via EmployeAffectationService (cache + historique synchronisés en un seul appel).
            $site = isset($data['site_id']) ? Site::find($data['site_id']) : null;
            $fonction = isset($data['fonction_rh_id']) ? FonctionRh::find($data['fonction_rh_id']) : null;
            app(EmployeAffectationService::class)->definir($employe, $site, $fonction, auth()->user());
        });

        return redirect()->route('employes.edit', $employe)
            ->with('success', "{$employe->nom_complet} a été mis à jour.");
    }

    /**
     * Règles communes à la création et à la modification. Les champs du dossier sont tous
     * facultatifs : les dossiers existants restent valides sans saisie complémentaire. La date de
     * sortie et son motif ne passent jamais par ce formulaire (DepartEmployeService).
     */
    private function regles(string $orgId, ?Employe $employe = null): array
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
            // Donnée sensible : ignorée sans `rh-employes.donnees_sensibles` (cf. enregistrerDonneesSensibles())
            'numero_cnss' => ['nullable', 'string', 'max:30'],
        ];
    }

    /**
     * Le sexe n'est plus saisi : il est déduit de la civilité pour garder `personnes.sexe` cohérent.
     *
     * @return array<string, mixed>
     */
    private function identiteCivile(array $data): array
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
    private function dossierEmploye(array $data): array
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
    private function enregistrerDonneesSensibles(Employe $employe, array $data): void
    {
        if (! auth()->user()->can('rh-employes.donnees_sensibles')) {
            return;
        }

        $employe->update(['numero_cnss' => $data['numero_cnss'] ?? null]);
    }

    /**
     * Effacer le téléphone depuis la fiche employé est refusé quand la personne a aussi un autre rôle
     * (compte, client, livreur…) : ce numéro sert à la reconnaître partout dans l'application.
     */
    private function assertTelephonePeutEtreEfface(Personne $personne): void
    {
        if (blank($personne->telephone)) {
            return;
        }

        $autresRoles = collect([
            'user' => 'compte utilisateur', 'client' => 'client', 'livreur' => 'livreur',
            'proprietaire' => 'propriétaire', 'fournisseur' => 'fournisseur',
            'prestataire' => 'prestataire', 'parrain' => 'parrain',
        ])->filter(fn (string $libelle, string $relation) => $personne->{$relation}()->exists());

        if ($autresRoles->isNotEmpty()) {
            throw ValidationException::withMessages([
                'telephone' => 'Ce numéro identifie aussi cette personne comme '.$autresRoles->implode(', ')
                    .' : il ne peut pas être effacé depuis la fiche employé (vous pouvez le remplacer).',
            ]);
        }
    }

    /**
     * Transfert explicite de site depuis l'écran RH (distinct de update() : action ciblée, avec
     * son propre motif "transfert", conserve la fonction actuelle de l'employé inchangée).
     */
    public function transfererSite(Request $request, Employe $employe): RedirectResponse
    {
        $this->authorize('update', $employe);
        abort_unless(PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);

        $orgId = auth()->user()->organization_id;

        $data = $request->validate([
            'site_id' => ['required', Rule::exists('sites', 'id')->where('organization_id', $orgId)],
        ], [
            'site_id.required' => 'Le site est obligatoire.',
        ]);

        $site = Site::findOrFail($data['site_id']);

        app(EmployeAffectationService::class)->definir($employe, $site, $employe->fonction, auth()->user(), 'transfert');

        return redirect()->route('employes.edit', $employe)
            ->with('success', "{$employe->nom_complet} a été transféré vers {$site->nom}.");
    }

    public function destroy(Employe $employe): RedirectResponse
    {
        $this->authorize('delete', $employe);
        abort_unless(PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);

        app(PdgService::class)->retirerSiPdg($employe);
        $employe->delete();

        return redirect()->route('employes.index')
            ->with('success', "{$employe->nom_complet} a été supprimé.");
    }

    private function messages(): array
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
