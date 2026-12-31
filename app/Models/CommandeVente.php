<?php

namespace App\Models;

use App\Enums\ClientType;
use App\Enums\CommissionGenerationStatut;
use App\Enums\ModeRemiseGrossiste;
use App\Enums\ModeTarification;
use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Services\CommandeVenteActiviteService;
use App\Services\ReferenceNumeroService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class CommandeVente extends Model
{
    use HasFactory, HasUlids, SoftDeletes;

    public const STATUT_AFFICHAGE_COMMISSIONS_A_VERSER = 'commissions_a_verser';

    /** Précommande remise au client par retrait (ADR 0019) : un affichage, jamais un statut stocké. */
    public const STATUT_AFFICHAGE_RETIREE = 'retiree';

    public const LIBELLE_RETIREE = 'Retirée';

    /** Statuts d'une précommande dont la marchandise n'est pas encore remise (ADR 0019). */
    public const STATUTS_PRECOMMANDE_AVANT_REMISE = [
        StatutCommandeVente::RESERVEE,
        StatutCommandeVente::A_PREPARER,
        StatutCommandeVente::PREPAREE,
        StatutCommandeVente::A_CHARGER,
        StatutCommandeVente::CHARGEMENT_EN_COURS,
    ];

    protected $table = 'commandes_ventes';

    protected $fillable = [
        'organization_id',
        'site_id',
        'vehicule_id',
        'equipe_livraison_id',
        'client_id',
        'client_vehicule_id',
        'reference',
        'total_commande',
        'mode_tarification_snapshot',
        'commission_eligible_snapshot',
        'nature_operation',
        'nature_client',
        'mode_remise_grossiste',
        'statut',
        'motif_annulation',
        'annulee_at',
        'annulee_par',
        'a_charger_at',
        'chargement_demarre_at',
        'chargement_valide_at',
        'livree_at',
        'reception_validee_at',
        'validated_at',
        'closed_at',
        'est_precommande',
        'date_remise_prevue',
        'preparation_lancee_at',
        'preparee_at',
        'remise_at',
        'created_by',
        'updated_by',
        'numero',
    ];

    protected $appends = ['statut_label'];

    protected function casts(): array
    {
        return [
            'total_commande' => 'decimal:2',
            'mode_tarification_snapshot' => ModeTarification::class,
            'commission_eligible_snapshot' => 'boolean',
            'nature_operation' => NatureOperation::class,
            'nature_client' => ClientType::class,
            'mode_remise_grossiste' => ModeRemiseGrossiste::class,
            'statut' => StatutCommandeVente::class,
            'annulee_at' => 'datetime',
            'a_charger_at' => 'datetime',
            'chargement_demarre_at' => 'datetime',
            'chargement_valide_at' => 'datetime',
            'livree_at' => 'datetime',
            'reception_validee_at' => 'datetime',
            'validated_at' => 'datetime',
            'closed_at' => 'datetime',
            'est_precommande' => 'boolean',
            'date_remise_prevue' => 'date:Y-m-d',
            'preparation_lancee_at' => 'datetime',
            'preparee_at' => 'datetime',
            'remise_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CommandeVente $c) {
            if (empty($c->reference)) {
                // Repli sur VENTE_STANDARD (même valeur que le défaut colonne) si nature_operation
                // n'a pas été renseigné avant la création — jamais un null pointer ici : les deux
                // points d'entrée réels (Ventes\StoreCommandeVenteController, PdvCheckoutService::
                // checkout()) le renseignent toujours explicitement, ce repli ne sert qu'aux
                // créations directes (tests, scripts) qui s'en remettent au défaut colonne.
                $prefixe = ($c->nature_operation ?? NatureOperation::VENTE_STANDARD)->prefixeReference();
                [$c->reference, $c->numero] = app(ReferenceNumeroService::class)->generer($c->organization_id, $prefixe);
            }
            if (empty($c->statut)) {
                $c->statut = StatutCommandeVente::BROUILLON;
            }
            // D12 (ADR 0060, lot 7c) : la nature du client est figée sur la commande à sa création,
            // quel que soit le point d'entrée (back-office, PDV, précommande, scripts).
            if ($c->nature_client === null && $c->client_id !== null) {
                $c->nature_client = self::natureActuelle($c->client_id);
            }
            if (Auth::check()) {
                $c->created_by = Auth::id();
                $c->updated_by = Auth::id();
            }
        });

        static::updating(function (CommandeVente $c) {
            if (Auth::check()) {
                $c->updated_by = Auth::id();
            }
            // Client remplacé sur la commande : la nature suit le nouveau client. Un changement de
            // nature du MÊME client ne touche jamais une commande existante (D14).
            if ($c->isDirty('client_id')) {
                $c->nature_client = $c->client_id !== null ? self::natureActuelle($c->client_id) : null;
            }
        });
    }

    // ── Relations ─────────────────────────────────────────────────────────────

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function vehicule(): BelongsTo
    {
        return $this->belongsTo(Vehicule::class);
    }

    /**
     * Équipe du véhicule figée au chargement (COMM-023), même supprimée depuis : c'est elle qui
     * reçoit la commission Livreurs. Null pour une commande antérieure à la règle ou sans
     * équipe au chargement.
     */
    public function equipeLivraison(): BelongsTo
    {
        return $this->belongsTo(EquipeLivraison::class, 'equipe_livraison_id')->withTrashed();
    }

    /**
     * Équipe qui reçoit la commission Livreurs : celle figée au chargement si elle appartient
     * bien au véhicule de la commande, sinon l'équipe actuelle du véhicule.
     */
    public function equipeLivraisonPourCommission(): ?EquipeLivraison
    {
        $figee = $this->equipeLivraison;
        if ($figee && $figee->vehicule_id === $this->vehicule_id) {
            return $figee;
        }

        return $this->vehicule?->equipe;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Nature du client pour cette commande (D12, D13) : celle enregistrée à la création ; pour une
     * commande antérieure au lot 7c (colonne vide), repli sur la nature actuelle du client —
     * exactement le comportement d'avant. Lue par les commissions, listes et exports.
     */
    public function natureClient(): ?ClientType
    {
        return $this->nature_client ?? $this->client?->type;
    }

    /**
     * Nature actuelle d'un client, lue brute : une valeur inconnue (donnée ancienne hors des quatre
     * natures) n'est pas enregistrée, la commande garde alors le repli sur la fiche client (D13).
     */
    private static function natureActuelle(string $clientId): ?ClientType
    {
        return ClientType::tryFrom((string) Client::whereKey($clientId)->toBase()->value('type'));
    }

    public function clientVehicule(): BelongsTo
    {
        return $this->belongsTo(ClientVehicle::class, 'client_vehicule_id');
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(CommandeVenteLigne::class);
    }

    public function facture(): HasOne
    {
        return $this->hasOne(FactureVente::class);
    }

    public function commissions(): MorphMany
    {
        return $this->morphMany(CommissionEnveloppe::class, 'source');
    }

    public function retours(): HasMany
    {
        return $this->hasMany(CommandeVenteRetour::class)->latest();
    }

    public function activites(): HasMany
    {
        // ULID en second critère : deux étapes de la même seconde (livraison puis clôture) restent
        // dans leur ordre réel.
        return $this->hasMany(CommandeVenteActivite::class)->latest()->orderByDesc('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function annuleePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annulee_par');
    }

    // ── Accessors ─────────────────────────────────────────────────────────────

    public function getStatutLabelAttribute(): string
    {
        return $this->statut instanceof StatutCommandeVente ? $this->statut->label() : '';
    }

    /**
     * Statut tel qu'affiché à l'écran (fiche, liste, export web) ; `statut` reste la valeur brute
     * du workflow et `statut_label` (API, mobile) n'est pas modifié.
     *
     * FACTURATION ne veut dire « À encaisser » que tant que la facture n'est pas soldée : une fois
     * PAYEE, la commande n'attend plus que le versement des commissions avant l'auto-clôture
     * (cf. cloturerSiComplete()). Afficher « À encaisser » à côté d'une facture « Payée » serait
     * contradictoire.
     *
     * @return array{value: string|null, label: string}
     */
    public function statutAffichage(): array
    {
        // Le statut opérationnel d'une précommande retirée prime : « À encaisser » ou « Commissions à
        // verser » relèvent de la facture, affichée à part.
        if ($this->estPrecommandeRetiree()) {
            return ['value' => self::STATUT_AFFICHAGE_RETIREE, 'label' => self::LIBELLE_RETIREE];
        }

        if ($this->isFacturation() && $this->facture?->isPayee()) {
            return [
                'value' => self::STATUT_AFFICHAGE_COMMISSIONS_A_VERSER,
                'label' => 'Commissions à verser',
            ];
        }

        return ['value' => $this->statut?->value, 'label' => $this->statut_label];
    }

    /**
     * Total des unités de la commande (somme des CommandeVenteLigne::quantite_effective). Charger
     * `lignes` en amont pour les listes : sans cela, chaque commande déclenche sa propre requête.
     */
    public function getQuantiteTotaleAttribute(): int
    {
        return (int) $this->lignes->sum(fn (CommandeVenteLigne $l) => $l->quantite_effective);
    }

    // ── Méthodes d'état ───────────────────────────────────────────────────────

    public function isBrouillon(): bool
    {
        return $this->statut === StatutCommandeVente::BROUILLON;
    }

    /** Source de vérité unique pour « cette commande peut être modifiée » — cf. StatutCommandeVente::isEditable() */
    public function isEditable(): bool
    {
        return $this->statut->isEditable();
    }

    public function isACharger(): bool
    {
        return $this->statut === StatutCommandeVente::A_CHARGER;
    }

    public function isChargementEnCours(): bool
    {
        return $this->statut === StatutCommandeVente::CHARGEMENT_EN_COURS;
    }

    public function isLivraisonEnCours(): bool
    {
        return $this->statut === StatutCommandeVente::LIVRAISON_EN_COURS;
    }

    public function isLivree(): bool
    {
        return $this->statut === StatutCommandeVente::LIVREE;
    }

    public function isFacturation(): bool
    {
        return $this->statut === StatutCommandeVente::FACTURATION;
    }

    public function isCloturee(): bool
    {
        return $this->statut === StatutCommandeVente::CLOTUREE;
    }

    /**
     * Source de vérité unique de « cette commande a besoin d'une validation de réception
     * explicite avant de passer en LIVREE » — jusqu'au 06/09/2026 réservé à distribution_client
     * (cf. docs/commissions.md COMM-004) ; étendu ce jour-là à Grossiste + Livraison (cf.
     * docs/grossiste.md, chantier « Réception Grossiste ») : une livraison Grossiste doit elle
     * aussi être réceptionnée par le client avant clôture, la facture au Grossiste restant
     * indépendante de la réception (montant recalculé sur le réceptionné, jamais au-delà). Une
     * vente standard sans véhicule (Enlèvement, Externe/Revendeur…) n'a jamais de véhicule à
     * réceptionner et reste donc toujours false.
     */
    public function requiertReceptionExplicite(): bool
    {
        return $this->nature_operation === NatureOperation::DISTRIBUTION_CLIENT
            || $this->mode_remise_grossiste === ModeRemiseGrossiste::LIVRAISON;
    }

    public function isReservee(): bool
    {
        return $this->statut === StatutCommandeVente::RESERVEE;
    }

    /**
     * Précommande dont la date prévue est dépassée sans que la marchandise ait été remise (ADR 0019) :
     * un indicateur dérivé, jamais un statut ni une expiration — la réservation reste active.
     */
    public function isEnRetard(): bool
    {
        return $this->estPrecommandeAvantRemise()
            && $this->date_remise_prevue !== null
            && $this->date_remise_prevue->lt(today());
    }

    /**
     * Précommande en retrait dont la marchandise est remise (retrait validé) mais pas encore
     * clôturée : statut `facturation`, affiché « Retirée » (spec § 6).
     */
    public function estPrecommandeRetiree(): bool
    {
        return $this->est_precommande
            && $this->remise_at !== null
            && $this->vehicule_id === null
            && $this->statut === StatutCommandeVente::FACTURATION;
    }

    /**
     * Précommande dont la marchandise n'est pas encore remise (ADR 0019) : ses encaissements sont des
     * acomptes (avance client 419100), sa facture reste « Créée ». La remise (retrait validé ou
     * chargement validé) renseigne `remise_at`.
     */
    public function estPrecommandeAvantRemise(): bool
    {
        return $this->est_precommande
            && $this->remise_at === null
            && in_array($this->statut, self::STATUTS_PRECOMMANDE_AVANT_REMISE, true);
    }

    /** Pendant SQL de isEnRetard(), pour filtrer une liste. */
    public function scopeEnRetard(Builder $query): Builder
    {
        return $query->where('est_precommande', true)
            ->whereNull('remise_at')
            ->whereIn('statut', array_map(fn (StatutCommandeVente $s) => $s->value, self::STATUTS_PRECOMMANDE_AVANT_REMISE))
            ->whereNotNull('date_remise_prevue')
            ->whereDate('date_remise_prevue', '<', today());
    }

    public function isAnnulee(): bool
    {
        return $this->statut === StatutCommandeVente::ANNULEE;
    }

    public function isRetournee(): bool
    {
        return $this->statut === StatutCommandeVente::RETOURNEE;
    }

    /**
     * Annulée exceptionnellement pour erreur de saisie (cf. AnnulationExceptionnelleService).
     * Volontairement distinct d'isAnnulee() : une telle commande n'est jamais supprimable
     * (DestroyCommandeVenteController), sa trace doit rester consultable.
     */
    public function isAnnuleeErreurSaisie(): bool
    {
        return $this->statut === StatutCommandeVente::ANNULEE_ERREUR_SAISIE;
    }

    /** Régularisations après encaissement (ADR 0043), la plus récente d'abord. */
    public function regularisations(): HasMany
    {
        return $this->hasMany(RegularisationVente::class, 'commande_vente_id')->latest('confirmee_at');
    }

    public function annulationExceptionnelle(): HasOne
    {
        return $this->hasOne(AnnulationExceptionnelle::class, 'commande_vente_id');
    }

    /**
     * Source de vérité unique de « un retour de livraison peut être enregistré maintenant » (cf.
     * CommandeVenteRetourService) : renvoie la raison du refus, ou null si le retour est possible.
     * Il l'est tant que la marchandise est en livraison ET que rien n'a été encaissé hors acompte —
     * le premier encaissement d'une vente standard fait passer la commande en LIVREE (cf.
     * CommandeVenteService::passerEnLivree()), mais le montant encaissé est aussi contrôlé
     * directement, un encaissement pouvant être créé sans passer par ce chemin (import, API). Les
     * acomptes d'une précommande, versés avant la livraison, ne la confirment pas (ADR 0019, C4) :
     * l'excédent éventuel devient un trop-perçu à rembourser.
     * Réservé aux ventes sans réception explicite : une commande à réception explicite (distribution,
     * Grossiste livré) constate déjà ce que le client a accepté via l'écart de réception (cf.
     * CommandeVenteService::validerReception()), avec ses propres règles de stock et de commission.
     */
    public function raisonRetourImpossible(): ?string
    {
        if (! $this->isLivraisonEnCours()) {
            return 'Un retour ne peut être enregistré que pendant la livraison, avant tout encaissement.';
        }

        if ($this->requiertReceptionExplicite()) {
            return 'Cette commande constate ce que le client a accepté à la validation de réception : utilisez l\'écart de réception, pas un retour.';
        }

        $this->loadMissing('lignes', 'facture');

        if ($this->facture && ($this->facture->isAnnulee() || $this->facture->montantEncaisseHorsAcomptes() > 0)) {
            return 'Un retour n\'est plus possible : la facture est annulée ou a déjà reçu un encaissement.';
        }

        if ($this->lignes->every(fn (CommandeVenteLigne $l) => $l->quantite_retournable <= 0)) {
            return 'Toute la marchandise chargée a déjà été retournée.';
        }

        return null;
    }

    public function isRetournable(): bool
    {
        return $this->raisonRetourImpossible() === null;
    }

    public function isEncaissable(): bool
    {
        return in_array($this->statut, [
            StatutCommandeVente::LIVRAISON_EN_COURS,
            StatutCommandeVente::LIVREE,
            StatutCommandeVente::FACTURATION,
            StatutCommandeVente::CLOTUREE,
        ], true);
    }

    public function getMontantLabel(): string
    {
        return number_format((float) $this->total_commande, 0, ',', ' ').' GNF';
    }

    // ── Auto-clôture sur paiement complet ─────────────────────────────────────

    /**
     * Clôture automatiquement la commande si :
     *  - statut LIVREE (workflow logistique) ou FACTURATION (vente directe)
     *  - la facture est entièrement payée
     *  - les commissions dues sont soit inexistantes de façon légitime
     *    (véhicule non éligible), soit générées avec succès ET versées
     *  - aucun retour de livraison n'attend sa réception à l'agence (ADR 0082)
     *
     * Ne clôture JAMAIS silencieusement une commande éligible dont la
     * génération de commission a échoué ou n'a pas encore été tentée — cf.
     * incident CMD-230826-004 : une collection de commissions vide suite à un
     * échec de génération était auparavant traitée comme "tout payé" par
     * vacuité logique (Collection::every() sur une collection vide renvoie
     * toujours true).
     */
    public function cloturerSiComplete(): bool
    {
        if (! $this->isLivree() && ! $this->isFacturation()) {
            return false;
        }

        // Retour de livraison déclaré mais pas encore réceptionné à l'agence (ADR 0082, RETREC-023).
        // Le suivi commercial du retour, lui, ne bloque jamais la clôture.
        if ($this->retours()->where('statut_reception', CommandeVenteRetour::RECEPTION_EN_ATTENTE)->exists()) {
            return false;
        }

        $facture = $this->load('facture')->facture;
        // Trop-perçu d'une précommande (ADR 0019) : la commande ne se clôture qu'une fois le client
        // remboursé de ce qu'il a versé en trop.
        if (! $facture?->isPayee() || $facture->tropPercu() > 0 || ! $this->commissionsPretesPourCloture()) {
            return false;
        }

        $this->statut = StatutCommandeVente::CLOTUREE;
        $this->closed_at = now();

        if (! $this->saveQuietly()) {
            return false;
        }

        // Clôture automatique : attribuée à l'utilisateur dont l'action l'a déclenchée, « Système »
        // hors requête authentifiée.
        CommandeVenteActiviteService::log($this, 'cloturee');

        return true;
    }

    private function commissionsPretesPourCloture(): bool
    {
        // Grossiste + Enlèvement (pas de véhicule) reste commission_eligible_snapshot=false —
        // cette valeur ne reflète que l'éligibilité véhicule (propriétaire/équipe), jamais celle
        // du consultant/site qui en sont indépendants (cf. CommissionEnveloppeGenerator). Ne
        // conclure "rien n'est dû" que si AUCUNE enveloppe n'a effectivement été générée, sinon
        // une commission consultant légitime pourrait être clôturée sans avoir été vérifiée/payée.
        if (! $this->commission_eligible_snapshot && ! $this->commissions()->exists()) {
            return true;
        }

        $processusId = CommissionProcessus::where('organization_id', $this->organization_id)
            ->where('code', CommissionProcessus::CODE_VENTE)
            ->value('id');

        $statutGeneration = $processusId
            ? CommissionGenerationAttempt::statutCourant(self::class, $this->id, $processusId)
            : null;

        // ERREUR (à régulariser) ou aucune tentative alors que la commande est éligible
        // et a déjà atteint son déclencheur (facture payée / chargement validé, déjà
        // garanti par les gardes ci-dessus) : jamais de clôture silencieuse, on attend
        // une tentative réussie.
        if ($statutGeneration !== CommissionGenerationStatut::SUCCES) {
            return false;
        }

        return $this->commissions()->get()->every(fn (CommissionEnveloppe $c) => $c->isPaye());
    }
}
