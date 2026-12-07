<?php

namespace App\Http\Controllers\Logistique;

use App\Http\Controllers\Controller;
use App\Notifications\DestinationTransfertChangeeNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Ouvre, depuis la cloche du back-office, une notification de changement de destination
 * (ADR 0077) : la marque lue, avec les autres redirections non lues du même transfert (déjà
 * traitées par cette ouverture), puis redirige vers la fiche du transfert. 404 pour une
 * notification d'un autre utilisateur ; l'accès à la fiche reste contrôlé par sa propre route
 * (logistique.read et même organisation : l'ancienne destination l'ouvre sans pouvoir réceptionner).
 */
class OuvrirTransfertRedirigeController extends Controller
{
    public function __invoke(Request $request, string $notification): RedirectResponse
    {
        $ouverte = $request->user()->notifications()
            ->where('type', DestinationTransfertChangeeNotification::class)
            ->whereKey($notification)
            ->firstOrFail();

        $transfertId = $ouverte->data['resource']['id'] ?? null;

        $request->user()->unreadNotifications()
            ->where('type', DestinationTransfertChangeeNotification::class)
            ->get()
            ->filter(fn ($n) => $n->is($ouverte) || ($n->data['resource']['id'] ?? null) === $transfertId)
            ->each->markAsRead();

        return redirect()->route('logistique.show', $transfertId);
    }
}
