<?php

namespace App\Http\Controllers\Ventes;

use App\Enums\StatutCommandeVente;
use App\Enums\TypeEcartLogistique;
use App\Http\Controllers\Controller;
use App\Jobs\NotifierChargementValideCommandeVenteJob;
use App\Models\CommandeVente;
use App\Services\CommandeVenteActiviteService;
use App\Services\CommandeVenteService;
use App\Support\Stock\Ecarts\SaisieEcarts;
use App\Support\Ventes\CommandeVenteFormBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AvancerStatutVenteController extends Controller
{
    /**
     * Avancer d'une étape dans le workflow :
     *   BROUILLON → A_CHARGER → CHARGEMENT_EN_COURS → LIVRAISON_EN_COURS
     * Pour les commandes à réception explicite uniquement (cf.
     * CommandeVente::requiertReceptionExplicite() : distribution_client, Grossiste + Livraison),
     * une étape supplémentaire est possible depuis LIVRAISON_EN_COURS : la validation de
     * réception (→ LIVREE), cf. CommandeVenteService::validerReception().
     */
    public function __invoke(Request $request, CommandeVente $commande_vente, CommandeVenteFormBuilder $formBuilder): RedirectResponse
    {
        $this->authorize('avancerStatut', $commande_vente);

        $request->validate([
            'lignes' => ['sometimes', 'array'],
            'lignes.*.id' => ['required_with:lignes', 'string'],
            'lignes.*.quantite_chargee' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'lignes.*.type_ecart' => ['sometimes', 'nullable', Rule::enum(TypeEcartLogistique::class)],
            'lignes.*.commentaire_ecart' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Validation de réception (commandes à réception explicite uniquement, cf.
            // CommandeVenteService::validerReception()).
            'lignes.*.quantite_livree' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'lignes.*.type_ecart_reception' => ['sometimes', 'nullable', Rule::enum(TypeEcartLogistique::class)],
            'lignes.*.commentaire_ecart_reception' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Motif de l'écart, un seul par ligne (ADR 0081, D8 révisée) ; sans lui, l'ancien type et
            // le motif libre sont convertis, le type n'étant jamais cru.
            ...SaisieEcarts::regles(),
            // Surplus de réception accepté ou refusé par le client (révision du 20/12/2026).
            ...SaisieEcarts::reglesTraitementSurplus(),
            ...SaisieEcarts::reglesCommentaireGeneral(),
        ], SaisieEcarts::messages());

        $ancienStatut = $commande_vente->statut;

        try {
            if ($ancienStatut === StatutCommandeVente::CHARGEMENT_EN_COURS) {
                $formBuilder->ensurePartageLivraisonConformeAuChargement($commande_vente, $request->input('lignes') ?? []);
            }

            CommandeVenteService::avancerStatut($commande_vente, $request->input('lignes') ?? [], SaisieEcarts::commentaireGeneral($request->input('commentaire')));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $action = match ($ancienStatut) {
            StatutCommandeVente::BROUILLON => 'confirmee',
            StatutCommandeVente::A_CHARGER => 'chargement_demarre',
            StatutCommandeVente::CHARGEMENT_EN_COURS => 'chargement_valide',
            StatutCommandeVente::LIVRAISON_EN_COURS => 'reception_validee',
            default => 'statut_change',
        };

        // Le chargement et la réception sont tracés par le service, dans leur transaction, avec le
        // détail par produit (TracabiliteEtapesVente) : jamais une seconde fois ici.
        if (! in_array($action, ['chargement_valide', 'reception_validee'], true)) {
            CommandeVenteActiviteService::log($commande_vente, $action);
        }

        // Notifications transactionnelles SMS/WhatsApp (cf. rapport
        // notifications de commande, 07/09/2026) — même point métier exact
        // que l'activité `chargement_valide` ci-dessus, jamais un déclencheur
        // séparé. Le job décide lui-même s'il y a réellement un livreur/client
        // à notifier et si une règle est active — ne bloque jamais cette
        // réponse (queued).
        if ($action === 'chargement_valide') {
            NotifierChargementValideCommandeVenteJob::dispatch($commande_vente->id, $commande_vente->reference);
        }

        return redirect()->route('ventes.show', $commande_vente)
            ->with('success', 'Statut mis à jour.');
    }
}
