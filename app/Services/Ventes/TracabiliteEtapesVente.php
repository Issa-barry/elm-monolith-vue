<?php

namespace App\Services\Ventes;

use App\Enums\AuditEvent;
use App\Enums\StatutCommandeVente;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\CommandeVenteActiviteService;
use App\Support\Stock\Ecarts\EcartQualifie;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\TraceSaisie;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Trace d'une étape logistique validée d'une vente (chargement, réception) : une entrée au journal
 * d'activité (événement métier, détail par produit) et une entrée à l'historique des modifications
 * (statut et montant avant / après, quantités déclarées). Écrite dans la transaction et sous le
 * verrou de l'étape : une étape refusée ou rejouée ne laisse aucune trace, une étape validée en
 * laisse exactement une. Les valeurs sont figées ; une annulation ultérieure ajoute sa propre trace
 * sans effacer celle-ci.
 */
final class TracabiliteEtapesVente
{
    /**
     * @param  array<string, EcartQualifie>  $ecarts  saisie qualifiée, indexée par ligne
     * @param  ?string  $commentaire  commentaire général facultatif de l'étape ; ne remplace aucun motif
     */
    public static function tracer(
        CommandeVente $commande,
        EtapeEcart $etape,
        array $ecarts,
        StatutCommandeVente $statutAvant,
        float $montantAvant,
        ?string $commentaire = null,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('La trace d\'une étape s\'écrit dans la transaction de l\'étape.');
        }

        [$action, $evenement, $cle] = match ($etape) {
            EtapeEcart::CHARGEMENT_VENTE => ['chargement_valide', AuditEvent::CHARGEMENT_VALIDE, 'chargement'],
            EtapeEcart::RECEPTION_VENTE => ['reception_validee', AuditEvent::RECEPTION_VALIDEE, 'reception'],
            default => throw new LogicException("Étape sans trace de vente : {$etape->value}."),
        };

        $commande->loadMissing('lignes.variante.produit');
        $lignes = $commande->lignes
            ->filter(fn (CommandeVenteLigne $l) => isset($ecarts[$l->id]))
            ->map(fn (CommandeVenteLigne $l) => TraceSaisie::ligne(
                $l->libelle_snapshot ?? $l->variante?->produit?->nom ?? 'Produit',
                $ecarts[$l->id],
            ))
            ->values()
            ->all();
        $montantApres = (float) $commande->total_commande;

        CommandeVenteActiviteService::log($commande, $action, array_filter([
            'quantite' => array_sum(array_column($lignes, 'quantite')),
            'lignes' => $lignes,
            'montant_avant' => $montantAvant,
            'montant_apres' => $montantApres,
            'commentaire' => $commentaire,
        ], fn ($valeur) => $valeur !== null));

        $auteur = Auth::user();

        app(AuditLogService::class)->record(
            $commande,
            $evenement,
            $auteur instanceof User ? $auteur : null,
            ['statut' => $statutAvant->value, 'total_commande' => $montantAvant],
            ['statut' => $commande->statut->value, 'total_commande' => $montantApres, $cle => $lignes],
        );
    }
}
