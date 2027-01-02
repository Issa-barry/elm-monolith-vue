<?php

namespace App\Services\Stock;

use App\Enums\AuditEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Activation du circuit des sorties de stock pour une organisation (ADR 0079). Tant qu'elle n'est pas
 * faite, les destinations de sortie du catalogue n'ont aucun effet sur les ajustements : tous les
 * motifs de diminution restent permis (STK-003 ne s'applique qu'après l'activation).
 *
 * L'activation est datée, attribuée et journalisée ; elle n'est jamais faite automatiquement. Son
 * point d'entrée (écran et permission) arrive avec le circuit des sorties (lot 3).
 */
final class ActivationSortiesStockService
{
    public function __construct(private readonly AuditLogService $audit) {}

    public static function estActive(string $organizationId): bool
    {
        return Organization::whereKey($organizationId)->whereNotNull('sorties_stock_activees_le')->exists();
    }

    /** Idempotent : une organisation déjà activée garde sa date et son auteur d'origine. */
    public function activer(Organization $organisation, User $auteur): Organization
    {
        if ($auteur->organization_id !== $organisation->id) {
            throw new InvalidArgumentException('L’auteur de l’activation n’appartient pas à l’organisation.');
        }

        return DB::transaction(function () use ($organisation, $auteur): Organization {
            $organisation = Organization::whereKey($organisation->id)->lockForUpdate()->firstOrFail();
            if ($organisation->sorties_stock_activees_le !== null) {
                return $organisation;
            }

            $organisation->forceFill([
                'sorties_stock_activees_le' => now(),
                'sorties_stock_activees_par' => $auteur->id,
            ])->save();

            $this->audit->record(
                $organisation,
                AuditEvent::UPDATED,
                $auteur,
                ['sorties_stock_activees_le' => null],
                ['sorties_stock_activees_le' => $organisation->sorties_stock_activees_le->toDateTimeString()],
                ['action' => 'activation_sorties_stock'],
                $organisation->id,
            );

            return $organisation;
        });
    }
}
