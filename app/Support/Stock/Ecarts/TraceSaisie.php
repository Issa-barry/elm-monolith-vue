<?php

namespace App\Support\Stock\Ecarts;

/**
 * Détail d'une saisie de quantités, figé dans le journal d'activité et l'historique d'une opération
 * (chargement, réception) au moment de sa validation. Les valeurs sont des copies, jamais relues sur
 * les lignes : une correction ou une annulation ultérieure ne réécrit pas ce qui a été déclaré.
 */
final class TraceSaisie
{
    /**
     * L'excédent (réception de transfert seulement) est la quantité déclarée en plus de la saisie,
     * déjà présente dans les motifs (« Excédent constaté »).
     *
     * @return array{produit: string, reference: int, quantite: int, ecart: int, sens: string, excedent: int, motifs: list<array{code: string, motif: string, quantite: int, commentaire: ?string}>}
     */
    public static function ligne(string $produit, EcartQualifie $ecart): array
    {
        return [
            'produit' => $produit,
            'reference' => $ecart->reference,
            'quantite' => $ecart->saisie,
            'ecart' => $ecart->ecart,
            'sens' => $ecart->sens->value,
            'excedent' => $ecart->excedent,
            'motifs' => array_map(fn (PartEcart $part) => [
                'code' => $part->motif->value,
                'motif' => $part->motif->label(),
                'quantite' => $part->quantite,
                'commentaire' => $part->commentaire,
            ], $ecart->parts),
        ];
    }
}
