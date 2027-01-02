<?php

namespace App\Models;

use App\Enums\DeclencheurCommissionLogistique;
use App\Enums\DeclencheurCommissionVente;
use App\Enums\ModeConfirmationAnnulationExceptionnelle;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class Parametre extends Model
{
    use HasUlids;

    // ── Groupes ───────────────────────────────────────────────────────────────
    public const GROUPE_GENERAL = 'general';

    public const GROUPE_PACKING = 'packing';

    // ── Types ─────────────────────────────────────────────────────────────────
    public const TYPE_STRING = 'string';

    public const TYPE_INTEGER = 'integer';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_JSON = 'json';

    public const TYPE_DECIMAL = 'decimal';

    // ── Groupes ───────────────────────────────────────────────────────────────
    public const GROUPE_VEHICULES = 'vehicules';

    public const GROUPE_CASHBACK = 'cashback';

    public const GROUPE_VENTES = 'ventes';

    public const GROUPE_CATALOGUE = 'catalogue';

    public const GROUPE_THEME = 'theme';

    public const GROUPE_DEPENSES = 'depenses';

    // ── Bornes système (indépendantes de l'organisation, non contournables) ────
    public const MAX_PHOTOS_PRODUIT_SYSTEME = 50;

    public const MAX_OPTIONS_PRODUIT_SYSTEME = 10;

    public const MAX_VALEURS_OPTION_SYSTEME = 100;

    public const MAX_VARIANTES_PRODUIT_SYSTEME = 500;

    // ── Clés ──────────────────────────────────────────────────────────────────
    public const CLE_SEUIL_STOCK_FAIBLE = 'seuil_stock_faible';

    public const CLE_NOTIFICATIONS_STOCK_ACTIVES = 'notifications_stock_actives';

    public const CLE_PRIX_ROULEAU_DEFAUT = 'prix_rouleau_defaut';

    public const CLE_PRODUIT_ROULEAU_ID = 'produit_rouleau_id';

    public const CLE_TAUX_PROPRIETAIRE_DEFAUT = 'taux_proprietaire_defaut';

    public const CLE_CASHBACK_SEUIL_ACHAT = 'cashback_seuil_achat';

    public const CLE_CASHBACK_MONTANT_GAIN = 'cashback_montant_gain';

    public const CLE_VENTES_AUTORISER_SAISIE_DESSOUS_QTE_MAX = 'ventes_autoriser_saisie_dessous_qte_max';

    public const CLE_VENTES_CONTROLE_IMPAYES_ACTIF = 'ventes_controle_impayes_actif';

    public const CLE_VENTES_SEUIL_IMPAYES_MAX = 'ventes_seuil_impayes_max';

    /**
     * Fréquence des pleins (DEPCARB-009, cf. FrequenceCarburantService) : nombre de commandes qu'un
     * véhicule doit faire entre deux dépenses de carburant. Défaut ACTIF à 3 (décision du 13/12/2026).
     * Édités depuis Paramètres → Dépenses seulement (groupe exclu de l'écran générique).
     */
    public const CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_ACTIF = 'depenses_controle_frequence_carburant_actif';

    public const CLE_DEPENSES_COMMANDES_ENTRE_PLEINS = 'depenses_commandes_entre_pleins';

    /** Date et heure réelles de la dernière activation du contrôle (vide quand il est désactivé). */
    public const CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_DEPUIS = 'depenses_controle_frequence_carburant_depuis';

    public const COMMANDES_ENTRE_PLEINS_DEFAUT = 3;

    public const COMMANDES_ENTRE_PLEINS_MAX = 50;

    /**
     * Politique globale d'organisation (DSI, 23/08/2026) : autoriser ou non le PDV et les
     * commandes vente à continuer quand le stock disponible est insuffisant ou nul — jamais un
     * réglage par produit (rejeté explicitement : "tous les produits vendables de
     * l'organisation suivent la même politique"), et jamais appliqué aux transferts ni aux
     * ajustements manuels (cf. TransfertLogistiqueService::checkDisponibiliteStockSource(),
     * toujours strict). Éditée depuis Paramètres > Paramètres produits (cf.
     * StockAjustementController), pas depuis l'écran générique EditParametreController (groupe
     * GROUPE_VENTES exclu de cet écran) — le groupe ne détermine que la catégorisation, pas
     * l'écran d'édition.
     */
    public const CLE_VENTES_AUTORISER_STOCK_NEGATIF = 'ventes_autoriser_stock_negatif';

    /**
     * Déclencheurs de génération des commissions — cf. DeclencheurCommissionVente /
     * DeclencheurCommissionLogistique et CommissionTriggerService. Choisissent
     * uniquement QUAND la commission naît, jamais dans quel statut : elle naît
     * toujours CREEE, quel que soit le déclencheur (cf. CommissionGenerator /
     * CommissionLogistiqueService) — seule la validation de la période de
     * paiement la fait passer CREEE→IMPAYE (cf. CommissionAdjustmentService::
     * activerCommissionsCreees()). Valeur par défaut (absence de ligne en base)
     * alignée sur le comportement historique de chaque politique, jamais
     * choisie arbitrairement — voir les accesseurs ci-dessous.
     */
    public const CLE_DECLENCHEUR_COMMISSION_VENTE = 'ventes_declencheur_commission_vente';

    public const CLE_DECLENCHEUR_COMMISSION_LOGISTIQUE = 'ventes_declencheur_commission_logistique';

    /**
     * PARRAIN-022 : date (AAAA-MM-JJ) à partir de laquelle une vente est refusée sur un partage dont
     * la part du parrain reste à répartir. Absente = garde-fou pas encore activé (mise en conformité
     * progressive des véhicules déjà parrainés) : l'état « À répartir » s'affiche sans bloquer.
     */
    public const CLE_REPARTITION_PARRAIN_OBLIGATOIRE_DU = 'ventes_repartition_parrain_obligatoire_du';

    /**
     * Niveau de confirmation des annulations exceptionnelles (cf. AnnulationExceptionnelleService,
     * ModeConfirmationAnnulationExceptionnelle) — défaut EMAIL_CODE (décision produit du
     * 24/09/2026) : une organisation qui n'a jamais configuré ce paramètre exige le code envoyé
     * par e-mail. Modifiable uniquement avec `parametres.update` ET `ventes.annuler_exceptionnel`.
     */
    public const CLE_VENTES_ANNULATION_EXCEPTIONNELLE_CONFIRMATION = 'ventes_annulation_exceptionnelle_confirmation';

    /**
     * Retour de livraison (ADR 0082, RETREC-014) : le déclarant d'un retour peut-il le réceptionner
     * lui-même ? Défaut NON (séparation des tâches, super administrateur compris). Modifiable
     * uniquement avec `parametres.update` ET `ventes.receptionner_retour` ; chaque usage est tracé.
     */
    public const CLE_VENTES_RETOUR_RECEPTION_PAR_DECLARANT = 'ventes_retour_reception_par_declarant';

    /**
     * Acompte des précommandes (ADR 0019, décision D6) — règles configurables par l'organisation,
     * jamais une permission ni un taux imposé : « acompte obligatoire » (oui/non) et taux saisi
     * librement. Obligatoire ⇒ taux strictement positif (1 à 100 %) ; non obligatoire ⇒ aucune somme
     * minimale. Jamais configuré ⇒ création de précommandes BLOQUÉE (révision D6 du 04/10/2026 : pas
     * de comportement par défaut, l'organisation doit choisir). Lus côté serveur à chaque création ;
     * les modifier ne change rien aux précommandes existantes.
     */
    public const CLE_VENTES_PRECOMMANDE_ACOMPTE_OBLIGATOIRE = 'ventes_precommande_acompte_obligatoire';

    public const CLE_VENTES_PRECOMMANDE_ACOMPTE_MIN_PCT = 'ventes_precommande_acompte_min_pct';

    /**
     * Sous déclencheur RECEPTION_EFFECTUEE : gouverne si l'admin doit explicitement cliquer
     * "Approuver la réception" avant que CommissionTriggerService::onTransfertReceptionEffectuee()
     * ne soit invoqué, ou si TransfertLogistiqueService::avancerStatut() l'invoque lui-même dès
     * que le transfert atteint RECEPTION (validation_reception mis à 'accord' automatiquement,
     * validated_by null pour distinguer une auto-approbation d'une décision humaine). Sans effet
     * sous CHARGEMENT_VALIDE : onTransfertReceptionEffectuee() y est déjà un no-op, la commission
     * étant née au départ — cf. COMM-007. N'a jamais été configurable avant le 07/09/2026 :
     * l'approbation admin était systématiquement obligatoire, ce qui reste le défaut (true).
     *
     * Depuis le 07/09/2026, ce paramètre n'est plus que le DÉFAUT organisation : un site peut
     * s'en écarter via sa propre colonne `sites.approbation_reception_logistique_obligatoire`
     * (dérogation explicite, résolue par le SITE DESTINATION du transfert — cf.
     * Site::approbationReceptionObligatoireEffective(),
     * TransfertLogistiqueService::approbationReceptionObligatoire()). Cette méthode
     * (`Parametre::isApprobationReceptionLogistiqueObligatoire()`) reste le SEUL point lu quand
     * aucun site n'a de dérogation configurée pour lui.
     */
    public const CLE_LOGISTIQUE_APPROBATION_RECEPTION_OBLIGATOIRE = 'logistique_approbation_reception_obligatoire';

    public const CLE_LOGISTIQUE_MESURES_EXIGEES = 'logistique_mesures_produits_exigees';

    public const CLE_MAX_PHOTOS_PRODUIT = 'max_photos_produit';

    public const CLE_MAX_OPTIONS_PRODUIT = 'max_options_produit';

    public const CLE_MAX_VALEURS_OPTION = 'max_valeurs_option';

    public const CLE_MAX_VARIANTES_PRODUIT = 'max_variantes_produit';

    // ── Thème global (preset PrimeVue / couleur principale / surface) ──────────
    // Administré via ThemeController, jamais via EditParametreController générique
    // (cf. UpdateParametreController::__invoke() qui refuse explicitement ce groupe) —
    // la validation contre la politique de l'environnement (ThemePolicyService)
    // ne doit avoir qu'un seul point d'entrée.
    public const CLE_THEME_PRESET = 'theme_preset';

    public const CLE_THEME_PRIMARY = 'theme_primary';

    public const CLE_THEME_SURFACE = 'theme_surface';

    protected $fillable = [
        'organization_id',
        'cle',
        'valeur',
        'type',
        'groupe',
        'description',
    ];

    // ── Cache ─────────────────────────────────────────────────────────────────

    private const ABSENT = '__parametre_absent__';

    private static function cacheKey(string $orgId, string $cle): string
    {
        return "parametre_{$orgId}_{$cle}";
    }

    // ── Lecture / écriture ────────────────────────────────────────────────────

    /**
     * Le cache garde la valeur stockée ou le marqueur ABSENT, jamais le défaut :
     * Laravel ne met pas `null` en cache (relancerait la requête à chaque appel),
     * et deux appelants d'une même clé peuvent passer des défauts différents.
     */
    public static function get(string $orgId, string $cle, mixed $default = null): mixed
    {
        $valeur = Cache::remember(self::cacheKey($orgId, $cle), 3600, function () use ($orgId, $cle) {
            $param = static::where('organization_id', $orgId)->where('cle', $cle)->first();

            return $param ? (self::castValue($param->valeur, $param->type) ?? self::ABSENT) : self::ABSENT;
        });

        return $valeur === self::ABSENT ? $default : $valeur;
    }

    public static function set(string $orgId, string $cle, mixed $valeur): void
    {
        static::where('organization_id', $orgId)->where('cle', $cle)->update(['valeur' => (string) $valeur]);
        Cache::forget(self::cacheKey($orgId, $cle));
    }

    public static function castValue(?string $valeur, string $type): mixed
    {
        if ($valeur === null) {
            return null;
        }

        return match ($type) {
            self::TYPE_INTEGER => (int) $valeur,
            self::TYPE_DECIMAL => round((float) $valeur, 2),
            self::TYPE_BOOLEAN => in_array($valeur, ['1', 'true', 'yes'], true),
            self::TYPE_JSON => json_decode($valeur, true),
            default => $valeur,
        };
    }

    public static function clearCache(string $orgId): void
    {
        foreach ([
            self::CLE_SEUIL_STOCK_FAIBLE,
            self::CLE_NOTIFICATIONS_STOCK_ACTIVES,
            self::CLE_PRIX_ROULEAU_DEFAUT,
            self::CLE_PRODUIT_ROULEAU_ID,
            self::CLE_TAUX_PROPRIETAIRE_DEFAUT,
            self::CLE_CASHBACK_SEUIL_ACHAT,
            self::CLE_CASHBACK_MONTANT_GAIN,
            self::CLE_VENTES_AUTORISER_SAISIE_DESSOUS_QTE_MAX,
            self::CLE_VENTES_CONTROLE_IMPAYES_ACTIF,
            self::CLE_VENTES_SEUIL_IMPAYES_MAX,
            self::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_ACTIF,
            self::CLE_DEPENSES_COMMANDES_ENTRE_PLEINS,
            self::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_DEPUIS,
            self::CLE_VENTES_AUTORISER_STOCK_NEGATIF,
            self::CLE_DECLENCHEUR_COMMISSION_VENTE,
            self::CLE_DECLENCHEUR_COMMISSION_LOGISTIQUE,
            self::CLE_VENTES_ANNULATION_EXCEPTIONNELLE_CONFIRMATION,
            self::CLE_VENTES_RETOUR_RECEPTION_PAR_DECLARANT,
            self::CLE_VENTES_PRECOMMANDE_ACOMPTE_OBLIGATOIRE,
            self::CLE_VENTES_PRECOMMANDE_ACOMPTE_MIN_PCT,
            self::CLE_LOGISTIQUE_APPROBATION_RECEPTION_OBLIGATOIRE,
            self::CLE_MAX_PHOTOS_PRODUIT,
            self::CLE_MAX_OPTIONS_PRODUIT,
            self::CLE_MAX_VALEURS_OPTION,
            self::CLE_MAX_VARIANTES_PRODUIT,
            self::CLE_THEME_PRESET,
            self::CLE_THEME_PRIMARY,
            self::CLE_THEME_SURFACE,
        ] as $cle) {
            Cache::forget(self::cacheKey($orgId, $cle));
        }
    }

    // ── Accesseurs nommés ─────────────────────────────────────────────────────

    public static function getSeuilStockFaible(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_SEUIL_STOCK_FAIBLE, 10);
    }

    public static function isNotificationsStockActives(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_NOTIFICATIONS_STOCK_ACTIVES, true);
    }

    public static function getPrixRouleauDefaut(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_PRIX_ROULEAU_DEFAUT, 500);
    }

    public static function getProduitRouleauId(string $orgId): ?string
    {
        $val = self::get($orgId, self::CLE_PRODUIT_ROULEAU_ID, null);

        return $val !== null ? (int) $val : null;
    }

    public static function getTauxProprietaireDefaut(string $orgId): float
    {
        return (float) self::get($orgId, self::CLE_TAUX_PROPRIETAIRE_DEFAUT, 60);
    }

    public static function getCashbackSeuilAchat(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_CASHBACK_SEUIL_ACHAT, 500000);
    }

    public static function getCashbackMontantGain(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_CASHBACK_MONTANT_GAIN, 25000);
    }

    public static function isVentesAutorisationSaisieDessousQteMax(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_VENTES_AUTORISER_SAISIE_DESSOUS_QTE_MAX, true);
    }

    public static function setVentesAutorisationSaisieDessousQteMax(string $orgId, bool $valeur): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_VENTES_AUTORISER_SAISIE_DESSOUS_QTE_MAX],
            [
                'valeur' => $valeur ? '1' : '0',
                'type' => self::TYPE_BOOLEAN,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Autoriser la saisie d\'une quantite inferieure a la capacite du vehicule',
            ],
        );

        Cache::forget(self::cacheKey($orgId, self::CLE_VENTES_AUTORISER_SAISIE_DESSOUS_QTE_MAX));
    }

    /**
     * Défaut ACTIF (décision produit du 18/08/2026, cf. discussion contrôle des impayés) : une
     * organisation qui n'a jamais explicitement configuré ce paramètre veut, par construction,
     * la règle stricte (aucune dette tolérée par défaut, cf. getVentesSeuilImpayesMax() = 0).
     * N'affecte jamais une organisation ayant déjà une ligne `parametres` explicite (set() écrit
     * une ligne réelle, ce fallback n'est lu que si aucune ligne n'existe) — donc aucune
     * réactivation arbitraire d'un contrôle déjà désactivé volontairement.
     */
    public static function isVentesControleImpayesActif(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_VENTES_CONTROLE_IMPAYES_ACTIF, true);
    }

    public static function getVentesSeuilImpayesMax(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_VENTES_SEUIL_IMPAYES_MAX, 0);
    }

    public static function setVentesControleImpayes(string $orgId, bool $actif, int $seuil): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_VENTES_CONTROLE_IMPAYES_ACTIF],
            [
                'valeur' => $actif ? '1' : '0',
                'type' => self::TYPE_BOOLEAN,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Activer le blocage de commande sur seuil d\'impayes',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_VENTES_CONTROLE_IMPAYES_ACTIF));

        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_VENTES_SEUIL_IMPAYES_MAX],
            [
                'valeur' => (string) $seuil,
                'type' => self::TYPE_INTEGER,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Seuil maximum de dette autorise (GNF)',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_VENTES_SEUIL_IMPAYES_MAX));
    }

    /** Défaut actif : une organisation qui n'a jamais réglé ce paramètre a le contrôle à 3 commandes. */
    public static function isDepensesControleFrequenceCarburantActif(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_ACTIF, true);
    }

    public static function getDepensesCommandesEntrePleins(string $orgId): int
    {
        $valeur = (int) self::get($orgId, self::CLE_DEPENSES_COMMANDES_ENTRE_PLEINS, self::COMMANDES_ENTRE_PLEINS_DEFAUT);

        return max(1, min(self::COMMANDES_ENTRE_PLEINS_MAX, $valeur));
    }

    /**
     * Activation réelle du contrôle : écrite à chaque passage de désactivé à actif (et par la migration
     * du 13/12/2026 pour les organisations existantes). Sans ligne, une organisation créée depuis a le
     * contrôle actif par défaut depuis sa création.
     */
    public static function getDepensesControleFrequenceCarburantDepuis(string $orgId): ?Carbon
    {
        if (! self::isDepensesControleFrequenceCarburantActif($orgId)) {
            return null;
        }

        $depuis = self::get($orgId, self::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_DEPUIS);
        if (is_string($depuis) && $depuis !== '') {
            return Carbon::parse($depuis);
        }

        return Organization::whereKey($orgId)->value('created_at');
    }

    public static function setDepensesFrequenceCarburant(string $orgId, bool $actif, int $commandesEntrePleins): void
    {
        $etaitActif = self::isDepensesControleFrequenceCarburantActif($orgId);
        $depuis = self::getDepensesControleFrequenceCarburantDepuis($orgId);

        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_DEPUIS],
            [
                'valeur' => match (true) {
                    ! $actif => null,
                    $etaitActif && $depuis !== null => $depuis->toDateTimeString(),
                    default => now()->toDateTimeString(),
                },
                'type' => self::TYPE_STRING,
                'groupe' => self::GROUPE_DEPENSES,
                'description' => 'Activation du controle du nombre de commandes entre deux pleins',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_DEPUIS));

        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_ACTIF],
            [
                'valeur' => $actif ? '1' : '0',
                'type' => self::TYPE_BOOLEAN,
                'groupe' => self::GROUPE_DEPENSES,
                'description' => 'Controler le nombre de commandes entre deux pleins d\'un vehicule',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_DEPENSES_CONTROLE_FREQUENCE_CARBURANT_ACTIF));

        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_DEPENSES_COMMANDES_ENTRE_PLEINS],
            [
                'valeur' => (string) $commandesEntrePleins,
                'type' => self::TYPE_INTEGER,
                'groupe' => self::GROUPE_DEPENSES,
                'description' => 'Nombre de commandes entre deux pleins d\'un vehicule',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_DEPENSES_COMMANDES_ENTRE_PLEINS));
    }

    /**
     * Défaut NON (false) : une organisation qui n'a jamais explicitement activé cette politique
     * garde le comportement strict — aucune vente n'est acceptée au-delà du stock disponible
     * tant qu'un admin ne l'a pas explicitement décidé (cf. décision produit du 23/08/2026).
     */
    public static function isVentesAutoriseesSansStock(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_VENTES_AUTORISER_STOCK_NEGATIF, false);
    }

    public static function setVentesAutoriserStockNegatif(string $orgId, bool $valeur): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_VENTES_AUTORISER_STOCK_NEGATIF],
            [
                'valeur' => $valeur ? '1' : '0',
                'type' => self::TYPE_BOOLEAN,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Autoriser le PDV et les commandes vente a continuer quand le stock disponible est insuffisant ou nul (le stock peut alors devenir negatif)',
            ],
        );

        Cache::forget(self::cacheKey($orgId, self::CLE_VENTES_AUTORISER_STOCK_NEGATIF));
    }

    // ── Déclencheurs de génération des commissions ──────────────────────────────

    /**
     * Défaut FACTURE_ENCAISSEE (décision produit du 18/08/2026) — n'affecte que les
     * organisations n'ayant jamais explicitement enregistré ce paramètre (cf. set() ci-dessous,
     * qui écrit une ligne réelle en base) : une organisation ayant déjà choisi CHARGEMENT_VALIDE
     * conserve son choix, jamais basculée arbitrairement par ce changement de fallback.
     */
    public static function getDeclencheurCommissionVente(string $orgId): DeclencheurCommissionVente
    {
        $valeur = self::get($orgId, self::CLE_DECLENCHEUR_COMMISSION_VENTE, DeclencheurCommissionVente::FACTURE_ENCAISSEE->value);

        return DeclencheurCommissionVente::tryFrom($valeur) ?? DeclencheurCommissionVente::FACTURE_ENCAISSEE;
    }

    public static function getRepartitionParrainObligatoireDu(string $orgId): ?string
    {
        $valeur = self::get($orgId, self::CLE_REPARTITION_PARRAIN_OBLIGATOIRE_DU);

        return is_string($valeur) && $valeur !== '' ? $valeur : null;
    }

    /** Le garde-fou PARRAIN-022 s'applique-t-il à une opération datée de $date ? */
    public static function repartitionParrainObligatoire(string $orgId, \DateTimeInterface $date): bool
    {
        $debut = self::getRepartitionParrainObligatoireDu($orgId);

        return $debut !== null && $date->format('Y-m-d') >= $debut;
    }

    public static function setRepartitionParrainObligatoireDu(string $orgId, ?string $date): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_REPARTITION_PARRAIN_OBLIGATOIRE_DU],
            [
                'valeur' => $date,
                'type' => self::TYPE_STRING,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Date à partir de laquelle une vente est refusée tant que la part du parrain n\'est pas répartie',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_REPARTITION_PARRAIN_OBLIGATOIRE_DU));
    }

    public static function setDeclencheurCommissionVente(string $orgId, DeclencheurCommissionVente $declencheur): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_DECLENCHEUR_COMMISSION_VENTE],
            [
                'valeur' => $declencheur->value,
                'type' => self::TYPE_STRING,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Événement métier déclenchant la naissance de la commission de vente',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_DECLENCHEUR_COMMISSION_VENTE));
    }

    /**
     * Défaut RECEPTION_EFFECTUEE : comportement historique de
     * CommissionLogistiqueService::genererAutomatique(), déclenché uniquement par
     * la validation admin de la réception (ValidationAdminController::handleAccord).
     * Volontairement différent du défaut vente — cf. CommissionTriggerService.
     */
    public static function getDeclencheurCommissionLogistique(string $orgId): DeclencheurCommissionLogistique
    {
        $valeur = self::get($orgId, self::CLE_DECLENCHEUR_COMMISSION_LOGISTIQUE, DeclencheurCommissionLogistique::RECEPTION_EFFECTUEE->value);

        return DeclencheurCommissionLogistique::tryFrom($valeur) ?? DeclencheurCommissionLogistique::RECEPTION_EFFECTUEE;
    }

    public static function getModeConfirmationAnnulationExceptionnelle(string $orgId): ModeConfirmationAnnulationExceptionnelle
    {
        $valeur = self::get($orgId, self::CLE_VENTES_ANNULATION_EXCEPTIONNELLE_CONFIRMATION, ModeConfirmationAnnulationExceptionnelle::EMAIL_CODE->value);

        return ModeConfirmationAnnulationExceptionnelle::tryFrom((string) $valeur) ?? ModeConfirmationAnnulationExceptionnelle::EMAIL_CODE;
    }

    public static function setModeConfirmationAnnulationExceptionnelle(string $orgId, ModeConfirmationAnnulationExceptionnelle $mode): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_VENTES_ANNULATION_EXCEPTIONNELLE_CONFIRMATION],
            [
                'valeur' => $mode->value,
                'type' => self::TYPE_STRING,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Niveau de confirmation des annulations exceptionnelles (code e-mail ou confirmation simple)',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_VENTES_ANNULATION_EXCEPTIONNELLE_CONFIRMATION));
    }

    public static function isVentesRetourReceptionParDeclarantAutorisee(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_VENTES_RETOUR_RECEPTION_PAR_DECLARANT, false);
    }

    public static function setVentesRetourReceptionParDeclarant(string $orgId, bool $valeur): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_VENTES_RETOUR_RECEPTION_PAR_DECLARANT],
            [
                'valeur' => $valeur ? '1' : '0',
                'type' => self::TYPE_BOOLEAN,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Autoriser le déclarant d\'un retour de livraison à le réceptionner',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_VENTES_RETOUR_RECEPTION_PAR_DECLARANT));
    }

    /**
     * L'organisation a-t-elle explicitement choisi si l'acompte est obligatoire ? Sans ce choix, aucune
     * précommande ne peut être créée (cf. CommandeVenteFormBuilder::redirectSiPrecommandeBloquee()).
     */
    public static function isPrecommandeConfiguree(string $orgId): bool
    {
        return self::get($orgId, self::CLE_VENTES_PRECOMMANDE_ACOMPTE_OBLIGATOIRE) !== null;
    }

    public static function isPrecommandeAcompteObligatoire(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_VENTES_PRECOMMANDE_ACOMPTE_OBLIGATOIRE, false);
    }

    public static function getPrecommandeAcompteMinPct(string $orgId): int
    {
        return max(0, min(100, (int) self::get($orgId, self::CLE_VENTES_PRECOMMANDE_ACOMPTE_MIN_PCT, 0)));
    }

    /** Validation métier (obligatoire ⇒ 1 à 100 %) faite par l'appelant, cf. UpdateVenteParametrageController. */
    public static function setPrecommandeAcompte(string $orgId, bool $obligatoire, int $minPct): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_VENTES_PRECOMMANDE_ACOMPTE_OBLIGATOIRE],
            [
                'valeur' => $obligatoire ? '1' : '0',
                'type' => self::TYPE_BOOLEAN,
                'groupe' => self::GROUPE_VENTES,
                'description' => "Exiger un acompte à la création d'une précommande",
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_VENTES_PRECOMMANDE_ACOMPTE_OBLIGATOIRE));

        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_VENTES_PRECOMMANDE_ACOMPTE_MIN_PCT],
            [
                'valeur' => (string) max(0, min(100, $minPct)),
                'type' => self::TYPE_INTEGER,
                'groupe' => self::GROUPE_VENTES,
                'description' => "Taux d'acompte d'une précommande (% du total), exigé quand l'acompte est obligatoire",
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_VENTES_PRECOMMANDE_ACOMPTE_MIN_PCT));
    }

    /**
     * Montant minimum de l'acompte d'une précommande de ce total : 0 si l'acompte n'est pas
     * obligatoire, sinon le taux configuré, arrondi au franc supérieur.
     */
    public static function precommandeAcompteMinimum(string $orgId, float $total): float
    {
        if (! self::isPrecommandeAcompteObligatoire($orgId)) {
            return 0.0;
        }

        return (float) ceil(round($total * self::getPrecommandeAcompteMinPct($orgId) / 100, 2));
    }

    public static function setDeclencheurCommissionLogistique(string $orgId, DeclencheurCommissionLogistique $declencheur): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_DECLENCHEUR_COMMISSION_LOGISTIQUE],
            [
                'valeur' => $declencheur->value,
                'type' => self::TYPE_STRING,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Événement métier déclenchant la génération de la commission logistique',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_DECLENCHEUR_COMMISSION_LOGISTIQUE));
    }

    /**
     * Défaut OUI (true) : comportement historique — l'approbation admin de la réception reste
     * toujours obligatoire pour une organisation n'ayant jamais explicitement configuré ce
     * paramètre (cf. set() ci-dessous, qui écrit une ligne réelle en base).
     */
    public static function isApprobationReceptionLogistiqueObligatoire(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_LOGISTIQUE_APPROBATION_RECEPTION_OBLIGATOIRE, true);
    }

    public static function setApprobationReceptionLogistiqueObligatoire(string $orgId, bool $valeur): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_LOGISTIQUE_APPROBATION_RECEPTION_OBLIGATOIRE],
            [
                'valeur' => $valeur ? '1' : '0',
                'type' => self::TYPE_BOOLEAN,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Exiger une approbation admin de la réception avant de générer la commission logistique (sous déclencheur RECEPTION_EFFECTUEE)',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_LOGISTIQUE_APPROBATION_RECEPTION_OBLIGATOIRE));
    }

    /**
     * Poids et volume des produits exigés au départ d'un transfert de la flotte (ADR 0084, TRL-016).
     * Désactivé par défaut : une mesure manquante laisse partir le transfert en « Contrôle incomplet ».
     */
    public static function isMesuresTransfertExigees(string $orgId): bool
    {
        return (bool) self::get($orgId, self::CLE_LOGISTIQUE_MESURES_EXIGEES, false);
    }

    public static function setMesuresTransfertExigees(string $orgId, bool $valeur): void
    {
        static::updateOrCreate(
            ['organization_id' => $orgId, 'cle' => self::CLE_LOGISTIQUE_MESURES_EXIGEES],
            [
                'valeur' => $valeur ? '1' : '0',
                'type' => self::TYPE_BOOLEAN,
                'groupe' => self::GROUPE_VENTES,
                'description' => 'Exiger le poids et le volume des produits au départ d\'un transfert de la flotte, quand le véhicule a une charge ou un volume utile',
            ],
        );
        Cache::forget(self::cacheKey($orgId, self::CLE_LOGISTIQUE_MESURES_EXIGEES));
    }

    public static function getMaxPhotosProduit(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_MAX_PHOTOS_PRODUIT, 6);
    }

    public static function getMaxOptionsProduit(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_MAX_OPTIONS_PRODUIT, 3);
    }

    public static function getMaxValeursOption(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_MAX_VALEURS_OPTION, 20);
    }

    public static function getMaxVariantesProduit(string $orgId): int
    {
        return (int) self::get($orgId, self::CLE_MAX_VARIANTES_PRODUIT, 100);
    }

    /**
     * Enregistre les 4 limites catalogue en une fois (formulaire "Configuration du catalogue").
     * Bornes système (MAX_*_SYSTEME) non contournables — à valider en amont côté FormRequest,
     * ici en dernier filet de sécurité.
     */
    public static function setLimitesCatalogue(string $orgId, int $maxPhotos, int $maxOptions, int $maxValeurs, int $maxVariantes): void
    {
        $entrees = [
            self::CLE_MAX_PHOTOS_PRODUIT => [min($maxPhotos, self::MAX_PHOTOS_PRODUIT_SYSTEME), 'Nombre maximum de photos par produit'],
            self::CLE_MAX_OPTIONS_PRODUIT => [min($maxOptions, self::MAX_OPTIONS_PRODUIT_SYSTEME), "Nombre maximum d'options par produit"],
            self::CLE_MAX_VALEURS_OPTION => [min($maxValeurs, self::MAX_VALEURS_OPTION_SYSTEME), 'Nombre maximum de valeurs par option'],
            self::CLE_MAX_VARIANTES_PRODUIT => [min($maxVariantes, self::MAX_VARIANTES_PRODUIT_SYSTEME), 'Nombre maximum de variantes générées par produit'],
        ];

        foreach ($entrees as $cle => [$valeur, $description]) {
            static::updateOrCreate(
                ['organization_id' => $orgId, 'cle' => $cle],
                [
                    'valeur' => (string) max(1, $valeur),
                    'type' => self::TYPE_INTEGER,
                    'groupe' => self::GROUPE_CATALOGUE,
                    'description' => $description,
                ],
            );
            Cache::forget(self::cacheKey($orgId, $cle));
        }
    }

    // ── Thème global ──────────────────────────────────────────────────────────

    public static function getThemePreset(string $orgId): ?string
    {
        return self::get($orgId, self::CLE_THEME_PRESET);
    }

    public static function getThemePrimary(string $orgId): ?string
    {
        return self::get($orgId, self::CLE_THEME_PRIMARY);
    }

    public static function getThemeSurface(string $orgId): ?string
    {
        return self::get($orgId, self::CLE_THEME_SURFACE);
    }

    /**
     * Enregistre les 3 axes du thème global en une fois. Ne valide PAS contre
     * la politique de l'environnement — c'est la responsabilité de l'appelant
     * (ThemeController, via UpdateThemeRequest) : ce modèle reste un mécanisme
     * de persistance générique, pas le porteur de la règle métier.
     */
    public static function setTheme(string $orgId, string $preset, string $primary, string $surface): void
    {
        $entrees = [
            self::CLE_THEME_PRESET => [$preset, 'Preset PrimeVue du thème global'],
            self::CLE_THEME_PRIMARY => [$primary, 'Couleur principale du thème global'],
            self::CLE_THEME_SURFACE => [$surface, 'Couleur de surface du thème global'],
        ];

        foreach ($entrees as $cle => [$valeur, $description]) {
            static::updateOrCreate(
                ['organization_id' => $orgId, 'cle' => $cle],
                [
                    'valeur' => $valeur,
                    'type' => self::TYPE_STRING,
                    'groupe' => self::GROUPE_THEME,
                    'description' => $description,
                ],
            );
            Cache::forget(self::cacheKey($orgId, $cle));
        }
    }

    // ── Relations ─────────────────────────────────────────────────────────────

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
