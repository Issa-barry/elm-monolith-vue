<?php

namespace App\Services\Logistique;

use App\Enums\MotifChangementDestination;
use App\Models\EquipeLivraison;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Notifications\DestinationTransfertChangeeNotification;
use App\Services\Notification\BeneficiaireUserResolver;
use App\Services\Notification\NotificationDispatcher;
use App\Services\Notification\PushBodyFormatter;
use App\Services\TransfertActiviteService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Changement de destination d'un transfert parti (ADR 0077). Opération métier distincte de la
 * modification d'un brouillon : le transfert garde sa référence, son site source, ses quantités et
 * ses commissions ; seule la destination, donc le site qui réceptionnera, change.
 *
 * - Aucun mouvement de stock : la sortie du départ reste celle du site source, et la marchandise
 *   n'entre en stock qu'à la réception, au site destinataire de ce moment-là.
 * - Aucune commission recalculée : elle est rattachée au site source (CommissionEnveloppeGenerator).
 * - Un retour partiel déjà enregistré reste acquis : tout le reste (chargé − retourné) part vers la
 *   nouvelle destination, qui ne pourra pas réceptionner davantage (ADR 0029).
 * - Une réception commencée par l'ancienne destination (saisie API avant validation) est effacée et
 *   tracée : la nouvelle destination repart d'une saisie vide.
 * - Changement et historique sont écrits ensemble, sous le verrou du transfert ; la destination
 *   vue par l'appelant est revérifiée, comme la réception le fait de son côté
 *   (TransfertLogistiqueService::verifierReceptionnaire()). Les notifications partent après le commit.
 */
class ChangementDestinationTransfertService
{
    public const COMMENTAIRE_LONGUEUR_MAX = 1000;

    public const CATEGORIE_NOTIFICATION = 'livraisons';

    public const MESSAGE_DESTINATION_CHANGEE = 'La destination de ce transfert a changé entre-temps : rien n\'a été enregistré. Actualisez la page.';

    public const MESSAGE_COMMENTAIRE_REQUIS = 'Précisez la raison du changement de destination.';

    public const MESSAGE_COMMENTAIRE_TROP_LONG = 'Le commentaire ne peut pas dépasser 1 000 caractères.';

    /**
     * @param  string  $destinationAttendueId  destination affichée quand l'utilisateur a ouvert le changement
     * @param  ?string  $commentaire  obligatoire pour le motif « Autre », facultatif sinon
     * @param  ?string  $dateArriveePrevue  nouvelle date d'arrivée prévue (Y-m-d), facultative
     *
     * @throws ValidationException si le commentaire, la date, le site ou l'état du transfert ne le permettent pas
     */
    public static function changer(
        TransfertLogistique $transfert,
        string $destinationAttendueId,
        string $nouvelleDestinationId,
        MotifChangementDestination $motif,
        ?string $commentaire,
        ?string $dateArriveePrevue,
        User $auteur,
    ): TransfertLogistique {
        $commentaire = self::commentaireValide($motif, $commentaire);
        $date = self::dateArriveeValide($dateArriveePrevue);

        $resultat = DB::transaction(function () use ($transfert, $destinationAttendueId, $nouvelleDestinationId, $motif, $commentaire, $date, $auteur) {
            $verrouille = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();

            if ($verrouille->site_destination_id !== $destinationAttendueId) {
                self::refuser('nouvelle_destination_id', self::MESSAGE_DESTINATION_CHANGEE);
            }

            $raison = $verrouille->raisonChangementDestinationImpossible();
            if ($raison !== null) {
                self::refuser('statut', $raison);
            }

            $nouvelle = self::nouvelleDestination($verrouille, $nouvelleDestinationId);
            $verrouille->loadMissing(['siteSource' => fn ($q) => $q->withTrashed(), 'siteDestination' => fn ($q) => $q->withTrashed()]);
            $ancienne = $verrouille->siteDestination;
            $ancienneDateArrivee = $verrouille->date_arrivee_prevue?->toDateString();
            $statut = $verrouille->statut;

            $saisieEffacee = self::effacerSaisieReception($verrouille);

            $verrouille->update(array_filter([
                'site_destination_id' => $nouvelle->id,
                'date_arrivee_prevue' => $date?->toDateString(),
            ], fn ($valeur) => $valeur !== null));

            TransfertActiviteService::log($verrouille, 'destination_changee', [
                'ancienne_destination_id' => $ancienne?->id,
                'ancienne_destination' => $ancienne?->nom,
                'nouvelle_destination_id' => $nouvelle->id,
                'nouvelle_destination' => $nouvelle->nom,
                'motif' => $motif->label(),
                'motif_code' => $motif->value,
                'commentaire' => $commentaire,
                'statut' => $statut->value,
                'statut_label' => $statut->label(),
                'ancienne_date_arrivee_prevue' => $ancienneDateArrivee,
                'nouvelle_date_arrivee_prevue' => $date?->toDateString() ?? $ancienneDateArrivee,
            ], $auteur->id);

            if ($saisieEffacee !== []) {
                TransfertActiviteService::log($verrouille, 'reception_saisie_effacee', [
                    'ancienne_destination' => $ancienne?->nom,
                    'lignes' => $saisieEffacee,
                ], $auteur->id);
            }

            $changement = [
                'organization_id' => $verrouille->organization_id,
                'transfert_id' => $verrouille->id,
                'reference' => $verrouille->reference,
                'site_source' => $verrouille->siteSource?->nom ?? '—',
                'ancienne_destination_id' => $ancienne?->id,
                'ancienne_destination' => $ancienne?->nom ?? '—',
                'nouvelle_destination_id' => $nouvelle->id,
                'nouvelle_destination' => $nouvelle->nom,
                'equipe_livraison_id' => $verrouille->equipe_livraison_id,
                'motif' => $motif->label(),
                'motif_code' => $motif->value,
                'commentaire' => $commentaire,
                'auteur_id' => $auteur->id,
                'auteur' => trim($auteur->prenom.' '.$auteur->nom) ?: null,
                'change_le' => now()->toIso8601String(),
            ];

            // Après le commit seulement : une redirection refusée ou annulée ne notifie rien.
            DB::afterCommit(fn () => self::notifier($changement));

            return $verrouille->fresh();
        });

        $transfert->refresh();

        return $resultat;
    }

    /**
     * Commentaire du motif, espaces de début et de fin retirés : fait d'espaces seuls, il est absent.
     * Obligatoire pour « Autre », facultatif sinon. Contrôlé ici pour tout appelant, en plus de la
     * validation HTTP.
     *
     * @throws ValidationException
     */
    public static function commentaireValide(MotifChangementDestination $motif, ?string $commentaire): ?string
    {
        $commentaire = trim((string) $commentaire);
        $commentaire = $commentaire === '' ? null : $commentaire;

        if ($commentaire === null && $motif->exigeCommentaire()) {
            self::refuser('commentaire', self::MESSAGE_COMMENTAIRE_REQUIS);
        }

        if ($commentaire !== null && mb_strlen($commentaire) > self::COMMENTAIRE_LONGUEUR_MAX) {
            self::refuser('commentaire', self::MESSAGE_COMMENTAIRE_TROP_LONG);
        }

        return $commentaire;
    }

    /** @throws ValidationException */
    private static function dateArriveeValide(?string $date): ?Carbon
    {
        if ($date === null || trim($date) === '') {
            return null;
        }

        try {
            $jour = Carbon::parse($date)->startOfDay();
        } catch (Throwable) {
            self::refuser('date_arrivee_prevue', 'La date d\'arrivée prévue est invalide.');
        }

        if ($jour->lt(today())) {
            self::refuser('date_arrivee_prevue', 'La date d\'arrivée prévue ne peut pas être antérieure à aujourd\'hui.');
        }

        return $jour;
    }

    /** @throws ValidationException */
    private static function nouvelleDestination(TransfertLogistique $transfert, string $siteId): Site
    {
        $site = Site::where('organization_id', $transfert->organization_id)->whereKey($siteId)->first();

        // Mêmes sites qu'à la création d'un transfert : tout site de l'organisation, quel que soit son
        // statut (décision du 07/12/2026, C1) ; un site supprimé n'est jamais proposé.
        if ($site === null) {
            self::refuser('nouvelle_destination_id', 'Le site choisi n\'existe pas dans votre organisation.');
        }

        if ($site->id === $transfert->site_source_id) {
            self::refuser('nouvelle_destination_id', 'La nouvelle destination ne peut pas être le site de départ : pour faire revenir la marchandise, enregistrez un retour.');
        }

        if ($site->id === $transfert->site_destination_id) {
            self::refuser('nouvelle_destination_id', 'Le transfert est déjà destiné à ce site.');
        }

        return $site;
    }

    /**
     * Efface la réception commencée par l'ancienne destination (quantité reçue, type et motif
     * d'écart) et retourne ce qui a été effacé, ligne par ligne, pour l'historique.
     *
     * @return list<array<string, mixed>>
     */
    private static function effacerSaisieReception(TransfertLogistique $transfert): array
    {
        $effacees = [];

        $transfert->load('lignes.variante.produit');
        foreach ($transfert->lignes as $ligne) {
            if ($ligne->quantite_recue === null && $ligne->ecart_type === null && $ligne->ecart_motif === null) {
                continue;
            }

            $effacees[] = [
                'ligne_id' => $ligne->id,
                'produit' => self::libelle($ligne),
                'quantite_recue' => $ligne->quantite_recue,
                'ecart_type' => $ligne->ecart_type?->value,
                'ecart_motif' => $ligne->ecart_motif,
            ];

            $ligne->update(['quantite_recue' => null, 'ecart_type' => null, 'ecart_motif' => null]);
        }

        return $effacees;
    }

    private static function libelle(TransfertLigne $ligne): string
    {
        return $ligne->variante?->produit?->nom ?? 'Produit';
    }

    /**
     * Dans l'application et en push : la nouvelle destination doit réceptionner, l'ancienne n'a
     * plus à le faire, le livreur de l'équipe affectée (s'il a un compte) livre ailleurs, les
     * administrateurs sont informés. Chacun ne reçoit qu'un message (le plus opérationnel),
     * l'auteur aucun. Un échec d'envoi ne remonte jamais : la redirection est déjà enregistrée.
     *
     * @param  array<string, mixed>  $changement
     */
    public static function notifier(array $changement): void
    {
        try {
            $exclus = collect([$changement['auteur_id']]);

            $nouvelle = self::utilisateursDuSite($changement['organization_id'], $changement['nouvelle_destination_id'])
                ->reject(fn (User $u) => $exclus->contains($u->id));
            $exclus = $exclus->merge($nouvelle->pluck('id'));

            $ancienne = $changement['ancienne_destination_id'] === null ? collect() : self::utilisateursDuSite($changement['organization_id'], $changement['ancienne_destination_id'])
                ->reject(fn (User $u) => $exclus->contains($u->id));
            $exclus = $exclus->merge($ancienne->pluck('id'));

            $livreurs = self::livreursDeLEquipe($changement['equipe_livraison_id'] ?? null)
                ->reject(fn (User $u) => $exclus->contains($u->id));
            $exclus = $exclus->merge($livreurs->pluck('id'));

            $admins = self::administrateurs($changement['organization_id'])
                ->reject(fn (User $u) => $exclus->contains($u->id));

            foreach ([
                DestinationTransfertChangeeNotification::NOUVELLE_DESTINATION => $nouvelle,
                DestinationTransfertChangeeNotification::ANCIENNE_DESTINATION => $ancienne,
                DestinationTransfertChangeeNotification::LIVREUR => $livreurs,
                DestinationTransfertChangeeNotification::ADMINISTRATEUR => $admins,
            ] as $destinataire => $utilisateurs) {
                if ($utilisateurs->isEmpty()) {
                    continue;
                }

                $notification = new DestinationTransfertChangeeNotification($changement, $destinataire);
                $donnees = $notification->toArray($utilisateurs->first());

                NotificationDispatcher::send(
                    $notification,
                    $utilisateurs->values(),
                    self::CATEGORIE_NOTIFICATION,
                    fn () => [
                        'title' => $donnees['titre'],
                        'body' => PushBodyFormatter::format($donnees),
                        'data' => ['type' => 'transfer.destination_changed', 'transfert_id' => $changement['transfert_id']],
                    ],
                );
            }
        } catch (Throwable $e) {
            Log::error('DestinationTransfertChangeeNotification : envoi échoué', [
                'transfert_id' => $changement['transfert_id'],
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Livreurs de l'équipe affectée au transfert qui ont un compte, résolus comme pour « Transfert
     * créé » (NotifierLivreursTransfertJob). Sans équipe ou sans compte : personne.
     *
     * @return Collection<int, User>
     */
    private static function livreursDeLEquipe(?string $equipeLivraisonId): Collection
    {
        if ($equipeLivraisonId === null) {
            return collect();
        }

        return (EquipeLivraison::find($equipeLivraisonId)?->livreurs ?? collect())
            ->map(fn ($livreur) => BeneficiaireUserResolver::resolve('livreur', $livreur->id))
            ->filter(fn (?User $u) => $u !== null && $u->is_active !== false)
            ->unique('id')
            ->values();
    }

    /**
     * Utilisateurs actifs rattachés au site et ayant `logistique.update`, comme les alertes d'écart
     * de réception (ADR 0032).
     *
     * @return Collection<int, User>
     */
    private static function utilisateursDuSite(string $organizationId, string $siteId): Collection
    {
        return User::where('organization_id', $organizationId)
            ->whereHas('sites', fn ($q) => $q->where('sites.id', $siteId))
            ->with('roles', 'permissions')
            ->get()
            ->filter(fn (User $u) => $u->is_active !== false && $u->checkPermissionTo('logistique.update'))
            ->values();
    }

    /** @return Collection<int, User> */
    private static function administrateurs(string $organizationId): Collection
    {
        return User::where('organization_id', $organizationId)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'admin_entreprise']))
            ->get()
            ->filter(fn (User $u) => $u->is_active !== false)
            ->values();
    }

    /** @throws ValidationException */
    private static function refuser(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }
}
