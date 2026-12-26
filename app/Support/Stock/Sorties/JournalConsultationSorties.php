<?php

namespace App\Support\Stock\Sorties;

use App\Enums\AuditEvent;
use App\Models\SortieStock;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Http\Request;

/**
 * Trace des consultations d'un bon de sortie (décision du 25/12/2026 : document sensible) :
 * ouverture de la fiche et du PDF (aperçu ou téléchargement), avec l'utilisateur, la date et
 * l'heure, le numéro du bon et l'action. Écrite dans le journal d'audit du bon, mais hors de
 * l'historique de la fiche (HistoriqueSortieStock), qui ne montre que les étapes du circuit.
 *
 * Seules les consultations volontaires comptent : le retour automatique sur la fiche après une
 * action (demande, modification, validation, remise, annulation, retour, réussie ou refusée) n'est
 * pas une consultation. Les contrôleurs de ces actions marquent la redirection (RETOUR_ACTION).
 */
final class JournalConsultationSorties
{
    public const ACTIONS = ['consultation', 'pdf'];

    /** Clé de session flash posée par les contrôleurs d'action sur leur redirection. */
    public const RETOUR_ACTION = 'sorties_stock_retour_action';

    public function __construct(private readonly AuditLogService $audit) {}

    /**
     * Ouverture volontaire de la fiche : ni rechargement partiel, ni retour après une action
     * (marqué, ou erreurs de validation renvoyées sur la page).
     */
    public static function estConsultationVolontaire(Request $request): bool
    {
        return ! $request->hasHeader('X-Inertia-Partial-Data')
            && ! $request->session()->has(self::RETOUR_ACTION)
            && ! $request->session()->has('errors');
    }

    public function fiche(SortieStock $sortie, User $user): void
    {
        $this->audit->record($sortie, AuditEvent::VIEWED, $user, null, ['numero' => $sortie->numero], ['action' => 'consultation']);
    }

    public function pdf(SortieStock $sortie, User $user, bool $apercu): void
    {
        $this->audit->record($sortie, AuditEvent::PRINTED, $user, null, [
            'numero' => $sortie->numero,
            'mode' => $apercu ? 'apercu' : 'telechargement',
        ], ['action' => 'pdf']);
    }
}
