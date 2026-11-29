<?php

namespace App\Support\Rh;

use App\Models\FonctionRh;

/**
 * Accès aux fonctions RH (Paramètres → RH) : permission `rh-referentiels.gerer`, et jamais la
 * fonction d'une autre organisation.
 */
final class DroitsFonctionRh
{
    public static function canManage(): bool
    {
        return (bool) auth()->user()?->can('rh-referentiels.gerer');
    }

    /** Isolation stricte : jamais la fonction d'une autre organisation, même en lecture. */
    public static function authorizeSameOrganization(FonctionRh $fonction): void
    {
        abort_if($fonction->organization_id !== auth()->user()->organization_id, 403);
    }
}
