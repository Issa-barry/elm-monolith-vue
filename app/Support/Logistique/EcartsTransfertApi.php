<?php

namespace App\Support\Logistique;

use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\TransfertLogistique;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\ReferenceEcart;
use App\Support\Stock\Ecarts\SensEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;

/**
 * Écarts d'un transfert exposés aux applications dans le détail (ADR 0081, lot 6) : le serveur reste
 * la seule source des motifs proposés, des quantités de référence et des plafonds. Les applications
 * construisent leurs choix avec ces données et le serveur revérifie tout à la validation.
 */
final class EcartsTransfertApi
{
    private const ETAPES = [
        'chargement' => EtapeEcart::CHARGEMENT_TRANSFERT,
        'reception' => EtapeEcart::RECEPTION_TRANSFERT,
    ];

    /**
     * Motifs proposés par étape et par sens, comme sur le web. `commentaire_obligatoire` reste dans
     * le contrat pour les applications déjà installées, toujours faux : aucun motif n'exige de
     * commentaire (ECLOG-005 révisée le 20/12/2026).
     *
     * @return array<string, array<string, list<array{value: string, label: string, commentaire_obligatoire: bool}>>>
     */
    public static function motifs(): array
    {
        $motifs = [];
        foreach (self::ETAPES as $etape) {
            foreach ([SensEcart::SURPLUS, SensEcart::MANQUANT] as $sens) {
                $motifs[$etape->value][$sens->value] = array_map(fn (MotifEcart $motif) => [
                    'value' => $motif->value,
                    'label' => $motif->label(),
                    'commentaire_obligatoire' => false,
                ], MotifEcart::proposes($etape, $sens));
            }
        }

        return $motifs;
    }

    /**
     * Traitements proposés pour un surplus à la réception (révision du 20/12/2026) : choisis par le
     * réceptionnaire, exécutés à l'approbation de la réception.
     *
     * @return list<array{value: string, label: string, commentaire_obligatoire: bool}>
     */
    public static function traitementsSurplus(): array
    {
        return array_map(fn (TraitementSurplus $traitement) => [
            'value' => $traitement->value,
            'label' => $traitement->label(),
            'commentaire_obligatoire' => $traitement->commentaireObligatoire(),
        ], TraitementSurplus::pour(EtapeEcart::RECEPTION_TRANSFERT));
    }

    /**
     * Par ligne et par étape : référence et plafond calculés par le serveur, puis l'écart validé
     * (saisie active du journal) avec ses motifs et son surplus (ou excédent d'une ancienne application).
     *
     * @return array<string, array<string, array<string, mixed>>> indexés par ligne
     */
    public static function lignes(TransfertLogistique $transfert): array
    {
        $saisies = EcartSaisie::query()
            ->with('repartitions')
            ->where('organization_id', $transfert->organization_id)
            ->where('operation_type', $transfert->getMorphClass())
            ->where('operation_id', $transfert->getKey())
            ->where('statut', EcartSaisie::STATUT_ACTIF)
            ->get()
            ->keyBy(fn (EcartSaisie $saisie) => $saisie->ligne_id.'|'.$saisie->etape->value);

        $lignes = [];
        foreach ($transfert->lignes as $ligne) {
            $chargement = ReferenceEcart::chargementTransfert($ligne);
            $reception = $ligne->quantite_chargee !== null ? ReferenceEcart::receptionTransfert($ligne) : null;

            $lignes[$ligne->id] = [
                'chargement' => self::etape($chargement, $saisies->get($ligne->id.'|'.EtapeEcart::CHARGEMENT_TRANSFERT->value)),
                'reception' => self::etape($reception, $saisies->get($ligne->id.'|'.EtapeEcart::RECEPTION_TRANSFERT->value)),
            ];
        }

        return $lignes;
    }

    /** @return array<string, mixed> */
    private static function etape(?ReferenceEcart $reference, ?EcartSaisie $saisie): array
    {
        return [
            'reference' => $reference?->reference,
            'plafond' => $reference?->plafond,
            'ecart' => $saisie === null ? null : self::saisie($saisie),
        ];
    }

    /** @return array<string, mixed> */
    private static function saisie(EcartSaisie $saisie): array
    {
        // Surplus saisi dans le reçu (motif choisi) ou excédent déclaré à part par une ancienne application.
        $excedent = $saisie->repartitions->first(fn (EcartRepartition $part) => $part->est_excedent);

        return [
            'sens' => $saisie->sens->value,
            'sens_label' => $saisie->sens->label(),
            'quantite_saisie' => $saisie->quantite_saisie,
            'ecart' => $saisie->ecart,
            'motifs' => $saisie->repartitions
                ->reject(fn (EcartRepartition $part) => $part->est_excedent)
                ->map(fn (EcartRepartition $part) => [
                    'motif' => $part->motif->value,
                    'label' => $part->motif->label(),
                    'quantite' => $part->quantite,
                    'commentaire' => $part->commentaire,
                ])->values()->all(),
            'excedent' => $excedent === null ? null : [
                'quantite' => $excedent->quantite,
                'commentaire' => $excedent->commentaire,
                'motif' => $excedent->motif->value,
                'motif_label' => $excedent->motif->label(),
                'traitement_propose' => $excedent->traitement_propose?->value,
                'traitement_propose_label' => $excedent->traitement_propose?->label(),
            ],
        ];
    }
}
