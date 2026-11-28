<?php

namespace App\Http\Controllers;

use App\Enums\StatutContrat;
use App\Enums\TypeContrat;
use App\Http\Controllers\Rh\Contrats\VerifieAccesContrat;
use App\Models\Contrat;
use App\Models\Employe;
use App\Services\Rh\ContratService;
use App\Services\Rh\DocumentContratService;
use App\Services\Rh\PdgService;
use App\Support\Rh\DroitsContrat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Actions d'écriture des contrats (création, modification, suppression). La liste et les formulaires sont
 * dans `Rh\Contrats\{Index,Create,Edit}ContratController` (lot C-1, 28/11/2026) ; ces actions-ci seront
 * découpées au lot C-2.
 */
class ContratController extends Controller
{
    use VerifieAccesContrat;

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Contrat::class);

        $orgId = auth()->user()->organization_id;
        abort_if(! $orgId, 403);

        $data = $this->sansSalaireNonAutorise($request->validate($this->rules($request, creation: true), $this->messages()));
        DroitsContrat::exigerPerimetre(Employe::where('organization_id', $orgId)->find($data['employe_id']));

        // Pas de contrat sans PDG désigné, signataire de tous les contrats (ADR 0048) : le PDF
        // ne pourrait pas être produit, aucun autre salarié n'est pris à sa place.
        app(PdgService::class)->exiger($orgId);

        $primes = array_values($data['primes'] ?? []);
        unset($data['primes']);
        abort_if($primes !== [] && ! DroitsContrat::peutAjouterPrimes(), 403);

        // Contrat et primes en une seule opération : si une prime est refusée, rien n'est enregistré.
        // Règle « un seul contrat actif », sous verrou de l'employé : commune avec l'import RH.
        $contrat = app(ContratService::class)->creerAvecPrimes($this->normaliserConditions($data), $primes, $orgId, auth()->user());

        // PDF produit tout de suite ; un échec n'annule pas le contrat (nouvelle tentative possible).
        $erreur = app(DocumentContratService::class)->genererAutomatiquement($contrat, auth()->user());

        $nombre = count($primes);
        $succes = match (true) {
            $nombre === 0 => 'Contrat créé.',
            $nombre === 1 => 'Contrat créé avec 1 prime validée.',
            default => "Contrat créé avec {$nombre} primes validées.",
        };

        return $this->apresEnregistrement($contrat, $succes, $erreur);
    }

    public function update(Request $request, Contrat $contrat): RedirectResponse
    {
        $this->authorize('update', $contrat);
        DroitsContrat::exigerPerimetre($contrat->employe);

        // Organisation du contrat, pas celle de l'acteur : le Gate::before du super administrateur
        // laisse passer la Policy, l'employé cible doit rester dans l'organisation du contrat.
        $orgId = $contrat->organization_id;

        $data = $this->normaliserConditions($this->sansSalaireNonAutorise($request->validate($this->rules($request), $this->messages())));
        DroitsContrat::exigerPerimetre(Employe::where('organization_id', $orgId)->find($data['employe_id']));

        // CDI => date_fin null
        if ($data['type_contrat'] === TypeContrat::CDI->value) {
            $data['date_fin'] = null;
        }

        // Statut non envoyé : le statut actuel est conservé (la colonne n'accepte pas null).
        if (($data['statut_contrat'] ?? null) === null) {
            unset($data['statut_contrat']);
        }

        $contrats = app(ContratService::class);

        DB::transaction(function () use ($contrat, $data, $orgId, $contrats) {
            $employe = $contrats->verrouillerEmploye($data['employe_id'], $orgId);

            $statutFinal = $data['statut_contrat'] ?? $contrat->statut_contrat->value;
            if ($statutFinal === StatutContrat::ACTIF->value) {
                $contrats->assertAucunAutreContratActif($employe->id, $contrat->id);
                // Réactiver un contrat d'un salarié sorti équivaudrait à une réembauche non définie.
                if ($contrat->statut_contrat !== StatutContrat::ACTIF) {
                    $contrats->assertPasSorti($employe);
                }
            }
            // Un contrat terminé sans date de fin n'a pas de période connue (ignoré comme dans la paie).
            if ($statutFinal === StatutContrat::ACTIF->value || ($data['date_fin'] ?? null) !== null) {
                $contrats->assertPasDeChevauchement($employe->id, $data['date_debut'], $data['date_fin'] ?? null, $contrat->id);
            }

            $contrat->update($data);
        });

        // PDF remis à jour tout de suite. Après une version signée, une nouvelle version (à faire
        // signer) n'est préparée que si une clause du contrat a réellement changé.
        $erreur = $contrat->statut_contrat === StatutContrat::ACTIF
            ? app(DocumentContratService::class)->genererAutomatiquement($contrat, auth()->user(), apresSignature: $contrat->wasChanged(DocumentContratService::CHAMPS_CONTRACTUELS))
            : null;

        return $this->apresEnregistrement($contrat, 'Contrat mis à jour.', $erreur);
    }

    /**
     * Vers la page du contrat (PDF, versions) pour qui peut la consulter, sinon vers la fiche du
     * salarié comme avant. Un échec du PDF est dit en clair, le contrat reste enregistré.
     */
    private function apresEnregistrement(Contrat $contrat, string $succes, ?string $erreurPdf): RedirectResponse
    {
        $redirection = $this->aAccesContrat(auth()->user(), $contrat)
            ? redirect()->route('contrats.document', $contrat)
            : redirect()->route('employes.edit', $contrat->employe_id);

        if ($erreurPdf !== null) {
            return $redirection->with('success', $succes)->with('error', 'Le PDF du contrat n’a pas pu être préparé. '.$erreurPdf);
        }

        return $redirection->with('success', $contrat->statut_contrat === StatutContrat::ACTIF
            ? $succes.' Le PDF du contrat est prêt ; il reste à le faire signer.'
            : $succes);
    }

    /** Sans période d'essai (0), l'unité n'a pas de sens : elle est vidée. */
    private function normaliserConditions(array $data): array
    {
        if (array_key_exists('periode_essai_duree', $data) && in_array($data['periode_essai_duree'], [null, 0, '0'], true)) {
            $data['periode_essai_unite'] = null;
        }
        if (($data['type_contrat'] ?? null) === TypeContrat::CDI->value) {
            $data['motif_cdd'] = null;
        }

        return $data;
    }

    public function destroy(Contrat $contrat): RedirectResponse
    {
        $this->authorize('delete', $contrat);
        DroitsContrat::exigerPerimetre($contrat->employe);

        $employeId = $contrat->employe_id;
        $contrat->delete();

        return redirect()->route('employes.edit', $employeId)
            ->with('success', 'Contrat supprimé.');
    }

    /**
     * L'appartenance de l'employé à l'organisation est contrôlée par ContratService::verrouillerEmploye() (404, comme
     * à la création), pas ici.
     */
    private function rules(Request $request, bool $creation = false): array
    {
        $isCdd = $request->input('type_contrat') === TypeContrat::CDD->value;
        // Conditions reprises dans le PDF (ADR 0048) : obligatoires à la création ; facultatives en
        // modification pour les contrats antérieurs (le PDF signale alors ce qui manque).
        $requis = $creation ? 'required' : 'nullable';

        return [
            'periode_essai_duree' => [$requis, 'integer', 'min:0', 'max:99'],
            'periode_essai_unite' => [
                Rule::requiredIf(fn () => (int) $request->input('periode_essai_duree') > 0),
                'nullable', Rule::in(array_keys(Contrat::UNITES_PERIODE_ESSAI)),
            ],
            'heures_hebdomadaires' => [$requis, 'numeric', 'gt:0', 'max:168', 'decimal:0,2'],
            'motif_cdd' => [$creation && $isCdd ? 'required' : 'nullable', 'string', 'max:255'],
            'employe_id' => ['required', 'exists:employes,id'],
            'type_contrat' => ['required', Rule::in(TypeContrat::values())],
            'date_debut' => 'required|date',
            'date_fin' => $isCdd
                ? ['required', 'date', 'after_or_equal:date_debut']
                : ['nullable', 'date', 'after_or_equal:date_debut'],
            'salaire_base' => 'nullable|numeric|min:0',
            'statut_contrat' => ['nullable', Rule::in(StatutContrat::values())],
            // Primes ajoutées à la création seulement : ensuite, la fiche du salarié (AFF-006).
            ...($creation ? [
                'primes' => ['nullable', 'array', 'max:20'],
                'primes.*.type_remuneration_id' => ['required', 'string'],
                'primes.*.date_debut' => ['required', 'date_format:Y-m-d'],
                'primes.*.montant' => ['nullable', 'numeric', 'gt:0', 'max:9999999999999'],
                'primes.*.taux' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            ] : []),
        ];
    }

    private function messages(): array
    {
        return [
            'employe_id.required' => "L'employé est obligatoire.",
            'employe_id.exists' => 'Employé introuvable.',
            'type_contrat.required' => 'Le type de contrat est obligatoire.',
            'type_contrat.in' => 'Type de contrat invalide.',
            'date_debut.required' => 'La date de début est obligatoire.',
            'date_fin.required' => 'La date de fin est obligatoire pour un CDD.',
            'date_fin.after_or_equal' => 'La date de fin doit être égale ou postérieure à la date de début.',
            'salaire_base.numeric' => 'Le salaire doit être un nombre.',
            'salaire_base.min' => 'Le salaire ne peut pas être négatif.',
            'periode_essai_duree.required' => 'Indiquez la durée de la période d’essai (0 s’il n’y en a pas).',
            'periode_essai_duree.integer' => 'La durée de la période d’essai doit être un nombre entier, sans lettres.',
            'periode_essai_duree.min' => 'La durée de la période d’essai ne peut pas être négative.',
            'periode_essai_duree.max' => 'La durée de la période d’essai ne peut pas dépasser 99.',
            'periode_essai_unite.required' => 'Choisissez « Semaines » ou « Mois » pour la période d’essai.',
            'periode_essai_unite.in' => 'Choisissez « Semaines » ou « Mois » pour la période d’essai.',
            'heures_hebdomadaires.required' => 'Indiquez le nombre d’heures de travail par semaine.',
            'heures_hebdomadaires.numeric' => 'Le nombre d’heures doit être un nombre, sans lettres.',
            'heures_hebdomadaires.gt' => 'Le nombre d’heures doit être supérieur à 0.',
            'heures_hebdomadaires.max' => 'Le nombre d’heures par semaine ne peut pas dépasser 168.',
            'heures_hebdomadaires.decimal' => 'Le nombre d’heures accepte au plus deux chiffres après la virgule.',
            'motif_cdd.required' => 'Indiquez le motif du CDD (ex. remplacement d’un salarié absent).',
            'motif_cdd.max' => 'Le motif du CDD est limité à 255 caractères.',
            'primes.*.type_remuneration_id.required' => 'Choisissez la prime, ou retirez cette ligne.',
            'primes.*.date_debut.required' => 'Indiquez la date d’effet de cette prime.',
            'primes.*.date_debut.date_format' => 'La date d’effet de cette prime est invalide.',
            'primes.*.montant.numeric' => 'Le montant doit être un nombre, sans lettres.',
            'primes.*.montant.gt' => 'Le montant doit être supérieur à 0.',
            'primes.*.montant.max' => 'Le montant est trop élevé.',
            'primes.*.taux.numeric' => 'Le taux doit être un nombre, sans lettres.',
            'primes.*.taux.gt' => 'Le taux doit être supérieur à 0.',
            'primes.*.taux.max' => 'Le taux ne peut pas dépasser 100 %.',
        ];
    }

    /**
     * Le salaire ne se saisit qu'avec `rh-remunerations.read` : sans cette permission, la valeur
     * envoyée est ignorée (le salaire existant reste intact en modification).
     */
    private function sansSalaireNonAutorise(array $data): array
    {
        if (! auth()->user()->can('rh-remunerations.read')) {
            unset($data['salaire_base']);
        }

        return $data;
    }
}
