<?php

namespace App\Support\Audit;

use App\Models\AuditLog;

/**
 * Ligne de journal d'actions affichée par l'historique comptable et par les historiques RH
 * (absence, primes, transmission de paie) : une seule mise en forme et un seul jeu de libellés de
 * modules.
 */
final class JournalActions
{
    /** Modules affichés et filtrables dans l'historique comptable. */
    public const MODULES = [
        'depenses' => 'Dépenses',
        'commissions_logistique' => 'Commission logistique',
        'commissions_vente' => 'Commission vente',
        'commissions_proprietaires' => 'Commission propriétaires',
        'salaires' => 'Salaires',
        'periodes_paiement' => 'Périodes de paiement',
        'fiches_paiement' => 'Fiches de paiement',
        'journal' => 'Journal comptable',
        'rh_types_remuneration' => 'Primes et avantages',
        'rh_affectations_remuneration' => 'Primes des salariés',
        'rh_transmissions_paie' => 'Transmission de paie',
    ];

    /**
     * Journaux RH confidentiels, jamais affichés dans l'historique comptable (docs/rh-absences.md,
     * ADR 0070) : motif médical et commentaire d'une absence. Ils restent consultables dans le module
     * RH (historique de chaque absence). Libellés gardés ici pour transformLog(), partagé avec RH.
     */
    private const MODULES_HORS_COMPTABILITE = [
        'rh_absences' => 'Absences',
    ];

    public static function transformLog(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'event_code' => $log->event_code,
            'event_label' => $log->event_label,
            'actor_name' => $log->actor_name_snapshot ?? 'Système',
            'auditable_type' => $log->auditable_type,
            'auditable_type_label' => class_basename($log->auditable_type ?? ''),
            'auditable_id' => $log->auditable_id,
            'module' => $log->meta['module'] ?? null,
            'module_label' => (self::MODULES + self::MODULES_HORS_COMPTABILITE)[$log->meta['module'] ?? ''] ?? ($log->meta['module'] ?? '—'),
            'description' => $log->meta['description'] ?? null,
            'old_values' => $log->old_values,
            'new_values' => $log->new_values,
            'meta' => $log->meta,
            'created_at' => $log->created_at?->format('d/m/Y H:i'),
        ];
    }
}
