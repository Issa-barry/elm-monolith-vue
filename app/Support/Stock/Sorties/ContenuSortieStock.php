<?php

namespace App\Support\Stock\Sorties;

use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Services\Stock\SortieStockService;

/**
 * Contenu lisible d'une demande de sortie, figé dans le journal d'audit à la demande et à chaque
 * modification : l'historique de la fiche montre ce qui a changé avec les libellés du moment, même
 * si un site, un véhicule ou un produit est renommé ensuite.
 */
final class ContenuSortieStock
{
    /** Champs comparés, dans l'ordre d'affichage, avec leur libellé. */
    public const CHAMPS = [
        'site' => 'Site de sortie',
        'destination' => 'Destination',
        'beneficiaire' => 'Bénéficiaire',
        'motif' => 'Motif',
        'date_intervention' => 'Date d’intervention',
        'observations' => 'Observations',
        'pieces' => 'Pièces',
    ];

    /** @return array<string, string|null> */
    public static function resume(SortieStock $sortie): array
    {
        $sortie->load(['site', 'vehicule', 'siteBeneficiaire', 'lignes.variante.produit', 'lignes.variante.valeurs.option']);

        return [
            'site' => $sortie->site?->nom,
            'destination' => $sortie->destination->label(),
            'beneficiaire' => $sortie->versVehicule()
                ? collect([$sortie->vehicule?->nom_vehicule, $sortie->vehicule?->immatriculation])->filter(fn (?string $p) => filled($p))->implode(' — ')
                : $sortie->siteBeneficiaire?->nom,
            'motif' => $sortie->libelleMotif(),
            'date_intervention' => $sortie->date_intervention?->format('d/m/Y'),
            'observations' => $sortie->observations,
            'pieces' => $sortie->lignes->map(fn (SortieStockLigne $ligne) => ($ligne->libelle_snapshot ?? SortieStockService::libelleVariante($ligne->variante)).' × '.$ligne->quantite)
                ->implode(', '),
        ];
    }

    /**
     * Champs modifiés entre deux résumés : [avant, après], limités à ce qui a changé.
     *
     * @param  array<string, string|null>  $avant
     * @param  array<string, string|null>  $apres
     * @return array{0: array<string, string|null>, 1: array<string, string|null>}
     */
    public static function differences(array $avant, array $apres): array
    {
        $modifies = array_filter(
            array_keys(self::CHAMPS),
            fn (string $champ) => (string) ($avant[$champ] ?? '') !== (string) ($apres[$champ] ?? ''),
        );

        return [
            array_intersect_key($avant, array_flip($modifies)),
            array_intersect_key($apres, array_flip($modifies)),
        ];
    }
}
