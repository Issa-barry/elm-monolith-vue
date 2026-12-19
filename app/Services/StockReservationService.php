<?php

namespace App\Services;

use App\Enums\StatutReservationStock;
use App\Models\StockReservation;
use App\Models\VarianteStock;
use Illuminate\Validation\ValidationException;

/**
 * Gestion des réservations de stock — la quantité affectée à une commande vente confirmée
 * (A_CHARGER) mais pas encore physiquement sortie. variante_stocks.qte_reservee est un compteur
 * dénormalisé dérivé des lignes StockReservation ACTIVE ; ces lignes restent la preuve métier
 * (jamais supprimées, seulement LIBEREE/CONSOMMEE — même principe d'immuabilité que
 * MouvementStock). Introduit le 24/08/2026 : avant cela, `Disponible` reflétait le seul stock
 * physique — deux commandes concurrentes pouvaient toutes deux être confirmées en promettant le
 * même stock, le conflit n'étant détecté qu'au chargement de l'une des deux (cf.
 * MouvementStockService::quantiteDisponible(), qui nette désormais qte_reservee).
 */
class StockReservationService
{
    /**
     * Réserve une quantité pour une variante × site, au nom d'une source (ligne de commande
     * vente confirmée). Verrouille (lockForUpdate) la ligne VarianteStock concernée — l'appelant
     * s'exécute déjà dans une DB::transaction, même convention que MouvementStockService::
     * appliquer() — puis incrémente qte_reservee et trace une StockReservation ACTIVE.
     * Idempotent par (source_type, source_id, site_id) : un second appel pour la même source est
     * un no-op silencieux (le workflow ne repasse de toute façon jamais par confirmer() pour une
     * commande déjà A_CHARGER).
     *
     * $allowNegative suit la même politique globale que MouvementStockService::appliquer()
     * (Parametre::isVentesAutoriseesSansStock()) — jamais un défaut implicite, l'appelant décide.
     *
     * @throws ValidationException si la quantité dépasse le disponible (stock physique moins
     *                             déjà réservé par d'autres sources) et $allowNegative est faux
     */
    public static function reserver(
        string $varianteId,
        string $siteId,
        string $orgId,
        int $quantite,
        string $sourceType,
        string $sourceId,
        ?string $userId,
        bool $allowNegative = false,
    ): void {
        if ($quantite <= 0) {
            return;
        }

        $dejaReserve = StockReservation::where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->exists();

        if ($dejaReserve) {
            return;
        }

        // VarianteStock::lockOuCreer() (25/08/2026) : même primitive de concurrence que
        // MouvementStockService::appliquer() — jamais un lockForUpdate()->first() suivi d'un
        // create() séparé, qui laisserait une fenêtre de course sur (produit_variante_id,
        // site_id) au tout premier mouvement/réservation d'une variante sur un site.
        $varianteStock = VarianteStock::lockOuCreer($varianteId, $siteId, $orgId);

        $qteStock = $varianteStock->qte_stock;
        $qteReserveeExistante = $varianteStock->qte_reservee;
        $disponible = $qteStock - $qteReserveeExistante;

        if ($quantite > $disponible && ! $allowNegative) {
            throw ValidationException::withMessages([
                'stock' => "Stock insuffisant pour réserver : {$quantite} demandés, {$disponible} disponibles.",
            ]);
        }

        $varianteStock->update(['qte_reservee' => $qteReserveeExistante + $quantite]);

        StockReservation::create([
            'organization_id' => $orgId,
            'site_id' => $siteId,
            'produit_variante_id' => $varianteId,
            'quantite' => $quantite,
            'statut' => StatutReservationStock::ACTIVE,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'created_by' => $userId,
            'reserved_at' => now(),
        ]);
    }

    /**
     * Réserve pour une source qui a pu être réservée puis libérée (bon de sortie revenu à
     * « Demandée » puis validé à nouveau, ADR 0079, STK-046). L'index unique (source × site) n'admet
     * qu'une réservation par source : une réservation LIBEREE est réactivée avec la nouvelle quantité,
     * sous le même contrôle de disponibilité que reserver(). Sans réservation existante, équivaut à
     * reserver(). Une réservation encore active ou consommée n'est jamais touchée.
     *
     * @throws ValidationException si la quantité dépasse le disponible
     */
    public static function reserverOuReactiver(
        string $varianteId,
        string $siteId,
        string $orgId,
        int $quantite,
        string $sourceType,
        string $sourceId,
        ?string $userId,
    ): void {
        $existante = StockReservation::where('organization_id', $orgId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->lockForUpdate()
            ->first();

        if ($existante === null) {
            self::reserver($varianteId, $siteId, $orgId, $quantite, $sourceType, $sourceId, $userId);

            return;
        }

        if ($existante->statut !== StatutReservationStock::LIBEREE || $quantite <= 0) {
            return;
        }

        $varianteStock = VarianteStock::lockOuCreer($varianteId, $siteId, $orgId);
        $disponible = $varianteStock->qte_stock - $varianteStock->qte_reservee;

        if ($quantite > $disponible) {
            throw ValidationException::withMessages([
                'stock' => "Stock insuffisant pour réserver : {$quantite} demandés, {$disponible} disponibles.",
            ]);
        }

        $varianteStock->update(['qte_reservee' => $varianteStock->qte_reservee + $quantite]);
        $existante->update([
            'quantite' => $quantite,
            'statut' => StatutReservationStock::ACTIVE,
            'created_by' => $userId,
            'reserved_at' => now(),
            'released_at' => null,
        ]);
    }

    /**
     * Libère une réservation active sans jamais décrémenter le stock physique — utilisé quand
     * une commande est annulée avant chargement. Décrémente qte_reservee (jamais sous 0) et
     * marque la réservation LIBEREE. Idempotent : no-op si aucune réservation active pour cette
     * source (jamais réservée, ou déjà libérée/consommée).
     */
    public static function liberer(string $sourceType, string $sourceId, string $siteId, string $orgId): void
    {
        self::terminer($sourceType, $sourceId, $siteId, $orgId, StatutReservationStock::LIBEREE);
    }

    /**
     * Consomme une réservation active — utilisé au chargement validé, AVANT le décrément
     * physique correspondant (MouvementStockService::sortirStock()) : sinon le garde-fou "le
     * stock physique ne descend jamais sous le réservé" de MouvementStockService::appliquer()
     * rejetterait à tort la propre consommation de cette réservation. La quantité réellement
     * chargée peut différer de la quantité réservée (écart) — la réservation est intégralement
     * libérée dans tous les cas, jamais partiellement : l'écart non chargé redevient
     * automatiquement disponible pour d'autres commandes. Idempotent.
     */
    public static function consommer(string $sourceType, string $sourceId, string $siteId, string $orgId): void
    {
        self::terminer($sourceType, $sourceId, $siteId, $orgId, StatutReservationStock::CONSOMMEE);
    }

    /**
     * Ramène une réservation active à une quantité inférieure (précommande préparée pour moins que
     * demandé, ADR 0019) : le surplus redevient disponible. Une seule réservation par source (index
     * unique source × site) : la quantité est réduite sur place — la quantité d'origine reste lisible
     * sur la ligne de commande (`quantite_demandee`) et dans son journal d'activité. Sans effet si la
     * quantité ne baisse pas ; libère tout si elle tombe à 0. L'appelant s'exécute dans une transaction.
     */
    public static function reduire(string $sourceType, string $sourceId, string $siteId, string $orgId, int $nouvelleQuantite): void
    {
        if ($nouvelleQuantite <= 0) {
            self::liberer($sourceType, $sourceId, $siteId, $orgId);

            return;
        }

        $reservation = StockReservation::where('organization_id', $orgId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->where('statut', StatutReservationStock::ACTIVE)
            ->lockForUpdate()
            ->first();

        if (! $reservation || $nouvelleQuantite >= $reservation->quantite) {
            return;
        }

        $varianteStock = VarianteStock::where('organization_id', $orgId)
            ->where('produit_variante_id', $reservation->produit_variante_id)
            ->where('site_id', $siteId)
            ->lockForUpdate()
            ->first();

        if ($varianteStock) {
            $varianteStock->update(['qte_reservee' => max(0, $varianteStock->qte_reservee - ($reservation->quantite - $nouvelleQuantite))]);
        }

        $reservation->update(['quantite' => $nouvelleQuantite]);
    }

    /**
     * $orgId explicite dans CHAQUE recherche (25/08/2026) — jusqu'ici, seule l'unicité globale
     * des ULID source_id empêchait une fuite entre organisations ; ce filtre est désormais une
     * défense explicite, cohérente avec le reste du module (MouvementStockService, IndexStockController),
     * plutôt qu'une dépendance implicite à l'unicité des identifiants.
     */
    private static function terminer(string $sourceType, string $sourceId, string $siteId, string $orgId, StatutReservationStock $statutFinal): void
    {
        $reservation = StockReservation::where('organization_id', $orgId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->where('statut', StatutReservationStock::ACTIVE)
            ->first();

        if (! $reservation) {
            return;
        }

        $varianteStock = VarianteStock::where('organization_id', $orgId)
            ->where('produit_variante_id', $reservation->produit_variante_id)
            ->where('site_id', $siteId)
            ->lockForUpdate()
            ->first();

        if ($varianteStock) {
            $varianteStock->update(['qte_reservee' => max(0, $varianteStock->qte_reservee - $reservation->quantite)]);
        }

        $reservation->update(['statut' => $statutFinal, 'released_at' => now()]);
    }

    /**
     * Quantité activement réservée par UNE source précise, sur ce site — permet de "rendre" sa
     * propre réservation au calcul de disponible au moment du recontrôle (une commande ne doit
     * jamais être bloquée par SA PROPRE réservation), cf. CommandeVenteService::
     * verifierDisponibiliteLignes().
     */
    public static function quantiteReserveeActivePourSource(string $sourceType, string $sourceId, string $siteId, string $orgId): int
    {
        return (int) StockReservation::where('organization_id', $orgId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->where('statut', StatutReservationStock::ACTIVE)
            ->sum('quantite');
    }
}
