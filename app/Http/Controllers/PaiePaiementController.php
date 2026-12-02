<?php

namespace App\Http\Controllers;

use App\Models\PaieLigne;
use App\Models\PaiePaiement;
use App\Services\Comptabilite\PaiementSalaireService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Ancien écran Paie (RH) — conservé jusqu'au retrait prévu de ce circuit. Les paiements passent par
 * le même service que Comptabilité > Paiement salaire (verrou, reste relu sous verrou, agence).
 */
class PaiePaiementController extends Controller
{
    public function store(Request $request, PaieLigne $ligne, PaiementSalaireService $paiements): RedirectResponse
    {
        $this->authorize('pay', $ligne->periode);

        $data = $request->validate(
            PaiementSalaireService::regles() + ['date_paiement' => ['required', 'date']],
            PaiementSalaireService::messages(),
        );

        // Idempotence (ADR 0073, lot 2) : même clé d'opération = même paiement, jamais deux.
        $operation = PaiementSalaireService::operationPourLigne($request, $ligne, $data);

        try {
            $paiements->payerLigne($ligne, $request->user(), $data, $operation);
        } catch (UniqueConstraintViolationException) {
            return back()->with('success', 'Paiement enregistré.');
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['montant' => $e->getMessage()]);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return back()->withErrors(['comptabilisation' => "Paiement non enregistré : {$e->getMessage()}"]);
        }

        return back()->with('success', 'Paiement enregistré.');
    }

    public function destroy(Request $request, PaiePaiement $paiement, PaiementSalaireService $paiements): RedirectResponse
    {
        $this->authorize('annulerPaiement', $paiement->ligne->periode);
        $data = $request->validate(PaiementSalaireService::reglesAnnulation(), [
            'motif.required' => "Indiquez le motif de l'annulation.",
            'motif.min' => "Indiquez le motif de l'annulation (5 caractères au moins).",
        ]);

        $paiements->annulerPaiement($paiement, $request->user(), $data['motif']);

        return back()->with('success', 'Paiement annulé.');
    }
}
