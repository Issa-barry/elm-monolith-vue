<?php

namespace App\Models;

use App\Enums\ModeTransportTransfert;
use App\Enums\StatutTransfert;
use App\Services\ReferenceNumeroService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class TransfertLogistique extends Model
{
    use HasUlids, SoftDeletes;

    protected $table = 'transferts_logistiques';

    /** Décision produit du 31/08/2026 : remplace l'ancien format TR-NNNNN-XXX. */
    private const REFERENCE_PREFIX = 'TRF';

    private const CODE_CHARSET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected $fillable = [
        'organization_id',
        'reference',
        'code_confirmation',
        'site_source_id',
        'site_destination_id',
        'vehicule_id',
        'equipe_livraison_id',
        'mode_transport',
        'transporteur_nom',
        'transporteur_telephone',
        'transport_reference',
        // Poids et volume connus au départ, figés avec le résultat du contrôle (ADR 0084, TRL-017).
        'poids_depart_kg',
        'volume_depart_m3',
        'controle_charge',
        'statut',
        'date_depart_prevue',
        'date_depart_reelle',
        'date_arrivee_prevue',
        'date_arrivee_reelle',
        'premiere_reception_at',
        'notes',
        'created_by',
        'validation_reception',
        'validated_by',
        'validated_at',
        'validation_motif',
        'equipe_figee_at',
        'cloture_automatique',
        'numero',
    ];

    protected $appends = ['statut_label'];

    protected function casts(): array
    {
        return [
            'statut' => StatutTransfert::class,
            'mode_transport' => ModeTransportTransfert::class,
            'poids_depart_kg' => 'float',
            'volume_depart_m3' => 'float',
            'controle_charge' => 'array',
            'date_depart_prevue' => 'date',
            'date_depart_reelle' => 'date',
            'date_arrivee_prevue' => 'date',
            'date_arrivee_reelle' => 'date',
            'premiere_reception_at' => 'datetime',
            'validated_at' => 'datetime',
            'equipe_figee_at' => 'datetime',
            'cloture_automatique' => 'boolean',
        ];
    }

    private static function generateConfirmationCode(): string
    {
        $charset = self::CODE_CHARSET;
        $len = strlen($charset);

        return $charset[random_int(0, $len - 1)]
            .$charset[random_int(0, $len - 1)]
            .$charset[random_int(0, $len - 1)];
    }

    protected static function booted(): void
    {
        // Un véhicule affecté sans mode précisé (application pas encore à jour) : mode flotte.
        static::saving(function (TransfertLogistique $t) {
            if ($t->mode_transport === null && $t->vehicule_id !== null) {
                $t->mode_transport = ModeTransportTransfert::FLOTTE;
            }
        });

        static::creating(function (TransfertLogistique $t) {
            if (empty($t->reference)) {
                // Remplace l'ancien MAX(numero)+1 non verrouillé (course possible entre deux
                // workers) par une séquence journalière verrouillée, scopée par organisation —
                // même générateur que CommandeVente (VTE-/DST-), cf. ReferenceNumeroService.
                // code_confirmation reste un code de confirmation distinct (affiché au chauffeur),
                // il n'entre plus dans la référence elle-même.
                [$t->reference, $t->numero] = app(ReferenceNumeroService::class)->generer($t->organization_id, self::REFERENCE_PREFIX);
                $t->code_confirmation = self::generateConfirmationCode();
            }
            if (empty($t->statut)) {
                $t->statut = StatutTransfert::BROUILLON;
            }
            if (Auth::check()) {
                $t->created_by = Auth::id();
            }
        });
    }

    // ── Relations ─────────────────────────────────────────────────────────────

    /**
     * Périmètre de consultation : toute l'organisation pour qui voit toutes les agences, sinon les
     * transferts partis de ses agences ou arrivant à l'une d'elles (vues Transferts et Réceptions du web).
     */
    public function scopeDansAgencesDe(Builder $query, User $user): Builder
    {
        if ($user->voitToutesLesAgences()) {
            return $query;
        }

        $siteIds = $user->sites()->pluck('sites.id');

        return $query->where(fn (Builder $q) => $q
            ->whereIn('site_source_id', $siteIds)
            ->orWhereIn('site_destination_id', $siteIds));
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function siteSource(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_source_id');
    }

    public function siteDestination(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_destination_id');
    }

    /**
     * Alias de siteSource() — jamais destination (même convention que
     * CommissionOperationContext::contexteDepuisTransfertLogistique(), "le site cible toujours
     * le site SOURCE du transfert"). Existe uniquement pour que les écrans de reporting
     * Comptabilité (CommissionVenteController/CommissionSiteController/CommissionProprietaireController),
     * qui eager-chargent `enveloppe.source.site` sur la relation polymorphe CommissionEnveloppe::source
     * (CommandeVente OU TransfertLogistique), ne lèvent plus RelationNotFoundException dès qu'un
     * TransfertLogistique apparaît dans le résultat (régression découverte le 02/09/2026 : jamais
     * déclenchée avant faute de commission Livreur générique visible sur un transfert réel).
     * CommandeVente::site() reste la relation "normale", inchangée.
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_source_id');
    }

    public function vehicule(): BelongsTo
    {
        return $this->belongsTo(Vehicule::class);
    }

    public function equipeLivraison(): BelongsTo
    {
        return $this->belongsTo(EquipeLivraison::class);
    }

    /**
     * Équipe qui reçoit la commission Livreurs (ADR 0084, TRL-010, même principe que COMM-023) : celle
     * figée au départ, même supprimée ou passée à un autre véhicule depuis. Sans équipe figée (parti
     * avant cette règle, ou véhicule sans équipe au départ), l'équipe actuelle du véhicule.
     */
    public function equipeLivraisonPourCommission(): ?EquipeLivraison
    {
        if ($this->equipe_figee_at !== null && $this->equipe_livraison_id !== null) {
            $figee = EquipeLivraison::withTrashed()->find($this->equipe_livraison_id);
            if ($figee !== null) {
                return $figee;
            }
        }

        return $this->vehicule?->equipe;
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(TransfertLigne::class);
    }

    /** @deprecated commission legacy (moteur CommissionLogistiqueService) — historique en lecture seule */
    public function commission(): HasOne
    {
        return $this->hasOne(CommissionLogistique::class);
    }

    /** Commissions générées par le moteur générique (CommissionEnveloppeGenerator), organisations migrées uniquement. */
    public function commissions(): MorphMany
    {
        return $this->morphMany(CommissionEnveloppe::class, 'source');
    }

    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function validateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function activites(): HasMany
    {
        return $this->hasMany(TransfertActivite::class)->orderBy('created_at');
    }

    public function retours(): HasMany
    {
        return $this->hasMany(TransfertRetour::class)->orderBy('created_at');
    }

    // ── Accessors ─────────────────────────────────────────────────────────────

    public function getStatutLabelAttribute(): string
    {
        return $this->statut instanceof StatutTransfert ? $this->statut->label() : '';
    }

    // ── Méthodes d'état ───────────────────────────────────────────────────────

    /** Transport par un moyen extérieur à la flotte (ADR 0084, TRL-009). */
    public function isHorsFlotte(): bool
    {
        return $this->mode_transport === ModeTransportTransfert::AUTRE;
    }

    /** Le transport s'organise et se modifie jusqu'à l'expédition (ADR 0084, TRL-007). */
    public function isTransportModifiable(): bool
    {
        return in_array($this->statut, [StatutTransfert::BROUILLON, StatutTransfert::CHARGEMENT], true);
    }

    public function isBrouillon(): bool
    {
        return $this->statut === StatutTransfert::BROUILLON;
    }

    public function isEditable(): bool
    {
        return $this->statut instanceof StatutTransfert && $this->statut->isEditable();
    }

    public function isTransit(): bool
    {
        return $this->statut === StatutTransfert::TRANSIT;
    }

    public function isReception(): bool
    {
        return $this->statut === StatutTransfert::RECEPTION;
    }

    public function isCloture(): bool
    {
        return $this->statut === StatutTransfert::CLOTURE;
    }

    public function isAnnule(): bool
    {
        return $this->statut === StatutTransfert::ANNULE;
    }

    public function isRetourne(): bool
    {
        return $this->statut === StatutTransfert::RETOURNE;
    }

    /**
     * Source de vérité unique de l'éligibilité au retour (ADR 0029) — relue par la Policy, l'écran
     * et TransfertRetourService. Un retour n'est possible qu'une fois la marchandise partie et
     * avant la clôture : en TRANSIT (quantité retournable = chargée − retournée) ou en RECEPTION
     * (seul ce qui n'a pas été reçu, et depuis l'ADR 0081 seulement les parts « Ramené au site
     * source » ou « Erreur de chargement » en attente, cf. TransfertLigne::quantite_retournable).
     */
    public function raisonRetourImpossible(): ?string
    {
        if (! in_array($this->statut, [StatutTransfert::TRANSIT, StatutTransfert::RECEPTION], true)) {
            return 'Un retour ne peut être enregistré qu\'une fois la marchandise partie et avant la clôture du transfert.';
        }

        $this->loadMissing('lignes');
        $this->lignes->each->setRelation('transfert', $this);

        if ($this->lignes->every(fn (TransfertLigne $l) => $l->quantite_retournable <= 0)) {
            return $this->isTransit()
                ? 'Toute la marchandise chargée a déjà été retournée.'
                : 'Rien ne peut revenir au site source : la marchandise a été reçue ou déjà retournée, et seul un écart déclaré « Ramené au site source » ou « Erreur de chargement » revient après la réception.';
        }

        return null;
    }

    public function isRetournable(): bool
    {
        return $this->raisonRetourImpossible() === null;
    }

    /**
     * Source de vérité unique de l'éligibilité au changement de destination (ADR 0077), relue par la
     * Policy, l'écran et ChangementDestinationTransfertService. Possible en chargement et en
     * livraison en cours, jamais après une première réception, même invalidée depuis
     * (`premiere_reception_at` n'est jamais effacée). En brouillon, la destination se modifie par
     * l'écran « Modifier ».
     */
    public function raisonChangementDestinationImpossible(): ?string
    {
        if ($this->premiere_reception_at !== null) {
            return 'Ce transfert a déjà été réceptionné une fois : sa destination ne peut plus être changée, même après invalidation de la réception.';
        }

        if ($this->statut === StatutTransfert::BROUILLON) {
            return 'Un transfert en brouillon change de destination par « Modifier ».';
        }

        if (! in_array($this->statut, [StatutTransfert::CHARGEMENT, StatutTransfert::TRANSIT], true)) {
            return 'La destination ne peut être changée qu\'en chargement ou en livraison en cours.';
        }

        return null;
    }

    public function isRedirigeable(): bool
    {
        return $this->raisonChangementDestinationImpossible() === null;
    }

    /**
     * Date de première réception à conserver quand une réception est invalidée : celle déjà connue,
     * sinon la date d'arrivée réelle que l'invalidation efface (réception antérieure à l'ADR 0077
     * sans trace reprise), sinon maintenant. Une réception invalidée a forcément eu lieu.
     */
    public function premiereReceptionAConserver(): Carbon
    {
        return $this->premiere_reception_at
            ?? $this->date_arrivee_reelle
            ?? now();
    }

    public function isAnnulable(): bool
    {
        return $this->statut instanceof StatutTransfert && $this->statut->isAnnulable();
    }

    public function isTerminal(): bool
    {
        return $this->statut instanceof StatutTransfert && $this->statut->isTerminal();
    }

    public function isValideeAdmin(): bool
    {
        return $this->validation_reception === 'accord';
    }

    public function isRefuseeAdmin(): bool
    {
        return $this->validation_reception === 'refus';
    }

    public function hasValidationAdmin(): bool
    {
        return $this->validation_reception !== null;
    }
}
