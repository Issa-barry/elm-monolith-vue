<?php

namespace App\Support\Rh;

use App\Models\AffectationRemuneration;
use App\Models\Contrat;
use App\Models\Employe;
use App\Services\Rh\AffectationRemunerationService;

/**
 * Droits propres aux écrans Contrats, communs à plusieurs actions : agence du salarié pour créer,
 * modifier ou supprimer un contrat, et primes ajoutées à la création. L'accès au contrat généré
 * (PDF, versions) est contrôlé par Rh\Contrats\VerifieAccesContrat.
 */
final class DroitsContrat
{
    /**
     * Primes ajoutées à la création du contrat : toujours validées d'emblée (décision du
     * 01/11/2026), donc réservées à qui peut à la fois attribuer et valider une prime.
     */
    public static function peutAjouterPrimes(): bool
    {
        return auth()->user()->can('create', AffectationRemuneration::class)
            && auth()->user()->can(AffectationRemunerationService::PERMISSION_VALIDATION);
    }

    /**
     * Créer, modifier ou supprimer un contrat : salarié d'une agence de rattachement (PerimetreEmploye),
     * comme la fiche employé. Un employé introuvable est laissé à ContratService (404).
     */
    public static function exigerPerimetre(?Employe $employe): void
    {
        abort_if($employe !== null && ! PerimetreEmploye::peutModifier(auth()->user(), $employe), 403);
    }

    /**
     * Contrat existant : agence de son salarié, y compris un salarié supprimé (archivé) — sans
     * cela, le contrat d'un salarié supprimé échapperait au contrôle d'agence.
     */
    public static function exigerPerimetreContrat(Contrat $contrat): void
    {
        self::exigerPerimetre(Employe::withTrashed()->find($contrat->employe_id));
    }
}
