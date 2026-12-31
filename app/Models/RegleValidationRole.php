<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Règle de validation par plafond d'un rôle pour un domaine métier (ADR 0021) : jusqu'à quel
 * montant, et pour quelles agences, un rôle peut valider, et s'il peut valider ses propres bons
 * (`peut_valider_ses_propres_bons`). La permission du domaine (ex. `achats.valider`) reste
 * nécessaire : la règle ne fait que la borner.
 */
class RegleValidationRole extends Model
{
    use HasUlids;

    public const DOMAINE_ACHATS = 'achats';

    /**
     * « Peut réceptionner pour » (décision du 12/10/2026) : agences, en plus de celles auxquelles
     * l'utilisateur est rattaché, pour lesquelles un rôle peut réceptionner les bons de commande
     * fournisseurs. Seul le périmètre compte : pas de plafond dans ce domaine.
     */
    public const DOMAINE_RECEPTIONS_ACHATS = 'receptions_achats';

    /**
     * Sorties de stock (ADR 0079, STK-044) : périmètre de sites et plafond de validation d'un bon de
     * sortie. V1 (P-DEF, 18/12/2026) : seule la règle de départ du super administrateur existe.
     */
    public const DOMAINE_SORTIES_STOCK = 'sorties_stock';

    public const PERIMETRES = ['toutes_agences', 'son_agence', 'agences_selectionnees'];

    protected $table = 'regles_validation_roles';

    protected $fillable = [
        'organization_id',
        'domaine',
        'role_name',
        'plafond',
        'plafond_illimite',
        'peut_valider_ses_propres_bons',
        'peut_valider_ses_propres_factures',
        'peut_valider_ses_propres_sorties',
        'perimetre',
        'sites',
    ];

    /** Réglages « valider ce qu'on a soi-même créé ou modifié en dernier », par type de document. */
    public const REGLAGES_AUTO_VALIDATION = ['peut_valider_ses_propres_bons', 'peut_valider_ses_propres_factures', 'peut_valider_ses_propres_sorties'];

    /**
     * Rôles qui reçoivent une règle par défaut « toutes agences, sans limite » (décision du
     * 07/10/2026), avec le droit de valider leurs propres bons (09/10/2026) et factures d'achat
     * (10/10/2026) : oui pour le super administrateur, non par défaut pour les autres.
     */
    public const ROLES_PAR_DEFAUT_ACHATS = [
        'admin_entreprise' => ['peut_valider_ses_propres_bons' => false, 'peut_valider_ses_propres_factures' => false],
        'super_admin' => ['peut_valider_ses_propres_bons' => true, 'peut_valider_ses_propres_factures' => true],
    ];

    /** Rôles qui réceptionnent par défaut pour toutes les agences (décision du 12/10/2026). */
    public const ROLES_PAR_DEFAUT_RECEPTIONS = ['super_admin'];

    /** Règle de départ des sorties de stock (P-DEF, validé le 18/12/2026) : super administrateur seul. */
    public const ROLES_PAR_DEFAUT_SORTIES_STOCK = ['super_admin'];

    protected $casts = [
        'plafond' => 'decimal:2',
        'plafond_illimite' => 'boolean',
        'peut_valider_ses_propres_bons' => 'boolean',
        'peut_valider_ses_propres_factures' => 'boolean',
        'peut_valider_ses_propres_sorties' => 'boolean',
        'sites' => 'array',
    ];

    /**
     * Règles de départ du domaine achats : simples DONNÉES de configuration, modifiables ou
     * supprimables dans Paramètres → Achats. Une règle déjà configurée n'est jamais écrasée.
     */
    public static function provisionnerAchatsParDefaut(string $organizationId): void
    {
        // Appelée aussi par la migration 2026_10_07_200400, qui s'exécute AVANT celles qui ajoutent
        // les colonnes d'auto-validation sur une base non encore déployée : une colonne n'est écrite
        // que si elle existe (les migrations 2026_10_09_200000 et 2026_10_10_100000 l'activent
        // ensuite pour super_admin).
        $colonnes = array_filter(
            self::REGLAGES_AUTO_VALIDATION,
            fn (string $colonne) => Schema::hasColumn((new self)->getTable(), $colonne),
        );

        foreach (self::ROLES_PAR_DEFAUT_ACHATS as $role => $autoValidation) {
            $valeurs = ['plafond' => null, 'plafond_illimite' => true, 'perimetre' => 'toutes_agences', 'sites' => null];
            foreach ($colonnes as $colonne) {
                $valeurs[$colonne] = $autoValidation[$colonne] ?? false;
            }

            self::firstOrCreate(
                ['organization_id' => $organizationId, 'domaine' => self::DOMAINE_ACHATS, 'role_name' => $role],
                $valeurs,
            );
        }
    }

    /**
     * Règle de départ « Peut réceptionner pour : toutes les agences » du super administrateur —
     * une DONNÉE de configuration, modifiable ou supprimable dans Paramètres → Achats, jamais une
     * exception de rôle dans le code. Une règle déjà configurée n'est jamais écrasée.
     */
    public static function provisionnerReceptionsParDefaut(string $organizationId): void
    {
        foreach (self::ROLES_PAR_DEFAUT_RECEPTIONS as $role) {
            self::firstOrCreate(
                ['organization_id' => $organizationId, 'domaine' => self::DOMAINE_RECEPTIONS_ACHATS, 'role_name' => $role],
                ['plafond' => null, 'plafond_illimite' => false, 'perimetre' => 'toutes_agences', 'sites' => null],
            );
        }
    }

    /**
     * Règle FIXE du rôle protégé (super administrateur) pour les sorties de stock (décision du
     * 25/12/2026) : toutes les agences, sans limite, rétablie telle quelle si elle a été modifiée
     * ou supprimée. Paramètres → Sorties de stock ne la propose plus et le serveur refuse de la
     * changer (ReglesValidationSorties). Le moteur reste sans exception de rôle : c'est cette
     * règle qui donne le droit, toujours présente.
     */
    public static function garantirRegleProtegeeSortiesStock(string $organizationId): void
    {
        self::updateOrCreate(
            ['organization_id' => $organizationId, 'domaine' => self::DOMAINE_SORTIES_STOCK, 'role_name' => 'super_admin'],
            ['plafond' => null, 'plafond_illimite' => true, 'perimetre' => 'toutes_agences', 'sites' => null],
        );
    }

    /**
     * Règle de départ du domaine sorties de stock (P-DEF) : le super administrateur valide pour toutes
     * les agences, sans limite de montant. Aucune règle pour les autres rôles. Une règle déjà
     * présente n’est jamais écrasée ici ; celle du super administrateur est de toute façon fixe
     * (garantirRegleProtegeeSortiesStock). `peut_valider_ses_propres_sorties` n’est plus lu depuis
     * le 20/12/2026 : le demandeur valide sa propre demande s’il en a la permission.
     */
    public static function provisionnerSortiesStockParDefaut(string $organizationId): void
    {
        foreach (self::ROLES_PAR_DEFAUT_SORTIES_STOCK as $role) {
            self::firstOrCreate(
                ['organization_id' => $organizationId, 'domaine' => self::DOMAINE_SORTIES_STOCK, 'role_name' => $role],
                ['plafond' => null, 'plafond_illimite' => true, 'perimetre' => 'toutes_agences', 'sites' => null, 'peut_valider_ses_propres_sorties' => false],
            );
        }
    }
}
