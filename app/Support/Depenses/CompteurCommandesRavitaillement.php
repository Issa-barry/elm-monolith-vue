<?php

namespace App\Support\Depenses;

use App\Enums\CategorieDepense;
use App\Enums\StatutCommandeVente;
use App\Enums\StatutDepense;
use App\Enums\StatutTransfert;
use App\Models\DepenseType;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Définition **unique** du compteur de commandes entre deux ravitaillements (DEPCARB-009,
 * docs/depenses-carburant-commande.md), partagée par le contrôle serveur de la saisie
 * (FrequenceCarburantService) et par la carte « Anomalies de ravitaillement » de Stat-Carburant &
 * Pneus (docs/anomalies-ravitaillement.md). Seuil et activation : RegleRavitaillement. Décisions du
 * 13/12/2026 :
 *
 * - **Plein** : dépense d'un type qui exige une commande (`commande_obligatoire`, ADR 0031),
 *   bénéficiaire le véhicule, rattachée à une commande, **non rejetée ni annulée, brouillon compris**
 *   (comme l'unicité DEPCARB-004). Rien n'est mémorisé : une dépense rejetée ou annulée cesse
 *   aussitôt de compter.
 * - **Commandes comptées** : ventes, distributions et transferts du véhicule **non annulés,
 *   brouillons compris**, toutes agences.
 * - **Ordre** : date de **création** de la commande, puis identifiant (ULID) : un **rang** toujours
 *   certain, comparable comme une chaîne. Chaque plein prend le rang de sa commande rattachée, même
 *   annulée depuis.
 * - **Compte** d'un plein : commandes comptées dont le rang est après celui du plein précédent
 *   (exclu) et jusqu'au sien (inclus). Seuil 3 : plein sur la commande 1, suivant sur la commande 4.
 */
final class CompteurCommandesRavitaillement
{
    public const VENTE = 'vente';

    public const TRANSFERT = 'transfert';

    /** Statuts d'une dépense qui en font un plein. */
    public const STATUTS_PLEIN = [StatutDepense::BROUILLON, StatutDepense::SOUMIS, StatutDepense::VALIDE];

    private const VENTES_ANNULEES = [StatutCommandeVente::ANNULEE, StatutCommandeVente::ANNULEE_ERREUR_SAISIE];

    /** Rang d'une commande : création à la seconde puis identifiant. */
    public static function rang(DateTimeInterface|string $creeLe, string $id): string
    {
        return Carbon::parse($creeLe)->format('Y-m-d H:i:s').'|'.$id;
    }

    /**
     * Types de dépense contrôlés : ceux qui exigent une commande (en pratique : Carburant).
     *
     * @return list<string>
     */
    public static function typesControles(string $orgId): array
    {
        return DepenseType::where('organization_id', $orgId)
            ->where('commande_obligatoire', true)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Pleins de l'organisation pour ces types (sans filtre de véhicule ni de période : chaque usage
     * ajoute les siens).
     *
     * @param  list<string>  $types
     */
    public static function pleins(string $orgId, array $types): Builder
    {
        return DB::table('depenses as d')
            ->where('d.organization_id', $orgId)
            ->whereNull('d.deleted_at')
            ->whereIn('d.statut', array_map(fn (StatutDepense $s) => $s->value, self::STATUTS_PLEIN))
            ->whereIn('d.depense_type_id', $types === [] ? [''] : $types)
            ->where('d.beneficiaire_type', CategorieDepense::VEHICULE->value)
            ->whereNotNull('d.beneficiaire_id');
    }

    /**
     * Commande rattachée à un plein (ADR 0031), ou null pour un plein sans commande (historique).
     *
     * @return ?array{type: string, id: string}
     */
    public static function ancre(?string $commandeVenteId, ?string $transfertLogistiqueId): ?array
    {
        return match (true) {
            $commandeVenteId !== null => ['type' => self::VENTE, 'id' => $commandeVenteId],
            $transfertLogistiqueId !== null => ['type' => self::TRANSFERT, 'id' => $transfertLogistiqueId],
            default => null,
        };
    }

    /**
     * Pleins rattachés à une commande d'un véhicule, rangés par leur commande. `$verrouiller` : lecture
     * verrouillante, dans la transaction d'enregistrement d'une dépense.
     *
     * @return Collection<int, array{depense_id: string, rang: string, reference: string, date: string}>
     */
    public static function pleinsVehicule(string $orgId, string $vehiculeId, ?string $exceptDepenseId = null, bool $verrouiller = false): Collection
    {
        $types = self::typesControles($orgId);

        $lire = fn (string $colonne, string $table) => self::pleins($orgId, $types)
            ->join("{$table} as c", 'c.id', '=', "d.{$colonne}")
            ->where('d.beneficiaire_id', $vehiculeId)
            ->when($exceptDepenseId, fn (Builder $q) => $q->where('d.id', '!=', $exceptDepenseId))
            ->when($verrouiller, fn (Builder $q) => $q->lockForUpdate())
            ->get(['d.id as depense_id', 'd.date_depense', 'c.id as commande_id', 'c.created_at as commande_creee_le', 'c.reference'])
            ->map(fn (object $l) => [
                'depense_id' => (string) $l->depense_id,
                'rang' => self::rang($l->commande_creee_le, (string) $l->commande_id),
                'reference' => (string) $l->reference,
                'date' => Carbon::parse($l->date_depense)->format('d/m/Y'),
            ]);

        return $lire('commande_vente_id', 'commandes_ventes')
            ->concat($lire('transfert_logistique_id', 'transferts_logistiques'))
            ->sortBy('rang')
            ->values();
    }

    /**
     * Lecture par l'index du véhicule (MySQL et MariaDB seulement ; SQLite garde son plan), pour une
     * **longue** fenêtre : MySQL choisit sinon l'index organisation + date de création et lit toutes
     * les commandes de l'organisation sur la fenêtre (25 véhicules sur un an : 1,8 s au lieu de
     * 0,3 s). Sur une fenêtre courte, son choix est le bon (un mois : 0,09 s au lieu de 0,38 s) :
     * c'est à l'appelant de décider (`commandes(..., indexVehicule: true)`). Le résultat ne change pas.
     */
    public static function parVehicule(Builder $query, string $table): Builder
    {
        return in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? $query->forceIndex("{$table}_vehicule_id_foreign")
            : $query;
    }

    /**
     * Commandes comptées des véhicules, en deux requêtes quel que soit leur nombre, groupées par
     * véhicule et rangées. `$depuis` limite la lecture aux commandes créées à partir de cet instant
     * (fenêtre d'un usage) ; null = tout l'historique.
     *
     * @param  list<string>  $vehicules
     * @return Collection<string, list<array{type: string, id: string, rang: string}>>
     */
    public static function commandes(string $orgId, array $vehicules, ?CarbonImmutable $depuis = null, bool $indexVehicule = false): Collection
    {
        if ($vehicules === []) {
            return collect();
        }

        $lire = fn (string $table, string $type, array $annules) => DB::table($table)
            ->when($indexVehicule, fn (Builder $q) => self::parVehicule($q, $table))
            ->where('organization_id', $orgId)
            ->whereIn('vehicule_id', $vehicules)
            ->whereNull('deleted_at')
            ->whereNotIn('statut', $annules)
            ->when($depuis, fn (Builder $q) => $q->where('created_at', '>=', $depuis->toDateTimeString()))
            ->get(['id', 'vehicule_id', 'created_at'])
            ->map(fn (object $l) => [
                'vehicule' => (string) $l->vehicule_id,
                'type' => $type,
                'id' => (string) $l->id,
                'rang' => self::rang($l->created_at, (string) $l->id),
            ]);

        return $lire('commandes_ventes', self::VENTE, array_map(fn (StatutCommandeVente $s) => $s->value, self::VENTES_ANNULEES))
            ->concat($lire('transferts_logistiques', self::TRANSFERT, [StatutTransfert::ANNULE->value]))
            ->sortBy('rang')
            ->groupBy('vehicule')
            ->map(fn (Collection $liste) => $liste
                ->map(fn (array $c) => ['type' => $c['type'], 'id' => $c['id'], 'rang' => $c['rang']])
                ->values()
                ->all());
    }

    /**
     * Commandes comptées après le rang `$apres` (exclu) et jusqu'au rang `$jusqua` (inclus).
     *
     * @param  list<array{type: string, id: string, rang: string}>  $commandes  commandes du véhicule (commandes())
     */
    public static function compter(array $commandes, string $apres, string $jusqua): int
    {
        return count(array_filter($commandes, fn (array $c) => $c['rang'] > $apres && $c['rang'] <= $jusqua));
    }
}
