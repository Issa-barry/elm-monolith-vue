<?php

namespace App\Support\Stock\Sorties;

use App\Enums\StatutSortieStock;
use App\Models\AuditLog;
use App\Models\SortieStock;
use App\Support\Documents\DocumentPdf;

/**
 * Historique d'une sortie de stock (fiche), du plus récent au plus ancien, lu dans le journal
 * d'audit de la sortie et d'elle seule : aucune entrée d'un autre module, ni les consultations
 * de la fiche ou du PDF (JournalConsultationSorties), tracées à part. Le journal ne fait que
 * s'allonger ; rien ne s'y modifie ni ne s'y supprime depuis l'application.
 */
final class HistoriqueSortieStock
{
    private const ACTIONS = [
        'demande' => 'Création',
        'modification' => 'Modification',
        'validation' => 'Validation',
        'remise' => 'Remise des pièces',
        'annulation' => 'Annulation',
        'retour' => 'Retour de pièces',
        'retour_a_demandee' => 'Retour à « Demandée »',
    ];

    /** Statut avant l'étape quand le journal ne le portait pas encore (entrées antérieures au 20/12/2026). */
    private const STATUT_AVANT = [
        'modification' => StatutSortieStock::DEMANDEE,
        'validation' => StatutSortieStock::DEMANDEE,
        'remise' => StatutSortieStock::VALIDEE,
        'retour' => StatutSortieStock::REMISE,
        'retour_a_demandee' => StatutSortieStock::VALIDEE,
    ];

    /** @return list<array<string, string|null>> */
    public static function pour(SortieStock $sortie): array
    {
        return AuditLog::query()
            ->where('organization_id', $sortie->organization_id)
            ->where('auditable_type', $sortie->getMorphClass())
            ->where('auditable_id', $sortie->getKey())
            ->where(fn ($q) => $q->whereNull('meta->action')->orWhereNotIn('meta->action', JournalConsultationSorties::ACTIONS))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (AuditLog $log) => self::entree($log))
            ->values()
            ->all();
    }

    /** @return array<string, string|null> */
    private static function entree(AuditLog $log): array
    {
        $action = (string) ($log->meta['action'] ?? '');
        $avant = $log->old_values['statut'] ?? self::STATUT_AVANT[$action]->value ?? null;
        $apres = $log->new_values['statut'] ?? null;

        return [
            'id' => $log->id,
            'le' => $log->created_at?->format(PresentationSortieStock::DATE_HEURE),
            'par' => $log->actor_name_snapshot,
            'action' => self::ACTIONS[$action] ?? (string) $log->event_label,
            'statut_avant' => $avant !== null ? StatutSortieStock::tryFrom($avant)?->label() : null,
            'statut_apres' => $apres !== null ? StatutSortieStock::tryFrom($apres)?->label() : null,
            'detail' => self::detail($action, $log->old_values ?? [], $log->new_values ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $ancien
     * @param  array<string, mixed>  $nouveau
     */
    private static function detail(string $action, array $ancien, array $nouveau): string
    {
        return match ($action) {
            'demande' => self::creation($nouveau['contenu'] ?? []),
            'modification' => self::modification($ancien['contenu'] ?? null, $nouveau['contenu'] ?? null),
            'validation' => isset($nouveau['montant_estime'])
                ? 'Demande validée, valeur estimée '.DocumentPdf::montant((float) $nouveau['montant_estime'])
                : 'Demande validée',
            'remise' => 'Pièces remises'.(isset($nouveau['date_remise']) ? ' le '.date('d/m/Y', strtotime((string) $nouveau['date_remise'])) : '')
                .(isset($nouveau['montant']) ? ', valeur '.DocumentPdf::montant((float) $nouveau['montant']) : ''),
            'annulation' => 'Motif : '.($nouveau['motif'] ?? '—'),
            'retour' => ($nouveau['quantite'] ?? '?').' × '.($nouveau['ligne'] ?? 'pièce').' — motif : '.($nouveau['motif'] ?? '—'),
            'retour_a_demandee' => self::retourADemandee($nouveau),
            default => '',
        };
    }

    /**
     * La remise ne renvoie à « Demandée » que pour une valeur au-delà du plafond ou inconnue : une
     * entrée antérieure au 20/12/2026, sans `valeur_inconnue`, dont la valeur ne dépasse pas le
     * plafond relève donc du second cas. Sans montant enregistré, aucune valeur n'est affichée.
     *
     * @param  array<string, mixed>  $nouveau
     */
    private static function retourADemandee(array $nouveau): string
    {
        if (! isset($nouveau['montant'], $nouveau['plafond'])) {
            return 'Validation à refaire';
        }
        if (($nouveau['valeur_inconnue'] ?? false) || (float) $nouveau['montant'] <= (float) $nouveau['plafond']) {
            return 'Une partie des produits n’a plus de valeur connue : validation à refaire';
        }

        return 'Valeur du jour '.DocumentPdf::montant((float) $nouveau['montant'])
            .' au-delà du plafond '.DocumentPdf::montant((float) $nouveau['plafond']).' : validation à refaire';
    }

    /** @param array<string, string|null> $contenu */
    private static function creation(array $contenu): string
    {
        if ($contenu === []) {
            return 'Demande créée';
        }

        return 'Demande créée : '.$contenu['pieces'].' — '.$contenu['site'].' → '.$contenu['beneficiaire'];
    }

    /**
     * @param  array<string, string|null>|null  $avant
     * @param  array<string, string|null>|null  $apres
     */
    private static function modification(?array $avant, ?array $apres): string
    {
        if ($avant === null && $apres === null) {
            return 'Demande modifiée';
        }
        $changements = [];
        foreach (ContenuSortieStock::CHAMPS as $champ => $libelle) {
            if (array_key_exists($champ, $apres ?? []) || array_key_exists($champ, $avant ?? [])) {
                $changements[] = $libelle.' : '.($avant[$champ] ?? '—').' → '.($apres[$champ] ?? '—');
            }
        }

        return $changements === [] ? 'Enregistrée sans changement' : implode(' ; ', $changements);
    }
}
