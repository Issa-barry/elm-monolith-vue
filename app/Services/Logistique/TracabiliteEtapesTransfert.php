<?php

namespace App\Services\Logistique;

use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Services\TransfertActiviteService;
use App\Support\Stock\Ecarts\EcartQualifie;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\ReferenceEcart;
use App\Support\Stock\Ecarts\SensEcart;
use App\Support\Stock\Ecarts\TraceSaisie;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Trace des étapes logistiques d'un transfert au journal d'activité (« Historique du transfert »),
 * dans la transaction et sous le verrou de l'étape : chargement et réception validés avec le détail
 * par produit (quantité, référence, écart, motifs, excédent), réception invalidée avec les quantités
 * annulées. Les valeurs sont figées ; une invalidation ajoute sa trace sans effacer celle de la
 * réception qu'elle annule. Une étape refusée ou rejouée ne laisse aucune trace.
 */
final class TracabiliteEtapesTransfert
{
    /**
     * @param  array<string, EcartQualifie>  $ecarts  saisie qualifiée, indexée par ligne
     * @param  ?string  $commentaire  commentaire général facultatif de l'étape ; ne remplace aucun motif
     * @param  ?array<string, mixed>  $charge  contrôle de la charge totale au départ : totaux, limites et mesures manquantes (ADR 0084, TRL-015)
     */
    public static function tracer(TransfertLogistique $transfert, EtapeEcart $etape, array $ecarts, ?string $auteurId, ?string $commentaire = null, ?array $charge = null): void
    {
        self::exigerTransaction();

        $action = match ($etape) {
            EtapeEcart::CHARGEMENT_TRANSFERT => 'chargement_valide',
            EtapeEcart::RECEPTION_TRANSFERT => 'reception_validee',
            default => throw new LogicException("Étape sans trace de transfert : {$etape->value}."),
        };

        $transfert->loadMissing('lignes.variante.produit');
        $lignes = $transfert->lignes
            ->filter(fn (TransfertLigne $l) => isset($ecarts[$l->id]))
            ->map(fn (TransfertLigne $l) => TraceSaisie::ligne(self::produit($l), $ecarts[$l->id]))
            ->values()
            ->all();

        TransfertActiviteService::log($transfert, $action, array_filter([
            'etape' => $etape->value,
            'quantite' => array_sum(array_column($lignes, 'quantite')),
            'lignes' => $lignes,
            'commentaire' => $commentaire,
            'charge' => $charge,
        ], fn ($valeur) => $valeur !== null), $auteurId);
    }

    /**
     * Réception renvoyée en livraison : quantités reçues annulées, figées avant la nouvelle saisie.
     * Les motifs de la réception annulée restent dans sa propre entrée.
     */
    public static function tracerInvalidation(TransfertLogistique $transfert, ?string $auteurId, string $motif): void
    {
        self::exigerTransaction();

        $lignes = $transfert->lignes()->with('variante.produit')->get()
            ->filter(fn (TransfertLigne $l) => $l->quantite_recue !== null)
            ->map(function (TransfertLigne $l) {
                $reference = ReferenceEcart::receptionTransfert($l)->reference;
                $ecart = (int) $l->quantite_recue - $reference;

                return [
                    'produit' => self::produit($l),
                    'reference' => $reference,
                    'quantite' => (int) $l->quantite_recue,
                    'ecart' => $ecart,
                    'sens' => SensEcart::depuis($ecart)->value,
                    'motifs' => [],
                ];
            })
            ->values()
            ->all();

        TransfertActiviteService::log($transfert, 'reception_invalidee', [
            'etape' => EtapeEcart::RECEPTION_TRANSFERT->value,
            'motif' => $motif,
            'quantite' => array_sum(array_column($lignes, 'quantite')),
            'lignes' => $lignes,
        ], $auteurId);
    }

    private static function produit(TransfertLigne $ligne): string
    {
        return $ligne->designation;
    }

    private static function exigerTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('La trace d\'une étape s\'écrit dans la transaction de l\'étape.');
        }
    }
}
