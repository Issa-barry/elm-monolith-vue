<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Changement de destination d'un transfert parti (ADR 0077), dans l'application et en push
 * (cf. ChangementDestinationTransfertService::notifier()). Le message dépend du destinataire :
 * l'ancienne destination n'a plus à réceptionner, la nouvelle doit réceptionner, le livreur livre
 * ailleurs, les administrateurs sont informés. Données figées au moment du changement : une redirection suivante
 * produit une nouvelle notification, jamais une réécriture.
 */
class DestinationTransfertChangeeNotification extends Notification
{
    public const ANCIENNE_DESTINATION = 'ancienne_destination';

    public const NOUVELLE_DESTINATION = 'nouvelle_destination';

    public const ADMINISTRATEUR = 'administrateur';

    /** Livreur de l'équipe affectée au transfert, s'il a un compte (ADR 0077, lot 3). */
    public const LIVREUR = 'livreur';

    /**
     * @param  array<string, mixed>  $changement  cf. ChangementDestinationTransfertService::changer()
     */
    public function __construct(
        private readonly array $changement,
        private readonly string $destinataire,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $c = $this->changement;
        $commentaire = $c['commentaire'] ?? null;
        $motif = Str::limit($commentaire === null ? $c['motif'] : "{$c['motif']} — {$commentaire}", 150);

        [$titre, $message] = match ($this->destinataire) {
            self::NOUVELLE_DESTINATION => [
                'Transfert à réceptionner',
                "Réf. {$c['reference']} — ce transfert parti de {$c['site_source']} est désormais destiné à {$c['nouvelle_destination']} (au lieu de {$c['ancienne_destination']}). Motif : {$motif}",
            ],
            self::LIVREUR => [
                'Destination de livraison modifiée',
                "Réf. {$c['reference']} — livrez désormais à {$c['nouvelle_destination']} (et non plus à {$c['ancienne_destination']}). Motif : {$motif}",
            ],
            self::ANCIENNE_DESTINATION => [
                'Transfert redirigé',
                "Réf. {$c['reference']} — ce transfert n'est plus destiné à {$c['ancienne_destination']} : il est redirigé vers {$c['nouvelle_destination']}. Motif : {$motif}",
            ],
            default => [
                'Changement de destination',
                "Réf. {$c['reference']} — destination changée : {$c['ancienne_destination']} → {$c['nouvelle_destination']} (départ : {$c['site_source']}). Motif : {$motif}",
            ],
        };

        return [
            'type' => 'transfert_destination_changee',
            'titre' => $titre,
            'message' => $message,
            'resource' => [
                'type' => 'transfert_logistique',
                'id' => $c['transfert_id'],
            ],
            'destinataire' => $this->destinataire,
            'reference' => $c['reference'],
            'site_source' => $c['site_source'],
            'ancienne_destination' => $c['ancienne_destination'],
            'nouvelle_destination' => $c['nouvelle_destination'],
            'motif' => $c['motif'],
            'motif_code' => $c['motif_code'] ?? null,
            'commentaire' => $commentaire,
            'auteur' => $c['auteur'],
            'change_le' => $c['change_le'],
        ];
    }
}
