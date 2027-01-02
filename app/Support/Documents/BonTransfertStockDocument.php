<?php

namespace App\Support\Documents;

use App\Models\Organization;
use App\Models\TransfertStock;
use App\Models\TransfertStockLigne;
use App\Models\User;
use App\Services\Stock\SortieStockService;

/**
 * Bon de transfert de stock entre sites (ADR 0079, lot 5), au modèle officiel : accompagne la
 * marchandise. Quantités demandée, expédiée et reçue ; aucun montant. Filigrane « NON VALIDÉ » tant
 * que la demande n'est pas validée, « ANNULÉ » si elle est annulée. Emplacements de signature pour
 * l'expéditeur et le réceptionnaire.
 */
final class BonTransfertStockDocument
{
    private const DATE_HEURE = 'd/m/Y à H:i';

    public static function depuis(TransfertStock $transfert, Organization $organisation): DocumentPdf
    {
        $transfert->loadMissing(['lignes.variante', 'siteSource', 'siteDestination', 'demandeur.personne', 'validateur.personne', 'expediteur.personne', 'receptionnaire.personne', 'cloturateur.personne', 'annulateur.personne']);

        return new DocumentPdf(
            type: 'bon_transfert_stock',
            vue: 'pdf.bon_transfert_stock',
            titre: 'BON DE TRANSFERT DE STOCK',
            reference: (string) $transfert->numero,
            organisation: IdentiteOrganisation::depuis($organisation),
            lignesAgence: ['De '.($transfert->siteSource?->nom ?? '—').' vers '.($transfert->siteDestination?->nom ?? '—')],
            metadonnees: [
                ['cle' => 'DEMANDE', 'valeur' => (string) $transfert->created_at?->format('d/m/Y')],
                ['cle' => 'EXPÉDITION', 'valeur' => $transfert->date_expedition?->format('d/m/Y') ?? '—'],
                ['cle' => 'RÉCEPTION', 'valeur' => $transfert->date_reception?->format('d/m/Y') ?? '—'],
                ['cle' => 'BON N°', 'valeur' => (string) $transfert->numero],
                ['cle' => 'STATUT', 'valeur' => (string) $transfert->statut_label],
            ],
            parties: [
                ['titre' => 'SITE DE DÉPART', 'lignes' => array_values(array_filter([
                    $transfert->siteSource?->nom ?? '—',
                    'Demandé par '.self::nom($transfert->demandeur),
                    $transfert->expediee_at ? 'Expédié par '.self::nom($transfert->expediteur) : null,
                ]))],
                ['titre' => 'SITE DESTINATAIRE', 'lignes' => array_values(array_filter([
                    $transfert->siteDestination?->nom ?? '—',
                    $transfert->recue_at ? 'Reçu par '.self::nom($transfert->receptionnaire) : null,
                ]))],
            ],
            colonnes: [
                ['libelle' => 'Désignation', 'numerique' => false, 'largeur' => '46%'],
                ['libelle' => 'Demandée', 'numerique' => true, 'largeur' => '18%'],
                ['libelle' => 'Expédiée', 'numerique' => true, 'largeur' => '18%'],
                ['libelle' => 'Reçue', 'numerique' => true, 'largeur' => '18%'],
            ],
            lignes: $transfert->lignes->sortBy('libelle_snapshot')->map(fn (TransfertStockLigne $ligne) => [
                'cellules' => [
                    $ligne->libelle_snapshot ?? SortieStockService::libelleVariante($ligne->variante),
                    (string) $ligne->qte_demandee,
                    $ligne->qte_expediee !== null ? (string) $ligne->qte_expediee : '—',
                    $ligne->qte_recue !== null ? (string) $ligne->qte_recue : '—',
                ],
                'detail' => self::detailLigne($ligne),
            ])->values()->all(),
            totaux: [],
            notes: $transfert->observations ?: null,
            encadre: self::encadre($transfert),
            filigrane: match (true) {
                $transfert->estAnnule() => 'ANNULÉ',
                $transfert->estDemande() => 'NON VALIDÉ',
                default => null,
            },
            infoPied: 'Généré le '.now()->format(self::DATE_HEURE),
            signatures: [
                ['titre' => 'Expéditeur', 'lignes' => ['Nom et signature']],
                ['titre' => 'Réceptionnaire', 'lignes' => ['Nom et signature']],
            ],
        );
    }

    private static function detailLigne(TransfertStockLigne $ligne): ?string
    {
        $details = array_filter([
            $ligne->variante?->sku ? 'Réf. '.$ligne->variante->sku : null,
            $ligne->motif_ecart ? 'Écart : '.$ligne->motif_ecart : null,
        ]);

        return $details === [] ? null : implode(' · ', $details);
    }

    /** @return array{ton: 'ok'|'attention'|'danger', titre: string, lignes: list<string>}|null */
    private static function encadre(TransfertStock $transfert): ?array
    {
        if ($transfert->estAnnule()) {
            return ['ton' => 'danger', 'titre' => 'Transfert annulé', 'lignes' => array_values(array_filter([
                $transfert->motif_annulation ?: null,
                $transfert->annulee_at ? 'Le '.$transfert->annulee_at->format(self::DATE_HEURE).' par '.self::nom($transfert->annulateur) : null,
            ]))];
        }
        if ($transfert->motif_non_recu) {
            return ['ton' => 'attention', 'titre' => 'Clos non reçu', 'lignes' => array_values(array_filter([
                $transfert->motif_non_recu,
                $transfert->cloturee_non_recue_at ? 'Le '.$transfert->cloturee_non_recue_at->format(self::DATE_HEURE).' par '.self::nom($transfert->cloturateur) : null,
            ]))];
        }
        if ($transfert->motif_reliquat) {
            return ['ton' => 'attention', 'titre' => 'Reliquat clos à l’expédition', 'lignes' => [$transfert->motif_reliquat]];
        }

        return null;
    }

    private static function nom(?User $user): string
    {
        $nom = $user ? trim(($user->prenom ?? '').' '.($user->nom ?? '')) : '';

        return $nom !== '' ? $nom : '—';
    }
}
