<?php

namespace App\Support\Ventes;

use App\Models\CommandeVente;
use App\Models\CommandeVenteRetour;
use App\Models\CommandeVenteRetourLigne;
use App\Models\User;
use App\Services\Ventes\ReceptionRetourVenteService;
use Illuminate\Support\Collection;

/**
 * Retours d'une vente tels que la fiche les affiche (ADR 0003, ADR 0082) : la déclaration, puis
 * l'état de la réception à l'agence, la répartition constatée et le suivi commercial. L'action
 * « Réceptionner le retour » n'est proposée qu'à qui peut la faire, selon la règle du service
 * (ReceptionRetourVenteService::raisonReceptionImpossible()) ; le serveur la revérifie à l'envoi.
 */
final class PresentationRetoursVente
{
    /** @return Collection<int, array<string, mixed>> */
    public static function pour(CommandeVente $commande, User $user): Collection
    {
        $commande->loadMissing(['retours.createdBy', 'retours.lignes', 'retours.receptionnePar', 'retours.livreur.personne']);

        $enAttente = $commande->retours->contains(fn (CommandeVenteRetour $r) => $r->estEnAttenteReception());
        // Une seule lecture pour toute la fiche, et seulement si une réception est encore à faire.
        $miseDeCotePermise = $enAttente && ReceptionRetourVenteService::raisonMiseDeCoteImpossible($commande) === null;

        return $commande->retours->map(function (CommandeVenteRetour $r) use ($user, $miseDeCotePermise) {
            $raison = $r->estEnAttenteReception() ? ReceptionRetourVenteService::raisonReceptionImpossible($r, $user) : null;

            return [
                'id' => $r->id,
                'nature' => $r->nature,
                'created_at' => $r->created_at->format('d/m/Y H:i'),
                'created_by' => $r->createdBy?->name ?? 'Système',
                'motif' => $r->motif->value,
                'motif_label' => $r->motif->label(),
                'commentaire' => $r->commentaire,
                'quantite_totale' => $r->quantite_totale,
                'montant_retourne' => (float) $r->montant_retourne,
                'retour_total' => $r->retour_total,
                'statut_reception' => $r->statut_reception,
                'statut_reception_label' => $r->estEnAttenteReception() ? 'En attente de réception' : 'Réceptionné',
                'livreur' => $r->livreur?->libelleAffichage(),
                'receptionne_at' => $r->receptionne_at?->format('d/m/Y H:i'),
                'receptionne_par' => $r->receptionnePar?->name,
                'commentaire_reception' => $r->commentaire_reception,
                'derogation_meme_auteur' => (bool) $r->derogation_meme_auteur,
                'a_suivre' => $r->suivi_commercial === CommandeVenteRetour::SUIVI_A_SUIVRE,
                'can_receptionner' => $r->estEnAttenteReception() && $raison === null,
                // Habilité mais déclarant sans dérogation : l'action reste masquée, la raison s'affiche.
                'reception_impossible' => $r->estEnAttenteReception() && $user->can('ventes.receptionner_retour') ? $raison : null,
                'mise_de_cote_permise' => $r->estEnAttenteReception() && $miseDeCotePermise,
                'lignes' => $r->lignes->map(fn (CommandeVenteRetourLigne $rl) => [
                    'id' => $rl->id,
                    'produit_nom' => $rl->libelle_snapshot,
                    'quantite' => $rl->quantite_retournee,
                    'montant' => (float) $rl->montant_retourne,
                    'quantite_recue_saine' => $rl->quantite_recue_saine,
                    'quantite_cassee' => $rl->quantite_cassee,
                    'quantite_perdue' => $rl->quantite_perdue,
                    'quantite_restee_client' => $rl->quantite_restee_client,
                    'quantite_refus_annule' => $rl->quantite_refus_annule,
                    'quantite_autre' => $rl->quantite_autre,
                    'justification_autre' => $rl->justification_autre,
                    'quantite_mise_de_cote' => $rl->quantite_mise_de_cote,
                ])->values(),
            ];
        })->values();
    }
}
