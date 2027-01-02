<?php

namespace App\Services;

use App\Enums\StockStatut;
use App\Models\MouvementStock;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Notifications\StockAlerteNotification;
use App\Services\Stock\ValorisationStockService;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Gestion des mouvements de stock, ventilés par site. Point d'entrée unique
 * (appliquer()) pour toute mutation de VarianteStock, afin qu'un seul chemin de
 * calcul (stock_avant/stock_apres, resynchronisation de l'agrégat produit,
 * traçabilité MouvementStock) existe dans toute l'application.
 *
 * Règle invariante : une ligne VarianteStock nouvellement créée démarre TOUJOURS
 * à 0. Le stock legacy (Produit::qte_stock, hérité de l'ancien modèle mono-stock
 * sans notion de site) n'est jamais recopié implicitement sur le premier site
 * touché — quel que soit le flux (ajustement manuel, vente, réception, transfert).
 * L'ordre dans lequel les agences sont touchées ne doit jamais décider de quelle
 * agence « possède » un stock historique non ventilé.
 */
class MouvementStockService
{
    /**
     * Primitive unique de mutation du stock par site. Verrouille (lockForUpdate)
     * la ligne VarianteStock concernée — tous les appelants s'exécutent déjà dans
     * une DB::transaction — l'initialise à 0 si absente, applique le delta,
     * resynchronise Produit::qte_stock, et trace un MouvementStock avec
     * stock_avant/stock_apres complets.
     *
     * $allowNegative gouverne ce qui se passe quand une sortie dépasse le stock
     * disponible : soit elle est refusée EN ENTIER avant toute écriture (défaut —
     * aucun mouvement créé, stock inchangé), soit elle est appliquée EN ENTIER,
     * quitte à faire passer le stock sous 0 (cf. Produit::autorise_vente_stock_negatif).
     * Il n'existe plus de troisième voie : jamais de clamp silencieux à 0 qui
     * n'appliquerait qu'une partie du delta demandé (cf. audit stock du 23/08/2026 —
     * un mouvement dont le calcul stock_avant/delta/stock_apres ne correspond plus
     * à la réalité rend le journal non réconciliable). Le contrôle est fait ICI,
     * sous le verrou — jamais seulement par un pré-contrôle dans l'appelant, qui
     * laisserait une fenêtre de concurrence (cf. faille TOCTOU relevée sur
     * AjusterStockProduitController avant ce correctif) ou pourrait être
     * contourné par un appel direct au service.
     *
     * $date est la date MÉTIER du mouvement (distincte de created_at, horodatage technique
     * immuable) — par défaut aujourd'hui pour tout mouvement automatique (vente, transfert,
     * réception), mais peut être choisie par l'utilisateur pour un ajustement manuel (cf.
     * AjusterStockProduitController, modale "Ajuster le stock"). Jamais dans le futur au niveau
     * de ce point d'entrée applicatif — la borne réelle est imposée par la validation de
     * l'appelant (before_or_equal:today), pas ici.
     *
     * $valorisation dit à quelle valeur le mouvement change la valorisation au CUMP de la variante
     * (ADR 0079, STK-022) : sans contexte, il est valorisé au CUMP du moment. Sans effet sur une
     * variante dont la valorisation n'est pas ouverte (cf. ValorisationStockService).
     *
     * @throws ValidationException si la sortie dépasse le disponible et $allowNegative est faux
     */
    public static function appliquer(
        string $varianteId,
        string $siteId,
        string $orgId,
        string $type, // 'entree' | 'sortie'
        int $quantite,
        ?string $sourceType = null,
        ?string $sourceId = null,
        ?string $userId = null,
        ?string $notes = null,
        ?string $date = null,
        bool $allowNegative = false,
        int $occurrence = 0,
        ?ContexteValorisation $valorisation = null,
    ): MouvementStock {
        // VarianteStock::lockOuCreer() (24-25/08/2026) : récupère la ligne sous verrou, ou la
        // matérialise à 0 si c'est le tout premier mouvement pour cette variante × site — de
        // façon protégée contre la concurrence (cf. docblock de la méthode). Conséquence
        // assumée : un refus juste après (sortie insuffisante) peut laisser une ligne à 0 en
        // base là où rien n'existait avant — observationnellement IDENTIQUE à "aucune ligne"
        // pour tout le reste de l'application (quantiteDisponible(), affichages, filtres
        // COALESCE(...,0)) : la priorité va à l'absence de course, pas à l'absence de ligne.
        $varianteStock = VarianteStock::lockOuCreer($varianteId, $siteId, $orgId);

        $stockAvant = $varianteStock->qte_stock;
        $qteReservee = $varianteStock->qte_reservee;
        $delta = $type === 'entree' ? $quantite : -$quantite;
        $stockApres = $stockAvant + $delta;

        // Le plancher est qte_reservee (jamais juste 0) depuis l'introduction de
        // StockReservationService (24/08/2026) : une sortie ne doit jamais faire passer le stock
        // physique sous ce qui est activement promis à d'autres commandes confirmées — sauf
        // quand cette sortie EST la consommation de cette réservation, auquel cas l'appelant a
        // déjà libéré la réservation concernée avant d'appeler appliquer() (cf.
        // StockReservationService::consommer(), CommandeVenteService::decrementerStock()).
        if ($type === 'sortie' && $stockApres < $qteReservee && ! $allowNegative) {
            throw ValidationException::withMessages([
                'stock' => "Stock insuffisant : {$quantite} demandés, ".($stockAvant - $qteReservee).' disponibles.',
            ]);
        }

        $varianteStock->update(['qte_stock' => $stockApres]);

        $produit = ProduitVariante::with('produit.produitType')->find($varianteId)?->produit;
        $produit?->resynchroniserQteStock();

        $valeur = $produit
            ? ValorisationStockService::valoriser($produit->id, $varianteId, $delta, $quantite, $valorisation ?? ContexteValorisation::standard())
            : [];

        $mouvement = MouvementStock::create([
            'organization_id' => $orgId,
            'site_id' => $siteId,
            'produit_variante_id' => $varianteId,
            'type' => $type,
            'quantite' => $quantite,
            'date' => $date ?? now()->toDateString(),
            'stock_avant' => $stockAvant,
            'stock_apres' => $stockApres,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'occurrence' => $occurrence,
            'notes' => $notes,
            'created_by' => $userId,
        ] + $valeur);

        if ($produit) {
            self::alerterSiFranchissementSeuil($produit, $siteId, $stockAvant, $stockApres, $qteReservee);
        }

        return $mouvement;
    }

    /**
     * Alerte les administrateurs (super_admin/admin_entreprise) de l'organisation quand ce
     * mouvement fait FRANCHIR le seuil d'alerte (transition Disponible → Faible/Rupture/Négatif)
     * pour ce couple produit × site — jamais à chaque mouvement tant que le produit reste sous le
     * seuil (cf. docblock StockAlerteNotification). Toujours envoyée à TOUS les administrateurs
     * de l'organisation, sans restriction d'agence (décision produit 30/08/2026) — jamais
     * seulement ceux rattachés au site concerné. Un site NON DISPONIBLE pour ce produit (cf.
     * StockStatutService::disponiblePourSite()) n'a aucune rupture "métier" possible, et un site
     * disponible mais SANS ALERTE active (cf. alerteActivePourSite()) n'envoie jamais cet email
     * — dans les deux cas, quel que soit le statut physique réel (décision du 02/09/2026,
     * révisée l'après-midi même : disponibilité et alerte sont deux gardes INDÉPENDANTES ici,
     * jamais mélangées dans statutPour() lui-même, qui reste une fonction pure).
     *
     * Ne doit JAMAIS interrompre le mouvement de stock ni l'opération métier appelante : toute
     * erreur (mail indisponible, etc.) est avalée et journalisée, même garantie que
     * CommissionEnveloppeGenerator::alerterCommissionManquante().
     */
    private static function alerterSiFranchissementSeuil(
        Produit $produit,
        string $siteId,
        int $stockAvant,
        int $stockApres,
        int $qteReservee,
    ): void {
        if (! $produit->produitType?->gere_stock) {
            return;
        }

        // Interrupteur d'organisation existant (Paramètres > Général > "Alertes de stock
        // faible", cf. Parametre::CLE_NOTIFICATIONS_STOCK_ACTIVES) — jamais dupliqué par un
        // second réglage : quand un admin le désactive, plus aucun email d'alerte stock ne
        // doit partir pour son organisation, quel que soit le produit/site concerné.
        if (! Parametre::isNotificationsStockActives($produit->organization_id)) {
            return;
        }

        try {
            $stockStatutService = app(StockStatutService::class);

            // Deux gardes INDÉPENDANTES, jamais fusionnées dans statutPour() (cf. docblock
            // ci-dessus) : un site non disponible ou sans alerte n'envoie jamais d'email, quel
            // que soit son statut physique réel.
            if (! $stockStatutService->disponiblePourSite($produit, $siteId) || ! $stockStatutService->alerteActivePourSite($produit, $siteId)) {
                return;
            }

            $seuil = $stockStatutService->seuilEffectifPourSite($produit, $siteId);

            $statutAvant = $stockStatutService->statutPour($stockAvant - $qteReservee, $seuil);
            $statutApres = $stockStatutService->statutPour($stockApres - $qteReservee, $seuil);

            $etaitEnAlerte = $statutAvant !== StockStatut::DISPONIBLE;
            $estEnAlerte = $statutApres !== StockStatut::DISPONIBLE;

            if ($etaitEnAlerte || ! $estEnAlerte) {
                return;
            }

            $site = Site::find($siteId);

            $destinataires = User::where('organization_id', $produit->organization_id)
                ->whereHas('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'admin_entreprise']))
                ->get();

            $notification = new StockAlerteNotification(
                $produit->id,
                $produit->nom,
                $site?->id,
                $site?->nom,
                $stockApres - $qteReservee,
                $seuil,
                $statutApres,
            );

            foreach ($destinataires as $destinataire) {
                $destinataire->notify($notification);
            }
        } catch (Throwable $e) {
            Log::error('StockAlerteNotification : envoi échoué', [
                'produit_id' => $produit->id,
                'site_id' => $siteId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Annule un mouvement précédemment appliqué via appliquer() : applique la quantité inverse EN
     * ENTIER à VarianteStock, resynchronise l'agrégat produit, puis trace un CONTRE-MOUVEMENT
     * (type inversé, même quantité) — jamais une suppression (correctif du 25/08/2026 : un
     * delete() effaçait la trace du mouvement original, en contradiction avec le principe
     * d'immuabilité de ce journal). Le mouvement original reste consultable ; son annule_par_id
     * pointe vers le contre-mouvement qui l'a neutralisé.
     *
     * Le stock n'est jamais ramené à 0 (correctif du 30/11/2026, même règle qu'appliquer()) : il
     * peut rester négatif (sortie annulée sur un stock négatif) ou le devenir (entrée annulée
     * alors que la marchandise est déjà ressortie). Le borner créait du stock fictif.
     *
     * Idempotent : un mouvement déjà annulé est un no-op. Le mouvement est relu sous verrou, après
     * celui du stock : l'instance reçue a pu être lue avant une annulation concurrente. À appeler
     * dans une transaction, comme appliquer().
     *
     * Utilisé quand une opération source est invalidée après coup (ex : réception de transfert
     * renvoyée en TRANSIT via supprimerEntreeDestination()).
     *
     * Valorisation (ADR 0079, STK-022 b) : le contre-mouvement annule exactement l'effet du
     * mouvement d'origine. $deltaTransit renseigné (réception de transfert invalidée) : l'effet est
     * recalculé depuis l'état de la ligne, la quantité revenant en transit.
     */
    private static function annulerMouvement(MouvementStock $mouvement, ?int $deltaTransit = null): void
    {
        if ($mouvement->annule_par_id) {
            return;
        }

        $varianteStock = VarianteStock::lockOuCreer($mouvement->produit_variante_id, $mouvement->site_id, $mouvement->organization_id);

        $mouvement = MouvementStock::whereKey($mouvement->id)->lockForUpdate()->firstOrFail();
        if ($mouvement->annule_par_id) {
            return;
        }

        $typeContraire = $mouvement->type === 'entree' ? 'sortie' : 'entree';
        $delta = $typeContraire === 'entree' ? $mouvement->quantite : -$mouvement->quantite;
        $stockAvant = $varianteStock->qte_stock;
        $qteReservee = $varianteStock->qte_reservee;
        $stockApres = $stockAvant + $delta;

        $varianteStock->update(['qte_stock' => $stockApres]);
        $produit = ProduitVariante::with('produit.produitType')->find($mouvement->produit_variante_id)?->produit;
        $produit?->resynchroniserQteStock();

        $contexte = $deltaTransit === null
            ? ContexteValorisation::annulation($mouvement)
            : ContexteValorisation::annulationTransfert($mouvement, $deltaTransit);
        $valeur = $produit
            ? ValorisationStockService::valoriser($produit->id, $mouvement->produit_variante_id, $delta, $mouvement->quantite, $contexte)
            : [];

        $contreMouvement = MouvementStock::create([
            'organization_id' => $mouvement->organization_id,
            'site_id' => $mouvement->site_id,
            'produit_variante_id' => $mouvement->produit_variante_id,
            'type' => $typeContraire,
            'quantite' => $mouvement->quantite,
            // Date du jour (pas celle du mouvement annulé) : l'annulation est un événement à
            // part entière, survenant "maintenant", jamais une correction rétroactive silencieuse
            // de la date du mouvement original.
            'date' => now()->toDateString(),
            'stock_avant' => $stockAvant,
            'stock_apres' => $stockApres,
            'source_type' => $mouvement->source_type,
            'source_id' => $mouvement->source_id,
            'occurrence' => self::occurrenceSuivante($mouvement->source_type, $mouvement->source_id, $mouvement->site_id, $typeContraire),
            'notes' => "Contre-mouvement — annule le mouvement {$mouvement->id}",
            'created_by' => Auth::id(),
        ] + $valeur);

        $mouvement->update(['annule_par_id' => $contreMouvement->id]);

        if ($produit) {
            self::alerterSiFranchissementSeuil($produit, $mouvement->site_id, $stockAvant, $stockApres, $qteReservee);
        }
    }

    /**
     * Enregistre la sortie de stock du site source : décrémente VarianteStock sur
     * site_source_id et trace le mouvement. Idempotent : ne rejoue pas si déjà
     * enregistré pour cette ligne (source_type/source_id/site_id/type).
     */
    public static function enregistrerSortieSource(TransfertLogistique $transfert): void
    {
        $transfert->loadMissing('lignes');
        $userId = Auth::id();

        foreach ($transfert->lignes as $ligne) {
            $quantite = $ligne->quantite_chargee ?? $ligne->quantite_demandee;
            if ($quantite <= 0) {
                continue;
            }

            $dejaTraite = MouvementStock::where('source_type', TransfertLigne::class)
                ->where('source_id', $ligne->id)
                ->where('site_id', $transfert->site_source_id)
                ->where('type', 'sortie')
                ->exists();

            if ($dejaTraite) {
                continue;
            }

            // Valorisation : la marchandise passe du site source au transit, toujours possédée par
            // l'organisation — ni la quantité ni la valeur valorisées ne changent (ADR 0079).
            self::appliquer(
                varianteId: $ligne->variante_id,
                siteId: $transfert->site_source_id,
                orgId: $transfert->organization_id,
                type: 'sortie',
                quantite: $quantite,
                sourceType: TransfertLigne::class,
                sourceId: $ligne->id,
                userId: $userId,
                valorisation: ContexteValorisation::transfert($quantite),
            );
        }
    }

    /**
     * Enregistre l'entrée de stock au site destination : incrémente VarianteStock
     * sur site_destination_id et trace le mouvement. Utilise quantite_recue
     * (données réelles de réception). Idempotent.
     */
    public static function enregistrerEntreeDestination(TransfertLogistique $transfert): void
    {
        $transfert->loadMissing('lignes');
        $userId = Auth::id();

        foreach ($transfert->lignes as $ligne) {
            // On comptabilise ce qui a réellement été reçu
            $quantite = $ligne->quantite_recue ?? $ligne->quantite_chargee ?? $ligne->quantite_demandee;

            // Valorisation (ADR 0079) : la ligne sort du transit. Ce qui était en transit (sorti du
            // site source, moins les retours) et n'est pas reçu est une perte, comptée ici une seule
            // fois. Une ligne reçue à 0 d'une variante valorisée laisse un mouvement de 0 qui porte
            // cette perte ; sans valorisation, elle n'écrit rien, comme avant.
            $enTransit = ValorisationStockService::quantiteSortieTransfert($ligne, $transfert->site_source_id)
                - (int) $ligne->quantite_retournee;
            $constatPerte = $quantite === 0 && $enTransit > 0 && ValorisationStockService::estOuverte($ligne->variante_id);
            if ($quantite <= 0 && ! $constatPerte) {
                continue;
            }

            // Seule une entrée active compte : celle d'une réception invalidée est annulée
            // (supprimerEntreeDestination()) et la nouvelle réception doit entrer en stock.
            $dejaTraite = MouvementStock::where('source_type', TransfertLigne::class)
                ->where('source_id', $ligne->id)
                ->where('site_id', $transfert->site_destination_id)
                ->where('type', 'entree')
                ->whereNull('annule_par_id')
                ->exists();

            if ($dejaTraite) {
                continue;
            }

            self::appliquer(
                varianteId: $ligne->variante_id,
                siteId: $transfert->site_destination_id,
                orgId: $transfert->organization_id,
                type: 'entree',
                quantite: $quantite,
                sourceType: TransfertLigne::class,
                sourceId: $ligne->id,
                userId: $userId,
                notes: $constatPerte ? 'Réception à 0 : quantité en transit constatée en perte' : null,
                occurrence: self::occurrenceSuivante(TransfertLigne::class, $ligne->id, $transfert->site_destination_id, 'entree'),
                valorisation: ContexteValorisation::transfert(-$enTransit),
            );
        }
    }

    /**
     * Rang du prochain mouvement d'une même source, d'un même site et d'un même type : 0 pour le
     * premier, puis un de plus que le dernier (index unique mouvements_source_occurrence_unique).
     * Deux écritures concurrentes calculent le même rang et la seconde est refusée par l'index.
     */
    private static function occurrenceSuivante(?string $sourceType, ?string $sourceId, string $siteId, string $type): int
    {
        if ($sourceType === null || $sourceId === null) {
            return 0;
        }

        $dernier = MouvementStock::where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->where('type', $type)
            ->max('occurrence');

        return $dernier === null ? 0 : (int) $dernier + 1;
    }

    /**
     * Supprime les entrées de stock destination créées lors de la réception, en
     * inversant symétriquement leur effet sur VarianteStock (cf. annulerMouvement()).
     * Appelé quand un admin invalide une réception pour la renvoyer en transit.
     */
    public static function supprimerEntreeDestination(TransfertLogistique $transfert): void
    {
        $transfert->loadMissing('lignes');

        foreach ($transfert->lignes as $ligne) {
            $mouvements = MouvementStock::where('source_type', TransfertLigne::class)
                ->where('source_id', $ligne->id)
                ->where('site_id', $transfert->site_destination_id)
                ->where('type', 'entree')
                ->whereNull('annule_par_id')
                ->orderBy('occurrence')
                ->get();

            // Valorisation (ADR 0079) : la ligne revient en transit pour ce qui est sorti du site
            // source moins tout ce qui est revenu, retours enregistrés après la réception compris.
            // Porté par le premier contre-mouvement de la ligne : la perte de la réception est ainsi
            // reprise une seule fois.
            $enTransit = ValorisationStockService::quantiteSortieTransfert($ligne, $transfert->site_source_id)
                - (int) $ligne->quantite_retournee;

            foreach ($mouvements->values() as $rang => $mouvement) {
                self::annulerMouvement($mouvement, $rang === 0 ? $enTransit : 0);
            }
        }
    }

    /**
     * Sortie de stock générique pour une variante sur un site donné — idempotent
     * sur (source_type, source_id, site_id, type). Utilisé par CommandeVenteService
     * (chargement logistique) et PdvCheckoutService (vente comptoir) — pas par les
     * transferts inter-sites, qui suivent un timing différent (voir
     * enregistrerSortieSource()/enregistrerEntreeDestination() ci-dessus).
     *
     * $allowNegative : cf. appliquer(). Réservé aux ventes (PDV/commande vente) — les
     * appelants décident au cas par cas selon Produit::autorise_vente_stock_negatif,
     * jamais un défaut implicite ici.
     *
     * @throws ValidationException si la sortie dépasse le disponible et $allowNegative est faux
     */
    public static function sortirStock(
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

        $dejaTraite = MouvementStock::where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->where('type', 'sortie')
            ->exists();

        if ($dejaTraite) {
            return;
        }

        self::appliquer(
            varianteId: $varianteId,
            siteId: $siteId,
            orgId: $orgId,
            type: 'sortie',
            quantite: $quantite,
            sourceType: $sourceType,
            sourceId: $sourceId,
            userId: $userId,
            allowNegative: $allowNegative,
        );
    }

    /**
     * Sortie supplémentaire d'une source qui a déjà sa sortie (ADR 0081, D2 révisée le 17/12/2026 :
     * surplus accepté à la réception d'une vente, au-delà du chargé). Rang suivant de la même
     * source : annulerSortieStock() la contre-passe avec la sortie du chargement. L'appelant tient
     * le verrou de l'opération, qui empêche un second appel pour la même étape.
     *
     * @throws ValidationException si la sortie dépasse le disponible et $allowNegative est faux
     */
    public static function sortirComplement(
        string $varianteId,
        string $siteId,
        string $orgId,
        int $quantite,
        string $sourceType,
        string $sourceId,
        ?string $userId,
        string $notes,
        bool $allowNegative = false,
    ): void {
        if ($quantite <= 0) {
            return;
        }

        self::appliquer(
            varianteId: $varianteId,
            siteId: $siteId,
            orgId: $orgId,
            type: 'sortie',
            quantite: $quantite,
            sourceType: $sourceType,
            sourceId: $sourceId,
            userId: $userId,
            notes: $notes,
            allowNegative: $allowNegative,
            occurrence: self::occurrenceSuivante($sourceType, $sourceId, $siteId, 'sortie'),
        );
    }

    /**
     * Réintègre au stock disponible du site la marchandise revenue d'une livraison (retour avant
     * encaissement, cf. CommandeVenteRetourService) : une ENTRÉE distincte, rattachée à la ligne de
     * retour — jamais une annulation de la sortie du chargement, qui reste intacte dans le journal
     * (SORTIE chargement, puis ENTRÉE retour). Idempotent sur (source_type, source_id, site_id,
     * type) — un second appel pour la même ligne de retour est un no-op. Décision produit du
     * 23/09/2026 : contrairement à l'écart de réception (distribution/Grossiste livré), un retour
     * remet toujours la marchandise en stock. Réutilisée telle quelle pour le retour au site source
     * d'un transfert logistique (TransfertRetourService, source TransfertRetourLigne, ADR 0029) —
     * distincte des mouvements TransfertLigne (sortie source, entrée destination).
     *
     * $valorisation : l'appelant désigne la sortie d'origine (ContexteValorisation::retour()) pour
     * que le retour soit valorisé à sa valeur unitaire (ADR 0079, STK-022 b).
     */
    public static function reintegrerRetour(
        string $varianteId,
        string $siteId,
        string $orgId,
        int $quantite,
        string $sourceType,
        string $sourceId,
        ?string $userId,
        ?ContexteValorisation $valorisation = null,
    ): void {
        if ($quantite <= 0) {
            return;
        }

        $dejaTraite = MouvementStock::where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->where('type', 'entree')
            ->exists();

        if ($dejaTraite) {
            return;
        }

        self::appliquer(
            varianteId: $varianteId,
            siteId: $siteId,
            orgId: $orgId,
            type: 'entree',
            quantite: $quantite,
            sourceType: $sourceType,
            sourceId: $sourceId,
            userId: $userId,
            valorisation: $valorisation,
        );
    }

    /**
     * Annule la sortie de stock précédemment enregistrée par sortirStock() pour une source
     * donnée, en inversant symétriquement son effet sur VarianteStock (cf. annulerMouvement()).
     * Idempotent : no-op si aucune sortie n'a jamais été enregistrée (rien à annuler) ou si elle
     * l'a déjà été. Utilisé par CommandeVenteService::annuler() pour la vente directe sans
     * véhicule (creerFactureDirecte() décrémente le stock immédiatement, sans étape de
     * réservation intermédiaire — contrairement au chemin véhicule, jamais annulable après son
     * propre décrément physique, cf. StatutCommandeVente::isAnnulable()).
     */
    public static function annulerSortieStock(string $sourceType, string $sourceId, string $siteId): void
    {
        $mouvements = MouvementStock::where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('site_id', $siteId)
            ->where('type', 'sortie')
            ->get();

        foreach ($mouvements as $mouvement) {
            self::annulerMouvement($mouvement);
        }
    }

    /**
     * Annule tous les mouvements d'une origine, entrées et sorties, par contre-mouvements (cf.
     * annulerMouvement()) : compensation d'une décision de régularisation d'écart (ADR 0081,
     * REGUL-005). Les contre-mouvements, qui portent la même origine, ne sont jamais annulés à leur
     * tour. Idempotent : un mouvement déjà annulé est un no-op.
     *
     * @return Collection<int, MouvementStock> mouvements annulés par cet appel
     */
    public static function annulerMouvementsDeSource(string $sourceType, string $sourceId): Collection
    {
        $mouvements = MouvementStock::where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereNull('annule_par_id')
            ->get();

        $contreMouvements = MouvementStock::where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereNotNull('annule_par_id')
            ->pluck('annule_par_id')
            ->all();

        $aAnnuler = $mouvements->reject(fn (MouvementStock $m) => in_array($m->id, $contreMouvements, true))->values();

        foreach ($aAnnuler as $mouvement) {
            self::annulerMouvement($mouvement);
        }

        return $aAnnuler;
    }

    /**
     * Quantité disponible pour une variante sur un site donné = stock physique moins réservé
     * (StockReservationService — commandes vente confirmées, pas encore chargées). Un site sans
     * ligne VarianteStock a strictement 0 de disponible — jamais de repli sur l'agrégat legacy
     * Produit::qte_stock, qui ne renseigne sur aucune agence en particulier. Point d'entrée
     * UNIQUE de ce calcul, réutilisé par toute la chaîne de vente (CommandeVenteService::
     * verifierDisponibiliteLignes(), AjusterStockProduitController,
     * TransfertLogistiqueService::checkDisponibiliteStockSource()) — jamais dupliqué en logique.
     * PdvCheckoutService::buildLignes() reste une exception : verrouillage groupé de plusieurs
     * lignes en une seule requête (concurrence PDV), mais applique le même calcul physique
     * moins réservé.
     */
    public static function quantiteDisponible(string $varianteId, string $siteId): int
    {
        $stock = VarianteStock::where('produit_variante_id', $varianteId)
            ->where('site_id', $siteId)
            ->first(['qte_stock', 'qte_reservee']);

        return (int) ($stock->qte_stock ?? 0) - (int) ($stock->qte_reservee ?? 0);
    }
}
