<?php

namespace App\Http\Controllers;

use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Jobs\NotifierChargementValideTransfertJob;
use App\Models\TransfertLogistique;
use App\Services\TransfertActiviteService;
use App\Services\TransfertLogistiqueService;
use App\Support\Stock\Ecarts\SaisieEcarts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gère les transitions de statut d'un transfert logistique.
 *
 * POST /logistique/{transfert}/statut          → avancer
 * DELETE /logistique/{transfert}/statut        → annuler
 */
class TransfertStatutController extends Controller
{
    /**
     * Avancer d'une étape.
     */
    public function avancer(Request $request, TransfertLogistique $transfert_logistique): RedirectResponse
    {
        $this->authorize('avancerStatut', $transfert_logistique);

        // Saisie exigée au chargement et à la réception, ligne par ligne, par le service.
        $request->validate([
            'lignes' => ['sometimes', 'array'],
            'lignes.*.id' => ['required_with:lignes', 'string'],
            // Chargement (CHARGEMENT → TRANSIT)
            'lignes.*.quantite_chargee' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'lignes.*.motif_ecart_chargement' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Réception (TRANSIT → RECEPTION)
            'lignes.*.quantite_recue' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'lignes.*.ecart_type' => ['sometimes', 'nullable', Rule::enum(TypeEcartLogistique::class)],
            'lignes.*.ecart_motif' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Motif de l'écart (un seul, D8 révisée) et excédent de réception (ADR 0081) ; sans eux,
            // l'ancien type et le motif libre sont convertis, le type n'étant jamais cru.
            ...SaisieEcarts::regles(),
            ...SaisieEcarts::reglesExcedent(),
            ...SaisieEcarts::reglesCommentaireGeneral(),
            // Destination affichée à l'ouverture de la réception (ADR 0077) : obligatoire sur le web,
            // la fenêtre de réception l'envoie toujours. L'API reste tolérante jusqu'au lot 3.
            'destination_attendue_id' => [
                Rule::requiredIf($transfert_logistique->statut === StatutTransfert::TRANSIT),
                'nullable',
                'string',
            ],
        ], [
            ...SaisieEcarts::messages(),
            'destination_attendue_id.required' => 'La destination affichée est inconnue : rechargez la fiche du transfert avant de réceptionner.',
        ]);

        // Saisie et transition sous le même verrou, au statut vu par cette requête (ADR 0074). À la
        // réception, la destination vue et les droits du réceptionnaire sont relus sous ce verrou
        // (ADR 0077) : une redirection intervenue entre-temps fait refuser la réception.
        $ancienStatut = $transfert_logistique->statut;

        try {
            TransfertLogistiqueService::avancerStatut(
                $transfert_logistique,
                $ancienStatut,
                $request->input('lignes') ?? [],
                $request->input('destination_attendue_id'),
                $request->user(),
                commentaire: SaisieEcarts::commentaireGeneral($request->input('commentaire')),
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $action = match ($ancienStatut) {
            StatutTransfert::BROUILLON => 'chargement_demarre',
            StatutTransfert::CHARGEMENT => 'chargement_valide',
            StatutTransfert::TRANSIT => 'reception_validee',
            StatutTransfert::RECEPTION => 'cloture',
            default => 'statut_change',
        };
        // Le chargement et la réception sont tracés par le service, dans leur transaction, avec le
        // détail par produit (TracabiliteEtapesTransfert) : jamais une seconde fois ici.
        if (! in_array($action, ['chargement_valide', 'reception_validee'], true)) {
            TransfertActiviteService::log($transfert_logistique, $action);
        }

        // Notifications transactionnelles SMS/WhatsApp (cf. rapport
        // notifications de commande, 07/09/2026) — même point métier exact que
        // l'activité `chargement_valide` ci-dessus. Livreur uniquement (aucun
        // client sur un transfert logistique), cf. docblock du job.
        if ($action === 'chargement_valide') {
            NotifierChargementValideTransfertJob::dispatch($transfert_logistique->id, $transfert_logistique->reference);
        }

        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('success', 'Statut mis à jour.');
    }

    /**
     * Annuler le transfert.
     */
    public function annuler(TransfertLogistique $transfert_logistique): RedirectResponse
    {
        $this->authorize('annuler', $transfert_logistique);

        // Gate::before laisse passer le super admin quel que soit le statut : l'état est
        // revérifié ici, et renvoyé comme erreur de formulaire (pas un 422 brut qu'Inertia
        // afficherait en page d'erreur).
        if (! $transfert_logistique->isAnnulable()) {
            return back()->withErrors([
                'statut' => 'L\'annulation n\'est possible qu\'en phase de brouillon ou de chargement : la marchandise est déjà partie.',
            ]);
        }

        TransfertLogistiqueService::annuler($transfert_logistique);
        TransfertActiviteService::log($transfert_logistique, 'annule');

        return redirect()->route('logistique.show', $transfert_logistique)
            ->with('success', 'Transfert annulé.');
    }
}
