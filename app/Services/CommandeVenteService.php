<?php

namespace App\Services;

use App\Enums\ClientType;
use App\Enums\ModeTarification;
use App\Enums\StatutCommandeVente;
use App\Enums\StatutCommission;
use App\Enums\StatutFactureVente;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\EquipeLivraison;
use App\Models\FactureVente;
use App\Models\Parametre;
use App\Models\ProduitVariante;
use App\Services\Comptabilite\VenteComptabilisationService;
use App\Services\Stock\JournalEcartsService;
use App\Services\Stock\PertesChargementService;
use App\Services\Vehicules\BlocageChargementVehiculeService;
use App\Services\Ventes\PrecommandeService;
use App\Services\Ventes\SurplusVenteService;
use App\Services\Ventes\TracabiliteEtapesVente;
use App\Support\Stock\Ecarts\EcartQualifie;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\ReferenceEcart;
use App\Support\Stock\Ecarts\SaisieEcarts;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CommandeVenteService
{
    /**
     * Décide si une NOUVELLE commande peut être créée pour ce site — bouton « Nouvelle
     * commande » de la page Ventes et route de création elle-même (les deux appellent cette
     * même méthode, cf. Ventes\{Index,Create,Store}CommandeVenteController). Toujours vrai si
     * la politique globale autorise la vente sans stock (Parametre::
     * isVentesAutoriseesSansStock()) ; sinon délègue à StockStatutService::
     * sitePossedeStockVendable() — une EXISTENCE ("ce site a-t-il au moins un produit
     * vendable maintenant ?"), jamais une somme de quantités : un produit à +5 et un autre à
     * -5 sur le même site reste vendable, une quantité négative isolée ne l'est jamais. Un
     * garde-fou volontairement grossier, pas une garantie ligne par ligne : le contrôle fin
     * par variante reste fait au moment réel de la vente (PDV, chargement de commande), jamais
     * dupliqué ici.
     */
    public const MESSAGE_PRECOMMANDE_NON_CONFIGUREE = "Les précommandes ne sont pas encore configurées : choisissez d'abord si l'acompte est obligatoire dans Paramètres → Ventes → Précommandes.";

    public const MESSAGE_PRECOMMANDE_SANS_STOCK = 'Impossible de créer une précommande : aucun stock disponible pour ce site.';

    /**
     * Pourquoi une précommande ne peut pas être créée sur ce site, ou null (ADR 0019) : paramétrage
     * d'acompte jamais choisi (décision D6), ou aucun stock disponible — contrôle STRICT, jamais de
     * réservation à découvert quelle que soit la politique de vente sans stock (décision D3).
     */
    public static function raisonPrecommandeImpossible(string $orgId, string $siteId): ?string
    {
        if (! Parametre::isPrecommandeConfiguree($orgId)) {
            return self::MESSAGE_PRECOMMANDE_NON_CONFIGUREE;
        }

        if (! app(StockStatutService::class)->sitePossedeStockVendable($orgId, $siteId)) {
            return self::MESSAGE_PRECOMMANDE_SANS_STOCK;
        }

        return null;
    }

    public static function siteAutoriseNouvelleCommande(string $orgId, string $siteId): bool
    {
        if (Parametre::isVentesAutoriseesSansStock($orgId)) {
            return true;
        }

        return app(StockStatutService::class)->sitePossedeStockVendable($orgId, $siteId);
    }

    /**
     * Workflow standard (pas de réception explicite requise, cf.
     * CommandeVente::requiertReceptionExplicite()) : BROUILLON → A_CHARGER →
     * CHARGEMENT_EN_COURS → LIVRAISON_EN_COURS → LIVREE (1er encaissement, cf.
     * passerEnLivree()) → CLOTUREE.
     *
     * Workflow avec réception explicite — distribution_client (décision produit du 30/08/2026,
     * révise COMM-004) et, depuis le 06/09/2026, Grossiste + Livraison (cf. docs/grossiste.md,
     * chantier « Réception Grossiste ») : même tronc commun jusqu'à LIVRAISON_EN_COURS, puis une
     * étape logistique supplémentaire — LIVRAISON_EN_COURS → LIVREE exige une validation de
     * réception explicite (cf. validerReception()), jamais l'encaissement. Commercialement
     * inchangé : même CommandeVente/FactureVente, même créance/paiement, indépendants de la
     * réception.
     *
     *            ↘ ANNULEE (depuis BROUILLON ou A_CHARGER seulement)
     *
     * Retour de livraison (vente standard, avant tout encaissement) : LIVRAISON_EN_COURS →
     * RETOURNEE quand toute la marchandise chargée revient, cf. CommandeVenteRetourService — un
     * retour partiel ne change pas le statut.
     *
     * @throws ValidationException si les pré-conditions ne sont pas satisfaites
     */
    public static function avancerStatut(CommandeVente $commande, array $lignesData = [], ?string $commentaire = null): CommandeVente
    {
        match ($commande->statut) {
            StatutCommandeVente::BROUILLON => self::confirmer($commande),
            StatutCommandeVente::A_CHARGER => self::demarrerChargement($commande),
            StatutCommandeVente::CHARGEMENT_EN_COURS => self::validerChargement($commande, $lignesData, $commentaire),
            StatutCommandeVente::LIVRAISON_EN_COURS => self::validerReception($commande, $lignesData, $commentaire),
            default => abort(422, 'Impossible d\'avancer depuis ce statut.'),
        };

        return $commande->fresh();
    }

    // ── Transitions ───────────────────────────────────────────────────────────

    /**
     * BROUILLON → A_CHARGER.
     * Vérifie qu'il y a au moins une ligne et (optionnellement) un véhicule.
     * Crée dans le même mouvement la facture associée, en statut « Créée ».
     * Aucune commission n'est générée à ce stade : elle naît du chargement réel,
     * pas de la commande — cf. validerChargement().
     */
    public static function confirmer(CommandeVente $commande): void
    {
        abort_if(! $commande->isBrouillon(), 422, 'Seule une commande en brouillon peut être confirmée.');

        self::validerPreconditions($commande, StatutCommandeVente::A_CHARGER);

        DB::transaction(function () use ($commande) {
            self::reserverLignes($commande);

            $commande->update([
                'statut' => StatutCommandeVente::A_CHARGER,
                'a_charger_at' => now(),
            ]);

            self::creerFactureInitiale($commande);
        });
    }

    /**
     * Annulation d'une précommande (ADR 0019) — même mécanique que l'annulation normale (réservation
     * libérée, facture annulée, aucune vente comptabilisée puisque rien n'a été remis). Les acomptes
     * sont remboursés AVANT par l'appelant (PrecommandeService::annuler()), dans la même transaction.
     */
    public static function annulerPrecommande(CommandeVente $commande, string $motif): void
    {
        abort_if(! $commande->est_precommande, 422, "Cette commande n'est pas une précommande.");

        self::appliquerAnnulation($commande, StatutCommandeVente::ANNULEE, $motif);
    }

    /**
     * Précommande (ADR 0019) : BROUILLON → RESERVEE. Réserve chaque ligne en mode STRICT — jamais à
     * découvert, quelle que soit la politique de vente sans stock (décision D3) — et crée la facture
     * en « Créée » : rien n'est sorti du stock ni vendu. L'acompte éventuel est enregistré par
     * l'appelant dans la même transaction (Ventes\StorePrecommandeController).
     */
    public static function enregistrerPrecommande(CommandeVente $commande): void
    {
        abort_if(! $commande->est_precommande, 422, 'Cette commande n\'est pas une précommande.');
        abort_if(! $commande->isBrouillon(), 422, 'Seule une précommande en cours de création peut être enregistrée.');

        $commande->loadMissing('lignes');
        if ($commande->lignes->isEmpty()) {
            throw ValidationException::withMessages([
                'lignes' => 'La précommande doit contenir au moins une ligne produit.',
            ]);
        }

        DB::transaction(function () use ($commande) {
            self::reserverLignes($commande, strict: true);

            $commande->update(['statut' => StatutCommandeVente::RESERVEE]);

            self::creerFactureInitiale($commande);
        });
    }

    /**
     * A_CHARGER : réserve la quantité demandée de chaque ligne — le disponible baisse dès la
     * confirmation, jamais seulement au chargement (cf. StockReservationService, correctif du
     * 24/08/2026 : avant cela, deux commandes concurrentes pouvaient toutes deux être confirmées
     * en promettant le même stock physique, le conflit n'étant détecté qu'au chargement de
     * l'une des deux — trop tard pour l'autre). Ignore les lignes dont le produit ne gère pas de
     * stock (type service) — même convention que decrementerStock(). Le contrôle de
     * disponibilité proprement dit a déjà eu lieu juste avant, dans validerPreconditions() →
     * checkDisponibiliteStock() ; StockReservationService::reserver() le REFAIT sous verrou (seul
     * endroit réellement protégé contre la concurrence), ce contrôle-ci n'est qu'un pré-filtre
     * offrant un message d'erreur groupé.
     */
    private static function reserverLignes(CommandeVente $commande, bool $strict = false): void
    {
        $commande->load('lignes.variante.produit.produitType');
        $userId = Auth::id();
        $autoriseVenteStockNegatif = ! $strict && Parametre::isVentesAutoriseesSansStock($commande->organization_id);

        foreach ($commande->lignes as $ligne) {
            $produit = $ligne->variante?->produit;
            if (! $produit?->produitType?->gere_stock) {
                continue;
            }

            StockReservationService::reserver(
                varianteId: $ligne->variante_id,
                siteId: $commande->site_id,
                orgId: $commande->organization_id,
                quantite: $ligne->quantite_demandee,
                sourceType: CommandeVenteLigne::class,
                sourceId: $ligne->id,
                userId: $userId,
                allowNegative: $autoriseVenteStockNegatif,
            );
        }
    }

    /**
     * Libère les réservations actives de chaque ligne (annulation avant la fin du chargement) —
     * no-op pour une ligne jamais réservée (annulation depuis BROUILLON) ou déjà consommée par la
     * validation du chargement (la sortie physique est alors annulée par annulerSortiesStock()).
     */
    public static function libererLignesReservees(CommandeVente $commande): void
    {
        $commande->loadMissing('lignes');

        foreach ($commande->lignes as $ligne) {
            StockReservationService::liberer(CommandeVenteLigne::class, $ligne->id, $commande->site_id, $commande->organization_id);
        }
    }

    /**
     * Annule par contre-mouvement (jamais par suppression) toute sortie physique enregistrée pour
     * les lignes : celle d'une vente directe (decrementerStockDirect()) comme celle du chargement
     * d'un véhicule (decrementerStock(), à validerChargement()). Idempotent, no-op sans sortie.
     * L'annulation normale n'atteint que le premier cas (jamais après le départ du véhicule) ;
     * l'annulation exceptionnelle pour erreur de saisie atteint aussi le second — la marchandise
     * n'a jamais réellement quitté le stock.
     */
    private static function annulerSortiesStock(CommandeVente $commande): void
    {
        $commande->loadMissing('lignes');

        foreach ($commande->lignes as $ligne) {
            MouvementStockService::annulerSortieStock(CommandeVenteLigne::class, $ligne->id, $commande->site_id);
        }
    }

    /**
     * Crée la facture (statut CREEE) — idempotent : ne la recrée pas si déjà
     * présente.
     */
    private static function creerFactureInitiale(CommandeVente $commande): void
    {
        // load() (et non loadMissing()) : si un appel précédent sur cette même
        // instance a mis en cache une relation "facture" nulle avant sa création,
        // loadMissing() ne la rafraîchirait pas et provoquerait une double création.
        $commande->load('facture');

        if (! $commande->facture) {
            FactureVente::create([
                'organization_id' => $commande->organization_id,
                'site_id' => $commande->site_id,
                'vehicule_id' => $commande->vehicule_id,
                'commande_vente_id' => $commande->id,
                'reference' => $commande->reference,
                'montant_brut' => $commande->total_commande,
                'montant_net' => $commande->total_commande,
            ]);
        }
    }

    /**
     * Vente directe client (sans véhicule) : BROUILLON → FACTURATION + création facture.
     * Aucune commission n'est générée.
     *
     * Correctif du 30/08/2026 : ce chemin ne passe jamais par confirmer()/reserverLignes()
     * (pas d'étape « à charger » pour une vente sans véhicule — la facture est immédiate), et
     * jusqu'ici ne décrémentait donc AUCUN stock physique — une facture pouvait être émise et
     * encaissée sans qu'aucun mouvement de stock correspondant n'existe. decrementerStockDirect()
     * décrémente désormais le stock physique directement (pas de réservation intermédiaire à
     * consommer, contrairement à decrementerStock() du chemin véhicule), sous le même verrou et
     * le même garde-fou anti-survente que le reste de l'application (MouvementStockService::
     * appliquer()).
     */
    public static function creerFactureDirecte(CommandeVente $commande): void
    {
        abort_if($commande->vehicule_id, 422, 'Cette méthode est réservée aux commandes sans véhicule.');
        abort_if(! $commande->isBrouillon(), 422, 'Seule une commande en brouillon peut être traitée.');

        $commande->loadMissing('lignes');

        if ($commande->lignes->isEmpty()) {
            throw ValidationException::withMessages([
                'lignes' => 'La commande doit contenir au moins une ligne produit.',
            ]);
        }

        DB::transaction(function () use ($commande) {
            $commande->update([
                'statut' => StatutCommandeVente::FACTURATION,
            ]);

            self::decrementerStockDirect($commande);

            $facture = FactureVente::create([
                'organization_id' => $commande->organization_id,
                'site_id' => $commande->site_id,
                'vehicule_id' => null,
                'commande_vente_id' => $commande->id,
                'reference' => $commande->reference,
                'montant_brut' => $commande->total_commande,
                'montant_net' => $commande->total_commande,
                'statut_facture' => StatutFactureVente::IMPAYEE,
            ]);

            self::comptabiliserVenteFacturee($facture);
            // Sans effet pour l'immense majorité des ventes directes (Externe) : voir le
            // docblock de CommissionTriggerService::onVenteDirecteFacturee(). Nécessaire pour
            // qu'un Grossiste en Enlèvement génère sa commission consultant (cf.
            // docs/grossiste.md) — ce chemin n'a pas d'étape de chargement à déclencher.
            CommissionTriggerService::onVenteDirecteFacturee($commande->fresh());
        });
    }

    /**
     * Décrément physique direct du stock pour la vente sans véhicule — sans réservation
     * préalable à consommer, contrairement à decrementerStock() (chemin véhicule, réservée dès
     * confirmer()). Même convention que decrementerStock()/reserverLignes() : ignore les lignes
     * dont le produit ne gère pas de stock (type service), respecte la politique d'organisation
     * de vente au-delà du disponible (Parametre::isVentesAutoriseesSansStock()). Idempotent
     * (MouvementStockService::sortirStock()) : un second appel sur la même commande est un no-op.
     */
    private static function decrementerStockDirect(CommandeVente $commande): void
    {
        $commande->load('lignes.variante.produit.produitType');
        $userId = Auth::id();
        $autoriseVenteStockNegatif = Parametre::isVentesAutoriseesSansStock($commande->organization_id);

        foreach ($commande->lignes as $ligne) {
            $produit = $ligne->variante?->produit;
            if (! $produit?->produitType?->gere_stock) {
                continue;
            }

            MouvementStockService::sortirStock(
                varianteId: $ligne->variante_id,
                siteId: $commande->site_id,
                orgId: $commande->organization_id,
                quantite: $ligne->quantite_demandee,
                sourceType: CommandeVenteLigne::class,
                sourceId: $ligne->id,
                userId: $userId,
                allowNegative: $autoriseVenteStockNegatif,
            );
        }
    }

    /**
     * Comptabilité générale, en aval — ne doit jamais empêcher une vente d'être
     * facturée (mode shadow, même principe que DepenseObserver/FicheComptabilisationService).
     */
    public static function comptabiliserVenteFacturee(FactureVente $facture): void
    {
        try {
            app(VenteComptabilisationService::class)->comptabiliserVenteFacturee($facture);
        } catch (\Throwable $e) {
            Log::error('Comptabilisation vente facturée échouée', [
                'facture_id' => $facture->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * A_CHARGER → CHARGEMENT_EN_COURS.
     * La facture existe déjà depuis confirmer() ; cette étape ne fait
     * qu'avancer le statut (sécurité : recrée la facture si jamais manquante,
     * pour les commandes créées avant ce correctif). Le véhicule est recontrôlé ici : un surplus (ADR 0081) ou
     * un retour non réceptionné (ADR 0082) a pu apparaître depuis la création de la commande.
     */
    public static function demarrerChargement(CommandeVente $commande): void
    {
        abort_if(! $commande->isACharger(), 422, 'La commande doit être en statut « À charger ».');
        BlocageChargementVehiculeService::exigerChargeable($commande->organization_id, $commande->vehicule_id, 'statut');

        DB::transaction(function () use ($commande) {
            self::creerFactureInitiale($commande);

            $commande->update([
                'statut' => StatutCommandeVente::CHARGEMENT_EN_COURS,
                'chargement_demarre_at' => now(),
            ]);
        });
    }

    /**
     * CHARGEMENT_EN_COURS → LIVRAISON_EN_COURS.
     * Enregistre les quantités chargées par ligne — quantités qui déterminent le calcul de la
     * commission de VENTE STANDARD, quel que soit le déclencheur configuré ; seul un retour de
     * livraison avant encaissement la réajuste ensuite, sur la quantité chargée nette des retours
     * (cf. CommandeVenteRetourService, CommissionTriggerService::onRetourEnregistre()). Sous CHARGEMENT_VALIDE
     * (déclencheur par défaut), c'est ici que la commission naît, en statut
     * CREEE — elle ne devient payable qu'à la validation de la période de
     * paiement qui la couvre (cf. CommissionTriggerService::onChargementValide(),
     * CommissionAdjustmentService::activerCommissionsCreees()). Pour une commande à réception
     * explicite (cf. CommandeVente::requiertReceptionExplicite() : distribution_client, Grossiste
     * + Livraison), onChargementValide() est un no-op : sa commission naît exclusivement à la
     * validation de réception, cf. validerReception().
     *
     * Chaque ligne a une quantité saisie (0 accepté) et tout écart chargé − demandé a un seul motif
     * choisi (D8 révisée), écrit au journal des écarts (ADR 0081) ; le statut est revérifié sous
     * verrou (ADR 0074).
     *
     * @param  array<array{id: string, quantite_chargee?: int|null, ecarts?: list<array<string, mixed>>, type_ecart?: string|null, commentaire_ecart?: string|null}>  $lignesData
     * @param  ?string  $commentaire  commentaire général facultatif du chargement, écrit dans sa trace d'activité
     */
    public static function validerChargement(CommandeVente $commande, array $lignesData = [], ?string $commentaire = null): void
    {
        abort_if(! $commande->isChargementEnCours(), 422, 'La commande doit être en cours de chargement.');

        DB::transaction(function () use ($commande, $lignesData, $commentaire) {
            self::verrouillerAuStatut($commande, StatutCommandeVente::CHARGEMENT_EN_COURS);
            $montantAvant = (float) $commande->total_commande;
            $ecarts = self::appliquerQuantitesChargees($commande, $lignesData);
            self::recalculerTotaux($commande);
            // validerPreconditions() (→ checkDisponibiliteStock()) DOIT s'exécuter avant
            // decrementerStock() : sinon le stock serait déjà décrémenté (ou l'exception déjà
            // levée depuis l'intérieur de MouvementStockService::appliquer(), sans jamais
            // atteindre ce contrôle) avant même d'avoir pu vérifier la disponibilité ligne par
            // ligne avec un message d'erreur groupé. Les pertes déclarées au chargement sortent
            // aussi du stock : contrôlées avec le chargé (ECLOG-008).
            self::validerPreconditions($commande->fresh(), StatutCommandeVente::LIVRAISON_EN_COURS, PertesChargementService::quantitesParLigne($ecarts));
            self::decrementerStock($commande);

            // COMM-023 : l'équipe qui charge est celle qui recevra la commission Livreurs, même si
            // l'équipe du véhicule change ou est supprimée avant le calcul.
            $commande->update([
                'statut' => StatutCommandeVente::LIVRAISON_EN_COURS,
                'chargement_valide_at' => now(),
                'equipe_livraison_id' => EquipeLivraison::idPourVehicule($commande->vehicule_id),
            ]);

            self::activerFacture($commande);
            CommissionTriggerService::onChargementValide($commande);
            self::journaliserEcarts($commande, EtapeEcart::CHARGEMENT_VENTE, $ecarts);
            TracabiliteEtapesVente::tracer($commande, EtapeEcart::CHARGEMENT_VENTE, $ecarts, StatutCommandeVente::CHARGEMENT_EN_COURS, $montantAvant, $commentaire);
        });
    }

    /**
     * Journal des écarts (ADR 0081, ECLOG-011), dans la transaction et sous le verrou de l'étape :
     * une saisie par ligne, conformes comprises, avec ses parts (motif choisi, parts du serveur). Au chargement,
     * les parts en perte sortent du stock du site de la commande (ECLOG-008), avec la même
     * politique de vente sans stock que le chargement ; à la réception, rien ne sort pour une perte
     * (ECLOG-009).
     *
     * @param  array<string, EcartQualifie>  $ecarts  indexés par ligne
     */
    private static function journaliserEcarts(CommandeVente $commande, EtapeEcart $etape, array $ecarts): void
    {
        $autoriseVenteStockNegatif = Parametre::isVentesAutoriseesSansStock($commande->organization_id);

        foreach ($commande->lignes as $ligne) {
            if (! isset($ecarts[$ligne->id])) {
                continue;
            }

            $saisie = JournalEcartsService::enregistrer($ecarts[$ligne->id], $ligne, $commande, [
                'organization_id' => $commande->organization_id,
                'produit_variante_id' => $ligne->variante_id,
                'site_id' => $commande->site_id,
                'auteur_id' => Auth::id(),
                'equipe_livraison_id' => $commande->equipe_livraison_id,
                'vehicule_id' => $commande->vehicule_id,
            ]);

            if ($etape->estChargement()) {
                PertesChargementService::sortir($saisie, $autoriseVenteStockNegatif);
            }
        }
    }

    /**
     * Active la facture encore en statut CREEE : IMPAYEE si un montant est dû,
     * sinon PAYEE directement — pas de dette à créer pour un montant nul (ex.
     * commande entièrement annulée au chargement).
     */
    private static function activerFacture(CommandeVente $commande): void
    {
        // Précommande (ADR 0019) : statut calculé depuis les acomptes, imputation 419100 → 411000,
        // cashback et clôture éventuels — cf. PrecommandeService::activerFacture().
        if ($commande->est_precommande) {
            app(PrecommandeService::class)->activerFacture($commande);

            return;
        }

        $commande->load('facture');

        if ($commande->facture && $commande->facture->statut_facture === StatutFactureVente::CREEE) {
            $commande->facture->update([
                'statut_facture' => (float) $commande->facture->montant_net > 0
                    ? StatutFactureVente::IMPAYEE
                    : StatutFactureVente::PAYEE,
            ]);

            self::comptabiliserVenteFacturee($commande->facture);
        }
    }

    /**
     * Verrouille la commande (même verrou que le retour et l'annulation exceptionnelle) et vérifie
     * en base qu'elle est toujours à l'étape attendue : une double soumission ou une annulation
     * concurrente ne revalide jamais une étape. À appeler en premier dans la transaction, puis
     * l'instance et ses lignes sont relues.
     */
    private static function verrouillerAuStatut(CommandeVente $commande, StatutCommandeVente $attendu): void
    {
        $statut = CommandeVente::whereKey($commande->id)->lockForUpdate()->firstOrFail()->statut;

        if ($statut !== $attendu) {
            SaisieQuantites::refuser(SaisieQuantites::MESSAGE_ETAPE_CHANGEE);
        }

        $commande->refresh()->load('lignes');
    }

    /**
     * Qualifie chaque ligne (ADR 0081) : sens calculé contre la quantité demandée, plafond de la
     * quantité préparée d'une précommande, un seul motif choisi par écart. Les refus de toutes les
     * lignes sont regroupés ; rien n'est écrit tant qu'une ligne est refusée.
     *
     * @return array<string, EcartQualifie> indexés par ligne
     */
    private static function appliquerQuantitesChargees(CommandeVente $commande, array $lignesData): array
    {
        $parLigne = SaisieQuantites::exiger($commande->lignes, $lignesData, 'quantite_chargee', 'quantite_livree', 'Toutes les lignes doivent avoir une quantité chargée renseignée.');
        $commande->loadMissing('lignes.variante.produit');
        $erreurs = [];
        $ecarts = [];

        foreach ($commande->lignes as $ligne) {
            $donnees = $parLigne->get($ligne->id);
            $ecart = SaisieEcarts::qualifier(
                EtapeEcart::CHARGEMENT_VENTE,
                self::nomArticle($ligne),
                ReferenceEcart::chargementVente($ligne, (bool) $commande->est_precommande),
                (int) $donnees['quantite_chargee'],
                $donnees,
                $donnees['type_ecart'] ?? null,
                $donnees['commentaire_ecart'] ?? null,
                $erreurs,
            );

            if ($ecart !== null) {
                $ecarts[$ligne->id] = $ecart;
            }
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages(['statut' => $erreurs]);
        }

        foreach ($commande->lignes as $ligne) {
            $donnees = $parLigne->get($ligne->id);

            $ligne->update([
                'quantite_chargee' => (int) $donnees['quantite_chargee'],
                'type_ecart' => SaisieEcarts::type($ecarts[$ligne->id]),
                'commentaire_ecart' => SaisieEcarts::motif($ecarts[$ligne->id], $donnees, $donnees['commentaire_ecart'] ?? null),
                'total_ligne' => (int) $donnees['quantite_chargee'] * self::prixUnitaireFacture($commande, $ligne),
            ]);
        }

        return $ecarts;
    }

    private static function prixUnitaireFacture(CommandeVente $commande, CommandeVenteLigne $ligne): float
    {
        return $commande->mode_tarification_snapshot === ModeTarification::PRIX_USINE
            ? (float) $ligne->prix_usine_snapshot
            : (float) $ligne->prix_vente_snapshot;
    }

    private static function nomArticle(CommandeVenteLigne $ligne): string
    {
        return $ligne->libelle_snapshot ?? $ligne->variante?->produit?->nom ?? 'Produit';
    }

    /**
     * LIVRAISON_EN_COURS → LIVREE, réservée aux commandes nécessitant une réception explicite
     * (cf. CommandeVente::requiertReceptionExplicite() : distribution_client depuis le
     * 30/08/2026 — décision produit révisant COMM-004, distribution devient un hybride
     * vente/logistique — puis Grossiste + Livraison depuis le 06/09/2026, cf. docs/grossiste.md,
     * chantier « Réception Grossiste »). Les autres commandes (vente standard sans réception,
     * Grossiste + Enlèvement compris) continuent de passer en LIVREE automatiquement au premier
     * encaissement, cf. passerEnLivree(). Enregistre les quantités réellement réceptionnées par
     * le client (quantite_livree, écart éventuel vs quantite_chargee), recalcule la facture sur
     * la base du réceptionné — le client n'est jamais facturé au-delà de ce qu'il a accepté
     * (décision produit) — puis déclenche la commission associée, dont la réception validée est
     * désormais l'UNIQUE déclencheur (cf. CommissionTriggerService::onReceptionValidee(), jamais
     * conditionné au paramètre organisation qui ne régit plus que les commandes sans réception).
     *
     * Un manquant de réception ne réajuste jamais le stock physique (décision produit du
     * 30/08/2026) : les unités refusées par le client restent sorties du stock, déjà décrémenté
     * au chargement — leur sort physique est traité hors de ce système. Un surplus accepté par le
     * client (plus que le chargé net des retours, ADR 0081, D2 révisée le 17/12/2026) est facturé,
     * commissionné et sort du stock du site à cet instant (sortirSurplusAcceptes()). Un surplus
     * refusé par le client (révision du 20/12/2026) n'est ni livré, ni facturé, ni sorti du stock :
     * il entre au journal à part, son retour au site est décidé et son arrivée reste à confirmer
     * (SurplusVenteService) ; d'ici là, la vente ne s'encaisse pas.
     *
     * Chaque ligne a une quantité saisie (0 accepté) et tout écart livré + retourné − chargé a un
     * seul motif choisi (ADR 0081, D8 révisée) ; le statut est revérifié sous verrou (ADR 0074).
     *
     * @param  array<array{id: string, quantite_livree?: int|null, ecarts?: list<array<string, mixed>>, type_ecart_reception?: string|null, commentaire_ecart_reception?: string|null}>  $lignesData
     * @param  ?string  $commentaire  commentaire général facultatif de la réception, écrit dans sa trace d'activité
     */
    public static function validerReception(CommandeVente $commande, array $lignesData = [], ?string $commentaire = null): void
    {
        abort_if(
            ! $commande->requiertReceptionExplicite(),
            422,
            'Cette étape ne s\'applique qu\'aux commandes nécessitant une validation de réception (distribution ou Grossiste livré).'
        );
        abort_if(! $commande->isLivraisonEnCours(), 422, 'La commande doit être en livraison.');

        DB::transaction(function () use ($commande, $lignesData, $commentaire) {
            self::verrouillerAuStatut($commande, StatutCommandeVente::LIVRAISON_EN_COURS);
            $montantAvant = (float) $commande->total_commande;
            $ecarts = self::appliquerQuantitesRecues($commande, $lignesData);
            self::recalculerTotaux($commande);
            self::sortirSurplusAcceptes($commande, $ecarts);

            $commande->update([
                'statut' => StatutCommandeVente::LIVREE,
                'livree_at' => now(),
                'reception_validee_at' => now(),
            ]);

            self::journaliserEcarts($commande, EtapeEcart::RECEPTION_VENTE, $ecarts);
            SurplusVenteService::enregistrerRefus($commande, Auth::id());
            TracabiliteEtapesVente::tracer($commande, EtapeEcart::RECEPTION_VENTE, $ecarts, StatutCommandeVente::LIVRAISON_EN_COURS, $montantAvant, $commentaire);
            CommissionTriggerService::onReceptionValidee($commande->fresh());

            // Précommande (ADR 0019) : la réception validée est la livraison définitive — statut de
            // facture recalculé sur le réceptionné, cashback différé jusqu'ici (D14), clôture.
            if ($commande->est_precommande) {
                app(PrecommandeService::class)->apresLivraisonDefinitive($commande);
            }
        });
    }

    /**
     * @param  array<array{id: string, quantite_livree?: int|null, ecarts?: list<array<string, mixed>>, type_ecart_reception?: string|null, commentaire_ecart_reception?: string|null}>  $lignesData
     * @return array<string, EcartQualifie> indexés par ligne
     */
    private static function appliquerQuantitesRecues(CommandeVente $commande, array $lignesData): array
    {
        $parLigne = SaisieQuantites::exiger($commande->lignes, $lignesData, 'quantite_livree', 'quantite_chargee', 'Toutes les lignes doivent avoir une quantité reçue renseignée.');
        $commande->loadMissing('lignes.variante.produit');
        $erreurs = [];
        $ecarts = [];

        // Quantité acceptée en bon état (ADR 0081, D1), sans plafond (D2 révisée) : la facture et la
        // commission portent sur l'accepté ; un surplus sort du stock (sortirSurplusAcceptes()).
        foreach ($commande->lignes as $ligne) {
            $donnees = $parLigne->get($ligne->id);
            $ecart = SaisieEcarts::qualifier(
                EtapeEcart::RECEPTION_VENTE,
                self::nomArticle($ligne),
                ReferenceEcart::receptionVente($ligne),
                (int) $donnees['quantite_livree'],
                $donnees,
                $donnees['type_ecart_reception'] ?? null,
                $donnees['commentaire_ecart_reception'] ?? null,
                $erreurs,
            );

            if ($ecart !== null) {
                $ecarts[$ligne->id] = $ecart;
            }
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages(['statut' => $erreurs]);
        }

        foreach ($commande->lignes as $ligne) {
            $donnees = $parLigne->get($ligne->id);

            // Quantité qualifiée : la saisie, sauf un surplus refusé par le client, qui n'est pas livré.
            $livree = (int) $ecarts[$ligne->id]->saisie;
            $ligne->update([
                'quantite_livree' => $livree,
                'type_ecart_reception' => SaisieEcarts::type($ecarts[$ligne->id]),
                'commentaire_ecart_reception' => SaisieEcarts::motif($ecarts[$ligne->id], $donnees, $donnees['commentaire_ecart_reception'] ?? null),
                'total_ligne' => $livree * self::prixUnitaireFacture($commande, $ligne),
            ]);
        }

        // Garde-fou : un encaissement (total ou partiel) a pu avoir lieu AVANT la validation de
        // réception — l'ordre inverse du cas nominal (« réception aujourd'hui, paiement la
        // semaine prochaine ») reste possible puisqu'une facture d'une commande à réception
        // explicite (distribution, Grossiste livré) est encaissable dès LIVRAISON_EN_COURS,
        // comme toute vente. Un écart de réception ne doit jamais faire repasser la facture sous
        // ce qui a déjà été réellement encaissé. Sauf pour une précommande (ADR 0019, C5) : ses
        // acomptes précèdent toujours la réception, l'excédent devient un trop-perçu à rembourser.
        $commande->load('lignes', 'facture');
        $nouveauTotal = (float) $commande->lignes->sum('total_ligne');
        $montantEncaisse = (float) ($commande->facture?->encaisseNet() ?? 0);

        if (! $commande->est_precommande && $montantEncaisse > $nouveauTotal) {
            throw ValidationException::withMessages([
                'lignes' => 'Impossible de valider cette réception : '
                    .number_format($montantEncaisse, 0, ',', ' ')
                    .' GNF déjà encaissés dépasseraient le nouveau montant facturé ('
                    .number_format($nouveauTotal, 0, ',', ' ')
                    .' GNF). Régularisez l\'encaissement avant de continuer.',
            ]);
        }

        return $ecarts;
    }

    /**
     * Surplus accepté à la réception (ADR 0081, D2 révisée le 17/12/2026) : plus a quitté le site
     * que le chargé déclaré, le client le garde et le paie. Le surplus sort du stock du site de la
     * commande, rattaché à la ligne comme la sortie du chargement : l'annulation exceptionnelle les
     * contre-passe ensemble, aucune entrée ni stock fictif n'est créé. Même contrôle de
     * disponibilité et même politique de vente sans stock qu'au chargement ; un refus annule toute
     * la réception. Ignore les produits sans gestion de stock.
     *
     * @param  array<string, EcartQualifie>  $ecarts  indexés par ligne
     */
    private static function sortirSurplusAcceptes(CommandeVente $commande, array $ecarts): void
    {
        $commande->loadMissing('lignes.variante.produit.produitType');
        $surplus = $commande->lignes
            ->filter(fn (CommandeVenteLigne $l) => ($ecarts[$l->id]->ecart ?? 0) > 0 && $l->variante?->produit?->produitType?->gere_stock)
            ->map(fn (CommandeVenteLigne $l) => ['ligne' => $l, 'quantite' => $ecarts[$l->id]->ecart]);

        if ($surplus->isEmpty()) {
            return;
        }

        $erreurs = [];
        self::verifierDisponibiliteLignes(
            $commande->organization_id,
            $commande->site_id,
            $surplus->map(fn (array $s) => ['variante_id' => $s['ligne']->variante_id, 'quantite' => $s['quantite']])->values()->all(),
            $erreurs,
        );
        if ($erreurs !== []) {
            throw ValidationException::withMessages(['statut' => [
                ...$erreurs,
                'Le surplus accepté par le client sort du stock du site : corrigez d\'abord le stock par un ajustement d\'inventaire.',
            ]]);
        }

        $autoriseVenteStockNegatif = Parametre::isVentesAutoriseesSansStock($commande->organization_id);

        foreach ($surplus as $s) {
            MouvementStockService::sortirComplement(
                varianteId: $s['ligne']->variante_id,
                siteId: $commande->site_id,
                orgId: $commande->organization_id,
                quantite: $s['quantite'],
                sourceType: CommandeVenteLigne::class,
                sourceId: $s['ligne']->id,
                userId: Auth::id(),
                notes: "Surplus accepté à la réception de {$commande->reference}",
                allowNegative: $autoriseVenteStockNegatif,
            );
        }
    }

    /**
     * Recalcule le total de la commande à partir des lignes (quantités réellement chargées,
     * réceptionnées — commandes à réception explicite, depuis validerReception() — ou nettes des
     * retours de livraison, depuis CommandeVenteRetourService) et répercute le nouveau montant sur
     * la facture associée si elle existe.
     */
    public static function recalculerTotaux(CommandeVente $commande): void
    {
        $commande->load('lignes', 'facture');

        $totalCommande = (float) $commande->lignes->sum('total_ligne');

        $commande->update(['total_commande' => $totalCommande]);

        if ($commande->facture) {
            $commande->facture->update([
                'montant_brut' => $totalCommande,
                'montant_net' => $totalCommande,
            ]);
        }
    }

    /**
     * Décrémente le stock du site de la commande, ligne par ligne, à partir
     * des quantités réellement chargées (repli sur la quantité demandée si
     * aucun écart n'a été saisi — même convention que MouvementStockService
     * pour les transferts logistiques). Indépendant du mode de tarification :
     * la sortie physique de stock a lieu que le véhicule soit pris en charge
     * par l'usine ou non. Idempotent : ne redécrémente jamais une ligne déjà
     * traitée (le workflow ne repasse de toute façon jamais par ce statut).
     *
     * Ignore les lignes dont le produit ne gère pas de stock (type service) — même
     * convention que PdvCheckoutService::buildLignes(), qui ne les fait jamais transiter
     * par MouvementStockService.
     *
     * allowNegative (cf. MouvementStockService::appliquer()) suit la politique globale
     * d'organisation (Parametre::isVentesAutoriseesSansStock()), lue une seule fois — jamais
     * par produit : c'est checkDisponibiliteStock() qui a déjà statué, en amont, sur ce qui
     * est autorisé.
     */
    public static function decrementerStock(CommandeVente $commande): void
    {
        $commande->load('lignes.variante.produit.produitType');
        $userId = Auth::id();
        $autoriseVenteStockNegatif = Parametre::isVentesAutoriseesSansStock($commande->organization_id);

        foreach ($commande->lignes as $ligne) {
            $produit = $ligne->variante?->produit;
            if (! $produit?->produitType?->gere_stock) {
                continue;
            }

            $quantite = $ligne->quantite_chargee ?? $ligne->quantite_demandee;

            // Consomme la réservation (créée à la confirmation) AVANT le décrément physique :
            // sinon le garde-fou "le stock physique ne descend jamais sous le réservé" de
            // MouvementStockService::appliquer() rejetterait à tort la propre consommation de
            // cette réservation. Libère intégralement la réservation quelle que soit la quantité
            // réellement chargée — un écart négatif (moins chargé que demandé) rend
            // automatiquement le surplus non chargé disponible pour d'autres commandes (cf.
            // StockReservationService::consommer()).
            StockReservationService::consommer(CommandeVenteLigne::class, $ligne->id, $commande->site_id, $commande->organization_id);

            MouvementStockService::sortirStock(
                varianteId: $ligne->variante_id,
                siteId: $commande->site_id,
                orgId: $commande->organization_id,
                quantite: $quantite,
                sourceType: CommandeVenteLigne::class,
                sourceId: $ligne->id,
                userId: $userId,
                allowNegative: $autoriseVenteStockNegatif,
            );
        }
    }

    /**
     * LIVRAISON_EN_COURS → LIVREE.
     * Déclenché automatiquement au premier encaissement.
     */
    public static function passerEnLivree(CommandeVente $commande): void
    {
        abort_if(! $commande->isLivraisonEnCours(), 422, 'La commande doit être en livraison.');

        $commande->update([
            'statut' => StatutCommandeVente::LIVREE,
            'livree_at' => now(),
        ]);
    }

    /**
     * Annuler — depuis BROUILLON, A_CHARGER ou FACTURATION (vente directe non encaissée). La
     * facture associée est également annulée si elle existe, quel que soit le statut de la
     * commande (flotte ou vente directe) : le garde-fou ci-dessous garantit déjà qu'elle n'a
     * reçu aucun encaissement. Sans cela, une commande flotte annulée depuis A_CHARGER
     * laisserait sa facture orpheline en statut CREEE (0 encaissé, solde > 0) — qui bloquerait
     * alors indéfiniment le véhicule pour toute nouvelle commande, cf.
     * SolvabiliteService::premiereFactureNonEncaisseeVehicule() (correctif du 20/08/2026, avant
     * cela seul le chemin vente directe annulait la facture).
     */
    public static function annuler(CommandeVente $commande, string $motif): void
    {
        abort_if($commande->isAnnulee(), 422, 'Cette commande est déjà annulée.');
        abort_if(
            ! $commande->statut->isAnnulable(),
            422,
            'L\'annulation n\'est possible que depuis les statuts « Brouillon », « À charger » ou « Facturation ».'
        );

        $commande->loadMissing('facture');
        abort_if(
            $commande->facture && (float) $commande->facture->montant_encaisse > 0,
            422,
            'Impossible d\'annuler une commande ayant reçu au moins un encaissement.'
        );

        DB::transaction(fn () => self::appliquerAnnulation($commande, StatutCommandeVente::ANNULEE, $motif));
    }

    /**
     * Annulation exceptionnelle d'une commande saisie par erreur — seul point d'entrée :
     * AnnulationExceptionnelleService::confirmer(), qui a déjà vérifié les garde-fous et supprimé
     * les encaissements (contrepassés) dans la même transaction. Aucune condition de statut ici :
     * la commande peut avoir été chargée, livrée, facturée ou clôturée.
     */
    public static function annulerPourErreurSaisie(CommandeVente $commande, string $motif): void
    {
        self::appliquerAnnulation($commande, StatutCommandeVente::ANNULEE_ERREUR_SAISIE, $motif);
    }

    /**
     * Effets communs aux deux annulations, à exécuter dans une transaction : statut, réservations
     * libérées, sorties de stock contre-passées, facture annulée (écriture de vente contrepassée)
     * et commissions non soldées annulées. La facture est relue : un encaissement supprimé juste
     * avant (annulation exceptionnelle) a pu faire évoluer son statut sur une autre instance.
     */
    private static function appliquerAnnulation(CommandeVente $commande, StatutCommandeVente $statut, string $motif): void
    {
        $commande->update([
            'statut' => $statut,
            'motif_annulation' => $motif,
            'annulee_at' => now(),
            'annulee_par' => Auth::id(),
        ]);

        self::libererLignesReservees($commande);
        self::annulerSortiesStock($commande);

        // Seule l'annulation pour erreur de saisie atteint une commande chargée : les pertes de son
        // chargement reviennent en stock avec ses autres sorties (D11) et ses écarts sont annulés
        // au journal, jamais effacés (ADR 0081, JOURNAL-003).
        if ($statut === StatutCommandeVente::ANNULEE_ERREUR_SAISIE) {
            PertesChargementService::annuler($commande);
            JournalEcartsService::annulerOperation($commande, Auth::id(), $motif);
        }

        $commande->load('facture', 'commissions');
        if ($commande->facture && ! $commande->facture->isAnnulee() && ! $commande->facture->isPayee()) {
            $commande->facture->update(['statut_facture' => StatutFactureVente::ANNULEE]);
            self::contrepasserVenteFactureeSiExistante($commande->facture, $motif);
        }

        self::annulerCommissionsAssociees($commande);
    }

    /**
     * Contrepasse la pièce comptable d'une facture déjà comptabilisée (statut IMPAYEE
     * atteint, cf. comptabiliserVenteFacturee()) puis annulée — sans effet si elle
     * n'avait jamais été comptabilisée (montant nul, ou échec de comptabilisation en
     * amont). Mode shadow, même principe que comptabiliserVenteFacturee().
     */
    private static function contrepasserVenteFactureeSiExistante(FactureVente $facture, string $motif): void
    {
        try {
            app(VenteComptabilisationService::class)->contrepasserVenteFactureeSiExistante($facture, 'Facture annulée — '.$motif);
        } catch (\Throwable $e) {
            Log::error('Contrepassation vente facturée (annulation) échouée', [
                'facture_id' => $facture->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Annuler une commande annule ses commissions non encore soldées : une part déjà
     * payée n'est jamais reprise (historique de paiement conservé tel quel).
     */
    private static function annulerCommissionsAssociees(CommandeVente $commande): void
    {
        foreach ($commande->commissions as $commission) {
            $commission->parts()
                ->whereNotIn('statut', [StatutCommission::PAYE->value, StatutCommission::ANNULEE->value])
                ->update(['statut' => StatutCommission::ANNULEE->value]);

            if ($commission->statut !== StatutCommission::PAYE) {
                $commission->update(['statut' => StatutCommission::ANNULEE->value]);
            }
        }

        // Une période déjà validée dont une fiche portait ces commissions est rouverte puis
        // recalculée (PeriodeValidationService::rouvrirSiDesynchronisee) ; un incident côté
        // période ne doit jamais faire échouer l'annulation elle-même.
        $dates = $commande->commissions->pluck('earned_at')->filter();
        if ($dates->isNotEmpty()) {
            try {
                app(PeriodeCalculatorService::class)->traiterPeriodesPourDates($commande->organization_id, $dates);
            } catch (\Throwable $e) {
                Log::error('Mise à jour des périodes après annulation de commissions échouée', [
                    'commande_id' => $commande->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    // ── Pré-conditions ────────────────────────────────────────────────────────

    /** @param  array<string, int>  $pertes  quantité perdue au chargement, par ligne (ECLOG-008) */
    public static function validerPreconditions(CommandeVente $commande, StatutCommandeVente $cible, array $pertes = []): void
    {
        $errors = [];

        match ($cible) {
            StatutCommandeVente::A_CHARGER => self::checkConfirmer($commande, $errors),
            StatutCommandeVente::LIVRAISON_EN_COURS => self::checkValiderChargement($commande, $errors, $pertes),
            default => null,
        };

        if (! empty($errors)) {
            throw ValidationException::withMessages(['statut' => $errors]);
        }
    }

    /**
     * BROUILLON → A_CHARGER : au moins une ligne requise. Le véhicule n'est obligatoire que
     * hors commande externe — un client EXTERNE charge sa propre commande sans véhicule
     * de flotte (facturée à prix usine, cf. VehiculeCommandeContextResolver). Recontrôle aussi
     * la disponibilité (24/08/2026, cf. reserverLignes()) : le stock a pu changer depuis la
     * création du brouillon (une autre commande confirmée entre-temps a pu le réserver) — jamais
     * suffisant de ne compter que sur le contrôle fait à la création (Ventes\{Store,Update}
     * CommandeVenteController).
     */
    private static function checkConfirmer(CommandeVente $commande, array &$errors): void
    {
        $commande->loadMissing('lignes', 'client');

        if ($commande->lignes->isEmpty()) {
            $errors[] = 'La commande doit contenir au moins une ligne produit.';
        }

        if (! $commande->vehicule_id && $commande->natureClient() !== ClientType::EXTERNE) {
            $errors[] = 'Un véhicule doit être assigné avant de confirmer la commande.';
        }

        self::checkDisponibiliteStock($commande, $errors);
    }

    /**
     * CHARGEMENT_EN_COURS → LIVRAISON_EN_COURS : toutes les quantités chargées renseignées,
     * puis (uniquement si c'est le cas) tout écart motivé et chaque ligne vérifiée contre le stock
     * disponible du site — cf. checkDisponibiliteStock().
     *
     * @param  array<string, int>  $pertes
     */
    private static function checkValiderChargement(CommandeVente $commande, array &$errors, array $pertes = []): void
    {
        $commande->loadMissing('lignes.variante.produit');

        $manquantes = $commande->lignes->filter(fn ($l) => $l->quantite_chargee === null);

        if ($manquantes->isNotEmpty()) {
            $errors[] = 'Toutes les lignes doivent avoir une quantité chargée renseignée.';

            return;
        }

        foreach ($commande->lignes as $ligne) {
            $erreur = SaisieQuantites::erreurMotif(self::nomArticle($ligne), $ligne->ecart_chargement, $ligne->commentaire_ecart);
            if ($erreur !== null) {
                $errors[] = $erreur;
            }
        }

        // Précommande (ADR 0019) : jamais plus que ce qui a été préparé — un supplément est une
        // nouvelle vente, la précommande ne change pas (règle R15).
        if ($commande->est_precommande) {
            foreach ($commande->lignes as $ligne) {
                if ($ligne->quantite_preparee !== null && $ligne->quantite_chargee > $ligne->quantite_preparee) {
                    $errors[] = "On ne peut pas charger plus que la quantité préparée ({$ligne->quantite_preparee}) : un supplément se vend à part.";
                }
            }
        }

        self::checkDisponibiliteStock($commande, $errors, $pertes);
    }

    /**
     * Vérifie, ligne par ligne et sur le site de la commande, que la quantité chargée ne
     * dépasse pas le stock disponible — cf. verifierDisponibiliteLignes() ci-dessous, point
     * d'entrée unique réutilisé par Ventes\{Store,Update}CommandeVenteController (création et
     * modification, 24/08/2026), checkConfirmer() (confirmation — réservation) ET ce contrôle au
     * chargement. Le stock a pu changer entre chaque étape (autre vente entre-temps,
     * ajustement...) : chaque contrôle reste indispensable même si le précédent a déjà validé la
     * commande à son étape.
     *
     * 'ligne_id' est transmis à chaque appel (BROUILLON compris) : verifierDisponibiliteLignes()
     * l'utilise pour rendre à la ligne sa PROPRE réservation active — sans effet tant qu'aucune
     * réservation n'existe encore (BROUILLON, avant confirmer()), indispensable dès A_CHARGER
     * pour ne jamais bloquer une commande sur SA propre réservation.
     *
     * Au chargement, une perte déclarée (casse, perte, détérioration) sort aussi du stock du site :
     * elle s'ajoute au chargé (ECLOG-008).
     *
     * @param  array<string, int>  $pertes  indexées par ligne
     */
    private static function checkDisponibiliteStock(CommandeVente $commande, array &$errors, array $pertes = []): void
    {
        $commande->loadMissing('lignes');

        $lignes = $commande->lignes->map(fn (CommandeVenteLigne $l) => [
            'ligne_id' => $l->id,
            'variante_id' => $l->variante_id,
            'quantite' => (int) ($l->quantite_chargee ?? $l->quantite_demandee) + ($pertes[$l->id] ?? 0),
        ])->all();

        $avant = count($errors);
        self::verifierDisponibiliteLignes($commande->organization_id, $commande->site_id, $lignes, $errors);

        if ($pertes !== [] && count($errors) > $avant) {
            $errors[] = PertesChargementService::MESSAGE_DISPONIBILITE;
        }
    }

    /**
     * Cœur RÉUTILISABLE du contrôle de disponibilité — jamais dupliqué en logique dans les
     * contrôleurs. Vérifie que chaque ligne (variante_id => quantité) ne dépasse pas le stock
     * disponible du site donné, sauf si la politique globale d'organisation autorise
     * explicitement la vente au-delà du disponible (Parametre::isVentesAutoriseesSansStock(),
     * paramètre DSI, réservé au PDV et aux commandes vente — jamais aux transferts/
     * ajustements, et jamais un réglage par produit). Appelée par :
     *  - Ventes\{Store,Update}CommandeVenteController (création/modification d'une commande,
     *    24/08/2026 — avant cette date, une commande pouvait être créée avec une quantité
     *    supérieure au stock, le seul contrôle existant était au chargement) ;
     *  - checkDisponibiliteStock() ci-dessus (chargement) ;
     *  - PdvCheckoutService::buildLignes() reste néanmoins un contrôle SÉPARÉ (verrouillage
     *    lockForUpdate() + vente comptoir immédiate, pas de brouillon à valider plus tard) —
     *    jamais dupliqué en RÈGLE (même Parametre, même MouvementStockService::
     *    quantiteDisponible()), seulement en mécanique d'appel.
     * Ignore les lignes dont le produit ne gère pas de stock (type service).
     *
     * MouvementStockService::quantiteDisponible() nette désormais le réservé de TOUTES les
     * sources (StockReservationService, 24/08/2026) — y compris la propre réservation de la
     * ligne en cours de recontrôle. Quand 'ligne_id' est fourni, sa réservation active est
     * rajoutée au disponible avant comparaison : une commande ne doit jamais être bloquée par SA
     * PROPRE réservation (ex : recontrôle au chargement, la ligne détient déjà sa réservation
     * depuis confirmer()). Absent (création/modification d'un brouillon, où aucune réservation
     * n'existe encore) : aucun effet, la propre réservation vaut 0.
     *
     * @param  array<int, array{ligne_id?: string, variante_id: string, quantite: int}>  $lignes
     * @param  array<int, string>  $errors  Passé par référence, une entrée par ligne en anomalie.
     * @param  bool  $strict  ignore la politique de vente sans stock (précommande, ADR 0019)
     */
    public static function verifierDisponibiliteLignes(string $orgId, string $siteId, array $lignes, array &$errors, bool $strict = false): void
    {
        if (! $strict && Parametre::isVentesAutoriseesSansStock($orgId)) {
            return;
        }

        $varianteIds = array_column($lignes, 'variante_id');
        $variantes = ProduitVariante::with('produit.produitType')
            ->whereIn('id', $varianteIds)
            ->get()
            ->keyBy('id');

        foreach ($lignes as $ligne) {
            $variante = $variantes->get($ligne['variante_id']);
            $produit = $variante?->produit;
            if (! $produit?->produitType?->gere_stock) {
                continue;
            }

            $disponible = MouvementStockService::quantiteDisponible($ligne['variante_id'], $siteId);

            if (! empty($ligne['ligne_id'])) {
                $disponible += StockReservationService::quantiteReserveeActivePourSource(CommandeVenteLigne::class, $ligne['ligne_id'], $siteId, $orgId);
            }

            if ($ligne['quantite'] > $disponible) {
                $errors[] = "Stock insuffisant pour « {$produit->nom} » : {$ligne['quantite']} demandés, {$disponible} disponibles.";
            }
        }
    }
}
