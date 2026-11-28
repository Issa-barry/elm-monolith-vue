<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Http\Controllers\Controller;
use App\Models\Employe;
use App\Models\FonctionRh;
use App\Models\Personne;
use App\Models\Site;
use App\Services\MatriculeService;
use App\Services\Rh\DossierEmployeService;
use App\Services\Rh\EmployeAffectationService;
use App\Support\Rh\ReglesEmploye;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StoreEmployeController extends Controller
{
    public function __construct(private readonly DossierEmployeService $dossier) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $this->authorize('create', Employe::class);

        $orgId = auth()->user()->organization_id;
        abort_if(! $orgId, 403);

        $data = $request->validate(ReglesEmploye::regles($orgId), ReglesEmploye::messages());

        ReglesEmploye::assertEmailUniqueInOrg($data['email'] ?? null, $orgId);

        // La date d'embauche n'est pas saisie à la création : elle vient du premier contrat
        // (ContratService::creer()) ou se renseigne ensuite dans la fiche.
        unset($data['date_embauche']);

        $telephoneInfo = filled($data['telephone'] ?? null) ? ReglesEmploye::resolveTelephone($data['telephone']) : null;
        $data['contact_urgence_telephone'] = ReglesEmploye::telephoneUrgence($data, $telephoneInfo['code_phone_pays'] ?? null);

        $identite = [
            'nom' => mb_strtoupper($data['nom'], 'UTF-8'),
            'prenom' => mb_convert_case(mb_strtolower($data['prenom'], 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
            'email' => $data['email'] ?? null,
            ...$this->dossier->identiteCivile($data),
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
                ...$this->dossier->dossierEmploye($data),
            ]);

            $this->dossier->enregistrerDonneesSensibles($employe, $data);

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
}
