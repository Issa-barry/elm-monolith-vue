<?php

namespace App\Http\Controllers\Rh\Employes;

use App\Enums\StatutEmploye;
use App\Http\Controllers\Controller;
use App\Models\Employe;
use App\Models\FonctionRh;
use App\Models\Personne;
use App\Models\Site;
use App\Services\Rh\DossierEmployeService;
use App\Services\Rh\EmployeAffectationService;
use App\Support\Rh\PerimetreEmploye;
use App\Support\Rh\ReglesEmploye;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateEmployeController extends Controller
{
    public function __construct(private readonly DossierEmployeService $dossier) {}

    public function __invoke(Request $request, Employe $employe): RedirectResponse
    {
        $this->authorize('update', $employe);
        abort_unless(PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);

        // Organisation de l'employé, pas celle de l'acteur : le Gate::before du super
        // administrateur laisse passer la Policy.
        $orgId = $employe->organization_id;

        $data = $request->validate(ReglesEmploye::regles($orgId, $employe), ReglesEmploye::messages());

        // Départ : seulement par « Enregistrer / Annuler le départ » (DepartEmployeService).
        if ($employe->statut === StatutEmploye::SORTI) {
            $data['statut'] = StatutEmploye::SORTI->value;
        }

        ReglesEmploye::assertEmailUniqueInOrg($data['email'] ?? null, $orgId, $employe->id);

        $telephoneInfo = filled($data['telephone'] ?? null) ? ReglesEmploye::resolveTelephone($data['telephone']) : null;
        if ($telephoneInfo !== null) {
            $this->assertTelephoneUniqueInOrg($telephoneInfo['telephone'], $orgId, $employe->personne_id);
        } else {
            $this->assertTelephonePeutEtreEfface($employe->personne);
        }
        $data['contact_urgence_telephone'] = ReglesEmploye::telephoneUrgence($data, $telephoneInfo['code_phone_pays'] ?? null, $employe->contact_urgence_telephone);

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
                ...$this->dossier->identiteCivile($data),
            ]);

            $employe->update([
                'type_employe' => $data['type_employe'],
                'statut' => $data['statut'],
                ...$this->dossier->dossierEmploye($data),
            ]);

            $this->dossier->enregistrerDonneesSensibles($employe, $data);

            // cf. StoreEmployeController : jamais d'écriture directe de employes.site_id/fonction_rh_id,
            // toujours via EmployeAffectationService (cache + historique synchronisés en un seul appel).
            $site = isset($data['site_id']) ? Site::find($data['site_id']) : null;
            $fonction = isset($data['fonction_rh_id']) ? FonctionRh::find($data['fonction_rh_id']) : null;
            app(EmployeAffectationService::class)->definir($employe, $site, $fonction, auth()->user());
        });

        return redirect()->route('employes.edit', $employe)
            ->with('success', "{$employe->nom_complet} a été mis à jour.");
    }

    /**
     * Un numéro déjà utilisé par une AUTRE Personne de l'organisation ferait échouer
     * `$employe->personne->update()` sur la contrainte unique (organization_id,
     * telephone_normalise) avec une QueryException brute (500) plutôt qu'une erreur de formulaire
     * — cf. personnes table. Pas de garde équivalente à la création (StoreEmployeController) :
     * Personne::resoudreOuCreer() gère déjà ce cas en RATTACHANT la Personne existante (une même
     * personne pouvant cumuler plusieurs rôles), seul un second Employe sur cette Personne est
     * rejeté (cf. StoreEmployeController::assertPasDejaEmploye()).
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
}
